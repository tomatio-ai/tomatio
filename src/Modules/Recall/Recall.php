<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Recall;

use AgentBrain\Core\Text;
use AgentBrain\Modules\DataStore\StoreMemory;
use AgentBrain\Modules\DataStore\TioDayIds;
use AgentBrain\Modules\Identity\Scopes;
use AgentBrain\Modules\Memory\MemoryRepository;
use AgentBrain\Modules\Review\ProposalService;
use InvalidArgumentException;
use Throwable;

/**
 * REC-1/REC-2/REC-3/REC-4: scoped, ranked search across raw memory and
 * approved knowledge/procedures.
 *
 * Every dependency is constructor-injectable so tests can substitute e.g. a
 * Scopes double that throws, or a poisoned vector-candidate filter, without
 * touching global state.
 */
class Recall {

	public const DEFAULT_LIMIT = 20;

	private Scopes $scopes;
	private MemoryScopedSearch $memorySearch;
	private KnowledgeSearch $knowledgeSearch;
	private MemoryRepository $memoryRepository;

	public function __construct(
		?Scopes $scopes = null,
		?MemoryScopedSearch $memorySearch = null,
		?KnowledgeSearch $knowledgeSearch = null,
		?MemoryRepository $memoryRepository = null
	) {
		$this->scopes           = $scopes ?? new Scopes();
		$this->memorySearch     = $memorySearch ?? new MemoryScopedSearch();
		$this->knowledgeSearch  = $knowledgeSearch ?? new KnowledgeSearch();
		$this->memoryRepository = $memoryRepository ?? new MemoryRepository();
	}

	/**
	 * @param array{limit?:int, since?:string, scope_ids?:int[]} $opts since: a
	 *        'Y-m-d H:i:s' UTC lower bound on created (see parseSince()).
	 *        #1190: with since and an empty $q, the newest rows the caller may
	 *        read, newest first. scope_ids (#1279, a project's scopes) narrows
	 *        the caller's read scopes; it never widens them.
	 * @return array<int, array{kind:string, id:int, scope_id:int, score:float, relevance:float, match:string, search_keys:?string, excerpt:string, created:string, importance:int, agent_id:int, client:?string, lifecycle:?string, updated:?string, origin:?string}>
	 */
	public function search( int $userId, string $q, array $opts = [] ): array {
		try {
			$allowedScopeIds = $this->scopes->readScopeIds( $userId );
			if ( isset( $opts['scope_ids'] ) ) {
				$allowedScopeIds = array_values( array_intersect( $allowedScopeIds, array_map( 'intval', (array) $opts['scope_ids'] ) ) );
			}
		} catch ( Throwable $e ) {
			// REC-1: any exception in scope resolution ⇒ empty result, fail
			// closed. Never let the exception propagate to the caller and
			// never fall back to "unfiltered".
			$this->audit( $userId, 'error' );

			return [];
		}

		if ( $allowedScopeIds === [] ) {
			$this->audit( $userId, 'denied' );

			return [];
		}

		$limit = max( 1, min( MemoryScopedSearch::MAX_LIMIT, (int) ( $opts['limit'] ?? self::DEFAULT_LIMIT ) ) );
		$since = isset( $opts['since'] ) && $opts['since'] !== '' ? $opts['since'] : null;

		if ( trim( $q ) === '' ) {
			if ( $since === null ) {
				return [];
			}

			// #1190: "what's new?" -- the newest rows, no ranking.
			$rows = array_map( function ( array $row ): array {
				$c = $this->memoryRowToCandidate( $row );

				return $c + [ 'score' => 1.0, 'relevance_norm' => 1.0, 'match' => 'recent' ];
			}, $this->memorySearch->latest( $allowedScopeIds, $limit, $since ) );
			$rows = self::kept( $rows, $userId );
			$this->audit( $userId, 'ok' );

			return array_values( array_map( [ self::class, 'present' ], $rows ) );
		}

		$useLike = $this->memorySearch->usesLikeFallback( $allowedScopeIds );
		// With since, older matches are dropped below, so look further.
		$fetch = $since !== null ? min( MemoryScopedSearch::MAX_LIMIT, $limit * 5 ) : $limit;

		$candidates = [];

		foreach ( $this->memorySearch->search( $q, $allowedScopeIds, $fetch, $useLike ) as $row ) {
			$candidates[] = $this->memoryRowToCandidate( $row );
		}

		foreach ( $this->knowledgeSearch->search( $q, $allowedScopeIds, $fetch, $useLike ) as $row ) {
			$candidates[] = $this->postRowToCandidate( $row );
		}

		foreach ( $this->vectorCandidates( $userId, $q, $allowedScopeIds ) as $candidate ) {
			$candidates[] = $candidate;
		}

		$candidates = $this->withSynonymFallback( $candidates, $q, $allowedScopeIds, $limit, $useLike );

		if ( $since !== null ) {
			$candidates = array_values( array_filter(
				$candidates,
				static fn ( array $c ): bool => (string) ( $c['created'] ?? '' ) >= $since
			) );
		}

		// #1551: before ranking and before the limit, so what is left out
		// never takes the place of a result the caller may have.
		$candidates = self::kept( $candidates, $userId );

		$candidates = Ranker::normalizeRelevance( $candidates );

		foreach ( $candidates as $i => $candidate ) {
			// Floor after normalisation so an exact keyword match is never 0
			// (keyword 0.5-1, synonym 0.25-0.5); a synonym-only batch is still
			// ranked below an equal literal match.
			$candidates[ $i ]['relevance_norm'] = Ranker::floorRelevance( (float) $candidate['relevance_norm'], (string) ( $candidate['match'] ?? 'keyword' ), Synonyms::WEIGHT );
		}

		foreach ( $candidates as $i => $candidate ) {
			// #1205: a page store copy ranks below written notes, unless the
			// query names it (its short ID or exact title): then it leads.
			$isCopy                        = ( $candidate['origin'] ?? null ) === StoreMemory::ORIGIN;
			$candidates[ $i ]['named']     = $isCopy && self::namesCopy( $q, $candidate );
			$candidates[ $i ]['page_copy'] = $isCopy && ! $candidates[ $i ]['named'];
			$candidates[ $i ]['score']     = Ranker::score( $candidates[ $i ] );
		}

		usort( $candidates, [ self::class, 'compare' ] );

		$candidates = self::pick( $candidates, $limit );

		$this->audit( $userId, 'ok' );

		return array_values( array_map( [ self::class, 'present' ], $candidates ) );
	}

