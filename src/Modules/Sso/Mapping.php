<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Sso;

use AgentBrain\Modules\Identity\Scopes;
use WP_User;

/**
 * Identity-provider groups to a TomaTío role and read/write scopes (#1296),
 * applied at every sign-in and at the daily check, so a group change takes
 * effect the next time either runs.
 *
 * Single sign-on manages only what it gave. It records the scope grants
 * and the role it set (user meta META_SCOPES, META_ROLE); when a group no
 * longer gives them, it takes back exactly those, and grants a curator
 * made by hand stay. Removing someone from every mapped group (with
 * "require a mapped group", the default) is offboarding (Offboard), which
 * takes everything.
 *
 * When groups give several roles the highest wins (Settings::roleRank).
 */
final class Mapping {

	/** User meta: {read: int[], write: int[]}, the scope grants single sign-on made. */
	public const META_SCOPES = 'ab_sso_scopes';

	/** User meta: the role single sign-on set last, '' or absent when it set none. */
	public const META_ROLE = 'ab_sso_role';

	/** User meta: the groups the provider sent at the last sign-in or check. */
	public const META_GROUPS = 'ab_sso_groups';

	/**
	 * The groups in a token's claims, under the configured claim name: a
	 * list of names (or ids), or a single one.
	 *
	 * @param array<string, mixed> $claims
	 * @return array<int, string>
	 */
	public static function groupsFrom( array $claims ): array {
		$claim = (string) Settings::get()['groups_claim'];
		$raw   = $claims[ $claim ] ?? [];
		if ( is_string( $raw ) || is_int( $raw ) ) {
			$raw = [ $raw ];
		}
		if ( ! is_array( $raw ) ) {
			return [];
		}
		$out = [];
		foreach ( $raw as $group ) {
			if ( ( is_string( $group ) || is_int( $group ) ) && trim( (string) $group ) !== '' ) {
				$out[] = substr( trim( (string) $group ), 0, 200 );
			}
			if ( count( $out ) >= 1000 ) {
				break;
			}
		}

		return array_values( array_unique( $out ) );
	}

	/**
	 * Whether the claims carry the groups claim at all (an empty list
	 * counts). Its absence usually means a setup mistake, or Entra ID's
	 * overage (_claim_names), not that someone left every group.
	 *
	 * @param array<string, mixed> $claims
	 */
	public static function hasClaim( array $claims ): bool {
		return array_key_exists( (string) Settings::get()['groups_claim'], $claims );
	}

	/**
	 * The mapping rows that match these groups (case does not matter; the
	 * row "*" matches everyone).
	 *
	 * @param array<int, string> $groups
	 * @return array<int, array{group:string, role:string, read:array<int, int>, write:array<int, int>}>
	 */
	public static function matches( array $groups ): array {
		$have = array_map( 'strtolower', $groups );
		$out  = [];
		foreach ( (array) Settings::get()['mappings'] as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$group = (string) ( $row['group'] ?? '' );
			if ( $group === Settings::EVERYONE || in_array( strtolower( $group ), $have, true ) ) {
				$out[] = [
					'group' => $group,
					'role'  => (string) ( $row['role'] ?? '' ),
					'read'  => array_map( 'intval', (array) ( $row['read'] ?? [] ) ),
					'write' => array_map( 'intval', (array) ( $row['write'] ?? [] ) ),
				];
			}
		}

		return $out;
	}

	/**
	 * What the matched rows give: the highest role ('' when none gives a
	 * role) and the union of their scopes.
	 *
	 * @param array<int, array{group:string, role:string, read:array<int, int>, write:array<int, int>}> $rows
	 * @return array{role:string, read:array<int, int>, write:array<int, int>}
	 */
	public static function desired( array $rows ): array {
		$role  = '';
		$read  = [];
		$write = [];
		foreach ( $rows as $row ) {
			if ( $row['role'] !== '' && ( $role === '' || Settings::roleRank( $row['role'] ) > Settings::roleRank( $role ) ) ) {
				$role = $row['role'];
			}
			$read  = array_merge( $read, $row['read'], $row['write'] );
			$write = array_merge( $write, $row['write'] );
		}
		$read  = array_values( array_unique( $read ) );
		$write = array_values( array_unique( $write ) );
		sort( $read );
		sort( $write );

		return [ 'role' => $role, 'read' => $read, 'write' => $write ];
	}

