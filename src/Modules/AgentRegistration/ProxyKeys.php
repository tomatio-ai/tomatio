<?php

declare(strict_types=1);

namespace AgentBrain\Modules\AgentRegistration;

use AgentBrain\Modules\AgentId\AgentIssuer;
use AgentBrain\Modules\AgentId\AgentMeta;
use AgentBrain\Modules\AgentId\Fqdn;
use AgentBrain\Modules\Identity\AgentProposals;
use AgentBrain\Modules\Identity\Capabilities;
use AgentBrain\Modules\Identity\ProxyAgent;
use WP_Error;

/**
 * Registration keys with a parent (#1188, slice 4). A key may name a proxy
 * agent as its parent: the agent the key makes becomes that proxy's child.
 * Two ways to get one:
 *
 *  - a person issues it on the Agents page ("Parent: this proxy"), or
 *  - the proxy itself (or a person naming a proxy) calls
 *    agent-registration-key-create.
 *
 * Either way the same rules hold. The parent is set by the server and is
 * never read from what the redeeming client sends. The key is for one agent
 * and, when a proxy makes it, lasts one hour by default and 24 hours at most.
 * What it grants is checked against the proxy's policy through the same
 * ProxyAgent::assessSpawn the spawn path uses, when the key is made and again
 * when it is used, so a key never grants more than the ceiling of that
 * moment. Keys not yet used reserve a slot of the live-children limit.
 *
 * The proxy hands the key to the client that will be the child; the client
 * redeems it and gets the credential. The proxy never receives the credential.
 * It does hold the key itself until it hands it over, which is a stated limit.
 */
final class ProxyKeys {

	/** Longest a proxy-made key lasts, whatever the brain's own limit says. */
	public const MAX_MINUTES     = 1440;
	public const DEFAULT_MINUTES = 60;

	/**
	 * Why proxy agent $proxyId cannot parent a key now, or null when it can:
	 * the setting is off, it is not a proxy (no such account, not a master
	 * agent or no policy), or it is suspended, revoked or not yet active.
	 */
	public static function parentProblem( int $proxyId ): ?WP_Error {
		if ( ! ProxyAgent::enabled() ) {
			return new WP_Error( 'ab_proxy_off', __( 'Proxy agents are off on this brain. An administrator turns them on in Settings > Onboarding.', 'tomatio' ), [ 'status' => 409 ] );
		}

		// A revoked proxy has no policy any more (#1189), so its status is read
		// first: the message says "revoked", not "not a proxy".
		$status = AgentIssuer::statusOf( $proxyId ) ?? AgentMeta::STATUS_ACTIVE;
		if ( $status === AgentMeta::STATUS_REVOKED ) {
			/* translators: %s: the proxy's status. */
			return new WP_Error( 'ab_proxy_not_active', sprintf( __( 'The proxy agent is %s, so it cannot parent a registration key.', 'tomatio' ), $status ), [ 'status' => 409 ] );
		}

		if ( ! ProxyAgent::isProxy( $proxyId ) ) {
			return new WP_Error( 'ab_not_a_proxy', __( 'That account is not a proxy agent: it needs to be a master agent that a person gave a proxy policy.', 'tomatio' ), [ 'status' => 403 ] );
		}

		if ( $status !== AgentMeta::STATUS_ACTIVE ) {
			/* translators: %s: the proxy's status (suspended, revoked or pending). */
			return new WP_Error( 'ab_proxy_not_active', sprintf( __( 'The proxy agent is %s, so it cannot parent a registration key.', 'tomatio' ), $status ), [ 'status' => 409 ] );
		}

		return null;
	}

	/**
	 * The ceiling check for a key: the proxy must be able to parent a key,
	 * and the class and scopes must be inside its policy, with a slot free
	 * (keys not yet used count as taken when $countReserved is true).
	 *
	 * @param array<int|string, mixed>|null $read
	 * @param array<int|string, mixed>|null $write
	 * @return array{class:string, read:int[], write:int[]}|WP_Error
	 */
	public static function assess( int $proxyId, string $class, ?array $read, ?array $write, bool $countReserved = true ) {
		$problem = self::parentProblem( $proxyId );
		if ( $problem instanceof WP_Error ) {
			return $problem;
		}

		if ( strtolower( trim( $class ) ) === AgentMeta::CLASS_OBSERVER ) {
			$write = [];
		}

		$spawn = ProxyAgent::assessSpawn( $proxyId, $class, $read, $write, $countReserved );
		if ( $spawn instanceof WP_Error ) {
			return $spawn;
		}

		if ( ! $spawn['inside'] ) {
			/* translators: %s: the limit that was exceeded. */
			return new WP_Error( 'ab_proxy_limit', sprintf( __( 'That is outside the proxy agent\'s limits (%s). No key was made.', 'tomatio' ), $spawn['limit'] ), [ 'status' => 403, 'limit' => $spawn['limit'] ] );
		}

		return [ 'class' => $spawn['class'], 'read' => $spawn['read'], 'write' => $spawn['write'] ];
	}