	/**
	 * `tomatio/recall_candidates` (#1551): lets a module leave candidates
	 * out for one reader, such as items marked sensitive for an agent under
	 * the sensitivity ceiling. A filter can only take rows away: anything
	 * that is not a list of the rows it was given is ignored.
	 *
	 * @param array<int, array<string, mixed>> $candidates
	 * @return array<int, array<string, mixed>>
	 */
	private static function kept( array $candidates, int $userId ): array {
		if ( $candidates === [] || ! function_exists( 'apply_filters' ) ) {
			return $candidates;
		}
		$kept = apply_filters( 'tomatio/recall_candidates', $candidates, $userId );

		return is_array( $kept ) && count( $kept ) <= count( $candidates ) ? array_values( $kept ) : $candidates;
	}

	/**
	 * One result row as callers see it.
	 *
	 * @param array<string, mixed> $c
	 * @return array{kind:string, id:int, scope_id:int, score:float, relevance:float, match:string, search_keys:?string, excerpt:string, created:string, importance:int, agent_id:int, client:?string, lifecycle:?string, updated:?string, origin:?string}
	 */
	private static function present( array $c ): array {
		return [
			'kind'       => $c['kind'],
			'id'         => $c['id'],
			'scope_id'   => $c['scope_id'],
			// score is the combined rank (relevance, recency, importance,
			// knowledge boost; see Ranker). relevance is match quality only
			// (0.5-1 for a keyword match, 0.25-0.5 for a synonym match: normalised within this result set, then floored so a literal match is never 0); importance is the
			// stored 0-100 value. Callers judging "does this match?" should
			// read relevance, not score.
			'score'      => round( $c['score'], 6 ),
			'relevance'  => round( (float) $c['relevance_norm'], 6 ),
			'match'      => (string) ( $c['match'] ?? 'keyword' ),
			'search_keys' => isset( $c['search_keys'] ) && $c['search_keys'] !== '' ? (string) $c['search_keys'] : null,
			'excerpt'    => $c['excerpt'],
			'created'    => $c['created'],
			'importance' => $c['importance'],
			// C1 (agentbrain-contracts.md "section-get / all Untrusted
			// wrappers carry the real agent_id"): memoryRowToCandidate()
			// and postRowToCandidate() already resolve this (memory rows:
			// agent_id column; knowledge/procedure rows: post_author) —
			// it was being computed and then dropped here before ever
			// reaching Abilities::registerMemorySearch()'s Untrusted::wrap().
			'agent_id'   => (int) ( $c['agent_id'] ?? 0 ),
			// P3 (the design contracts "Fix wave — mixed
			// Kimi + Claude team test", Unit P): result-shaping only —
			// which MCP client wrote the row, null for system-written
			// memories/rows with no client (all knowledge/procedure
			// posts, and any memory row written before this column
			// existed). No change to matching, ranking, or scope
			// filtering.
			'client'     => isset( $c['client'] ) && $c['client'] !== '' ? (string) $c['client'] : null,
			// #594: null for current items; "stale" for a reference page,
			// with updated, when its source last changed it.
			'lifecycle'  => $c['lifecycle'] ?? null,
			'updated'    => isset( $c['lifecycle'] ) ? (string) ( $c['updated'] ?? '' ) : null,
			// #1205: "page store" for a copy the store wrote of a page's item
			// (a TíoDay done entry, decision, comment or closed task); null
			// for a note someone wrote and for knowledge.
			'origin'     => $c['origin'] ?? null,
		];
	}

