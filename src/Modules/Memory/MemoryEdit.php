<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Memory;

use AgentBrain\Core\Db;
use AgentBrain\Core\Hooks;
use AgentBrain\Modules\AgentId\AgentMeta;
use AgentBrain\Modules\Artifacts\ObjectAccess;
use AgentBrain\Modules\Identity\Capabilities;
use AgentBrain\Modules\Identity\Scopes;
use AgentBrain\Modules\OAuth\RoleSwitching;
use InvalidArgumentException;
use WP_Error;

/**
 * #1421 (B333): fix or remove a wrong memory in place, instead of writing a
 * second one beside it that leaves the wrong one searchable.
 *
 * Who may: on a memory in a scope they read, the agent that wrote it; the
 * person who wrote it through that agent (via); the person who issued that
 * agent; and curators and managers. A person behind a role-switching
 * connection counts as the caller too. Agents other than the writer may not.
 *
 * update() changes content, search_keys and importance in place and keeps
 * the previous version as a deleted row (previous_version_id), so nothing is
 * lost. delete() soft-deletes (status "deleted", the same transition as the
 * review queue's reject and proxy-child-memory-retire): the row leaves every
 * read and search and stays in the table. The audit log records identifiers,
 * never content. Only active memories of the note types change here: held
 * (proposed) rows wait for review, rolled-up rows are history, and voice
 * profiles have their own tools.
 *
 * B333, second part: a memory's earlier versions are linked to it (the
 * current row is derived from each), so they can be listed: earlier(). A new
 * memory can replace older ones (supersede(), memory-write's supersedes):
 * each is deleted and linked the same way. A curator or manager brings a
 * deleted memory back with restore().
 */
final class MemoryEdit {

	public const EVENT_UPDATE = 'memory_updated';
	public const EVENT_DELETE = 'memory_deleted';
	public const EVENT_SUPERSEDE = 'memory_superseded';
	public const EVENT_RESTORE   = 'memory_restored';

	/** The most memories one memory-write may replace. */
	public const MAX_SUPERSEDES = 10;

	/**
	 * The people and agents the call speaks for: the caller, and the person behind it.
	 *
	 * @return array<int, int>
	 */
	private static function callers( int $actorId ): array {
		$person = RoleSwitching::person();

		return array_values( array_unique( array_filter( [ $actorId, $person ], static fn ( int $id ): bool => $id > 0 ) ) );
	}

