<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Provenance;

use AgentBrain\Core\ActionContext;
use AgentBrain\Core\AuthorizedBy;
use AgentBrain\Core\Db;
use AgentBrain\Core\Hooks;
use AgentBrain\Modules\Admin\ScopeVisibility;
use AgentBrain\Modules\AgentId\AgentMeta;
use AgentBrain\Modules\Artifacts\Cpts as ArtifactCpts;
use AgentBrain\Modules\Audit\Repository as AuditRepository;
use AgentBrain\Modules\Identity\Capabilities;
use AgentBrain\Modules\Identity\Scopes;
use AgentBrain\Modules\Memory\MemoryRepository;
use AgentBrain\Modules\Memory\Routing\Router;
use AgentBrain\Modules\ReadLog\Limits;

/**
 * Restricted sources stay restricted (derived-data guard).
 *
 * The scope permission on a source does not stop its content from leaving:
 * an agent that may read a restricted scope can write what it read into a
 * scope more people can read: a summary of a leadership-only plan, written
 * into the whole team's scope. This guard closes that route for agent writes.
 *
 * At write time it gathers the scopes of everything the agent built on:
 *  - every item its MCP session has read so far (ActionContext::sessionReads(),
 *    which unlike the per-write read set is NOT cleared by a write, so an
 *    unrelated write in between does not launder a restricted read), and
 *  - every brain item the write cites.
 *
 * A source scope S widens the target scope T when someone who can read T
 * cannot read S. Curators and administrators see every scope, so they never
 * make a difference either way; only scope grants (ab_read_scopes) count.
 *
 * An agent counts as the person who issued it (B361): a reader of T that is
 * an agent is covered when the agent itself or its issuing person holds a
 * grant for S. A person's own Tíos reading their private scope therefore do
 * not make every other scope "narrower" than it. Two exceptions count as
 * themselves, as before: an agent nobody issued, and an outside assistant
 * with limits (#1539: excerpts only or a daily limit on whole items), which
 * is somebody else's AI even though a person issued it. Only the target's
 * readers are mapped this way: an agent's grant for S never stands in for
 * its person.
 *
 * The site setting OPTION picks what happens to such a write:
 *  - 'review' (default): it is stored but held for a curator (memory rows get
 *    status `proposed`, so no agent reads it until a curator keeps it);
 *  - 'block': it is refused, and the agent is told which scopes it may use;
 *  - 'off': no check.
 *
 * Where it runs (#845):
 *  - memory-write: a held row is stored with status `proposed`; the
 *    compression runner only reads `active` rows, so nothing derived from a
 *    held row (facts, episodes, the knowledge proposals ProposalService
 *    makes from facts) exists until a curator keeps it;
 *  - section-update: a held draft carries META_HOLD; it cannot be published
 *    in one step and only a curator may approve it (which clears the hold),
 *    so an assembled artifact, and the knowledge proposal made from it, is
 *    never built on an uncleared hold;
 *  - comment-convert to a review note (a knowledge proposal): the proposal
 *    carries META_HOLD, shows the reason in the Review inbox and is never
 *    auto-approved (Review\AutoApprove).
 *
 * No self-review (#879): a hold that only the person driving the agent would
 * clear is skipped. When a curator's own agent reads the curator's private
 * scope (the session briefing does that on every connection) and then writes
 * into a team scope, holding the write only asks that curator to approve
 * what they just asked for. So when the person behind the call (AuthorizedBy,
 * or the actor itself when a person writes) is a curator, and every widening
 * source scope is granted to nobody but that person and the acting agent,
 * the write is saved as usual and audited as EVENT_SELF_CLEARED instead, in
 * review and block mode alike. A source scope anyone else holds a grant for
 * (a leadership scope with two leaders), an agent with no person behind it,
 * or a person who is not a curator is still held.
 *
 * Identifiers only: the guard never reads or copies content. When action
 * context is switched off for the site (ActionContext::enabled()), the guard
 * still checks cited items but cannot see reads.
 */
