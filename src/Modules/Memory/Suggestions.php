<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Memory;

use AgentBrain\Core\Db;
use AgentBrain\Modules\Admin\ScopeVisibility;
use AgentBrain\Modules\Identity\Scopes;
use AgentBrain\Modules\Provenance\ScopeGuard;
use AgentBrain\Modules\Recall\MemoryScopedSearch;

/**
 * B360: memories an agent writes as suggestions (memory-write "suggest":
 * true). Such a row is stored as proposed in its scope, so no read or search
 * returns it, and waits in the Review Queue, review-queue and the person's
 * TíoDay ("Held for review") until someone decides it.
 *
 * Who decides: a row held only because it is a suggestion (ONLY) may be
 * kept or dropped by the person behind the agent that wrote it, even when
 * they are not a curator, by their own click (TíoDay); their agent could
 * have written it straight into the scope. A row the scope guard or the
 * sensitivity router would have held anyway (ALSO_HELD) keeps the curator
 * rule. Over MCP nothing changes: review-decide stays curators only and
 * author-is-not-reviewer, so an AI never approves its own suggestion.
 */
final class Suggestions {

	/** Not a suggestion. */
	public const NONE = 0;

	/** A suggestion held only because it is one: the person behind its agent may decide it. */
	public const ONLY = 1;

	/** A suggestion the scope guard or the sensitivity router would have held anyway: curators decide it. */
	public const ALSO_HELD = 2;

	/** Open suggestions one conversation may have at once. */
	public const CAP = 5;

	/** Without a conversation id, the cap counts the agent's open suggestions of this many hours. */
	public const CAP_HOURS = 24;

	public const EVENT_SUGGESTED = 'memory.suggested';

	/**
	 * Open (undecided) suggestions of a conversation, or, with no conversation
	 * id, of the agent in the last CAP_HOURS.
	 */
	public static function openCount( ?string $conversation, int $agentId ): int {
		$table = MemoryRepository::memoryTable();
		if ( $conversation !== null && $conversation !== '' ) {
			$rows = Db::getResults(
				"SELECT COUNT(*) AS n FROM {$table} WHERE status = %s AND suggestion > 0 AND conversation = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
				[ 'proposed', $conversation ]
			);
		} else {
			$rows = Db::getResults(
				"SELECT COUNT(*) AS n FROM {$table} WHERE status = %s AND suggestion > 0 AND agent_id = %d AND conversation IS NULL AND created >= %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
				[ 'proposed', $agentId, gmdate( 'Y-m-d H:i:s', time() - self::CAP_HOURS * 3600 ) ]
			);
		}

		return (int) ( $rows[0]['n'] ?? 0 );
	}

	/** The refusal when a conversation already has CAP open suggestions. */
	public static function capMessage(): string {
		return sprintf(
			/* translators: %d: the most open suggestions per conversation. */
			__( 'Not saved: this conversation already has %d suggestions waiting for the person. Ask them to approve or drop those first (on their TíoDay, under Not saved), or save only what they approve in chat now.', 'tomatio' ),
			self::CAP
		);
	}

	/** The note on a saved suggestion. */
	public static function savedNote( int $kind ): string {
		$note = __( 'Saved as a suggestion, not as a memory: nobody can read or search it yet. It waits for the person, who approves or drops it on their TíoDay (Not saved, Held for review) or in the Review Queue. Do not approve it yourself, and do not write it again.', 'tomatio' );

		return $kind === self::ALSO_HELD
			? $note . ' ' . __( 'It would have been held for review anyway, so a curator decides it.', 'tomatio' )
			: $note;
	}

	/**
	 * The suggestion kind of a proposed row (NONE, ONLY or ALSO_HELD), NONE
	 * for any other row.
	 */
	public static function kindOf( int $memoryId ): int {
		$rows = Db::getResults(
			'SELECT suggestion FROM ' . MemoryRepository::memoryTable() . ' WHERE id = %d AND status = %s',
			[ $memoryId, 'proposed' ]
		);

		return (int) ( $rows[0]['suggestion'] ?? 0 );
	}

	/**
	 * Whether $personId may keep or drop suggestion $memoryId without being
	 * a curator: it is held only because it is a suggestion, one of their
	 * own agents wrote it (or it was written through them), and they can
	 * read its scope.
	 */
	public static function personMayDecide( int $personId, int $memoryId ): bool {
		if ( $personId <= 0 || $memoryId <= 0 ) {
			return false;
		}

		$rows = Db::getResults(
			'SELECT agent_id, agent_written, via, scope_id, suggestion FROM ' . MemoryRepository::memoryTable() . ' WHERE id = %d AND status = %s',
			[ $memoryId, 'proposed' ]
		);
		if ( $rows === [] || (int) $rows[0]['suggestion'] !== self::ONLY || ScopeGuard::holdFor( $memoryId ) !== [] ) {
			return false;
		}

		$row = $rows[0];

		return self::isOwn( $personId, (int) ( $row['via'] ?? 0 ), (int) $row['agent_written'] === 1 ? (int) $row['agent_id'] : 0, ScopeGuard::ownAgents( $personId ) )
			&& ScopeVisibility::canSeeScope( $personId, (int) $row['scope_id'] );
	}

	/**
	 * Whether a row written through $via by $agentId is the person's own:
	 * written through them, or by an agent they issued.
	 *
	 * @param int[] $ownAgents
	 */
	public static function isOwn( int $personId, int $via, int $agentId, array $ownAgents ): bool {
		return $personId > 0 && ( $via === $personId || ( $agentId > 0 && in_array( $agentId, array_map( 'intval', $ownAgents ), true ) ) );
	}

	/**
	 * An active memory the agent can read that says the same as $content, or
	 * 0. Cheap: one scoped search, then a compare that ignores case,
	 * punctuation, spacing and a leading date.
	 */
	public static function repeatOf( string $content, int $actorId ): int {
		$scopes = ( new Scopes() )->readScopeIds( $actorId );
		if ( $scopes === [] ) {
			return 0;
		}

		$search = new MemoryScopedSearch();
		$query  = mb_substr( $content, 0, 1000 );
		foreach ( $search->search( $query, $scopes, 5, $search->usesLikeFallback( $scopes ) ) as $row ) {
			if ( self::same( (string) $row['content'], $content ) ) {
				return (int) $row['id'];
			}
		}

		return 0;
	}

	/** Whether two texts say the same, ignoring case, punctuation, spacing and a leading date. */
	public static function same( string $a, string $b ): bool {
		$a = self::normal( $a );

		return $a !== '' && $a === self::normal( $b );
	}

	private static function normal( string $text ): string {
		$text = mb_strtolower( $text, 'UTF-8' );
		$text = (string) preg_replace( '/^\s*\d{4}-\d{2}-\d{2}\b[\s:.,;\-–—]*/u', '', $text );
		$text = (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $text );

		return trim( $text );
	}
}