	/**
	 * The row, if $actorId may change it; else a WP_Error saying why.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public static function editable( int $actorId, int $memoryId ) {
		$scopes = new Scopes();
		$read   = [];
		foreach ( self::callers( $actorId ) as $id ) {
			$read = array_merge( $read, $scopes->readScopeIds( $id ) );
		}

		$row = $memoryId > 0 ? ( new MemoryRepository() )->get( $memoryId, $read, true ) : null;
		if ( $row === null ) {
			return new WP_Error( 'ab_not_found', __( 'No such memory in a scope you can read.', 'tomatio' ), [ 'status' => 404 ] );
		}

		if ( (string) $row['status'] === 'deleted' ) {
			return new WP_Error( 'ab_memory_deleted', __( 'That memory is already deleted.', 'tomatio' ), [ 'status' => 409 ] );
		}
		if ( (string) $row['status'] !== 'active' ) {
			return new WP_Error( 'ab_memory_not_active', __( 'Only an active memory can be changed here. A held memory waits for a curator to keep or delete it in the review queue; a rolled-up one is history.', 'tomatio' ), [ 'status' => 409 ] );
		}
		if ( (string) $row['type'] === 'voice' ) {
			return new WP_Error( 'ab_memory_voice', __( 'A voice profile is changed with the voice tools, not here.', 'tomatio' ), [ 'status' => 409 ] );
		}

		$author = (int) $row['agent_id'];
		$via    = (int) ( $row['via'] ?? 0 );
		$issuer = (int) get_user_meta( $author, AgentMeta::ISSUED_BY, true );
		foreach ( self::callers( $actorId ) as $id ) {
			$person = ! Capabilities::isPureAgent( $id );
			if ( $id === $author
				|| ( $person && ( $id === $via || ( $issuer > 0 && $id === $issuer ) ) )
				|| ( $person && ( ObjectAccess::userIsCurator( $id ) || user_can( $id, Capabilities::CAP_MANAGE ) ) ) ) {
				return $row;
			}
		}

		return new WP_Error( 'ab_memory_not_yours', __( 'Only the agent that wrote this memory, the person behind it, or a curator may change it. Write a new memory that corrects it, or ask a curator.', 'tomatio' ), [ 'status' => 403 ] );
	}

	/**
	 * @param array<string, mixed> $changes content, search_keys and/or importance
	 * @return array<string, mixed>|WP_Error
	 */
	public static function update( int $actorId, int $memoryId, array $changes, string $reason = '' ) {
		$row = self::editable( $actorId, $memoryId );
		if ( $row instanceof WP_Error ) {
			return $row;
		}

		$set = [];
		if ( array_key_exists( 'content', $changes ) ) {
			$content = is_string( $changes['content'] ) ? $changes['content'] : '';
			if ( trim( $content ) === '' ) {
				return new WP_Error( 'ab_invalid_input', __( 'content must not be empty. To remove the memory, use memory-delete.', 'tomatio' ), [ 'status' => 400 ] );
			}
			if ( strlen( $content ) > MemoryRepository::maxContentBytes() ) {
				return new WP_Error( 'ab_content_too_large', MemoryRepository::contentTooLargeMessage(), [ 'status' => 413 ] );
			}
			$set['content'] = $content;
		}
		if ( array_key_exists( 'search_keys', $changes ) ) {
			$set['search_keys'] = is_string( $changes['search_keys'] ) ? $changes['search_keys'] : '';
		}
		if ( array_key_exists( 'importance', $changes ) ) {
			$importance = is_numeric( $changes['importance'] ) ? (int) $changes['importance'] : -1;
			if ( $importance < 0 || $importance > 100 ) {
				return new WP_Error( 'ab_invalid_input', __( 'importance is a whole number from 0 to 100.', 'tomatio' ), [ 'status' => 400 ] );
			}
			$set['importance'] = $importance;
		}
		if ( $set === [] ) {
			return new WP_Error( 'ab_invalid_input', __( 'Give at least one of content, search_keys or importance.', 'tomatio' ), [ 'status' => 400 ] );
		}

		$changed = [];
		foreach ( $set as $field => $value ) {
			if ( (string) ( $row[ $field ] ?? '' ) !== (string) $value ) {
				$changed[] = $field;
			}
		}
		if ( $changed === [] ) {
			return self::answer( $row, [], 0, __( 'Nothing changed: the memory already says that.', 'tomatio' ) );
		}

		// The previous version stays, as a deleted row nobody reads by accident.
		try {
			$previous = ( new MemoryRepository() )->insert(
				[
					'agent_id'      => (int) $row['agent_id'],
					'scope_id'      => (int) $row['scope_id'],
					'type'          => (string) $row['type'],
					'content'       => (string) $row['content'],
					'search_keys'   => isset( $row['search_keys'] ) && $row['search_keys'] !== '' ? (string) $row['search_keys'] : null,
					'importance'    => (int) $row['importance'],
					'status'        => 'deleted',
					'agent_written' => (int) ( $row['agent_written'] ?? 1 ),
					'via'           => (int) ( $row['via'] ?? 0 ),
					'created'       => (string) $row['created'],
					'expires'       => isset( $row['expires'] ) && $row['expires'] !== '' ? (string) $row['expires'] : null,
				]
			);
		} catch ( InvalidArgumentException | InsertFailed $e ) {
			return new WP_Error( 'ab_memory_update_failed', __( 'The memory could not be changed. Nothing was changed.', 'tomatio' ), [ 'status' => 500 ] );
		}

		global $wpdb;
		$formats = [];
		foreach ( array_keys( $set ) as $field ) {
			$formats[] = $field === 'importance' ? '%d' : '%s';
		}
		$updated = $wpdb->update( MemoryRepository::memoryTable(), $set, [ 'id' => $memoryId, 'status' => 'active' ], $formats, [ '%d', '%s' ] );
		if ( (int) $updated !== 1 ) {
			$wpdb->delete( MemoryRepository::memoryTable(), [ 'id' => $previous ], [ '%d' ] );

			return new WP_Error( 'ab_memory_conflict', __( 'The memory changed while it was being edited. Read it again.', 'tomatio' ), [ 'status' => 409 ] );
		}

		// The link is what lists the earlier versions of this memory later.
		( new MemoryRepository() )->link( 'memory', $memoryId, [ $previous ] );

		self::audit( $actorId, self::EVENT_UPDATE, $row, [ 'fields' => $changed, 'previous_version_id' => $previous ] + ( $reason !== '' ? [ 'reason' => mb_substr( $reason, 0, 200 ) ] : [] ) );

		return self::answer( array_merge( $row, $set ), $changed, $previous, __( 'Updated in place. The previous version is kept as a deleted row, and the audit log says who changed it.', 'tomatio' ) );
	}