final class ScopeGuard {

	public const OPTION = 'ab_scope_guard';

	/** Filter name (fired as tomatio/scope_guard_mode through Core\Hooks). */
	public const FILTER_MODE = 'scope_guard_mode';

	/** Post meta on a held section or knowledge proposal: the source scope ids. */
	public const META_HOLD = 'ab_scope_hold';

	public const MODES = [ 'review', 'block', 'off' ];

	/** Option holding why each held memory row was held: memory id => source scope ids. */
	public const HOLDS_OPTION = 'ab_scope_holds';

	public const EVENT_HELD    = 'provenance.scope_hold';
	public const EVENT_BLOCKED = 'provenance.scope_block';

	/** Audit event for a write not held because only its own person would review it (#879). */
	public const EVENT_SELF_CLEARED = 'provenance.scope_self_cleared';

	/** Cap on remembered hold reasons; the oldest are dropped first. */
	private const MAX_HOLDS = 500;

	/** @var array<int, int[]>|null scope id => reader user ids, per request. */
	private static ?array $readers = null;

	/** @var array<int, int[]> person id => agents they issued, per request. */
	private static array $own = [];

	/** @var array<int, int>|null agent id => issuing person, per request (B361). */
	private static ?array $issuers = null;

	public static function mode(): string {
		$mode = 'review';
		if ( function_exists( 'get_option' ) ) {
			$mode = (string) get_option( self::OPTION, 'review' );
		}
		if ( function_exists( 'apply_filters' ) ) {
			$mode = (string) Hooks::filter( self::FILTER_MODE, $mode );
		}

		return in_array( $mode, self::MODES, true ) ? $mode : 'review';
	}

	/**
	 * The source scopes that would widen if content built on them were
	 * written into $targetScopeId. [] when the write is fine (or the guard is
	 * off).
	 *
	 * @param array<int, array{kind:string, id:int, version?:int|null}> $cites
	 * @return int[]
	 */
	public static function widenedSources( int $targetScopeId, array $cites = [] ): array {
		if ( self::mode() === 'off' || $targetScopeId <= 0 ) {
			return [];
		}

		$items = array_merge( ActionContext::sessionReads(), $cites );

		return self::widening( $targetScopeId, self::scopesOf( $items ), self::readerMap(), self::issuerMap() );
	}

	/**
	 * Pure core of the check, kept free of WordPress for unit tests: the
	 * source scopes that some reader of the target cannot read. A target
	 * reader listed in $issuers (an agent, B361) is covered when it or its
	 * issuing person holds a grant for the source.
	 *
	 * @param int[]              $sourceScopeIds
	 * @param array<int, int[]>  $readers scope id => reader user ids
	 * @param array<int, int>    $issuers agent id => issuing person, from issuerMap()
	 * @return int[]
	 */
	public static function widening( int $targetScopeId, array $sourceScopeIds, array $readers, array $issuers = [] ): array {
		$target = array_flip( $readers[ $targetScopeId ] ?? [] );
		$out    = [];

		foreach ( array_unique( array_map( 'intval', $sourceScopeIds ) ) as $sourceId ) {
			if ( $sourceId <= 0 || $sourceId === $targetScopeId ) {
				continue;
			}
			$source = array_flip( $readers[ $sourceId ] ?? [] );
			foreach ( $target as $userId => $_ ) {
				$person = (int) ( $issuers[ $userId ] ?? 0 );
				if ( ! isset( $source[ $userId ] ) && ! ( $person > 0 && isset( $source[ $person ] ) ) ) {
					$out[] = $sourceId;
					break;
				}
			}
		}

		sort( $out );

		return $out;
	}

