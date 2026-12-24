<?php

declare(strict_types=1);

namespace AgentBrain\Modules\DataStore;

use AgentBrain\Core\Db;
use AgentBrain\Modules\Admin\HomeWorkspace;
use AgentBrain\Modules\Identity\Capabilities;
use AgentBrain\Modules\Mcp\AbilityNames;
use AgentBrain\Modules\Mcp\Module as McpModule;
use AgentBrain\Modules\Mcp\SaveCoverage;
use AgentBrain\Modules\Memory\MemoryRepository;
use AgentBrain\Modules\Memory\Suggestions;
use AgentBrain\Modules\Provenance\ItemCites;
use AgentBrain\Modules\Provenance\ScopeGuard;
use AgentBrain\Modules\Review\MemoryProposalQueue;
use AgentBrain\Modules\Review\ReviewAbilities;
use AgentBrain\Modules\Review\ReviewChat;

/**
 * B357: what did not reach the brain, on the person's own TíoDay and over
 * MCP (tioday-unsaved-get). Three lists:
 *
 *  - conversations: conversations of the person's own connections and
 *    agents that changed something and saved no memory, in the last DAYS
 *    days. The B353 record (SaveCoverage::unsavedFor), never its content:
 *    when it started, how long, which app, how many calls.
 *  - items: done and decided items of the person's TíoDay in those days
 *    whose only memory is the automatic copy (StoreMemory), so the why was
 *    never written. See saved() for when an item counts as saved.
 *  - held: memories held for review (status proposed) in scopes the person
 *    reads, when the person may approve knowledge. Text only for the
 *    person's own (written by them or their own agents, or through them).
 *
 * On the page it is the read-only `unsaved` feed, for the TíoDay's person
 * only (anyone else, a keeper or a public link, gets nothing). Approve on
 * the page writes answers/m<id> {status: approve}; written() acts on it
 * only for a page write (a share link or the members address, never an MCP
 * store write) by the TíoDay's person who may approve knowledge, through
 * MemoryProposalQueue::decide(), as the wp-admin Review Queue does. An AI
 * decides through review-decide, with its author-is-not-reviewer rule.
 */
final class NotSaved {

	/** The page's feed. */
	public const COLLECTION = 'unsaved';

	/** How far back conversations and items are looked for, in days. */
	public const DAYS     = 7;
	public const DAYS_MAX = 30;

	/** Entries per list, at most; the counts cover them all. */
	public const LIST_MAX = 50;

	/** An approve answer from the page: answers/m<memory id>. */
	public const ANSWER_PREFIX = 'm';

	/** Pages of a collection read for one list, at most (StoreData::QUERY_MAX_LIMIT each). */
	private const SCAN_PAGES = 10;

	/** Own memories read to find the notes written for items, at most. */
	private const NOTES_MAX = 2000;

	private static bool $busy = false;

	public static function register(): void {
		add_filter( 'tomatio/store_feed', [ self::class, 'feed' ], 10, 4 );
		add_action( 'tomatio/store_written', [ self::class, 'written' ], 20, 5 );
		add_action( 'wp_abilities_api_init', [ self::class, 'registerAbility' ] );
	}