	/**
	 * B343: opens the loop on a memory ($what says what still has to be
	 * confirmed) or closes it ($what is ''). The same people may do it as
	 * may change the memory. $answer is what an update in the same call
	 * returned; the loop is added to it.
	 *
	 * @param array<string, mixed>|null $answer
	 * @return array<string, mixed>|WP_Error
	 */
	public static function pending( int $actorId, int $memoryId, string $what, ?array $answer = null ) {
		$row = self::editable( $actorId, $memoryId );
		if ( $row instanceof WP_Error ) {
			return $row;
		}

		if ( $what === '' ) {
			$closed  = OpenLoops::close( $actorId, $memoryId );
			$message = $closed
				? __( 'Closed: the memory no longer waits for confirmation.', 'tomatio' )
				: __( 'The memory was not waiting for confirmation.', 'tomatio' );
			$loop    = null;
		} else {
			$loop = OpenLoops::open( $actorId, $memoryId, (int) $row['scope_id'], $what );
			if ( $loop instanceof WP_Error ) {
				return $loop;
			}
			$message = __( 'Marked as not confirmed yet. It stays listed in briefings until memory-update closes it with pending: "".', 'tomatio' );
		}

		$answer            ??= self::answer( $row, [], 0, '' );
		$answer['message']   = trim( (string) ( $answer['message'] ?? '' ) . ' ' . $message );
		$answer['pending']   = $loop;

		return $answer;
	}

	/** @return array<string, mixed>|WP_Error */
	public static function delete( int $actorId, int $memoryId, string $reason = '' ) {
		$row = self::editable( $actorId, $memoryId );
		if ( $row instanceof WP_Error ) {
			return $row;
		}

		global $wpdb;
		$updated = $wpdb->update( MemoryRepository::memoryTable(), [ 'status' => 'deleted' ], [ 'id' => $memoryId, 'status' => 'active' ], [ '%s' ], [ '%d', '%s' ] );
		if ( (int) $updated !== 1 ) {
			return new WP_Error( 'ab_memory_conflict', __( 'The memory changed while it was being deleted. Read it again.', 'tomatio' ), [ 'status' => 409 ] );
		}

		self::audit( $actorId, self::EVENT_DELETE, $row, $reason !== '' ? [ 'reason' => mb_substr( $reason, 0, 200 ) ] : [] );

		return [
			'memory_id' => $memoryId,
			'status'    => 'deleted',
			'scope_id'  => (int) $row['scope_id'],
			'message'   => __( 'Deleted. The memory no longer shows in reads or search. The row is kept as deleted, and the audit log says who deleted it.', 'tomatio' ),
		];
	}

