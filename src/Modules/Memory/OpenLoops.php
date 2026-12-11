<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Memory;

use AgentBrain\Modules\DataStore\StoreData;
use AgentBrain\Modules\DataStore\TioDay;
use AgentBrain\Modules\Identity\Scopes;
use WP_Error;

/**
 * B343: open loops. A memory can say that something still has to be
 * confirmed ("the fix is merged; nobody has checked it on the live site").
 * Such a memory is pending: the brain keeps it in front of people and
 * agents until someone closes it, instead of counting on a later session
 * to remember that the last word was "should work now".
 *
 *  - memory-write and memory-update take `pending`: what still has to be
 *    confirmed. An empty string closes the loop.
 *  - While it is open, every briefing of someone who reads the memory's
 *    scope lists it (briefing()), and the TíoDay of the person behind the
 *    connection that wrote it carries a task "Confirm: …", when that
 *    connection may keep a TíoDay.
 *  - Closing either side closes the other: `pending: ""` closes the task,
 *    and a task closed on the page closes the loop the next time the
 *    loops are read.
 *
 * Kept in one option (not autoloaded): the list is short by nature, and a
 * loop is a pointer to a memory, not content of its own. A loop whose
 * memory was deleted or replaced goes away by itself.
 */
final class OpenLoops {

	public const OPTION       = 'ab_open_loops';
	public const MAX_WHAT     = 300;
	public const MAX_OPEN     = 500;
	public const IN_BRIEFING  = 8;
	public const EVENT_OPENED = 'memory_loop_opened';
	public const EVENT_CLOSED = 'memory_loop_closed';

	/**
	 * The `pending` an input gives: null when it is left out, '' to close,
	 * else what has to be confirmed.
	 *
	 * @param array<string, mixed> $input
	 * @return string|null|WP_Error
	 */
	public static function given( array $input ) {
		if ( ! array_key_exists( 'pending', $input ) || $input['pending'] === null ) {
			return null;
		}
		if ( ! is_string( $input['pending'] ) ) {
			return new WP_Error( 'ab_invalid_input', __( 'pending is a sentence saying what still has to be confirmed, or an empty string to close it.', 'tomatio' ), [ 'status' => 400 ] );
		}
		$what = trim( (string) preg_replace( '/\s+/u', ' ', $input['pending'] ) );
		if ( mb_strlen( $what ) > self::MAX_WHAT ) {
			/* translators: %d: number of characters. */
			return new WP_Error( 'ab_invalid_input', sprintf( __( 'pending may be at most %d characters: say in one sentence what still has to be confirmed.', 'tomatio' ), self::MAX_WHAT ), [ 'status' => 400 ] );
		}

		return $what;
	}

	/** What `pending` means, for the tools that take it. */
	public static function inputDescription(): string {
		return 'Optional: what still has to be confirmed, in one sentence, when this records something as done that nobody has checked (a fix, a release). The memory stays listed in briefings and on the person\'s TíoDay until memory-update closes it with pending: "".';
	}

	/**
	 * Marks $memoryId as pending (or changes what it waits for).
	 *
	 * @return array{what: string, since: string, task: ?string}|WP_Error
	 */
	public static function open( int $actorId, int $memoryId, int $scopeId, string $what ) {
		$loops = self::all();
		$key   = (string) $memoryId;
		if ( ! isset( $loops[ $key ] ) && count( $loops ) >= self::MAX_OPEN ) {
			/* translators: %d: number of open items. */
			return new WP_Error( 'ab_too_many_open_loops', sprintf( __( 'This brain already has %d memories waiting for confirmation. Close some first (memory-update with pending: "").', 'tomatio' ), self::MAX_OPEN ), [ 'status' => 409 ] );
		}

		$loop = $loops[ $key ] ?? [
			'since'    => gmdate( 'Y-m-d' ),
			'scope_id' => $scopeId,
			'agent_id' => $actorId,
			'task'     => null,
		];
		$loop['what'] = $what;
		if ( ! is_array( $loop['task'] ?? null ) ) {
			$loop['task'] = self::addTask( $memoryId, $what );
		}

		$loops[ $key ] = $loop;
		self::save( $loops );
		self::audit( $actorId, self::EVENT_OPENED, $memoryId, $scopeId );

		return [
			'what'  => $what,
			'since' => (string) $loop['since'],
			'task'  => is_array( $loop['task'] ) ? (string) ( $loop['task']['id'] ?? $loop['task']['key'] ) : null,
		];
	}