	public static function registerAbility(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		AbilityNames::registerOnce(
			AbilityNames::TIODAY_UNSAVED,
			[
				'label'               => __( 'See what was not saved', 'tomatio' ),
				'description'         => __( 'What did not reach the brain, for the person behind this connection, the same three lists their TíoDay shows under Not saved. conversations: their conversations in the last days that changed something and saved no memory (when, which app, how many calls; never what was said). items: done and decided items on their TíoDay whose only memory is the automatic copy, so the why was never written. held: memories held for review that they may approve, and suggestions their own AIs wrote (suggestion: true; memory-write "suggest"), which they approve or drop themselves. Use it when the person asks what was not saved. Offer to write up an item with memory-write: say why it was done or decided, put its short ID (D12, C3) in search_keys, and cite its copy (cites kind memory, copy_memory_id); it then drops off. A held memory is approved with review-decide when can_decide is true, otherwise by the person on their TíoDay or in the Review Queue; a suggestion of their own AI never in chat, also not on their yes. days: how far back, 1 to 30 (default 7).', 'tomatio' ),
				'category'            => McpModule::CATEGORY,
				'input_schema'        => [
					'type'                 => 'object',
					'properties'           => [
						'days' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => self::DAYS_MAX, 'description' => 'How many days back (default 7).' ],
					],
					'additionalProperties' => false,
				],
				'output_schema'       => [
					'type'       => 'object',
					'properties' => [
						'conversations' => [ 'type' => 'array', 'description' => 'Newest first: {started (UTC), minutes, app (its name), client (the label it sent), calls, changes, todo}.' ],
						'items'         => [ 'type' => 'array', 'description' => 'Newest first: {ref, id (D12 or C3), kind (done or decision), title, date, copy_memory_id, todo}.' ],
						'held'          => [ 'type' => 'array', 'description' => 'Oldest first: {memory_id, scope, created, written_by, own, suggestion, line (own only), can_decide, todo}.' ],
						'counts'        => [ 'type' => 'object', 'description' => '{conversations, items, held}: all of them, also those past the list limit.' ],
						'days'          => [ 'type' => 'integer' ],
						'message'       => [ 'type' => 'string' ],
					],
					'required'   => [ 'conversations', 'items', 'held', 'counts', 'days', 'message' ],
				],
				'permission_callback' => static fn (): bool => self::mcpPerson() > 0,
				'execute_callback'    => static function ( $input ) {
					$person = self::mcpPerson();
					if ( $person <= 0 ) {
						return new \WP_Error( 'ab_forbidden', __( 'Only a person, or an AI acting for one, has a not-saved list.', 'tomatio' ), [ 'status' => 403 ] );
					}
					$input = is_array( $input ) ? $input : [];
					$days  = isset( $input['days'] ) && is_numeric( $input['days'] ) ? (int) $input['days'] : self::DAYS;

					return self::lists( $person, TioDay::forPerson( $person ), time(), max( 1, min( self::DAYS_MAX, $days ) ), true );
				},
			]
		);
	}

	/** The person behind an MCP connection that may use the brain, or 0. */
	private static function mcpPerson(): int {
		$userId = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		if ( $userId <= 0 || ! user_can( $userId, Capabilities::CAP_USE_MCP ) ) {
			return 0;
		}

		return TioDay::person();
	}

	/**
	 * tomatio/store_feed: a TíoDay's `unsaved`, for its person only.
	 *
	 * @param mixed $docs
	 * @return mixed
	 */
	public static function feed( $docs, int $artifactId, string $collection, int $viewerId ) {
		if ( $collection !== self::COLLECTION || ! TioDayIds::isTioDay( $artifactId ) ) {
			return $docs;
		}
		$owner = (int) get_post_meta( $artifactId, HomeWorkspace::META_OWNER, true );
		if ( $viewerId <= 0 || $viewerId !== $owner ) {
			return [];
		}

		return self::docs( self::lists( $owner, $artifactId, time(), self::DAYS, false ) );
	}

	/**
	 * The lists as feed documents: one meta {kind: meta, conversations,
	 * items, held, days}, then each entry with its kind.
	 *
	 * @param array<string, mixed> $lists As lists() gives them.
	 * @return list<array{key: string, value: array<string, mixed>}>
	 */
	public static function docs( array $lists ): array {
		$out = [ [ 'key' => 'meta', 'value' => [ 'kind' => 'meta', 'days' => $lists['days'] ] + $lists['counts'] ] ];
		foreach ( $lists['conversations'] as $n => $c ) {
			$out[] = [ 'key' => 'c' . $n, 'value' => [ 'kind' => 'conversation', 'at' => $c['started'] ] + $c ];
		}
		foreach ( $lists['items'] as $item ) {
			$out[] = [ 'key' => 'i-' . str_replace( ':', '-', $item['ref'] ), 'value' => [ 'kind' => 'item' ] + $item ];
		}
		foreach ( $lists['held'] as $held ) {
			$out[] = [ 'key' => self::ANSWER_PREFIX . $held['memory_id'], 'value' => [ 'kind' => 'held' ] + $held ];
		}

		return $out;
	}

	/**
	 * The three lists of $personId: their TíoDay is $artifactId (0: none,
	 * so no items). $mcp: an AI reads it (held rows say whether this
	 * connection may decide them); otherwise the person's page.
	 *
	 * @return array{conversations: list<array<string, mixed>>, items: list<array<string, mixed>>, held: list<array<string, mixed>>, counts: array{conversations: int, items: int, held: int}, days: int, message: string}
	 */
	public static function lists( int $personId, int $artifactId, int $now, int $days, bool $mcp ): array {
		$since = $now - $days * DAY_IN_SECONDS;
		$own   = self::ownIds( $personId );

		$conversations = array_map(
			static fn ( array $c ): array => [
				'started' => $c['started'],
				'minutes' => $c['minutes'],
				'app'     => $c['app'],
				// B362: the label the app sent, next to its name.
				'client'  => $c['client'],
				'calls'   => $c['calls'],
				'changes' => $c['changes'],
				'todo'    => __( 'It changed things and saved no memory. If it mattered, open that conversation and ask it to save what it did and why.', 'tomatio' ),
			],
			SaveCoverage::unsavedFor( $own, $since )
		);
		$items = $artifactId > 0 ? self::items( $artifactId, $personId, $own, $since ) : [];
		$held  = self::held( $personId, $own, $mcp );

		$counts = [ 'conversations' => count( $conversations ), 'items' => count( $items ), 'held' => count( $held ) ];
		$total  = array_sum( $counts );

		return [
			'conversations' => array_slice( $conversations, 0, self::LIST_MAX ),
			'items'         => array_slice( $items, 0, self::LIST_MAX ),
			'held'          => array_slice( $held, 0, self::LIST_MAX ),
			'counts'        => $counts,
			'days'          => $days,
			'message'       => $total === 0
				/* translators: %d: number of days */
				? sprintf( __( 'Everything of the last %d days reached the brain.', 'tomatio' ), $days )
				/* translators: 1: conversations, 2: items, 3: held memories, 4: number of days */
				: sprintf( __( 'Not saved in the last %4$d days: %1$d conversation(s) that changed things, %2$d done or decided item(s) without a written why, %3$d memory(ies) held for review.', 'tomatio' ), $counts['conversations'], $counts['items'], $counts['held'], $days ),
		];
	}

	/**
	 * The person and their own agents: whose conversations and notes count.
	 *
	 * @return list<int>
	 */
	public static function ownIds( int $personId ): array {
		return array_values( array_unique( array_merge( [ $personId ], ScopeGuard::ownAgents( $personId ) ) ) );
	}

	/**
	 * Done and decided items of the TíoDay since $since that no memory
	 * records but their automatic copy, newest first.
	 *
	 * @param list<int> $own
	 * @return list<array<string, mixed>>
	 */
	public static function items( int $artifactId, int $personId, array $own, int $since ): array {
		$day   = gmdate( 'Y-m-d', $since );
		$found = [];
		foreach ( [ 'done' => 'done', 'decisions' => 'decision' ] as $collection => $kind ) {
			// Keys start with the day (TioDay::allocate), so the read starts there.
			foreach ( self::since( $artifactId, $collection, $day ) as $doc ) {
				$value = is_array( $doc['value'] ?? null ) ? $doc['value'] : [];
				$date  = is_string( $value['date'] ?? null ) && $value['date'] !== '' ? $value['date'] : substr( (string) $doc['key'], 0, 10 );
				if ( strcmp( $date, $day ) < 0 || ( $collection === 'decisions' && TioDay::isSuperseded( $value ) ) ) {
					continue;
				}
				// A merge log memory already records it (StoreMemory::recordedElsewhere).
				if ( (int) ( $value[ StoreMemory::RECORDED_AS ] ?? 0 ) > 0 ) {
					continue;
				}
				$found[] = [
					'ref'            => TioDayIds::REFS[ $collection ] . ':' . $doc['key'],
					'id'             => is_string( $value[ TioDayIds::FIELD ] ?? null ) ? (string) TioDayIds::normalize( $value[ TioDayIds::FIELD ] ) : '',
					'kind'           => $kind,
					'title'          => is_string( $value['title'] ?? null ) ? $value['title'] : (string) $doc['key'],
					'date'           => $date,
					'copy_memory_id' => StoreMemory::memoryOf( $artifactId, $collection, (string) $doc['key'] ),
					'numbers'        => self::numbers( $value['links'] ?? null ),
				];
			}
		}
		if ( $found === [] ) {
			return [];
		}

		$cited = self::citedCopies( array_values( array_filter( array_column( $found, 'copy_memory_id' ) ) ) );
		$notes = self::notes( $personId, $own, $day );

		$out = [];
		foreach ( $found as $item ) {
			if ( self::saved( $item, $cited, $notes ) ) {
				continue;
			}
			$name = $item['id'] !== '' ? $item['id'] : $item['title'];
			unset( $item['numbers'] );
			$out[] = $item + [
				'todo' => $item['kind'] === 'decision'
					/* translators: %s: the decision's short ID or title */
					? sprintf( __( 'Ask an AI to write up %s: why it was decided and what it changes.', 'tomatio' ), $name )
					/* translators: %s: the done item's short ID or title */
					: sprintf( __( 'Ask an AI to write up %s: why it was done and what it changes.', 'tomatio' ), $name ),
			];
		}
		usort( $out, static fn ( array $a, array $b ): int => strcmp( $b['date'], $a['date'] ) ?: strcmp( $b['ref'], $a['ref'] ) );

		return $out;
	}

	/**
	 * The documents of $collection whose key sorts after $day, a page at a
	 * time, at most SCAN_PAGES pages.
	 *
	 * @return \Generator<int, array<string, mixed>>
	 */
	private static function since( int $artifactId, string $collection, string $day ): \Generator {
		$after = $day;
		for ( $n = 0; $n < self::SCAN_PAGES && $after !== null; ++$n ) {
			$page = StoreData::page( $artifactId, $collection, '', 'asc', null, $after, StoreData::QUERY_MAX_LIMIT );
			yield from $page['docs'];
			$after = $page['next'];
		}
	}

	/**
	 * Whether a memory besides its copy records $item. Pure: public for
	 * tests. It does when:
	 *  - a memory cites its copy ($cited holds the copies some active
	 *    memory cites), or
	 *  - one of $notes (the person's own memories since the window began,
	 *    copies left out) written on or after the item's day names the
	 *    item's short ID (D12, C3) as a word, or an issue or pull request
	 *    the item links to (#123, or its address).
	 * Short IDs are per TíoDay, so only the person's own notes are read for
	 * them: someone else's D12 is another item.
	 *
	 * @param array{id: string, date: string, copy_memory_id: int, numbers: list<string>} $item
	 * @param array<int, bool>                                                             $cited
	 * @param list<array{created: string, text: string}>                                   $notes
	 */
	public static function saved( array $item, array $cited, array $notes ): bool {
		if ( $item['copy_memory_id'] > 0 && isset( $cited[ $item['copy_memory_id'] ] ) ) {
			return true;
		}
		$patterns = [];
		if ( $item['id'] !== '' && preg_match( '/^([A-Z])(\d+)$/', $item['id'], $m ) === 1 ) {
			$patterns[] = '/(?<![A-Za-z0-9])' . $m[1] . '-?0*' . $m[2] . '(?![0-9])/i';
		}
		foreach ( $item['numbers'] as $number ) {
			$patterns[] = '/(?<![A-Za-z0-9&])#' . preg_quote( $number, '/' ) . '(?![0-9])/';
			$patterns[] = '~/(?:issues|pulls|pull)/' . preg_quote( $number, '~' ) . '(?![0-9])~';
		}
		if ( $patterns === [] ) {
			return false;
		}
		foreach ( $notes as $note ) {
			if ( strcmp( substr( $note['created'], 0, 10 ), $item['date'] ) < 0 ) {
				continue;
			}
			foreach ( $patterns as $pattern ) {
				if ( preg_match( $pattern, $note['text'] ) === 1 ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * The issue and pull request numbers an item links to.
	 *
	 * @param mixed $links
	 * @return list<string>
	 */
	public static function numbers( $links ): array {
		$out = [];
		foreach ( is_array( $links ) ? $links : [] as $link ) {
			$url = is_array( $link ) && is_string( $link['url'] ?? null ) ? $link['url'] : '';
			if ( preg_match( '~/(?:issues|pulls|pull)/(\d+)(?:[/?#]|$)~', $url, $m ) === 1 ) {
				$out[] = $m[1];
			}
		}

		return array_values( array_unique( $out ) );
	}

	/**
	 * Which of $copyIds an active memory cites.
	 *
	 * @param list<int> $copyIds
	 * @return array<int, bool>
	 */
	private static function citedCopies( array $copyIds ): array {
		if ( $copyIds === [] ) {
			return [];
		}
		$cites  = ItemCites::table();
		$memory = MemoryRepository::memoryTable();
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from Db::table(); placeholders only.
		$rows = Db::getResults(
			"SELECT DISTINCT c.cited_id FROM {$cites} c JOIN {$memory} m ON m.id = c.item_id
				WHERE c.item_kind = %s AND c.cited_kind = %s AND m.status = %s AND c.cited_id IN (" . implode( ', ', array_fill( 0, count( $copyIds ), '%d' ) ) . ')',
			array_merge( [ 'memory', 'memory', 'active' ], $copyIds )
		);
		// phpcs:enable

		$out = [];
		foreach ( $rows as $row ) {
			$out[ (int) $row['cited_id'] ] = true;
		}

		return $out;
	}

	/**
	 * The person's own active memories since $day (written by them or their
	 * agents, or through them), copies left out, newest first.
	 *
	 * @param list<int> $own
	 * @return list<array{created: string, text: string}>
	 */
	private static function notes( int $personId, array $own, string $day ): array {
		$memory = MemoryRepository::memoryTable();
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Db::table(); placeholders only.
		$rows = Db::getResults(
			"SELECT created, search_keys, content FROM {$memory}
				WHERE status = %s AND created >= %s AND (via = %d OR agent_id IN (" . implode( ', ', array_fill( 0, count( $own ), '%d' ) ) . '))
				ORDER BY id DESC LIMIT %d',
			array_merge( [ 'active', $day . ' 00:00:00', $personId ], $own, [ self::NOTES_MAX ] )
		);
		// phpcs:enable

		$out = [];
		foreach ( $rows as $row ) {
			$keys = isset( $row['search_keys'] ) ? (string) $row['search_keys'] : null;
			if ( StoreMemory::isCopy( $keys ) ) {
				continue;
			}
			$out[] = [ 'created' => (string) $row['created'], 'text' => (string) $keys . "\n" . (string) $row['content'] ];
		}

		return $out;
	}

	/**
	 * Memories held for review that $personId may decide, oldest first: for
	 * someone who may approve knowledge, those in scopes they read; for
	 * anyone else, only suggestions their own agents wrote that nothing but
	 * the suggestion holds (B360, Suggestions::personMayDecide).
	 *
	 * @param list<int> $own
	 * @return list<array<string, mixed>>
	 */
	public static function held( int $personId, array $own, bool $mcp ): array {
		if ( $personId <= 0 ) {
			return [];
		}
		$curator = user_can( $personId, Capabilities::CAP_APPROVE_KNOWLEDGE );

		$out = [];
		foreach ( MemoryProposalQueue::pending( $personId ) as $row ) {
			$id         = (int) $row['id'];
			$suggestion = $row['suggestion'] > 0;
			if ( ! $curator && ! ( $suggestion && Suggestions::personMayDecide( $personId, $id ) ) ) {
				continue;
			}
			$via   = MemoryProposalQueue::proposedVia( $id );
			$mine  = $via === $personId || ( $row['agent_id'] > 0 && in_array( (int) $row['agent_id'], $own, true ) );
			$agent = $row['agent_id'] > 0 ? get_userdata( (int) $row['agent_id'] ) : false;
			$entry = [
				'memory_id'  => $id,
				'scope'      => (string) $row['scope'],
				'created'    => (string) $row['created'],
				'written_by' => $agent instanceof \WP_User ? (string) $agent->display_name : '',
				'own'        => $mine,
				'suggestion' => $suggestion,
			];
			// No text of anyone else's memory: the Review Queue shows it.
			if ( $mine ) {
				$entry['line'] = ReviewChat::line( (string) $row['content'] );
			}
			if ( $mcp ) {
				// B360: an AI never decides its person's suggestion in chat.
				$entry['can_decide'] = $curator && ! ReviewAbilities::isOwnItem( (int) $row['agent_id'], [ $via ] ) && ! ReviewAbilities::ownSuggestion( $id );
			}
			if ( $suggestion && $mine ) {
				$entry['todo'] = __( 'An AI suggested saving this. Approve it if it is true and fine for everyone in its scope to read, or drop it.', 'tomatio' );
			} elseif ( $mine ) {
				$entry['todo'] = __( 'Approve it if it is true and fine for everyone in its scope to read.', 'tomatio' );
			} else {
				$entry['todo'] = __( 'Read it in the Review Queue, then approve it there or here.', 'tomatio' );
			}
			$out[]         = $entry;
		}

		return $out;
	}

	/**
	 * tomatio/store_written: Approve on the page, answers/m<id> {status:
	 * approve}, and Drop on a suggestion, {status: drop}. Acted on only for a
	 * page write by the TíoDay's person who may decide that memory
	 * (mayDecide); the answer is removed either way.
	 *
	 * @param mixed                $value
	 * @param array<string, mixed> $by
	 */
	public static function written( int $artifactId, string $collection, string $key, $value, array $by ): void {
		$status = is_array( $value ) ? ( $value['status'] ?? '' ) : '';
		if ( self::$busy || $collection !== TioDayStale::COLLECTION || ! in_array( $status, [ 'approve', 'drop' ], true ) ) {
			return;
		}
		if ( preg_match( '/^' . self::ANSWER_PREFIX . '(\d{1,19})$/', $key, $m ) !== 1 || ! TioDayIds::isTioDay( $artifactId ) ) {
			return;
		}

		self::$busy = true;
		try {
			$userId   = self::pageWriter( $by );
			$memoryId = (int) $m[1];
			// Drop is for suggestions only (B360); other held memories are dropped in the Review Queue.
			if ( $userId > 0 && self::mayDecide( $userId, $artifactId, $memoryId ) && ( $status === 'approve' || Suggestions::kindOf( $memoryId ) > 0 ) ) {
				MemoryProposalQueue::decide( $memoryId, $status === 'approve' ? 'approve' : 'reject', $userId );
			}
			StoreData::delete( $artifactId, TioDayStale::COLLECTION, $key, null, StoreData::anonymousAttribution() );
		} finally {
			self::$busy = false;
		}
	}

	/**
	 * The signed-in person behind a write from the page, or 0. A page write
	 * carries the share link it came through (StoreData::viaLink); a store
	 * write over MCP (artifact-store-set) does not, so an AI cannot approve
	 * here what review-decide would refuse it.
	 *
	 * @param array<string, mixed> $by
	 */
	public static function pageWriter( array $by ): int {
		if ( ! array_key_exists( 'link', $by ) || ! empty( $by['anonymous'] ) ) {
			return 0;
		}

		return (int) ( $by['id'] ?? 0 );
	}

	/** Whether $userId may approve held memories from this TíoDay: its person, when they may approve knowledge. */
	public static function mayApprove( int $userId, int $artifactId ): bool {
		return $userId > 0
			&& (int) get_post_meta( $artifactId, HomeWorkspace::META_OWNER, true ) === $userId
			&& user_can( $userId, Capabilities::CAP_APPROVE_KNOWLEDGE );
	}

	/**
	 * Whether $userId may decide held memory $memoryId from this TíoDay: its
	 * person, when they may approve knowledge or (B360) when it is a
	 * suggestion of their own agent that nothing else holds.
	 */
	public static function mayDecide( int $userId, int $artifactId, int $memoryId ): bool {
		if ( self::mayApprove( $userId, $artifactId ) ) {
			return true;
		}

		return $userId > 0
			&& (int) get_post_meta( $artifactId, HomeWorkspace::META_OWNER, true ) === $userId
			&& Suggestions::personMayDecide( $userId, $memoryId );
	}
}