	/**
	 * The rows a new memory may replace, keyed by id: every one must be a
	 * memory $actorId may change, else the first refusal comes back and
	 * nothing should be written.
	 *
	 * @param array<int, mixed> $ids
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	public static function supersedable( int $actorId, array $ids ) {
		$clean = [];
		foreach ( $ids as $id ) {
			if ( ! is_int( $id ) || $id <= 0 ) {
				return new WP_Error( 'ab_invalid_input', __( 'supersedes is a list of memory ids.', 'tomatio' ), [ 'status' => 400 ] );
			}
			$clean[ $id ] = true;
		}
		if ( count( $clean ) > self::MAX_SUPERSEDES ) {
			/* translators: %d: a number */
			return new WP_Error( 'ab_invalid_input', sprintf( __( 'supersedes takes at most %d memory ids.', 'tomatio' ), self::MAX_SUPERSEDES ), [ 'status' => 400 ] );
		}

		$rows = [];
		foreach ( array_keys( $clean ) as $id ) {
			$row = self::editable( $actorId, $id );
			if ( $row instanceof WP_Error ) {
				/* translators: 1: memory id, 2: why it cannot be replaced */
				return new WP_Error( $row->get_error_code(), sprintf( __( 'Memory %1$d cannot be replaced: %2$s Nothing was written.', 'tomatio' ), $id, $row->get_error_message() ), $row->get_error_data() );
			}
			$rows[ $id ] = $row;
		}

		return $rows;
	}

	/**
	 * Memory $newId replaces $rows (from supersedable()): each leaves reads
	 * and search, stays as a deleted row and is linked to the new one.
	 *
	 * @param array<int, array<string, mixed>> $rows
	 * @return array<int, int> the ids replaced
	 */
	public static function supersede( int $actorId, int $newId, array $rows ): array {
		global $wpdb;

		$done = [];
		foreach ( $rows as $id => $row ) {
			$id = (int) $id;
			if ( $id === $newId ) {
				continue;
			}
			$updated = $wpdb->update( MemoryRepository::memoryTable(), [ 'status' => 'deleted' ], [ 'id' => $id, 'status' => 'active' ], [ '%s' ], [ '%d', '%s' ] );
			if ( (int) $updated !== 1 ) {
				continue;
			}
			$done[] = $id;
			self::audit( $actorId, self::EVENT_SUPERSEDE, $row, [ 'superseded_by' => $newId ] );
		}
		if ( $done !== [] ) {
			( new MemoryRepository() )->link( 'memory', $newId, $done );
		}

		return $done;
	}

	/**
	 * The deleted rows memory $memoryId was made from: its earlier versions
	 * and the memories it replaced, newest first. For screens that already
	 * checked the viewer may see the memory.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function earlier( int $memoryId ): array {
		$memory = MemoryRepository::memoryTable();
		$links  = MemoryRepository::linksTable();

		return $memoryId > 0 ? Db::getResults(
			"SELECT m.* FROM {$links} l JOIN {$memory} m ON m.id = l.source_id WHERE l.derived_kind = %s AND l.derived_id = %d AND m.status = %s ORDER BY m.id DESC LIMIT 50",
			[ 'memory', $memoryId, 'deleted' ]
		) : [];
	}

	/**
	 * The memories that took the place of $memoryId (it is an earlier
	 * version of them, or they replaced it), newest first.
	 *
	 * @return array<int, int>
	 */
	public static function replacedBy( int $memoryId ): array {
		$memory = MemoryRepository::memoryTable();
		$links  = MemoryRepository::linksTable();

		$rows = $memoryId > 0 ? Db::getResults(
			"SELECT m.id FROM {$links} l JOIN {$memory} m ON m.id = l.derived_id WHERE l.derived_kind = %s AND l.source_id = %d AND m.status = %s ORDER BY m.id DESC LIMIT 10",
			[ 'memory', $memoryId, 'active' ]
		) : [];

		return array_map( static fn ( array $row ): int => (int) $row['id'], $rows );
	}

	/**
	 * A curator or manager brings a deleted memory back: it is active again
	 * and shows in reads and search.
	 *
	 * @return true|WP_Error
	 */
	public static function restore( int $actorId, int $memoryId ) {
		if ( $actorId <= 0 || Capabilities::isPureAgent( $actorId ) || ! ( ObjectAccess::userIsCurator( $actorId ) || user_can( $actorId, Capabilities::CAP_MANAGE ) ) ) {
			return new WP_Error( 'ab_forbidden', __( 'Only a curator or manager restores a deleted memory.', 'tomatio' ), [ 'status' => 403 ] );
		}

		$rows = $memoryId > 0 ? Db::getResults( 'SELECT * FROM ' . MemoryRepository::memoryTable() . ' WHERE id = %d LIMIT 1', [ $memoryId ] ) : [];
		$row  = $rows[0] ?? null;
		if ( $row === null ) {
			return new WP_Error( 'ab_not_found', __( 'No such memory.', 'tomatio' ), [ 'status' => 404 ] );
		}
		if ( (string) $row['status'] !== 'deleted' ) {
			return new WP_Error( 'ab_memory_not_deleted', __( 'Only a deleted memory can be restored.', 'tomatio' ), [ 'status' => 409 ] );
		}

		global $wpdb;
		$updated = $wpdb->update( MemoryRepository::memoryTable(), [ 'status' => 'active' ], [ 'id' => $memoryId, 'status' => 'deleted' ], [ '%s' ], [ '%d', '%s' ] );
		if ( (int) $updated !== 1 ) {
			return new WP_Error( 'ab_memory_conflict', __( 'The memory changed while it was being restored. Read it again.', 'tomatio' ), [ 'status' => 409 ] );
		}

		self::audit( $actorId, self::EVENT_RESTORE, $row, [] );

		return true;
	}

	/**
	 * Identifiers only, never the content.
	 *
	 * @param array<string, mixed> $row
	 * @param array<string, mixed> $meta
	 */
	private static function audit( int $actorId, string $event, array $row, array $meta ): void {
		$person = RoleSwitching::person();
		Hooks::action(
			'audit',
			[
				'actor_id'    => $actorId,
				'event'       => $event,
				'status'      => 'ok',
				'object_type' => 'ab_memory',
				'object_id'   => (string) (int) $row['id'],
				'meta'        => [ 'author_id' => (int) $row['agent_id'], 'scope_id' => (int) $row['scope_id'] ] + ( $person > 0 && $person !== $actorId ? [ 'for' => $person ] : [] ) + $meta,
			]
		);
	}

	/**
	 * @param array<string, mixed> $row
	 * @param array<int, string>   $changed
	 * @return array<string, mixed>
	 */
	private static function answer( array $row, array $changed, int $previous, string $message ): array {
		return [
			'memory_id'           => (int) $row['id'],
			'status'              => 'active',
			'scope_id'            => (int) $row['scope_id'],
			'importance'          => (int) $row['importance'],
			'search_keys'         => isset( $row['search_keys'] ) && $row['search_keys'] !== '' ? (string) $row['search_keys'] : null,
			'changed'             => $changed,
			'previous_version_id' => $previous > 0 ? $previous : null,
			'message'             => $message,
		];
	}
}