	/**
	 * #1205: whether $q names this page store copy: one of its words is the
	 * copy's short ID (T12), or $q is the item's exact title (the copy reads
	 * "…: <title>.").
	 *
	 * @param array<string, mixed> $c
	 */
	private static function namesCopy( string $q, array $c ): bool {
		$shortId = StoreMemory::shortIdOf( isset( $c['search_keys'] ) ? (string) $c['search_keys'] : null );
		if ( $shortId !== null ) {
			$words = preg_split( '/[\s,;:.!?()"\'«»“”]+/u', $q, -1, PREG_SPLIT_NO_EMPTY );
			foreach ( is_array( $words ) ? $words : [] as $word ) {
				if ( TioDayIds::normalize( $word ) === $shortId ) {
					return true;
				}
			}
		}

		$fold  = static fn ( string $text ): string => trim( (string) preg_replace( '/\s+/u', ' ', mb_strtolower( $text, 'UTF-8' ) ) );
		$title = rtrim( trim( (string) preg_replace( '/^["\'«“]+|["\'»”]+$/u', '', $fold( $q ) ) ), '.' );

		return $title !== '' && str_contains( $fold( (string) ( $c['content'] ?? '' ) ), ': ' . $title . '.' );
	}

	/**
	 * #1190: a memory-search `since` as a 'Y-m-d H:i:s' UTC bound. Takes a
	 * date (2026-11-26), an ISO 8601 datetime, "today" or "yesterday" (UTC
	 * days), or an age such as 24h, 7d or 2w. Empty means no bound (null).
	 *
	 * @throws InvalidArgumentException When $since is none of those.
	 */
	public static function parseSince( string $since, ?int $now = null ): ?string {
		$raw   = trim( $since );
		$since = strtolower( $raw );
		$now   = $now ?? time();
		if ( $since === '' ) {
			return null;
		}
		if ( $since === 'today' ) {
			return gmdate( 'Y-m-d 00:00:00', $now );
		}
		if ( $since === 'yesterday' ) {
			return gmdate( 'Y-m-d 00:00:00', $now - 86400 );
		}
		if ( preg_match( '/^(\d{1,4})\s*(h|d|w)$/', $since, $m ) === 1 ) {
			$unit = [ 'h' => 3600, 'd' => 86400, 'w' => 604800 ][ $m[2] ];

			return gmdate( 'Y-m-d H:i:s', $now - (int) $m[1] * $unit );
		}
		if ( preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $since, $m ) === 1 ) {
			if ( ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
				throw new InvalidArgumentException( 'since: not a real date' );
			}

			return $since . ' 00:00:00';
		}
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}[t ]\d{2}:\d{2}(:\d{2})?/i', $raw ) === 1 ) {
			$hasZone = (bool) preg_match( '/(z|[+-]\d{2}:?\d{2})$/i', $raw );
			$ts      = strtotime( $hasZone ? $raw : $raw . ' UTC' );
			if ( $ts !== false ) {
				return gmdate( 'Y-m-d H:i:s', $ts );
			}
		}

		throw new InvalidArgumentException( 'since must be a date (2026-11-26), an ISO 8601 datetime, today, yesterday, or an age such as 24h, 7d or 2w' );
	}

	/**
	 * The result order: current items before reference pages (#594), a page
	 * store copy the query names (#1205) before the rest, then combined
	 * score, then match quality, then id.
	 *
	 * @param array<string, mixed> $a
	 * @param array<string, mixed> $b
	 */
	private static function compare( array $a, array $b ): int {
		// #594 (PCP 5.5 item 2): reference pages (lifecycle stale) come
		// after every current result, whatever their score.
		$byLifecycle = (int) ( ( $a['lifecycle'] ?? null ) !== null ) <=> (int) ( ( $b['lifecycle'] ?? null ) !== null );
		if ( $byLifecycle !== 0 ) {
			return $byLifecycle;
		}
		// #1205: a search for "T12" or an item's exact title wants that item.
		$byNamed = (int) ! empty( $b['named'] ) <=> (int) ! empty( $a['named'] );
		if ( $byNamed !== 0 ) {
			return $byNamed;
		}
		if ( $a['score'] === $b['score'] ) {
			// Equal combined rank: better match first, then stable by id.
			$byRelevance = $b['relevance_norm'] <=> $a['relevance_norm'];

			return $byRelevance !== 0 ? $byRelevance : $a['id'] <=> $b['id'];
		}

		return $b['score'] <=> $a['score'];
	}

	/**
	 * The first $limit results, keeping room for rows found only through a
	 * synonym (T199): when literal matches fill the list, a quarter of it
	 * goes to the best synonym rows, so work written up in other words
	 * ("simpler TíoDay" for "TíoDay redesign") still shows. Expects $sorted
	 * in compare() order and keeps that order.
	 *
	 * @param array<int, array<string, mixed>> $sorted
	 * @return array<int, array<string, mixed>>
	 */
	private static function pick( array $sorted, int $limit ): array {
		$top     = array_slice( $sorted, 0, $limit );
		$reserve = intdiv( $limit, 4 );
		if ( $reserve === 0 || count( $sorted ) <= $limit ) {
			return $top;
		}

		$shown = count( array_filter( $top, static fn ( array $c ): bool => ( $c['match'] ?? 'keyword' ) === 'synonym' ) );
		$more  = array_slice( array_values( array_filter(
			array_slice( $sorted, $limit ),
			static fn ( array $c ): bool => ( $c['match'] ?? 'keyword' ) === 'synonym'
		) ), 0, max( 0, $reserve - $shown ) );
		if ( $more === [] ) {
			return $top;
		}

		$top = array_merge( array_slice( $top, 0, $limit - count( $more ) ), $more );
		usort( $top, [ self::class, 'compare' ] );

		return $top;
	}

	/**
	 * #64: retry with synonym terms only and merge the new rows in, marked
	 * match=synonym (their normalised relevance is down-weighted by
	 * Synonyms::WEIGHT). Rows already found by the literal query are never
	 * replaced or boosted. T199: this runs even when the literal query
	 * fills the list; pick() keeps room for the synonym rows.
	 *
	 * @param array<int, array<string, mixed>> $candidates
	 * @param int[]                            $allowedScopeIds
	 * @return array<int, array<string, mixed>>
	 */
	private function withSynonymFallback( array $candidates, string $q, array $allowedScopeIds, int $limit, bool $useLike ): array {
		$extra = Synonyms::expand( Tokenizer::tokenize( $q ) );
		if ( $extra === [] ) {
			return $candidates;
		}

		$seen = [];
		foreach ( $candidates as $c ) {
			$seen[ $c['kind'] . ':' . $c['id'] ] = true;
		}

		$expanded = implode( ' ', $extra );
		$found    = [];

		foreach ( $this->memorySearch->search( $expanded, $allowedScopeIds, $limit, $useLike ) as $row ) {
			$found[] = $this->memoryRowToCandidate( $row );
		}
		foreach ( $this->knowledgeSearch->search( $expanded, $allowedScopeIds, $limit, $useLike ) as $row ) {
			$found[] = $this->postRowToCandidate( $row );
		}

		foreach ( $found as $c ) {
			$key = $c['kind'] . ':' . $c['id'];
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ]   = true;
			$c['match']     = 'synonym';
			$candidates[]   = $c;
		}

		return $candidates;
	}

	/**
	 * REC-4: resolve+re-check every candidate the vector-search seam offers
	 * before it can ever reach the merged result set. A candidate whose id
	 * doesn't exist, or exists but isn't tagged with one of the caller's
	 * allowed scopes, is silently dropped here — this is the enforcement
	 * point a poisoned/compromised vector index cannot bypass.
	 *
	 * @param int[] $allowedScopeIds
	 * @return array<int, array<string, mixed>>
	 */
	private function vectorCandidates( int $userId, string $q, array $allowedScopeIds ): array {
		if ( ! function_exists( 'apply_filters' ) ) {
			return [];
		}

		$raw = \AgentBrain\Core\Hooks::filter( 'recall_vector_candidates', [], $userId, $q );
		if ( ! is_array( $raw ) ) {
			return [];
		}

		$resolved = [];

		foreach ( $raw as $candidate ) {
			if ( ! is_array( $candidate ) ) {
				continue;
			}

			$kind        = (string) ( $candidate['kind'] ?? '' );
			$id          = (int) ( $candidate['id'] ?? 0 );
			$vectorScore = (float) ( $candidate['score'] ?? 0.0 );

			if ( $id <= 0 ) {
				continue;
			}

			if ( $kind === 'memory' ) {
				$row = $this->memoryRepository->get( $id, $allowedScopeIds );
				if ( $row === null ) {
					continue; // Out of scope or nonexistent: dropped, never merged.
				}
				if ( (string) ( $row['status'] ?? '' ) !== 'active' ) {
					continue; // Rolled up/deleted/proposed: invisible everywhere else in Recall, so dropped here too.
				}
				$row = $this->memoryRowToCandidate( $row );
			} elseif ( $kind === 'knowledge' || $kind === 'procedure' ) {
				$postType = $kind === 'procedure' ? 'ab_procedure' : 'ab_knowledge';
				$row      = $this->knowledgeSearch->getScoped( $id, $allowedScopeIds, $postType );
				if ( $row === null ) {
					continue; // Out of scope, not approved, or nonexistent: dropped.
				}
				$row = $this->postRowToCandidate( $row );
			} else {
				continue;
			}

			$row['relevance'] = max( $row['relevance'], $vectorScore );
			$resolved[]       = $row;
		}

		return $resolved;
	}

	/**
	 * The snippet a memory row shows in search results, as plain text.
	 * Public so a reader that lists memory rows another way (the proxy
	 * agent's child-memory list, #1188) shows the same excerpt.
	 *
	 * Result-shaping only: memory rows are almost always already plain
	 * text, but legacy outcome memories (pre-dating the plain-text write
	 * path) can carry raw Gutenberg block markup the same as
	 * knowledge/procedure posts do. Only run those through
	 * Text::plainTextFromBlocks() -- gated on the literal block-comment
	 * marker -- so ordinary plain-text memory rows are excerpted
	 * byte-for-byte identically to before this fix.
	 */
	public static function memoryExcerpt( string $content ): string {
		$source = str_contains( $content, '<!-- wp:' )
			? self::plainText( $content )
			: $content;

		return self::excerpt( $source );
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	private function memoryRowToCandidate( array $row ): array {
		$content = (string) ( $row['content'] ?? '' );

		return [
			'kind'          => 'memory',
			'id'            => (int) ( $row['id'] ?? 0 ),
			'scope_id'      => (int) ( $row['scope_id'] ?? 0 ),
			'relevance'     => (float) ( $row['relevance'] ?? 0.0 ),
			'importance'    => (int) ( $row['importance'] ?? 0 ),
			'created'       => (string) ( $row['created'] ?? '' ),
			'excerpt'       => self::memoryExcerpt( $content ),
			'content'       => $content,
			'status'        => (string) ( $row['status'] ?? '' ),
			'agent_id'      => (int) ( $row['agent_id'] ?? 0 ),
			'agent_written' => (int) ( $row['agent_written'] ?? 1 ),
			'search_keys'   => isset( $row['search_keys'] ) && is_string( $row['search_keys'] ) ? $row['search_keys'] : null,
			'client'        => isset( $row['client'] ) && $row['client'] !== '' ? (string) $row['client'] : null,
			'origin'        => StoreMemory::isCopy( isset( $row['search_keys'] ) && is_string( $row['search_keys'] ) ? $row['search_keys'] : null ) ? StoreMemory::ORIGIN : null,
		];
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	private function postRowToCandidate( array $row ): array {
		$kind    = ( (string) ( $row['post_type'] ?? '' ) ) === 'ab_procedure' ? 'procedure' : 'knowledge';
		$title   = (string) ( $row['post_title'] ?? '' );
		$content = (string) ( $row['post_content'] ?? '' );
		$id      = (int) ( $row['ID'] ?? 0 );

		$importance = 70;
		if ( function_exists( 'get_post_meta' ) && $id > 0 ) {
			$meta = get_post_meta( $id, 'ab_importance', true );
			if ( is_numeric( $meta ) ) {
				$importance = max( 0, min( 100, (int) $meta ) );
			}
		}

		return [
			'kind'          => $kind,
			'id'            => $id,
			'scope_id'      => (int) ( $row['scope_id'] ?? 0 ),
			'relevance'     => (float) ( $row['relevance'] ?? 0.0 ),
			'importance'    => $importance,
			'created'       => (string) ( $row['post_date_gmt'] ?? '' ),
			// Knowledge/procedure post_content is always Gutenberg block
			// markup; excerpting the raw markup leaked `<!-- wp:paragraph
			// --><p>...` straight into agent-visible search results. Run it
			// through the same plain-text extraction Briefing/ReviewActions
			// already use before building the "title: text" excerpt.
			'excerpt'       => self::excerpt( trim( $title . ': ' . self::plainText( $content ) ) ),
			'content'       => $content !== '' ? $content : $title,
			'status'        => (string) ( $row['post_status'] ?? '' ),
			'agent_id'      => self::resolveKnowledgeAgentId( $id, (int) ( $row['post_author'] ?? 0 ) ),
			'agent_written' => 0,
			'lifecycle'     => isset( $row['lifecycle'] ) && is_string( $row['lifecycle'] ) && $row['lifecycle'] !== '' ? $row['lifecycle'] : null,
			'updated'       => (string) ( $row['post_modified_gmt'] ?? '' ),
		];
	}

	/**
	 * C1 fix-round: single source of truth for "who authored this
	 * knowledge/procedure post" (agentbrain-contracts.md "knowledge:
	 * proposing agent meta ab_proposing_agent else post_author"), so
	 * memory-search (via postRowToCandidate() above) and
	 * Mcp\Abilities::registerKnowledgeRead() can never diverge on the
	 * answer. The proposing agent (set when a fact is proposed into
	 * ab_knowledge via the review pipeline — see
	 * ProposalService::META_PROPOSING_AGENT) is the real author;
	 * post_author is only a fallback for rows that predate/bypass that
	 * pipeline.
	 */
	public static function resolveKnowledgeAgentId( int $postId, int $postAuthor ): int {
		if ( $postId <= 0 || ! function_exists( 'get_post_meta' ) ) {
			return $postAuthor;
		}

		$proposingAgent = (int) get_post_meta( $postId, ProposalService::META_PROPOSING_AGENT, true );

		return $proposingAgent > 0 ? $proposingAgent : $postAuthor;
	}

	/**
	 * Result-shaping helper: strip Gutenberg block markup down to readable
	 * plain text via Core\Text::plainTextFromBlocks(), the same extraction
	 * Briefing/ReviewActions already use. Text::plainTextFromBlocks() relies
	 * on WordPress's wp_strip_all_tags()/parse_blocks(), neither of which
	 * exists under the no-WP unit-test bootstrap (RecallSearchTest exercises
	 * postRowToCandidate() with fakes there) -- guarded the same way the
	 * rest of this class already guards optional WP functions
	 * (function_exists( 'get_post_meta' ) above), so unit coverage keeps
	 * running against plain fixture content unchanged while the real
	 * (integration/production) path gets the fix.
	 */
	private static function plainText( string $content ): string {
		if ( ! function_exists( 'wp_strip_all_tags' ) ) {
			return $content;
		}

		return Text::plainTextFromBlocks( $content );
	}

	private static function excerpt( string $text, int $maxLen = 200 ): string {
		$normalized = preg_replace( '/\s+/', ' ', $text );
		$normalized = trim( $normalized ?? $text );

		if ( mb_strlen( $normalized ) <= $maxLen ) {
			return $normalized;
		}

		return mb_substr( $normalized, 0, $maxLen - 1 ) . '…';
	}

	private function audit( int $userId, string $status ): void {
		if ( ! function_exists( 'do_action' ) ) {
			return;
		}

		\AgentBrain\Core\Hooks::action( 'audit', [
			'actor_id' => $userId,
			'event'    => 'recall_search',
			'status'   => $status,
		] );
	}
}