	/**
	 * Splits the widening sources of a write into what is held and what is
	 * cleared as a self-review (#879): [held, selfCleared]. Exactly one of
	 * the two is non-empty when $widened is.
	 *
	 * @param int[] $widened from widenedSources()
	 * @return array{0:int[], 1:int[]}
	 */
	public static function split( array $widened, int $actorId ): array {
		if ( $widened === [] ) {
			return [ [], [] ];
		}

		$person = self::reviewerFor( $actorId );
		if ( $person > 0 && self::selfReview( $widened, self::readerMap(), $person, $actorId, self::ownAgents( $person ) ) ) {
			return [ [], $widened ];
		}

		return [ $widened, [] ];
	}

	/**
	 * Pure core of the self-review test, kept free of WordPress for unit
	 * tests: true when no one but $personId, $actorId and the person's own
	 * agents ($ownAgents, #958) holds a read grant for any of the widening
	 * source scopes.
	 *
	 * @param int[]             $widened
	 * @param array<int, int[]> $readers scope id => reader user ids
	 * @param int[]             $ownAgents agents $personId issued
	 */
	public static function selfReview( array $widened, array $readers, int $personId, int $actorId, array $ownAgents = [] ): bool {
		if ( $widened === [] || $personId <= 0 ) {
			return false;
		}

		$own = array_flip( array_map( 'intval', $ownAgents ) );

		foreach ( $widened as $scopeId ) {
			foreach ( $readers[ (int) $scopeId ] ?? [] as $userId ) {
				$userId = (int) $userId;
				if ( $userId !== $personId && $userId !== $actorId && ! isset( $own[ $userId ] ) ) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * The person who would review a hold on $actorId's write themselves: the
	 * person behind the call (AuthorizedBy), or the actor when it is a person,
	 * and only when that person is a curator who may approve both memory and
	 * sections. 0 otherwise (a pure agent, an agent as the "person", a member).
	 */
	public static function reviewerFor( int $actorId ): int {
		if ( $actorId <= 0 || ! function_exists( 'get_userdata' ) || ! function_exists( 'user_can' ) ) {
			return 0;
		}

		return self::curator( AuthorizedBy::id() > 0 ? AuthorizedBy::id() : $actorId );
	}

	/**
	 * $person when they are a person (not an agent) who may approve both
	 * memory and sections; 0 otherwise.
	 */
	public static function curator( int $person ): int {
		if ( $person <= 0 || ! function_exists( 'get_userdata' ) || ! function_exists( 'user_can' ) ) {
			return 0;
		}

		$user = get_userdata( $person );
		if ( ! $user instanceof \WP_User || in_array( Capabilities::ROLE_AGENT, (array) $user->roles, true ) ) {
			return 0;
		}

		if ( ! user_can( $person, Capabilities::CAP_APPROVE_KNOWLEDGE ) || ! user_can( $person, Capabilities::CAP_MANAGE_ARTIFACTS ) ) {
			return 0;
		}

		return $person;
	}

	/**
	 * The agents $personId issued (AgentMeta::ISSUED_BY): their own Tíos,
	 * which count as that person in the self-review test (#958).
	 *
	 * @return int[]
	 */
	public static function ownAgents( int $personId ): array {
		if ( $personId <= 0 || ! function_exists( 'get_users' ) ) {
			return [];
		}
		if ( ! isset( self::$own[ $personId ] ) ) {
			$ids = get_users( [
				'role'        => Capabilities::ROLE_AGENT,
				'meta_key'    => AgentMeta::ISSUED_BY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- once per write, cached per request.
				'meta_value'  => (string) $personId, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- as above.
				'fields'      => 'ID',
				'number'      => 1000,
				'count_total' => false,
			] );

			self::$own[ $personId ] = array_values( array_map( 'intval', $ids ) );
		}

		return self::$own[ $personId ];
	}

	/**
	 * Releases open memory holds that today's rule would not hold. The
	 * widening is worked out again for the row's scope from the remembered
	 * source scopes (B361: a person's own agents count as the person, so a
	 * row held only because of them goes); what still widens is released
	 * when only its own person would review it (#958: rows held before #879,
	 * or held because the person's other Tíos could read the source scope).
	 * The person is the one the write was made for (the row's `via`), else
	 * the writing agent when it is a person. A suggestion (B360) and a row
	 * the sensitivity router also held stay held. A released row becomes
	 * active, its hold is forgotten, and it is audited as EVENT_SELF_CLEARED.
	 * Returns how many were released.
	 */
	public static function releaseSelfReviewHolds(): int {
		if ( ! function_exists( 'get_option' ) ) {
			return 0;
		}

		$holds = get_option( self::HOLDS_OPTION, [] );
		if ( ! is_array( $holds ) || $holds === [] ) {
			return 0;
		}

		global $wpdb;
		$table    = MemoryRepository::memoryTable();
		$released = 0;

		foreach ( $holds as $memoryId => $sources ) {
			$memoryId = (int) $memoryId;
			$rows     = Db::getResults( "SELECT * FROM {$table} WHERE id = %d", [ $memoryId ] );
			// B360: a suggestion waits for its person whatever else held it.
			if ( $rows === [] || (string) $rows[0]['status'] !== 'proposed' || ! is_array( $sources ) || (int) ( $rows[0]['suggestion'] ?? 0 ) > 0 ) {
				continue;
			}

			$actor  = (int) $rows[0]['agent_id'];
			$scopes = array_values( array_map( 'intval', $sources ) );
			$still  = self::widening( (int) $rows[0]['scope_id'], $scopes, self::readerMap(), self::issuerMap() );
			if ( $still !== [] ) {
				$person = self::curator( (int) ( $rows[0]['via'] ?? 0 ) > 0 ? (int) $rows[0]['via'] : $actor );
				if ( $person <= 0 || ! self::selfReview( $still, self::readerMap(), $person, $actor, self::ownAgents( $person ) ) ) {
					continue;
				}
			}
			if ( self::sensitiveHold( $memoryId ) ) {
				continue;
			}

			$updated = $wpdb->update( $table, [ 'status' => 'active' ], [ 'id' => $memoryId, 'status' => 'proposed' ], [ '%s' ], [ '%d', '%s' ] );
			if ( (int) $updated !== 1 ) {
				continue;
			}

			self::forgetHold( $memoryId );
			self::audit( $actor, self::EVENT_SELF_CLEARED, 'ab_memory', (string) $memoryId, (int) $rows[0]['scope_id'], $scopes );
			++$released;
		}

		return $released;
	}

	/**
	 * Whether the sensitivity router also held this memory row (its audit
	 * row Router::EVENT_SENSITIVE), so releasing the scope hold alone must
	 * not make it readable. Audit rows older than the retention are gone;
	 * a row that old is released on the scope rule alone, as before B361.
	 */
	private static function sensitiveHold( int $memoryId ): bool {
		$rows = Db::getResults(
			'SELECT id FROM ' . AuditRepository::tableName() . ' WHERE event = %s AND object_type = %s AND object_id = %s LIMIT 1',
			[ Router::EVENT_SENSITIVE, 'ab_memory', (string) $memoryId ]
		);

		return $rows !== [];
	}

	/**
	 * The scope ids of the given brain items. Unknown or scope-less items are
	 * skipped: they cannot be more restricted than the brain itself.
	 *
	 * @param array<int, array{kind:string, id:int}> $items
	 * @return int[]
	 */
	public static function scopesOf( array $items ): array {
		$memoryIds = [];
		$postIds   = [];

		foreach ( $items as $item ) {
			$kind = (string) $item['kind'];
			$id   = (int) $item['id'];
			if ( $id <= 0 ) {
				continue;
			}
			if ( $kind === 'memory' ) {
				$memoryIds[ $id ] = $id;
			} elseif ( in_array( $kind, [ 'knowledge', 'procedure', 'section', 'artifact' ], true ) ) {
				$postIds[ $id ] = $kind;
			}
		}

		$scopes = [];

		if ( $memoryIds !== [] ) {
			$ids  = array_values( $memoryIds );
			$rows = Db::getResults(
				'SELECT DISTINCT scope_id FROM ' . MemoryRepository::memoryTable()
				. ' WHERE id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')',
				$ids
			);
			foreach ( $rows as $row ) {
				$scopes[] = (int) $row['scope_id'];
			}
		}

		foreach ( $postIds as $id => $kind ) {
			if ( $kind === 'knowledge' || $kind === 'procedure' ) {
				$terms = function_exists( 'wp_get_post_terms' ) ? wp_get_post_terms( $id, Scopes::TAXONOMY, [ 'fields' => 'ids' ] ) : [];
				if ( is_array( $terms ) ) {
					foreach ( $terms as $termId ) {
						$scopes[] = (int) $termId;
					}
				}
				continue;
			}

			$artifactId = $kind === 'section' && function_exists( 'wp_get_post_parent_id' ) ? (int) wp_get_post_parent_id( $id ) : $id;
			$scopeId    = $artifactId > 0 && function_exists( 'get_post_meta' ) ? (int) get_post_meta( $artifactId, ArtifactCpts::META_SCOPE_ID, true ) : 0;
			if ( $scopeId > 0 ) {
				$scopes[] = $scopeId;
			}
		}

		return array_values( array_unique( array_filter( $scopes, static fn ( int $s ): bool => $s > 0 ) ) );
	}

	/**
	 * Every scope's readers from scope grants (ab_read_scopes user meta), read
	 * once per request.
	 *
	 * @return array<int, int[]>
	 */
	public static function readerMap(): array {
		if ( self::$readers !== null ) {
			return self::$readers;
		}

		global $wpdb;
		self::$readers = [];
		if ( ! isset( $wpdb->usermeta ) ) {
			return self::$readers;
		}

		$rows = Db::getResults(
			"SELECT user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key = %s",
			[ Scopes::META_READ_SCOPES ]
		);

		foreach ( $rows as $row ) {
			$value = function_exists( 'maybe_unserialize' ) ? maybe_unserialize( $row['meta_value'] ) : null;
			if ( ! is_array( $value ) ) {
				continue;
			}
			foreach ( $value as $scopeId ) {
				if ( is_int( $scopeId ) || ( is_string( $scopeId ) && ctype_digit( $scopeId ) ) ) {
					self::$readers[ (int) $scopeId ][] = (int) $row['user_id'];
				}
			}
		}

		return self::$readers;
	}

	/**
	 * Every agent that counts as its issuing person in widening() (B361):
	 * agent id => the person (not an agent) in its AgentMeta::ISSUED_BY.
	 * Outside assistants with limits (#1539) are left out, so they count as
	 * themselves. Read once per request.
	 *
	 * @return array<int, int>
	 */
	public static function issuerMap(): array {
		if ( self::$issuers !== null ) {
			return self::$issuers;
		}

		global $wpdb;
		self::$issuers = [];
		if ( ! isset( $wpdb->usermeta ) || ! function_exists( 'get_users' ) ) {
			return self::$issuers;
		}

		$issued = [];
		foreach ( Db::getResults( "SELECT user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key = %s", [ AgentMeta::ISSUED_BY ] ) as $row ) {
			$issued[ (int) $row['user_id'] ] = (int) $row['meta_value'];
		}
		if ( $issued === [] ) {
			return self::$issuers;
		}

		$limits = [];
		foreach ( Db::getResults(
			"SELECT user_id, meta_key, meta_value FROM {$wpdb->usermeta} WHERE meta_key IN (%s, %s)",
			[ Limits::META_EXCERPTS, Limits::META_DAILY ]
		) as $row ) {
			$limits[ (int) $row['user_id'] ][ (string) $row['meta_key'] ] = (string) $row['meta_value'];
		}

		$agents = array_flip( array_map( 'intval', get_users( [ 'role' => Capabilities::ROLE_AGENT, 'fields' => 'ID', 'number' => -1, 'count_total' => false ] ) ) );

		self::$issuers = self::issuers( $issued, $agents, $limits );

		return self::$issuers;
	}

	/**
	 * Pure core of issuerMap(), kept free of WordPress for unit tests.
	 *
	 * @param array<int, int>                    $issued agent id => ISSUED_BY value
	 * @param array<int, mixed>                  $agents user ids with the agent role, as keys
	 * @param array<int, array<string, string>>  $limits user id => #1539 limit meta (key => value)
	 * @return array<int, int>
	 */
	public static function issuers( array $issued, array $agents, array $limits ): array {
		$out = [];
		foreach ( $issued as $agentId => $person ) {
			$agentId = (int) $agentId;
			$person  = (int) $person;
			if ( $person <= 0 || $person === $agentId || ! isset( $agents[ $agentId ] ) || isset( $agents[ $person ] ) ) {
				continue;
			}
			if ( self::outsideAssistant( $limits[ $agentId ] ?? [] ) ) {
				continue;
			}
			$out[ $agentId ] = $person;
		}

		return $out;
	}

	/**
	 * Whether an agent's #1539 limits mark it as an outside assistant: it is
	 * excerpts only, or it has a daily limit on whole items. An end date
	 * alone does not: a proxy's children get one by default (#1188).
	 *
	 * @param array<string, string> $meta Limits::META_EXCERPTS / META_DAILY values
	 */
	public static function outsideAssistant( array $meta ): bool {
		$daily = $meta[ Limits::META_DAILY ] ?? '';

		return ( $meta[ Limits::META_EXCERPTS ] ?? '' ) === '1' || ( is_numeric( $daily ) && (int) $daily > 0 );
	}

	/**
	 * Scope names for messages, "Name (id)". Only called with scopes the agent read itself.
	 *
	 * @param int[] $scopeIds
	 */
	public static function labels( array $scopeIds ): string {
		$names = [];
		foreach ( $scopeIds as $id ) {
			$term    = function_exists( 'get_term' ) ? get_term( (int) $id, Scopes::TAXONOMY ) : null;
			$names[] = $term instanceof \WP_Term ? sprintf( '%s (scope_id %d)', $term->name, (int) $id ) : sprintf( 'scope_id %d', (int) $id );
		}

		return implode( ', ', $names );
	}

	/**
	 * Remembers why a memory row was held, for the Review inbox.
	 *
	 * @param int[] $sourceScopeIds
	 */
	public static function rememberHold( int $memoryId, array $sourceScopeIds ): void {
		if ( $memoryId <= 0 || ! function_exists( 'get_option' ) ) {
			return;
		}

		$holds = get_option( self::HOLDS_OPTION, [] );
		$holds = is_array( $holds ) ? $holds : [];

		$holds[ $memoryId ] = array_values( array_map( 'intval', $sourceScopeIds ) );
		if ( count( $holds ) > self::MAX_HOLDS ) {
			$holds = array_slice( $holds, - self::MAX_HOLDS, null, true );
		}

		update_option( self::HOLDS_OPTION, $holds, false );
	}

	/** @return int[] the source scopes a held memory row was built from, [] if it was not held. */
	public static function holdFor( int $memoryId ): array {
		$holds = function_exists( 'get_option' ) ? get_option( self::HOLDS_OPTION, [] ) : [];

		return is_array( $holds ) && isset( $holds[ $memoryId ] ) && is_array( $holds[ $memoryId ] )
			? array_values( array_map( 'intval', $holds[ $memoryId ] ) )
			: [];
	}

	public static function forgetHold( int $memoryId ): void {
		if ( ! function_exists( 'get_option' ) ) {
			return;
		}

		$holds = get_option( self::HOLDS_OPTION, [] );
		if ( is_array( $holds ) && isset( $holds[ $memoryId ] ) ) {
			unset( $holds[ $memoryId ] );
			update_option( self::HOLDS_OPTION, $holds, false );
		}
	}

	/**
	 * Names a curator may see: scope names are not secret to someone who reviews this scope.
	 *
	 * @param int[] $scopeIds
	 */
	public static function curatorLabels( int $curatorId, array $scopeIds ): string {
		$names = [];
		foreach ( $scopeIds as $id ) {
			if ( ! ScopeVisibility::canSeeScope( $curatorId, (int) $id ) ) {
				$names[] = __( 'a scope you cannot see', 'tomatio' );
				continue;
			}
			$term    = function_exists( 'get_term' ) ? get_term( (int) $id, Scopes::TAXONOMY ) : null;
			$names[] = $term instanceof \WP_Term ? $term->name : '#' . (int) $id;
		}

		return implode( ', ', array_unique( $names ) );
	}

	/** The scope a section is written into: its artifact's scope, 0 if none. */
	public static function sectionScope( int $sectionId ): int {
		if ( $sectionId <= 0 || ! function_exists( 'wp_get_post_parent_id' ) ) {
			return 0;
		}

		$artifactId = (int) wp_get_post_parent_id( $sectionId );

		return $artifactId > 0 ? (int) get_post_meta( $artifactId, ArtifactCpts::META_SCOPE_ID, true ) : 0;
	}

	/**
	 * Marks a section or knowledge proposal as held, adding to any earlier hold.
	 *
	 * @param int[] $sourceScopeIds
	 */
	public static function holdPost( int $postId, array $sourceScopeIds ): void {
		if ( $postId <= 0 || ! function_exists( 'update_post_meta' ) ) {
			return;
		}

		$merged = array_values( array_unique( array_merge( self::postHold( $postId ), array_map( 'intval', $sourceScopeIds ) ) ) );
		sort( $merged );
		update_post_meta( $postId, self::META_HOLD, $merged );
	}

	/** @return int[] the source scopes a post is held for, [] if it is not held. */
	public static function postHold( int $postId ): array {
		if ( $postId <= 0 || ! function_exists( 'get_post_meta' ) ) {
			return [];
		}

		$hold = get_post_meta( $postId, self::META_HOLD, true );

		return is_array( $hold ) ? array_values( array_filter( array_map( 'intval', $hold ) ) ) : [];
	}

	public static function clearPostHold( int $postId ): void {
		if ( $postId > 0 && function_exists( 'delete_post_meta' ) ) {
			delete_post_meta( $postId, self::META_HOLD );
		}
	}

	/**
	 * Audits a hold or a refusal (identifiers only).
	 *
	 * @param int[] $sourceScopeIds
	 */
	public static function audit( int $actorId, string $event, string $objectType, string $objectId, int $scopeId, array $sourceScopeIds ): void {
		Hooks::action( 'audit', [
			'actor_id'    => $actorId,
			'event'       => $event,
			'status'      => $event === self::EVENT_BLOCKED ? 'denied' : 'ok',
			'object_type' => $objectType,
			'object_id'   => $objectId,
			'meta'        => [ 'scope_id' => $scopeId, 'source_scopes' => array_values( $sourceScopeIds ) ],
		] );
	}

	/**
	 * The refusal an agent gets in block mode.
	 *
	 * @param int[] $sourceScopeIds
	 */
	public static function refusal( array $sourceScopeIds, int $targetScopeId ): \WP_Error {
		return new \WP_Error( 'ab_scope_widening', sprintf(
			/* translators: 1: source scope names, 2: target scope id */
			__( 'Not saved: this session read %1$s, which fewer people can read than scope_id %2$d. Write it to one of those scopes instead, or ask a curator.', 'tomatio' ),
			self::labels( $sourceScopeIds ),
			$targetScopeId
		), [ 'status' => 403 ] );
	}

	/**
	 * The note an agent gets when its write is held.
	 *
	 * @param int[] $sourceScopeIds
	 */
	public static function heldNote( array $sourceScopeIds ): string {
		return sprintf(
			/* translators: %s: source scope names */
			__( 'Saved but held for a curator: this session read %s, which fewer people can read than this scope. Only a curator can approve it.', 'tomatio' ),
			self::labels( $sourceScopeIds )
		);
	}

	/** Tests only. */
	public static function reset(): void {
		self::$readers = null;
		self::$own     = [];
		self::$issuers = null;
	}
}
