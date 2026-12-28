<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Sso;

use AgentBrain\Core\Config;
use AgentBrain\Core\SecretBox;
use AgentBrain\Core\SecretBoxException;
use AgentBrain\Modules\Identity\Capabilities;
use AgentBrain\Modules\Identity\Scopes;

/**
 * Single sign-on settings (#1296), one option. The brain's administrator
 * pastes their own OpenID Connect client (issuer, client id, secret): no
 * registration or DNS on TomaTío's side. The client secret is sealed with
 * SecretBox and never shown again.
 *
 * wp-config.php escape hatches, for a brain whose identity provider is
 * broken or misconfigured:
 *  - TOMATIO_SSO_DISABLE: single sign-on is off (the button goes, nobody
 *    signs in through it, the daily check stops).
 *  - TOMATIO_SSO_ALLOW_PASSWORDS: password sign-in works for everyone again,
 *    whatever the "password sign-in off" setting says.
 */
final class Settings {

	public const OPTION = 'ab_sso';

	/** SecretBox purpose of the client secret. */
	private const PURPOSE = 'sso-client-secret';

	/** Rows in the group mapping table, at most. */
	public const MAX_MAPPINGS = 100;

	/** A group value that matches everyone the provider signs in. */
	public const EVERYONE = '*';

	/**
	 * Defaults. require_group is on: someone in no mapped group cannot sign
	 * in, and loses access if they had it.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return [
			'enabled'        => false,
			'issuer'         => '',
			'client_id'      => '',
			'client_secret'  => '',
			'label'          => '',
			'scopes'         => '',
			'groups_claim'   => 'groups',
			'domains'        => [],
			'create_accounts' => true,
			'require_group'  => true,
			'default_role'   => '',
			'trust_email'    => false,
			'offline'        => true,
			'stale_days'     => 0,
			'password_off'   => false,
			'break_glass'    => [],
			'mappings'       => [],
		];
	}

	/** @return array<string, mixed> */
	public static function get(): array {
		$stored = get_option( self::OPTION, [] );

		return array_merge( self::defaults(), is_array( $stored ) ? $stored : [] );
	}

	/** @param array<string, mixed> $settings Already sanitised (sanitize()). */
	public static function save( array $settings ): void {
		update_option( self::OPTION, array_merge( self::defaults(), $settings ), false );
	}

	/** Single sign-on is on, filled in and not turned off in wp-config.php. */
	public static function active(): bool {
		if ( Config::flag( 'SSO_DISABLE' ) ) {
			return false;
		}
		$s = self::get();

		return ! empty( $s['enabled'] ) && (string) $s['issuer'] !== '' && (string) $s['client_id'] !== '' && self::clientSecret() !== '';
	}

	/** Password sign-in is turned off for people (break-glass accounts keep it). */
	public static function passwordsOff(): bool {
		if ( Config::flag( 'SSO_ALLOW_PASSWORDS' ) || ! self::active() ) {
			return false;
		}

		return ! empty( self::get()['password_off'] );
	}

	/** @return array<int, int> */
	public static function breakGlass(): array {
		return array_values( array_filter( array_map( 'intval', (array) self::get()['break_glass'] ), static fn ( int $id ): bool => $id > 0 ) );
	}

	public static function isBreakGlass( int $userId ): bool {
		return $userId > 0 && in_array( $userId, self::breakGlass(), true );
	}

	/** The client secret, opened; '' when none is stored or it cannot be opened. */
	public static function clientSecret(): string {
		$sealed = (string) self::get()['client_secret'];
		if ( $sealed === '' ) {
			return '';
		}
		try {
			return SecretBox::open( $sealed, SecretBox::currentMaterial(), self::PURPOSE );
		} catch ( SecretBoxException $e ) {
			$previous = SecretBox::previousMaterial();
			if ( $previous === null ) {
				return '';
			}
			try {
				return SecretBox::open( $sealed, $previous, self::PURPOSE );
			} catch ( SecretBoxException $e ) {
				return '';
			}
		}
	}