	/**
	 * Make a one-use key for a child of $proxyId. $actorId is who asked: the
	 * proxy on its own connection, or a person master naming it. The callers
	 * decide who may call (MasterAbilities); this checks the proxy and the
	 * ceiling, validates the child, stores the key hashed and audits it
	 * without the key.
	 *
	 * Input: name (3 to 32 characters, a-z, 0-9, "-"), job, class, read_scope_ids,
	 * write_scope_ids, expires_in_minutes (1 to 1440, default 60).
	 *
	 * @param array<string, mixed> $input
	 * @return array{key:string, id:int, expires:string, parent:int, class:string, name:string, read_scope_ids:int[], write_scope_ids:int[], message:string}|WP_Error
	 */
	public static function mint( int $actorId, int $proxyId, array $input ) {
		$problem = self::parentProblem( $proxyId );
		if ( $problem instanceof WP_Error ) {
			return $problem;
		}

		$name = is_string( $input['name'] ?? null ) ? trim( $input['name'] ) : '';
		if ( ! Fqdn::isValidName( $name ) ) {
			return self::invalid( __( 'name must be 3 to 32 characters: a-z, 0-9 and "-", starting with a letter.', 'tomatio' ) );
		}
		if ( AgentProposals::nameTaken( $name ) || RegistrationStore::nameReserved( $name ) ) {
			return self::invalid( __( 'An agent, a proposal or a key not yet used already has that name. Pick another.', 'tomatio' ) );
		}

		$job = trim( sanitize_textarea_field( is_string( $input['job'] ?? null ) ? $input['job'] : '' ) );
		if ( $job === '' || self::length( $job ) > AgentProposals::ROLE_MAX ) {
			/* translators: %d: maximum length. */
			return self::invalid( sprintf( __( 'job is required: one sentence on what the agent does, at most %d characters.', 'tomatio' ), AgentProposals::ROLE_MAX ) );
		}

		$ttl = self::lifetime( $input['expires_in_minutes'] ?? null );
		if ( $ttl instanceof WP_Error ) {
			return $ttl;
		}

		$read  = isset( $input['read_scope_ids'] ) ? (array) $input['read_scope_ids'] : null;
		$write = isset( $input['write_scope_ids'] ) ? (array) $input['write_scope_ids'] : null;
		$class = is_string( $input['class'] ?? null ) ? $input['class'] : '';

		// The check and the insert run under the proxy's lock (the check is the
		// re-check: a key made a moment ago by another request counts).
		$locked = ProxyAgent::lockSpawns( $proxyId );
		if ( $locked instanceof WP_Error ) {
			return $locked;
		}

		try {
			$allowed = self::assess( $proxyId, $class, $read, $write );
			if ( $allowed instanceof WP_Error ) {
				return $allowed;
			}

			$created = RegistrationStore::create( $allowed['class'], $allowed['read'], $allowed['write'], $name, $actorId, 1, 0, $proxyId, $job, $ttl );
			if ( $created instanceof WP_Error ) {
				return $created;
			}

			\AgentBrain\Core\Hooks::action( 'audit', [
				'actor_id'    => $actorId,
				'event'       => 'agent.proxy_key_minted',
				'status'      => 'ok',
				'object_type' => 'registration',
				'object_id'   => (string) $created['id'],
				'meta'        => [
					'parent'          => $proxyId,
					'registration'    => $created['id'],
					'class'           => $allowed['class'],
					'read_scope_ids'  => $allowed['read'],
					'write_scope_ids' => $allowed['write'],
					'expires'         => $created['expires'] . ' UTC',
					'fqdn'            => AgentIssuer::fqdnFor( $proxyId ),
				],
			] );

			return [
				'key'             => $created['key'],
				'id'              => $created['id'],
				'expires'         => $created['expires'],
				'parent'          => $proxyId,
				'class'           => $allowed['class'],
				'name'            => $name,
				'read_scope_ids'  => $allowed['read'],
				'write_scope_ids' => $allowed['write'],
				/* translators: %s: when the key stops working (UTC). */
				'message'         => sprintf( __( 'This key is shown once and works once. Give it to the client that will be the new agent, with the MCP address and the instructions to call agent-register. It stops working at %s UTC, or if this proxy is suspended, revoked or loses its policy before then. The new agent\'s own access is issued to that client only, never to you.', 'tomatio' ), $created['expires'] ),
			];
		} finally {
			ProxyAgent::unlockSpawns( $proxyId );
		}
	}

