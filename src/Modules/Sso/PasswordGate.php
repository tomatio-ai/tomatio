<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Sso;

use AgentBrain\Modules\Identity\Capabilities;
use WP_Error;
use WP_User;

/**
 * Password sign-in, when single sign-on is on (#1296).
 *
 *  - "Password sign-in off": people sign in only through the provider.
 *    The break-glass administrators keep their password, so the brain can
 *    be reached when the provider is down or misconfigured. Agents are not
 *    affected (they sign in with their own credentials).
 *  - Someone single sign-on offboarded cannot sign in with a password or
 *    an application password at all, whatever that setting says, until the
 *    provider lets them in again.
 *
 * wp_authenticate_user runs inside the username and email password checks
 * only, so application passwords and OAuth are not touched by the first
 * rule. TOMATIO_SSO_ALLOW_PASSWORDS in wp-config.php turns the first rule
 * off (Settings::passwordsOff()).
 */
final class PasswordGate {

	public static function register(): void {
		add_filter( 'wp_authenticate_user', [ self::class, 'check' ], 99, 1 );
		add_filter( 'allow_password_reset', [ self::class, 'allowReset' ], 99, 2 );
		add_filter( 'wp_is_application_passwords_available_for_user', [ self::class, 'allowAppPasswords' ], 99, 2 );
	}

	/**
	 * @param WP_User|WP_Error $user
	 * @return WP_User|WP_Error
	 */
	public static function check( $user ) {
		if ( ! $user instanceof WP_User ) {
			return $user;
		}
		$why = self::refusal( $user );
		if ( $why === null ) {
			return $user;
		}
		\AgentBrain\Core\Hooks::action( 'audit', [
			'actor_id'    => (int) $user->ID,
			'event'       => 'sso.password_refused',
			'status'      => 'denied',
			'object_type' => 'user',
			'object_id'   => (string) $user->ID,
			'meta'        => [ 'why' => $why ],
		] );

		return new WP_Error( 'tomatio_' . $why, esc_html( Login::messageFor( $why ) ) );
	}

	/**
	 * @param bool|WP_Error $allow
	 * @param int|string    $userId
	 * @return bool|WP_Error
	 */
	public static function allowReset( $allow, $userId ) {
		$user = get_userdata( (int) $userId );

		return $user instanceof WP_User && self::refusal( $user ) !== null ? false : $allow;
	}

	/**
	 * @param bool  $available
	 * @param mixed $user
	 */
	public static function allowAppPasswords( $available, $user ): bool {
		return $user instanceof WP_User && Offboard::isOffboarded( (int) $user->ID ) ? false : (bool) $available;
	}

	/** Why $user may not use a password: 'offboarded', 'sso_only', or null when they may. */
	public static function refusal( WP_User $user ): ?string {
		$userId = (int) $user->ID;
		if ( Offboard::isOffboarded( $userId ) && ! Settings::isBreakGlass( $userId ) ) {
			return 'offboarded';
		}
		if ( ! Settings::passwordsOff() || Settings::isBreakGlass( $userId ) ) {
			return null;
		}
		if ( in_array( Capabilities::ROLE_AGENT, (array) $user->roles, true ) ) {
			return null;
		}

		return 'sso_only';
	}
}