	/** Closes the loop on $memoryId, and its task. False when there was none. */
	public static function close( int $actorId, int $memoryId ): bool {
		$loops = self::all();
		$key   = (string) $memoryId;
		if ( ! isset( $loops[ $key ] ) ) {
			return false;
		}
		$loop = $loops[ $key ];
		unset( $loops[ $key ] );
		self::save( $loops );

		$task = is_array( $loop['task'] ?? null ) ? $loop['task'] : null;
		if ( $task !== null && self::taskOpen( $task ) ) {
			TioDay::task( (int) $task['artifact'], (int) $task['owner'], [ 'slug' => (string) $task['key'], 'close' => true ] );
		}
		self::audit( $actorId, self::EVENT_CLOSED, $memoryId, (int) ( $loop['scope_id'] ?? 0 ) );

		return true;
	}

	/**
	 * The loop on one memory, or null.
	 *
	 * @return array{what: string, since: string}|null
	 */
	public static function of( int $memoryId ): ?array {
		$loop = self::all()[ (string) $memoryId ] ?? null;

		return $loop === null ? null : [ 'what' => (string) $loop['what'], 'since' => (string) $loop['since'] ];
	}

	/**
	 * The open loops on memories in $scopeIds, oldest first. Loops whose
	 * memory is gone, or whose task was closed on the page, are closed here.
	 *
	 * @param int[] $scopeIds
	 * @return array<int, array{memory_id: int, what: string, since: string, scope_id: int}>
	 */
	public static function openIn( array $scopeIds ): array {
		$scopeIds = array_map( 'intval', $scopeIds );
		$loops    = self::all();
		$repo     = new MemoryRepository();
		$rows     = [];
		$changed  = false;

		foreach ( $loops as $key => $loop ) {
			$memoryId = (int) $key;
			$scopeId  = (int) ( $loop['scope_id'] ?? 0 );
			$task     = is_array( $loop['task'] ?? null ) ? $loop['task'] : null;
			if ( $repo->get( $memoryId, [ $scopeId ] ) === null || ( $task !== null && ! self::taskOpen( $task ) ) ) {
				unset( $loops[ $key ] );
				$changed = true;
				self::audit( 0, self::EVENT_CLOSED, $memoryId, $scopeId );
				continue;
			}
			if ( in_array( $scopeId, $scopeIds, true ) ) {
				$rows[] = [ 'memory_id' => $memoryId, 'what' => (string) $loop['what'], 'since' => (string) $loop['since'], 'scope_id' => $scopeId ];
			}
		}
		if ( $changed ) {
			self::save( $loops );
		}

		usort( $rows, static fn ( array $a, array $b ): int => [ $a['since'], $a['memory_id'] ] <=> [ $b['since'], $b['memory_id'] ] );

		return $rows;
	}

