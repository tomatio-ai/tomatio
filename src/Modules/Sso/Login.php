<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Sso;

use AgentBrain\Core\SecretBox;
use AgentBrain\Core\SecretBoxException;
use AgentBrain\Modules\Identity\Capabilities;
use WP_User;

/**
 * Sign in through the identity provider (#1296): OpenID Connect
 * authorization code flow with PKCE (S256), state and nonce, on the
 * brain's own sign-in page (wp-login.php?action=tomatio-sso), so it needs
 * no extra address, DNS record or registration on TomaTío's side.
 *
 * begin() makes the provider address and a one-time record (a transient
 * keyed by the hash of state) holding the PKCE verifier, the nonce, where
 * to go afterwards and the hash of a random value set as a cookie on this
 * browser. complete() takes the record once, checks the cookie (so a
 * callback link made for someone else's browser cannot sign this one in),
 * exchanges the code, checks the ID token's signature and claims, finds or
 * makes the account and applies the group mapping.
 *
 * Accounts: linked by the provider's subject (META_SUBJECT, issuer and
 * sub). At the first sign-in a person is matched by verified email to an
 * existing account, or a new account is made. An account that can manage
 * the brain (administrators, curators) is never matched by email: its
 * owner links it while signed in (linkUrl()), so whoever controls an
 * email address at the provider cannot take it over. Agents and
 * break-glass accounts never sign in through the provider.
 *
 * The OAuth authorize page already sends signed-out people to
 * wp_login_url(); the button keeps redirect_to, so connecting an AI works
 * through the provider too.
 */
final class Login {

	public const ACTION = 'tomatio-sso';

	/** Cookie that binds a sign-in to the browser that started it. */
	public const COOKIE = 'tomatio_sso';

	/** User meta: "<issuer>|<sub>", the provider account this one is linked to. */
	public const META_SUBJECT = 'ab_sso_subject';

	/** User meta: the provider's refresh token, sealed with SecretBox. */
	public const META_REFRESH = 'ab_sso_refresh';

	/** User meta: last sign-in through the provider (unix time). */
	public const META_SIGNED_IN = 'ab_sso_signed_in';

	/** User meta: last time the daily check heard from the provider about them (unix time). */
	public const META_CHECKED = 'ab_sso_checked';

	/** Nonce action for "link single sign-on to my account". */
	public const LINK_NONCE = 'tomatio_sso_link';

	private const TTL = 10 * MINUTE_IN_SECONDS;

	private const REFRESH_PURPOSE = 'sso-refresh-token';

	public static function register(): void {
		add_action( 'login_form_' . self::ACTION, [ self::class, 'handle' ] );
		add_filter( 'login_message', [ self::class, 'loginMessage' ] );
	}

	/** The redirect URI to register with the provider. */
	public static function redirectUri(): string {
		return add_query_arg( 'action', self::ACTION, wp_login_url() );
	}

	/** The button's address, keeping where to go afterwards. */
	public static function startUrl( string $redirectTo = '' ): string {
		$args = [ 'action' => self::ACTION ];
		if ( $redirectTo !== '' ) {
			$args['redirect_to'] = rawurlencode( $redirectTo );
		}

		return add_query_arg( $args, wp_login_url() );
	}

	/**
	 * "Link single sign-on to my account": for the signed-in person, who
	 * then signs in at the provider; that provider account is linked to
	 * theirs. The only way to link an account that can manage the brain.
	 */
	public static function linkUrl( string $redirectTo = '' ): string {
		$args = [ 'action' => self::ACTION, 'link' => '1', '_wpnonce' => wp_create_nonce( self::LINK_NONCE ) ];
		if ( $redirectTo !== '' ) {
			$args['redirect_to'] = rawurlencode( $redirectTo );
		}

		return add_query_arg( $args, wp_login_url() );
	}

