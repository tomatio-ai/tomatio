<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Identity;

use AgentBrain\Core\ActionContext;
use AgentBrain\Core\Hooks;
use AgentBrain\Core\Untrusted;
use AgentBrain\Modules\AgentId\AgentIssuer;
use AgentBrain\Modules\AgentId\AgentMeta;
use AgentBrain\Modules\Mcp\Present;
use AgentBrain\Modules\Memory\MemoryRepository;
use AgentBrain\Modules\Recall\Recall;
use WP_Error;

/**
 * Proxy agent memory control (#1188, slice 5): observe and curate, nothing
 * more.
 *
 *  - listChildren(): the active memories the proxy's direct children wrote, newest
 *    first, cut to the scopes the proxy reads itself (the same Scopes::readScopeIds list
 *    memory-search and memory-get use), through MemoryRepository, which
 *    applies the scope list in SQL and leaves out deleted, held and
 *    rolled-up rows. A scope the proxy does not read is never listed, and
 *    asking for one by id is refused. Pages are keyset pages (before_id), so a
 *    row written between two pages neither repeats nor skips another. Each
 *    entry has only the wrapped excerpt, never a plain copy, and says whether
 *    an agent or a person wrote it (written_by). What the proxy reads is recorded in
 *    the session's read set, so the restricted-scope derivation guard sees
 *    it like any other read.
 *  - retire(): at the curate tier, soft-deletes one active memory (status
 *    "deleted", the same transition the review queue's reject makes) when a
 *    direct child wrote it and the proxy reads its scope. Never the proxy's
 *    own memory, a non-child's, a held one (that is a reject, and a person
 *    decides it) or a rolled-up one. Only a row an AGENT wrote: a row a person
 *    wrote while connected as the child (via set, or not flagged agent_written)
 *    is a person's word, and a proxy never retires it.
 *
 * Not here, on purpose: promoting a memory to shared knowledge, approving a
 * held memory, forgetting, pinning or retention. The review abilities refuse
 * a proxy (ProxyMemoryTest pins that).
 *
 * The children are read live (AgentMeta::childrenOf) at every call, so a
 * re-parented or reassigned child is not the proxy's any more.
 */
final class ProxyMemory {

	public const DEFAULT_LIMIT = 20;
	public const MAX_LIMIT     = 100;

	public const EVENT_RETIRE = 'memory.proxy_retire';

	/**
	 * Why $proxyId may not use the memory tools now, or null when it may:
	 * the setting is off, it is not a proxy, it is suspended or revoked, or
	 * (for $curate) its tier is observe.
	 */
	public static function problem( int $proxyId, bool $curate ): ?WP_Error {
		if ( ! ProxyAgent::enabled() ) {
			return new WP_Error( 'ab_proxy_off', __( 'Proxy agents are off on this brain. An administrator turns them on in Settings > Onboarding.', 'tomatio' ), [ 'status' => 409 ] );
		}

		// A revoked proxy has no policy any more (#1189): say "revoked", not "not a proxy".
		$status = AgentIssuer::statusOf( $proxyId ) ?? AgentMeta::STATUS_ACTIVE;
		if ( $status === AgentMeta::STATUS_REVOKED ) {
			/* translators: %s: the proxy's status (suspended, revoked or pending). */
			return new WP_Error( 'ab_proxy_not_active', sprintf( __( 'The proxy agent is %s, so it cannot use its agents\' memory.', 'tomatio' ), $status ), [ 'status' => 409 ] );
		}

		$policy = ProxyAgent::isProxy( $proxyId ) ? ProxyAgent::policyOf( $proxyId ) : null;
		if ( $policy === null ) {
			return new WP_Error( 'ab_not_a_proxy', __( 'Only a proxy agent, a master agent that a person gave a proxy policy, uses this tool.', 'tomatio' ), [ 'status' => 403 ] );
		}

		if ( $status !== AgentMeta::STATUS_ACTIVE ) {
			/* translators: %s: the proxy's status (suspended, revoked or pending). */
			return new WP_Error( 'ab_proxy_not_active', sprintf( __( 'The proxy agent is %s, so it cannot use its agents\' memory.', 'tomatio' ), $status ), [ 'status' => 409 ] );
		}

		if ( $curate && $policy['tier'] !== ProxyAgent::TIER_CURATE ) {
			return new WP_Error( 'ab_proxy_observe_only', __( 'This proxy agent is at the observe tier: it can read its agents\' memory but not retire any. A person raises the tier with proxy-agent-set.', 'tomatio' ), [ 'status' => 403 ] );
		}

		return null;
	}