	public static function sealSecret( string $secret ): string {
		return SecretBox::seal( $secret, SecretBox::currentMaterial(), self::PURPOSE );
	}

	/** The scopes asked of the provider: openid email profile, plus the extra ones set. */
	public static function requestScopes(): string {
		$s      = self::get();
		$scopes = [ 'openid', 'email', 'profile' ];
		foreach ( preg_split( '/[\s,]+/', (string) $s['scopes'] ) ?: [] as $extra ) {
			if ( $extra !== '' && preg_match( '/^[\x21\x23-\x5b\x5d-\x7e]+$/', $extra ) === 1 ) {
				$scopes[] = $extra;
			}
		}
		if ( ! empty( $s['offline'] ) && ! self::isGoogle() ) {
			$scopes[] = 'offline_access';
		}

		return implode( ' ', array_values( array_unique( $scopes ) ) );
	}

	/** Google asks for a refresh token its own way (access_type=offline), not with offline_access. */
	public static function isGoogle(): bool {
		return rtrim( (string) self::get()['issuer'], '/' ) === 'https://accounts.google.com';
	}

	/**
	 * Roles a group may give: every role but agent and guest. Rank decides
	 * which wins when someone is in several groups (higher first).
	 *
	 * @return array<string, string> role => translated name
	 */
	public static function roles(): array {
		$out = [];
		foreach ( wp_roles()->get_names() as $role => $name ) {
			if ( in_array( $role, [ Capabilities::ROLE_AGENT, \AgentBrain\Modules\Guests\Gate::ROLE ], true ) ) {
				continue;
			}
			$out[ (string) $role ] = translate_user_role( (string) $name );
		}

		return $out;
	}

	public static function roleRank( string $role ): int {
		$ranks = [ 'administrator' => 100, Capabilities::ROLE_CURATOR => 90, 'editor' => 50, 'author' => 40, 'contributor' => 30, 'subscriber' => 10 ];

		return $ranks[ $role ] ?? 20;
	}