	/** The briefing's block for $userId; '' when nothing they read is pending. */
	public static function briefing( int $userId ): string {
		if ( $userId <= 0 || self::all() === [] ) {
			return '';
		}
		$rows = self::openIn( ( new Scopes() )->readScopeIds( $userId ) );
		if ( $rows === [] ) {
			return '';
		}

		$lines = [];
		foreach ( array_slice( $rows, 0, self::IN_BRIEFING ) as $row ) {
			/* translators: 1: memory id, 2: date (YYYY-MM-DD), 3: what has to be confirmed. */
			$lines[] = '- ' . sprintf( __( 'memory %1$d, since %2$s: %3$s', 'tomatio' ), $row['memory_id'], $row['since'], $row['what'] );
		}
		$more = count( $rows ) - count( $lines );
		if ( $more > 0 ) {
			/* translators: %d: number of further items. */
			$lines[] = '- ' . sprintf( __( 'and %d more', 'tomatio' ), $more );
		}

		return sprintf(
			/* translators: %d: number of memories. */
			_n(
				'Not confirmed yet: %d memory records something as done that nobody has confirmed. Do not report it as settled. When the conversation touches it, say it is still open; when it is confirmed or turned out wrong, correct the memory with memory-update and pass pending: "" to close it.',
				'Not confirmed yet: %d memories record something as done that nobody has confirmed. Do not report these as settled. When the conversation touches one, say it is still open; when it is confirmed or turned out wrong, correct the memory with memory-update and pass pending: "" to close it.',
				count( $rows ),
				'tomatio'
			),
			count( $rows )
		) . "\n" . implode( "\n", $lines );
	}

	/**
	 * A task on the TíoDay of the person behind this connection, when the
	 * connection may keep one.
	 *
	 * @return array{artifact: int, owner: int, key: string, id: ?string}|null
	 */
	private static function addTask( int $memoryId, string $what ): ?array {
		$target = TioDay::resolve();
		if ( $target instanceof WP_Error || TioDay::check( [], true ) !== true ) {
			return null;
		}

		$stored = TioDay::task(
			$target['id'],
			$target['owner'],
			[
				/* translators: %s: what has to be confirmed. */
				'title'  => mb_substr( sprintf( __( 'Confirm: %s', 'tomatio' ), $what ), 0, TioDay::MAX_TITLE ),
				/* translators: %d: memory id. */
				'why'    => sprintf( __( 'Memory %d records this as done, and nobody has confirmed it yet. Close this task once it is confirmed, or tell your AI what happened: it then corrects the memory and closes this.', 'tomatio' ), $memoryId ),
				'group'  => 'waiting',
				'status' => 'waiting',
			]
		);
		if ( $stored instanceof WP_Error || ! isset( $stored['key'] ) ) {
			return null;
		}

		return [
			'artifact' => (int) $target['id'],
			'owner'    => (int) $target['owner'],
			'key'      => (string) $stored['key'],
			'id'       => isset( $stored['id'] ) && is_string( $stored['id'] ) ? $stored['id'] : null,
		];
	}

	/** @param array<string, mixed> $task */
	private static function taskOpen( array $task ): bool {
		$stored = StoreData::get( (int) ( $task['artifact'] ?? 0 ), 'tasks', (string) ( $task['key'] ?? '' ) );
		$value  = is_array( $stored ) && is_array( $stored['value'] ?? null ) ? $stored['value'] : null;

		return $value !== null && ( $value['status'] ?? '' ) !== 'done';
	}

	/** @return array<int|string, array<string, mixed>> */
	private static function all(): array {
		$stored = get_option( self::OPTION, [] );
		$loops  = [];
		foreach ( is_array( $stored ) ? $stored : [] as $key => $loop ) {
			if ( is_array( $loop ) && is_string( $loop['what'] ?? null ) && is_string( $loop['since'] ?? null ) ) {
				$loops[ $key ] = $loop;
			}
		}

		return $loops;
	}

	/** @param array<int|string, array<string, mixed>> $loops */
	private static function save( array $loops ): void {
		if ( $loops === [] ) {
			delete_option( self::OPTION );

			return;
		}
		update_option( self::OPTION, $loops, false );
	}

	private static function audit( int $actorId, string $event, int $memoryId, int $scopeId ): void {
		\AgentBrain\Core\Hooks::action(
			'audit',
			[
				'actor_id'    => $actorId,
				'event'       => $event,
				'status'      => 'ok',
				'object_type' => 'ab_memory',
				'object_id'   => (string) $memoryId,
				'meta'        => [ 'scope_id' => $scopeId ],
			]
		);
	}
}