	/**
	 * The proxy's direct children: never the proxy itself.
	 *
	 * @return int[]
	 */
	public static function children( int $proxyId ): array {
		return array_values( array_filter( AgentMeta::childrenOf( $proxyId ), static fn ( int $id ): bool => $id > 0 && $id !== $proxyId ) );
	}

	/**
	 * List the proxy's children's active memories.
	 *
	 * @param array<string, mixed> $input scope_ids?, child_id?, limit?, before_id?, offset? (deprecated, ignored)
	 * @return array<string, mixed>|WP_Error
	 */
	public static function listChildren( int $proxyId, array $input ) {
		$problem = self::problem( $proxyId, false );
		if ( $problem !== null ) {
			return $problem;
		}

		$readable = ( new Scopes() )->readScopeIds( $proxyId );
		$scopes   = $readable;
		if ( isset( $input['scope_ids'] ) ) {
			$asked = array_values( array_unique( array_map( 'intval', (array) $input['scope_ids'] ) ) );
			foreach ( $asked as $scopeId ) {
				if ( ! in_array( $scopeId, $readable, true ) ) {
					/* translators: %d: a scope id. */
					return new WP_Error( 'ab_proxy_scope', sprintf( __( 'This proxy agent does not read scope %d, so it cannot list its agents\' memory there. A proxy sees its agents\' memory only in scopes it reads itself.', 'tomatio' ), $scopeId ), [ 'status' => 403, 'scope_id' => $scopeId ] );
				}
			}
			$scopes = $asked;
		}

		$children = self::children( $proxyId );
		if ( isset( $input['child_id'] ) && (int) $input['child_id'] !== 0 ) {
			$child = (int) $input['child_id'];
			if ( ! in_array( $child, $children, true ) ) {
				/* translators: %d: an account id. */
				return new WP_Error( 'ab_proxy_not_child', sprintf( __( 'Account %d is not one of this proxy agent\'s own agents.', 'tomatio' ), $child ), [ 'status' => 403 ] );
			}
			$children = [ $child ];
		}

		$limit = isset( $input['limit'] ) && (int) $input['limit'] >= 1 ? min( self::MAX_LIMIT, (int) $input['limit'] ) : self::DEFAULT_LIMIT;

		// Keyset paging: before_id is the next_before_id of the page before. The
		// old offset input is accepted for one release and ignored (deprecated).
		$before = 0;
		if ( array_key_exists( 'before_id', $input ) && $input['before_id'] !== null ) {
			$given = $input['before_id'];
			if ( is_string( $given ) && preg_match( '/^[0-9]{1,18}$/', trim( $given ) ) === 1 ) {
				$given = (int) trim( $given );
			}
			if ( ! is_int( $given ) || $given < 1 ) {
				return new WP_Error( 'ab_invalid_input', sprintf(
					/* translators: %s: the value given as before_id. */
					__( 'before_id is the id of the last memory on the previous page, a whole number above 0. "%s" is not one.', 'tomatio' ),
					is_scalar( $given ) ? mb_substr( (string) $given, 0, 40 ) : 'a list'
				), [ 'status' => 422 ] );
			}
			$before = $given;
		}

		$repository = new MemoryRepository();
		// One more than a page, to know whether another page follows.
		$rows  = $repository->activeByAuthors( $children, $scopes, $limit + 1, $before );
		$more  = count( $rows ) > $limit;
		$rows  = array_slice( $rows, 0, $limit );
		$total = $repository->countActiveByAuthors( $children, $scopes );

		$memories = [];
		foreach ( $rows as $row ) {
			$byAgent    = (int) ( $row['agent_written'] ?? 1 ) === 1 && (int) ( $row['via'] ?? 0 ) === 0;
			$memories[] = [
				'id'         => (int) $row['id'],
				'scope_id'   => (int) $row['scope_id'],
				'type'       => (string) $row['type'],
				'child_id'   => (int) $row['agent_id'],
				'created'    => Present::iso( (string) $row['created'] ),
				'written_by' => $byAgent ? 'agent' : 'person',
				'excerpt'    => Untrusted::wrap( Recall::memoryExcerpt( (string) $row['content'] ), [
					'source'        => 'memory',
					'agent_id'      => (int) $row['agent_id'],
					'memory_id'     => (int) $row['id'],
					'agent_written' => $byAgent,
				] ),
			];
		}

		// What the proxy read counts as read in this session, so a later
		// write into a wider scope meets the same derivation guard.
		ActionContext::recordMany( array_map( static fn ( array $memory ): array => [ 'memory', $memory['id'] ], $memories ) );

		return [
			'memories'       => $memories,
			'count'          => count( $memories ),
			'total'          => $total,
			'limit'          => $limit,
			'next_before_id' => $more && $memories !== [] ? $memories[ count( $memories ) - 1 ]['id'] : null,
		];
	}