	/**
	 * wp-login.php?action=tomatio-sso: the start (no state) or the
	 * provider's answer (state and code, or error).
	 */
	public static function handle(): void {
		nocache_headers();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the OIDC state, bound to this browser, is the check.
		$query = (array) wp_unslash( $_GET );
		// phpcs:enable

		if ( ! Settings::active() ) {
			self::fail( 'not_configured' );
		}

		if ( ! isset( $query['state'] ) && ! isset( $query['code'] ) && ! isset( $query['error'] ) ) {
			$redirect = isset( $query['redirect_to'] ) && is_string( $query['redirect_to'] ) ? $query['redirect_to'] : '';
			$link     = 0;
			if ( isset( $query['link'] ) ) {
				$nonce = isset( $query['_wpnonce'] ) && is_string( $query['_wpnonce'] ) ? $query['_wpnonce'] : '';
				if ( ! is_user_logged_in() || ! wp_verify_nonce( $nonce, self::LINK_NONCE ) ) {
					self::fail( 'link' );
				}
				$link = get_current_user_id();
			}
			try {
				$started = self::begin( $redirect, $link );
			} catch ( SsoException $e ) {
				self::fail( $e->getMessage() );
			}
			self::setCookie( $started['cookie'], time() + self::TTL );
			// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- the provider the administrator set, from its discovery document.
			wp_redirect( $started['url'] );
			exit;
		}

		$cookie = isset( $_COOKIE[ self::COOKIE ] ) ? (string) wp_unslash( $_COOKIE[ self::COOKIE ] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared as a hash only.
		self::setCookie( '', time() - YEAR_IN_SECONDS );
		try {
			$done = self::complete( $query, $cookie );
		} catch ( SsoException $e ) {
			self::fail( $e->getMessage() );
		}

		wp_set_auth_cookie( $done['user_id'], false, is_ssl() );
		$user = get_userdata( $done['user_id'] );
		if ( $user instanceof WP_User ) {
			do_action( 'wp_login', $user->user_login, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
		}
		wp_safe_redirect( $done['redirect'] );
		exit;
	}

	/**
	 * Start a sign-in: the provider address to send the browser to, and
	 * the cookie value binding the sign-in to it. $linkUser is the
	 * signed-in person asking to link their account (linkUrl()), else 0.
	 *
	 * @return array{url:string, cookie:string, state:string}
	 * @throws SsoException
	 */
	public static function begin( string $redirectTo, int $linkUser = 0 ): array {
		$doc      = Provider::discovery();
		$settings = Settings::get();
		$state    = Jwt::b64urlEncode( random_bytes( 32 ) );
		$nonce    = Jwt::b64urlEncode( random_bytes( 32 ) );
		$verifier = Jwt::b64urlEncode( random_bytes( 48 ) );
		$cookie   = Jwt::b64urlEncode( random_bytes( 32 ) );
		$redirect = wp_validate_redirect( $redirectTo, admin_url() );

		set_transient( self::stateKey( $state ), [
			'verifier' => $verifier,
			'nonce'    => $nonce,
			'redirect' => $redirect,
			'bind'     => hash( 'sha256', $cookie ),
			'link'     => $linkUser,
		], self::TTL );

		$params = [
			'response_type'         => 'code',
			'client_id'             => (string) $settings['client_id'],
			'redirect_uri'          => self::redirectUri(),
			'scope'                 => Settings::requestScopes(),
			'state'                 => $state,
			'nonce'                 => $nonce,
			'code_challenge'        => Jwt::b64urlEncode( hash( 'sha256', $verifier, true ) ),
			'code_challenge_method' => 'S256',
		];
		if ( ! empty( $settings['offline'] ) && Settings::isGoogle() ) {
			$params['access_type'] = 'offline';
			$params['prompt']      = 'consent';
		}
		$endpoint = (string) $doc['authorization_endpoint'];
		$url      = $endpoint . ( str_contains( $endpoint, '?' ) ? '&' : '?' ) . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );

		return [ 'url' => $url, 'cookie' => $cookie, 'state' => $state ];
	}

	/**
	 * Finish a sign-in from the provider's answer. Returns the account and
	 * where to send it; throws with a short code on any failure, after
	 * auditing it.
	 *
	 * @param array<string, mixed> $query The callback's query string.
	 * @return array{user_id:int, redirect:string, created:bool}
	 * @throws SsoException
	 */
	public static function complete( array $query, string $cookie ): array {
		try {
			return self::completeOrThrow( $query, $cookie );
		} catch ( SsoException $e ) {
			self::audit( 'sso.refused', 0, 'denied', [ 'code' => $e->getMessage() ] );
			throw $e;
		}
	}

	/**
	 * @param array<string, mixed> $query
	 * @return array{user_id:int, redirect:string, created:bool}
	 * @throws SsoException
	 */
	private static function completeOrThrow( array $query, string $cookie ): array {
		if ( ! Settings::active() ) {
			throw new SsoException( 'not_configured' );
		}
		$state = isset( $query['state'] ) && is_string( $query['state'] ) ? $query['state'] : '';
		if ( $state === '' || strlen( $state ) > 200 ) {
			throw new SsoException( 'state' );
		}
		$key    = self::stateKey( $state );
		$record = get_transient( $key );
		delete_transient( $key ); // One use only, whatever happens next.
		if ( ! is_array( $record ) || ! isset( $record['bind'], $record['verifier'], $record['nonce'] ) ) {
			throw new SsoException( 'state' );
		}
		if ( $cookie === '' || ! hash_equals( (string) $record['bind'], hash( 'sha256', $cookie ) ) ) {
			throw new SsoException( 'browser' );
		}
		if ( isset( $query['error'] ) ) {
			throw new SsoException( 'provider_error' );
		}
		$code = isset( $query['code'] ) && is_string( $query['code'] ) ? $query['code'] : '';
		if ( $code === '' || strlen( $code ) > 4096 ) {
			throw new SsoException( 'code' );
		}

		$tokens = Provider::exchange( $code, (string) $record['verifier'], self::redirectUri() );
		$claims = Provider::verifiedClaims( (string) $tokens['id_token'] );
		$issuer = (string) Provider::discovery()['issuer'];
		Jwt::checkClaims( $claims, $issuer, (string) Settings::get()['client_id'], (string) $record['nonce'], time() );

		$groups   = Mapping::groupsFrom( $claims );
		$hasClaim = Mapping::hasClaim( $claims );
		if ( $groups === [] && isset( $tokens['access_token'] ) && is_string( $tokens['access_token'] ) ) {
			// Some providers send groups only from userinfo.
			$info = Provider::userinfo( $tokens['access_token'] );
			if ( is_array( $info ) && ( $info['sub'] ?? null ) === $claims['sub'] ) {
				$groups   = Mapping::groupsFrom( $info );
				$hasClaim = $hasClaim || Mapping::hasClaim( $info );
			}
		}

		$subject = $issuer . '|' . (string) $claims['sub'];
		$linked  = self::userBySubject( $subject );
		$matched = Mapping::matches( $groups );
		$linkTo  = (int) ( $record['link'] ?? 0 );
		if ( $linkTo > 0 && $linked > 0 && $linked !== $linkTo ) {
			throw new SsoException( 'linked_elsewhere' );
		}

		if ( ! self::domainAllowed( $claims, $linked ) ) {
			if ( $linked > 0 ) {
				Offboard::run( $linked, 'domain' );
			}
			throw new SsoException( 'domain' );
		}
		if ( ! empty( Settings::get()['require_group'] ) && $matched === [] ) {
			if ( ! $hasClaim ) {
				// No groups claim at all: most likely the claim is set up wrong
				// (or Entra ID's group overage), not a removal. Refuse, take nothing.
				throw new SsoException( 'no_groups_claim' );
			}
			// Removed from every mapped group: refuse, and take back what they had.
			if ( $linked > 0 ) {
				Offboard::run( $linked, 'not_in_group' );
			}
			throw new SsoException( 'no_group' );
		}

		$created = false;
		if ( $linked > 0 ) {
			$userId = $linked;
		} elseif ( $linkTo > 0 ) {
			$userId = self::link( $linkTo, $subject, $issuer, 'self' );
		} else {
			$userId = self::linkOrCreate( $claims, $subject, $issuer, $created );
		}
		self::refuseSpecial( $userId );

		Offboard::reinstate( $userId );
		Mapping::apply( $userId, $groups, $created );

		$refresh = isset( $tokens['refresh_token'] ) && is_string( $tokens['refresh_token'] ) ? $tokens['refresh_token'] : '';
		if ( $refresh !== '' ) {
			self::storeRefresh( $userId, $refresh );
		}
		update_user_meta( $userId, self::META_SIGNED_IN, time() );
		update_user_meta( $userId, self::META_CHECKED, time() );

		self::audit( 'sso.signed_in', $userId, 'ok', [ 'created' => $created, 'groups' => count( $groups ), 'refresh_token' => $refresh !== '' ] );

		return [ 'user_id' => $userId, 'redirect' => (string) ( $record['redirect'] ?? admin_url() ), 'created' => $created ];
	}

	/**
	 * The account this provider account is linked to, 0 when none.
	 */
	public static function userBySubject( string $subject ): int {
		$ids = get_users( [
			'meta_key'   => self::META_SUBJECT, // phpcs:ignore WordPress.DB.SlowDBQuery -- once per sign-in.
			'meta_value' => $subject, // phpcs:ignore WordPress.DB.SlowDBQuery
			'fields'     => 'ID',
			'number'     => 2,
		] );

		return count( $ids ) === 1 ? (int) $ids[0] : 0;
	}

	/**
	 * First sign-in: link the account with this verified email, or make
	 * one. Throws when the email is not verified, the account can manage
	 * the brain (its owner links it while signed in), the account is
	 * linked to another account at this provider, or new accounts are off.
	 *
	 * @param array<string, mixed> $claims
	 * @throws SsoException
	 */
	private static function linkOrCreate( array $claims, string $subject, string $issuer, bool &$created ): int {
		$email = self::verifiedEmail( $claims );
		if ( $email === '' ) {
			throw new SsoException( 'email_unverified' );
		}

		$existing = get_user_by( 'email', $email );
		if ( $existing instanceof WP_User ) {
			self::refuseSpecial( (int) $existing->ID );
			if ( self::isPrivileged( (int) $existing->ID ) ) {
				throw new SsoException( 'link_privileged' );
			}

			return self::link( (int) $existing->ID, $subject, $issuer, 'email' );
		}

		if ( empty( Settings::get()['create_accounts'] ) ) {
			throw new SsoException( 'no_account' );
		}

		$userId = wp_insert_user( [
			'user_login'   => self::uniqueLogin( $email ),
			'user_email'   => $email,
			'user_pass'    => wp_generate_password( 64, true, true ),
			'display_name' => self::claimString( $claims, 'name', $email ),
			'first_name'   => self::claimString( $claims, 'given_name', '' ),
			'last_name'    => self::claimString( $claims, 'family_name', '' ),
			'role'         => '',
		] );
		if ( is_wp_error( $userId ) ) {
			throw new SsoException( 'account_create' );
		}
		update_user_meta( (int) $userId, self::META_SUBJECT, $subject );
		$created = true;
		self::audit( 'sso.account_created', (int) $userId, 'ok', [ 'email' => $email ] );

		return (int) $userId;
	}

	/**
	 * Link an account to this provider account. A link to another account
	 * at the same issuer refuses; one left from an earlier issuer (the
	 * administrator changed provider) is replaced.
	 *
	 * @throws SsoException
	 */
	private static function link( int $userId, string $subject, string $issuer, string $via ): int {
		self::refuseSpecial( $userId );
		$other = (string) get_user_meta( $userId, self::META_SUBJECT, true );
		if ( $other !== '' && $other !== $subject && str_starts_with( $other, $issuer . '|' ) ) {
			throw new SsoException( 'linked_elsewhere' );
		}
		update_user_meta( $userId, self::META_SUBJECT, $subject );
		$meta = [ 'via' => $via ];
		if ( $other !== '' && $other !== $subject ) {
			$meta['replaced'] = $other;
		}
		self::audit( 'sso.linked', $userId, 'ok', $meta );

		return $userId;
	}

	/**
	 * Accounts whose takeover would hand over the brain: they are never
	 * matched by email, only linked by their signed-in owner.
	 */
	public static function isPrivileged( int $userId ): bool {
		return user_can( $userId, 'manage_options' )
			|| user_can( $userId, Capabilities::CAP_MANAGE )
			|| user_can( $userId, Capabilities::CAP_GRANT_SCOPES )
			|| ( is_multisite() && is_super_admin( $userId ) );
	}

	/**
	 * Agents and break-glass accounts never sign in through the provider:
	 * agents are not people, and the break-glass account must work when the
	 * provider does not (or is not to be trusted).
	 *
	 * @throws SsoException
	 */
	private static function refuseSpecial( int $userId ): void {
		$user = get_userdata( $userId );
		if ( ! $user instanceof WP_User ) {
			throw new SsoException( 'account_create' );
		}
		if ( in_array( Capabilities::ROLE_AGENT, (array) $user->roles, true ) ) {
			throw new SsoException( 'agent' );
		}
		if ( Settings::isBreakGlass( $userId ) ) {
			throw new SsoException( 'break_glass' );
		}
	}

	/**
	 * The email to match or create an account with: present and verified
	 * by the provider (email_verified), or present when the administrator
	 * trusts this provider's emails (Entra ID sends no email_verified).
	 *
	 * @param array<string, mixed> $claims
	 */
	public static function verifiedEmail( array $claims ): string {
		$email = isset( $claims['email'] ) && is_string( $claims['email'] ) ? strtolower( trim( $claims['email'] ) ) : '';
		if ( $email === '' || ! is_email( $email ) ) {
			return '';
		}
		$verified = ( $claims['email_verified'] ?? null ) === true || ( $claims['email_verified'] ?? null ) === 'true';

		return $verified || ! empty( Settings::get()['trust_email'] ) ? $email : '';
	}

	/**
	 * With allowed domains set, the email must be in one of them. Only an
	 * email the provider verified (or one it is trusted for) counts; a linked
	 * account without one is judged by its stored email. Google: its hd
	 * claim (the Workspace domain), since a Google account can carry any
	 * email address.
	 *
	 * @param array<string, mixed> $claims
	 */
	private static function domainAllowed( array $claims, int $linked ): bool {
		$domains = (array) Settings::get()['domains'];
		if ( $domains === [] ) {
			return true;
		}
		if ( Settings::isGoogle() ) {
			$hd = isset( $claims['hd'] ) && is_string( $claims['hd'] ) ? strtolower( trim( $claims['hd'] ) ) : '';

			return $hd !== '' && in_array( $hd, $domains, true );
		}
		$email = self::verifiedEmail( $claims );
		if ( $email === '' && $linked > 0 ) {
			$user  = get_userdata( $linked );
			$email = $user instanceof WP_User ? strtolower( (string) $user->user_email ) : '';
		}
		$at = strrpos( $email, '@' );

		return $at !== false && in_array( substr( $email, $at + 1 ), $domains, true );
	}

	private static function uniqueLogin( string $email ): string {
		$base = sanitize_user( strstr( $email, '@', true ) ?: $email, true );
		$base = $base !== '' ? substr( $base, 0, 50 ) : 'member';
		$login = $base;
		for ( $i = 2; username_exists( $login ); $i++ ) {
			$login = $base . $i;
		}

		return $login;
	}

	/** @param array<string, mixed> $claims */
	private static function claimString( array $claims, string $name, string $fallback ): string {
		$value = isset( $claims[ $name ] ) && is_string( $claims[ $name ] ) ? sanitize_text_field( $claims[ $name ] ) : '';

		return $value !== '' ? substr( $value, 0, 250 ) : $fallback;
	}

	public static function storeRefresh( int $userId, string $token ): void {
		if ( strlen( $token ) > 8192 ) {
			return;
		}
		update_user_meta( $userId, self::META_REFRESH, SecretBox::seal( $token, SecretBox::currentMaterial(), self::REFRESH_PURPOSE ) );
	}

	public static function refreshToken( int $userId ): string {
		$sealed = (string) get_user_meta( $userId, self::META_REFRESH, true );
		if ( $sealed === '' ) {
			return '';
		}
		try {
			return SecretBox::open( $sealed, SecretBox::currentMaterial(), self::REFRESH_PURPOSE );
		} catch ( SecretBoxException $e ) {
			$previous = SecretBox::previousMaterial();
			try {
				return $previous !== null ? SecretBox::open( $sealed, $previous, self::REFRESH_PURPOSE ) : '';
			} catch ( SecretBoxException $e ) {
				return '';
			}
		}
	}

	private static function stateKey( string $state ): string {
		return 'ab_sso_st_' . substr( hash( 'sha256', $state ), 0, 40 );
	}

	private static function setCookie( string $value, int $expires ): void {
		if ( headers_sent() ) {
			return;
		}
		setcookie( self::COOKIE, $value, [
			'expires'  => $expires,
			// wp-login.php lives under the site address, which may differ from home's path.
			'path'     => defined( 'SITECOOKIEPATH' ) && (string) constant( 'SITECOOKIEPATH' ) !== '' ? (string) constant( 'SITECOOKIEPATH' ) : '/',
			'domain'   => defined( 'COOKIE_DOMAIN' ) && constant( 'COOKIE_DOMAIN' ) ? (string) constant( 'COOKIE_DOMAIN' ) : '',
			'secure'   => is_ssl(),
			'httponly' => true,
			'samesite' => 'Lax',
		] );
	}

	/** Back to the sign-in page with a plain message. */
	private static function fail( string $code ): never {
		wp_safe_redirect( add_query_arg( 'tomatio_sso_error', rawurlencode( $code ), wp_login_url() ) );
		exit;
	}

	/**
	 * The sign-in page: the provider's button, and why the last try failed.
	 *
	 * @param mixed $message
	 */
	public static function loginMessage( $message ): string {
		$message = is_string( $message ) ? $message : '';
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only display flags.
		$error = isset( $_GET['tomatio_sso_error'] ) ? sanitize_key( wp_unslash( (string) $_GET['tomatio_sso_error'] ) ) : '';
		$to    = isset( $_REQUEST['redirect_to'] ) && is_string( $_REQUEST['redirect_to'] ) ? wp_unslash( $_REQUEST['redirect_to'] ) : '';
		// phpcs:enable
		if ( $error !== '' ) {
			$message .= '<div id="login_error" class="notice notice-error"><p>' . esc_html( self::messageFor( $error ) ) . '</p></div>';
		}
		if ( ! Settings::active() ) {
			return $message;
		}
		$label    = (string) Settings::get()['label'];
		$label    = $label !== '' ? $label : __( 'your company account', 'tomatio' );
		$message .= '<p class="ab-sso-login" style="margin:0 0 16px;text-align:center"><a class="button button-primary button-large" style="width:100%;text-align:center" href="' . esc_url( self::startUrl( $to ) ) . '">'
			/* translators: %s: what the person signs in with, such as "JumpCloud" or "your company account". */
			. esc_html( sprintf( __( 'Sign in with %s', 'tomatio' ), $label ) ) . '</a></p>';
		if ( Settings::passwordsOff() ) {
			$message .= '<p class="message">' . esc_html__( 'Password sign-in is turned off here. Use the button above; the form below is for emergency administrator accounts only.', 'tomatio' ) . '</p>';
		}

		return $message;
	}

	/** A plain sentence for a failure code; details stay in the audit log. */
	public static function messageFor( string $code ): string {
		switch ( $code ) {
			case 'no_group':
				return __( 'Your account is not in a group that may use this brain. Ask your administrator.', 'tomatio' );
			case 'domain':
				return __( 'Accounts from this email domain may not sign in here.', 'tomatio' );
			case 'email_unverified':
				return __( 'Your identity provider did not confirm your email address, so no account could be matched or made.', 'tomatio' );
			case 'no_account':
				return __( 'There is no account for you on this brain yet. Ask your administrator to add you.', 'tomatio' );
			case 'link_privileged':
				return __( 'This account can manage the brain, so it is not linked by email. Sign in with its password, then link single sign-on under TomaTío > Settings > Sign-in.', 'tomatio' );
			case 'link':
				return __( 'That link expired. Sign in, then try linking single sign-on again.', 'tomatio' );
			case 'no_groups_claim':
				return __( 'Your identity provider sent no groups, so this brain cannot tell what you may use. Ask your administrator to check the groups claim.', 'tomatio' );
			case 'linked_elsewhere':
				return __( 'This brain account is already linked to another sign-in. Ask your administrator.', 'tomatio' );
			case 'break_glass':
				return __( 'This is an emergency administrator account. Sign in with its password instead.', 'tomatio' );
			case 'agent':
				return __( 'Agents cannot sign in this way.', 'tomatio' );
			case 'not_configured':
				return __( 'Single sign-on is not set up on this brain.', 'tomatio' );
			case 'state':
			case 'browser':
				return __( 'That sign-in link expired or was started in another browser. Try again.', 'tomatio' );
			case 'provider_error':
				return __( 'Your identity provider did not sign you in. Try again, or ask your administrator.', 'tomatio' );
			case 'sso_only':
				return __( 'Password sign-in is turned off for your account. Use single sign-on.', 'tomatio' );
			case 'offboarded':
				return __( 'Your access to this brain was removed. Sign in through your identity provider if it was given back.', 'tomatio' );
			default:
				return __( 'Single sign-on did not work. Try again, or ask your administrator.', 'tomatio' );
		}
	}

	/** @param array<string, mixed> $meta */
	private static function audit( string $event, int $userId, string $status, array $meta ): void {
		\AgentBrain\Core\Hooks::action( 'audit', [
			'actor_id'    => $userId,
			'event'       => $event,
			'status'      => $status,
			'object_type' => 'user',
			'object_id'   => (string) $userId,
			'meta'        => $meta,
		] );
	}
}
