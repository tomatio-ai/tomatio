<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Sso;

use AgentBrain\Modules\AgentId\AgentIssuer;
use AgentBrain\Modules\AgentId\AgentMeta;
use AgentBrain\Modules\Identity\HandOver;
use WP_User;

/**
 * Offboarding through single sign-on (#1296): someone the identity
 * provider no longer lets in (removed from every mapped group, disabled,
 * deleted) loses their access to the brain and their AIs lose theirs.
 *
 * It reuses the hand-over revoke steps (#850, HandOver::revokeAccessBySystem):
 * every scope grant, the approval grant, application passwords, OAuth
 * connections (their own and those they authorized for an agent), unused
 * registration keys and open sessions. On top of those it suspends the
 * agents they issued (their own AIs), removes their role and stops their
 * password sign-in (PasswordGate) until the provider lets them in again.
 * What they own stays where it is: moving it is a hand over, done by a
 * curator. Every step is in the audit log, with the reason.
 *
 * Signing in again through the provider, in a mapped group, reinstates
 * them: Mapping gives back the role and scopes their groups give. Their
 * agents stay suspended and their AI connections must be made again.
 */
final class Offboard {

	/** User meta: when single sign-on offboarded them (unix time); absent when they may sign in. */
	public const META_AT = 'ab_sso_offboarded';

	/** User meta: why (not_in_group, provider_refused, stale, domain). */
	public const META_REASON = 'ab_sso_offboarded_why';

	public static function isOffboarded( int $userId ): bool {
		return $userId > 0 && (int) get_user_meta( $userId, self::META_AT, true ) > 0;
	}

	/**
	 * Revoke everything $userId holds. Break-glass accounts are never
	 * offboarded (they never sign in through the provider).
	 *
	 * @return array<string, mixed>|null What was revoked; null when nothing was done.
	 */
	public static function run( int $userId, string $reason ): ?array {
		$user = get_userdata( $userId );
		if ( ! $user instanceof WP_User || Settings::isBreakGlass( $userId ) ) {
			return null;
		}

		$revoked = HandOver::revokeAccessBySystem( $userId, 'sso:' . $reason );

		$agents = [];
		foreach ( HandOver::ownAgents( $userId ) as $agent ) {
			$agentId = (int) $agent['id'];
			$status  = AgentIssuer::statusOf( $agentId ) ?? AgentMeta::STATUS_ACTIVE;
			if ( AgentMeta::canTransition( $status, AgentMeta::STATUS_SUSPENDED ) && ( new AgentIssuer() )->setStatus( $agentId, AgentMeta::STATUS_SUSPENDED, 0, 'single sign-on: ' . $reason ) === true ) {
				$agents[] = $agentId;
			}
		}

		$role = array_values( (array) $user->roles );
		if ( ! is_super_admin( $userId ) ) {
			$user->set_role( '' );
		}

		delete_user_meta( $userId, Mapping::META_SCOPES );
		delete_user_meta( $userId, Mapping::META_ROLE );
		delete_user_meta( $userId, Login::META_REFRESH );
		update_user_meta( $userId, self::META_AT, time() );
		update_user_meta( $userId, self::META_REASON, $reason );

		$out = $revoked + [ 'agents_suspended' => $agents, 'role_removed' => $role ];
		\AgentBrain\Core\Hooks::action( 'audit', [
			'actor_id'    => 0,
			'event'       => 'sso.offboarded',
			'status'      => 'ok',
			'object_type' => 'user',
			'object_id'   => (string) $userId,
			'meta'        => [ 'reason' => $reason ] + $out,
		] );

		return $out;
	}

	/** Clear the offboarded mark when the provider lets them in again. */
	public static function reinstate( int $userId ): void {
		if ( ! self::isOffboarded( $userId ) ) {
			return;
		}
		$was = (string) get_user_meta( $userId, self::META_REASON, true );
		delete_user_meta( $userId, self::META_AT );
		delete_user_meta( $userId, self::META_REASON );
		\AgentBrain\Core\Hooks::action( 'audit', [
			'actor_id'    => $userId,
			'event'       => 'sso.reinstated',
			'status'      => 'ok',
			'object_type' => 'user',
			'object_id'   => (string) $userId,
			'meta'        => [ 'was' => $was ],
		] );
	}
}