	/**
	 * Bring $userId's role and scopes in line with $groups. $isNew: the
	 * account was just made, so it gets the default role when no group
	 * gives one. Every change is audited (scope_grant/scope_revoke lines
	 * from Scopes, and one sso.access_applied line).
	 *
	 * @param array<int, string> $groups
	 * @return array{role:string, role_changed:bool, granted:array<string, array<int, int>>, revoked:array<string, array<int, int>>}
	 */
	public static function apply( int $userId, array $groups, bool $isNew ): array {
		$want = self::desired( self::matches( $groups ) );
		$user = get_userdata( $userId );
		$out  = [ 'role' => '', 'role_changed' => false, 'granted' => [ 'read' => [], 'write' => [] ], 'revoked' => [ 'read' => [], 'write' => [] ] ];
		if ( ! $user instanceof WP_User ) {
			return $out;
		}

		// Role.
		$current = array_values( (array) $user->roles );
		$managed = (string) get_user_meta( $userId, self::META_ROLE, true );
		$target  = null;
		if ( $want['role'] !== '' ) {
			$target = $want['role'];
		} elseif ( $isNew || ( $managed !== '' && in_array( $managed, $current, true ) ) ) {
			// No group gives a role: a new account, or one whose role single
			// sign-on set, gets the default role.
			$default = (string) Settings::get()['default_role'];
			$target  = $default !== '' ? $default : (string) get_option( 'default_role', 'subscriber' );
		}
		if ( $target !== null && ! is_super_admin( $userId ) && $current !== [ $target ] ) {
			$user->set_role( $target );
			$out['role_changed'] = true;
		}
		update_user_meta( $userId, self::META_ROLE, $want['role'] );
		$out['role'] = $target ?? ( $current[0] ?? '' );

		// Scopes: grant what the groups give and the person lacks; take back
		// what single sign-on gave that the groups no longer give.
		$scopes    = new Scopes();
		$was       = get_user_meta( $userId, self::META_SCOPES, true );
		$was       = is_array( $was ) ? $was : [];
		$nowManage = [];
		foreach ( [ 'read', 'write' ] as $list ) {
			$have      = $list === 'read' ? $scopes->readScopeIds( $userId ) : $scopes->writeScopeIds( $userId );
			$wasManage = array_map( 'intval', (array) ( $was[ $list ] ?? [] ) );
			foreach ( array_diff( $want[ $list ], $have ) as $scopeId ) {
				if ( $scopes->grantBySystem( $userId, $list, (int) $scopeId ) ) {
					$out['granted'][ $list ][] = (int) $scopeId;
					$wasManage[]               = (int) $scopeId;
				}
			}
			foreach ( array_intersect( array_diff( $wasManage, $want[ $list ] ), $have ) as $scopeId ) {
				if ( $scopes->revokeBySystem( $userId, $list, (int) $scopeId ) ) {
					$out['revoked'][ $list ][] = (int) $scopeId;
				}
			}
			$nowManage[ $list ] = array_values( array_intersect( array_unique( $wasManage ), $want[ $list ] ) );
		}
		update_user_meta( $userId, self::META_SCOPES, $nowManage );
		update_user_meta( $userId, self::META_GROUPS, $groups );

		self::audit( 'sso.access_applied', $userId, [
			'groups'  => array_slice( $groups, 0, 50 ),
			'role'    => $out['role'],
			'granted' => $out['granted'],
			'revoked' => $out['revoked'],
		] );

		return $out;
	}

	/** @param array<string, mixed> $meta */
	private static function audit( string $event, int $userId, array $meta ): void {
		\AgentBrain\Core\Hooks::action( 'audit', [
			'actor_id'    => 0,
			'event'       => $event,
			'status'      => 'ok',
			'object_type' => 'user',
			'object_id'   => (string) $userId,
			'meta'        => $meta,
		] );
	}
}