	/**
	 * The life of a proxy-made key in seconds: from 1 minute up to 24 hours
	 * (and never past the brain's own key lifetime). Default one hour.
	 *
	 * @param mixed $minutes
	 * @return int|WP_Error
	 */
	private static function lifetime( $minutes ) {
		$limit = min( self::MAX_MINUTES * MINUTE_IN_SECONDS, RegistrationStore::ttlSeconds() );

		if ( $minutes === null ) {
			return min( self::DEFAULT_MINUTES * MINUTE_IN_SECONDS, $limit );
		}

		if ( ! is_int( $minutes ) || $minutes < 1 ) {
			return self::invalid( __( 'expires_in_minutes must be a whole number of minutes, 1 or more.', 'tomatio' ) );
		}

		if ( $minutes * MINUTE_IN_SECONDS > $limit ) {
			$hours = (int) ( $limit / HOUR_IN_SECONDS );

			/* translators: %d: the most hours a key can last. */
			return self::invalid( sprintf( _n( 'A key can last at most %d hour here. Ask for less.', 'A key can last at most %d hours here. Ask for less.', $hours, 'tomatio' ), $hours ) );
		}

		return $minutes * MINUTE_IN_SECONDS;
	}

	/**
	 * Checked when a parented key is used, before it is claimed. A refusal
	 * does not burn the key: it can work later if the cause goes away (a
	 * proxy reactivated, the setting back on). Null for a key with no parent.
	 *
	 * Checks the proxy as it is now, and the class and scopes the key
	 * recorded against its policy now, and that the proxy still has a free
	 * slot: its live children, without this key's own reserved slot, are
	 * fewer than its maximum.
	 *
	 * @param array<string, mixed> $record
	 */
	public static function redeemGate( array $record ): ?WP_Error {
		$parent = (int) ( $record['parent_id'] ?? 0 );
		if ( $parent <= 0 ) {
			return null;
		}

		$allowed = self::assess( $parent, (string) $record['agent_class'], (array) $record['read_ids'], (array) $record['write_ids'], false );
		if ( $allowed instanceof WP_Error ) {
			/* translators: %s: why the key cannot be used now. */
			return new WP_Error( 'ab_proxy_key_refused', sprintf( __( 'This registration key cannot be used now. %s', 'tomatio' ), $allowed->get_error_message() ), [ 'status' => 409 ] );
		}

		return null;
	}

	/**
	 * Inside the redemption transaction: the server sets the parent link
	 * (and, when the policy has a child lifetime, when the child lapses), as
	 * a spawn does.
	 *
	 * @param array<string, mixed> $record
	 */
	public static function adopt( array $record, int $userId ): void {
		$parent = (int) ( $record['parent_id'] ?? 0 );
		if ( $parent <= 0 ) {
			return;
		}

		update_user_meta( $userId, AgentMeta::PARENT, $parent );

		$policy = ProxyAgent::policyOf( $parent );
		if ( $policy !== null && $policy['child_lifetime_days'] > 0 ) {
			update_user_meta( $userId, AgentMeta::EXPIRES_AT, time() + $policy['child_lifetime_days'] * DAY_IN_SECONDS );
		}
	}

	/**
	 * After the redemption committed: the audit row for the enrolment. Never
	 * holds the key.
	 *
	 * @param array<string, mixed> $record
	 */
	public static function auditEnrolled( array $record, int $userId, string $fqdn ): void {
		$parent = (int) ( $record['parent_id'] ?? 0 );
		if ( $parent <= 0 ) {
			return;
		}

		\AgentBrain\Core\Hooks::action( 'audit', [
			'actor_id'    => (int) $record['issued_by'],
			'event'       => 'agent.proxy_enrolled',
			'status'      => 'ok',
			'object_type' => 'user',
			'object_id'   => (string) $userId,
			'meta'        => [
				'parent'       => $parent,
				'registration' => (int) $record['id'],
				'class'        => (string) $record['agent_class'],
				'fqdn'         => $fqdn,
			],
		] );
	}

	/**
	 * The proxy agents a person can pick as a key's parent: active, with a
	 * policy, only while the setting is on.
	 *
	 * @return array<int, array{id:int, label:string}>
	 */
	public static function proxies(): array {
		if ( ! ProxyAgent::enabled() ) {
			return [];
		}

		$ids = get_users( [
			'role'         => Capabilities::ROLE_AGENT,
			'meta_key'     => ProxyAgent::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- a short, admin-only lookup.
			'meta_compare' => 'EXISTS',
			'fields'       => 'ID',
			'orderby'      => 'ID',
		] );

		$rows = [];
		foreach ( $ids as $id ) {
			$id = (int) $id;
			if ( self::parentProblem( $id ) !== null ) {
				continue;
			}
			$user   = get_userdata( $id );
			$rows[] = [ 'id' => $id, 'label' => $user instanceof \WP_User ? (string) $user->display_name : (string) $id ];
		}

		return $rows;
	}

	private static function length( string $text ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $text ) : strlen( $text );
	}

	private static function invalid( string $message ): WP_Error {
		return new WP_Error( 'ab_invalid_input', $message, [ 'status' => 422 ] );
	}
}