	/**
	 * Retire (soft-delete) one memory a direct child wrote.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public static function retire( int $proxyId, int $memoryId ) {
		$problem = self::problem( $proxyId, true );
		if ( $problem !== null ) {
			return $problem;
		}

		$repository = new MemoryRepository();
		// Hidden rows are fetched too (the explicit path), so an already
		// retired row is told apart from one that does not exist. The scope
		// list still applies in the SQL.
		$row = $memoryId > 0 ? $repository->get( $memoryId, ( new Scopes() )->readScopeIds( $proxyId ), true ) : null;
		if ( $row === null ) {
			return new WP_Error( 'ab_not_found', __( 'No such memory in a scope this proxy agent reads.', 'tomatio' ), [ 'status' => 404 ] );
		}

		$author = (int) $row['agent_id'];
		if ( $author === $proxyId ) {
			return new WP_Error( 'ab_proxy_own_memory', __( 'A proxy agent does not retire its own memory.', 'tomatio' ), [ 'status' => 403 ] );
		}
		if ( ! in_array( $author, self::children( $proxyId ), true ) ) {
			return new WP_Error( 'ab_proxy_not_child', __( 'That memory was not written by one of this proxy agent\'s own agents.', 'tomatio' ), [ 'status' => 403 ] );
		}

		// #1189: the child's account is not always the child. A row a person
		// wrote while connected as the child (via) or that is not flagged as an
		// agent's is that person's word, so a proxy never retires it.
		if ( (int) ( $row['agent_written'] ?? 1 ) !== 1 || (int) ( $row['via'] ?? 0 ) > 0 ) {
			return new WP_Error( 'ab_proxy_person_memory', __( 'That memory was written by a person connected as this agent, not by the agent. A proxy agent retires only what an agent wrote. A person decides this one.', 'tomatio' ), [ 'status' => 403 ] );
		}

		$status  = (string) $row['status'];
		$scopeId = (int) $row['scope_id'];
		if ( $status === 'deleted' ) {
			return self::done( $memoryId, $author, $scopeId, true );
		}
		if ( $status !== 'active' || (string) $row['type'] === 'voice' ) {
			return new WP_Error( 'ab_proxy_not_active', __( 'Only an active memory can be retired. A held memory waits for a person to keep or delete it.', 'tomatio' ), [ 'status' => 409 ] );
		}

		global $wpdb;
		$updated = $wpdb->update( MemoryRepository::memoryTable(), [ 'status' => 'deleted' ], [ 'id' => $memoryId, 'status' => 'active' ], [ '%s' ], [ '%d', '%s' ] );
		if ( (int) $updated !== 1 ) {
			// Changed under us: report what it is now.
			$now = $repository->get( $memoryId, [ $scopeId ], true );
			if ( $now !== null && (string) $now['status'] === 'deleted' ) {
				return self::done( $memoryId, $author, $scopeId, true );
			}

			return new WP_Error( 'ab_proxy_conflict', __( 'The memory changed while it was being retired. Look at it again.', 'tomatio' ), [ 'status' => 409 ] );
		}

		// Identifiers only, never the content.
		Hooks::action( 'audit', [
			'actor_id'    => $proxyId,
			'event'       => self::EVENT_RETIRE,
			'status'      => 'ok',
			'object_type' => 'ab_memory',
			'object_id'   => (string) $memoryId,
			'meta'        => [ 'child_id' => $author, 'scope_id' => $scopeId ],
		] );

		return self::done( $memoryId, $author, $scopeId, false );
	}

	/** @return array<string, mixed> */
	private static function done( int $memoryId, int $child, int $scopeId, bool $already ): array {
		return [
			'memory_id'       => $memoryId,
			'status'          => 'deleted',
			'already_retired' => $already,
			'child_id'        => $child,
			'scope_id'        => $scopeId,
			'message'         => $already
				? __( 'That memory was already retired. Nothing changed.', 'tomatio' )
				: __( 'Retired. The memory no longer shows in reads. It is kept as a deleted row and the audit log says who retired it.', 'tomatio' ),
		];
	}
}