	/**
	 * Clean what the settings form sent. $current supplies the stored
	 * client secret when the field is left empty. Returns the settings, or
	 * an error code for the first problem.
	 *
	 * @param array<string, mixed> $input
	 * @param array<string, mixed> $current
	 * @return array<string, mixed>|string
	 */
	public static function sanitize( array $input, array $current ) {
		$out = self::defaults();

		$out['enabled'] = ! empty( $input['enabled'] );

		$issuer = trim( (string) ( $input['issuer'] ?? '' ) );
		if ( $issuer !== '' && ! self::isHttpsUrl( $issuer ) ) {
			return 'issuer';
		}
		$out['issuer'] = $issuer;

		$out['client_id'] = substr( trim( sanitize_text_field( (string) ( $input['client_id'] ?? '' ) ) ), 0, 255 );

		$secret = trim( (string) ( $input['client_secret'] ?? '' ) );
		if ( ! empty( $input['clear_secret'] ) ) {
			$out['client_secret'] = '';
		} elseif ( $secret !== '' ) {
			if ( strlen( $secret ) > 1024 ) {
				return 'secret';
			}
			$out['client_secret'] = self::sealSecret( $secret );
		} else {
			$out['client_secret'] = (string) ( $current['client_secret'] ?? '' );
		}

		$out['label']        = substr( sanitize_text_field( (string) ( $input['label'] ?? '' ) ), 0, 80 );
		$out['scopes']       = substr( sanitize_text_field( (string) ( $input['scopes'] ?? '' ) ), 0, 255 );
		$claim               = trim( (string) ( $input['groups_claim'] ?? '' ) );
		$out['groups_claim'] = preg_match( '/^[A-Za-z0-9_:.\/-]{1,100}$/', $claim ) === 1 ? $claim : 'groups';

		$domains = [];
		foreach ( preg_split( '/[\s,]+/', strtolower( (string) ( $input['domains'] ?? '' ) ) ) ?: [] as $domain ) {
			$domain = ltrim( trim( $domain ), '@' );
			if ( $domain === '' ) {
				continue;
			}
			if ( preg_match( '/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $domain ) !== 1 ) {
				return 'domains';
			}
			$domains[] = $domain;
		}
		$out['domains'] = array_values( array_unique( $domains ) );

		$out['create_accounts'] = ! empty( $input['create_accounts'] );
		$out['require_group']   = ! empty( $input['require_group'] );
		$out['trust_email']     = ! empty( $input['trust_email'] );
		$out['offline']         = ! empty( $input['offline'] );
		$out['stale_days']      = max( 0, min( 365, (int) ( $input['stale_days'] ?? 0 ) ) );

		$roles        = self::roles();
		$defaultRole  = (string) ( $input['default_role'] ?? '' );
		if ( $defaultRole !== '' && ! isset( $roles[ $defaultRole ] ) ) {
			return 'role';
		}
		$out['default_role'] = $defaultRole;

		$mappings = [];
		foreach ( (array) ( $input['mappings'] ?? [] ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$group = trim( sanitize_text_field( (string) ( $row['group'] ?? '' ) ) );
			if ( $group === '' ) {
				continue; // An empty row is a removed or unused one.
			}
			if ( strlen( $group ) > 200 ) {
				return 'group';
			}
			$role = (string) ( $row['role'] ?? '' );
			if ( $role !== '' && ! isset( $roles[ $role ] ) ) {
				return 'role';
			}
			$read  = [];
			$write = [];
			foreach ( (array) ( $row['scopes'] ?? [] ) as $scopeId => $level ) {
				$scopeId = (int) $scopeId;
				if ( $scopeId <= 0 || ! in_array( $level, [ 'read', 'write' ], true ) ) {
					continue;
				}
				if ( ! self::scopeExists( $scopeId ) ) {
					return 'scope';
				}
				$read[] = $scopeId;
				if ( $level === 'write' ) {
					$write[] = $scopeId;
				}
			}
			$mappings[] = [ 'group' => $group, 'role' => $role, 'read' => $read, 'write' => $write ];
			if ( count( $mappings ) > self::MAX_MAPPINGS ) {
				return 'mappings';
			}
		}
		$out['mappings'] = $mappings;

		$breakGlass = [];
		foreach ( (array) ( $input['break_glass'] ?? [] ) as $userId ) {
			$userId = (int) $userId;
			$user   = $userId > 0 ? get_userdata( $userId ) : false;
			if ( ! $user instanceof \WP_User || ! in_array( 'administrator', (array) $user->roles, true ) ) {
				return 'break_glass_admin';
			}
			$breakGlass[] = $userId;
		}
		$out['break_glass']  = array_values( array_unique( $breakGlass ) );
		$out['password_off'] = ! empty( $input['password_off'] );
		if ( $out['password_off'] && $out['break_glass'] === [] ) {
			return 'break_glass';
		}

		if ( $out['enabled'] && ( $out['issuer'] === '' || $out['client_id'] === '' || $out['client_secret'] === '' ) ) {
			return 'incomplete';
		}

		return $out;
	}

	public static function isHttpsUrl( string $url ): bool {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) || isset( $parts['user'] ) ) {
			return false;
		}
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );

		// A test or a provider on this machine may use http (tomatio/sso_allow_http); nothing else may.
		return $scheme === 'https' || ( $scheme === 'http' && (bool) \AgentBrain\Core\Hooks::filter( 'sso_allow_http', false ) );
	}

	private static function scopeExists( int $scopeId ): bool {
		$term = get_term( $scopeId, Scopes::TAXONOMY );

		return $term instanceof \WP_Term;
	}
}
