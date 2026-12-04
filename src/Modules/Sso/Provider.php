<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Sso;

/**
 * Talks to the OpenID Connect provider (#1296): discovery, the signing
 * keys (JWKS), the code exchange, refresh and userinfo. Everything goes
 * through wp_safe_remote_*, so a provider address that resolves to this
 * machine or a private network is refused unless the site allows it.
 *
 * Discovery is cached for 12 hours and the keys for an hour; a token
 * signed with a key not in the cache fetches the keys again (at most once
 * a minute), so a provider's key rotation works without anyone acting.
 */
final class Provider {

	private const DISCOVERY_TTL = 12 * HOUR_IN_SECONDS;
	private const JWKS_TTL      = HOUR_IN_SECONDS;
	private const TIMEOUT       = 10;

	/**
	 * The provider's discovery document. Its issuer must be the configured
	 * one (a trailing slash aside); the endpoints must be https.
	 *
	 * @return array<string, mixed>
	 * @throws SsoException
	 */
	public static function discovery( bool $fresh = false ): array {
		$issuer = (string) Settings::get()['issuer'];
		if ( $issuer === '' ) {
			throw new SsoException( 'not_configured' );
		}
		$key    = 'ab_sso_disc_' . md5( $issuer );
		$cached = $fresh ? false : get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$doc = self::getJson( rtrim( $issuer, '/' ) . '/.well-known/openid-configuration' );
		if ( ! isset( $doc['issuer'] ) || ! is_string( $doc['issuer'] ) || rtrim( $doc['issuer'], '/' ) !== rtrim( $issuer, '/' ) ) {
			throw new SsoException( 'discovery_issuer' );
		}
		foreach ( [ 'authorization_endpoint', 'token_endpoint', 'jwks_uri' ] as $field ) {
			if ( ! isset( $doc[ $field ] ) || ! is_string( $doc[ $field ] ) || ! self::isEndpoint( $doc[ $field ] ) ) {
				throw new SsoException( 'discovery_' . $field ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a fixed code, never shown as HTML.
			}
		}
		if ( isset( $doc['userinfo_endpoint'] ) && ( ! is_string( $doc['userinfo_endpoint'] ) || ! self::isEndpoint( $doc['userinfo_endpoint'] ) ) ) {
			unset( $doc['userinfo_endpoint'] );
		}
		$keep = array_intersect_key( $doc, array_flip( [ 'issuer', 'authorization_endpoint', 'token_endpoint', 'jwks_uri', 'userinfo_endpoint', 'token_endpoint_auth_methods_supported', 'code_challenge_methods_supported', 'id_token_signing_alg_values_supported' ] ) );
		set_transient( $key, $keep, self::DISCOVERY_TTL );

		return $keep;
	}

	/**
	 * @return array<string, mixed>
	 * @throws SsoException
	 */
	public static function jwks( bool $fresh = false ): array {
		$uri    = (string) self::discovery()['jwks_uri'];
		$key    = 'ab_sso_jwks_' . md5( $uri );
		$cached = get_transient( $key );
		if ( is_array( $cached ) && ! $fresh ) {
			return $cached;
		}
		if ( $fresh && is_array( $cached ) && get_transient( $key . '_t' ) !== false ) {
			return $cached; // Fetched again less than a minute ago.
		}
		$doc = self::getJson( $uri );
		if ( ! isset( $doc['keys'] ) || ! is_array( $doc['keys'] ) ) {
			throw new SsoException( 'jwks_format' );
		}
		set_transient( $key, [ 'keys' => array_values( $doc['keys'] ) ], self::JWKS_TTL );
		set_transient( $key . '_t', 1, MINUTE_IN_SECONDS );

		return [ 'keys' => array_values( $doc['keys'] ) ];
	}

	/**
	 * Verify an ID token's signature, fetching the keys again once when the
	 * cached ones do not fit (the provider rotated its key).
	 *
	 * @return array<string, mixed> Its claims (not yet checked).
	 * @throws SsoException
	 */
	public static function verifiedClaims( string $idToken ): array {
		try {
			return Jwt::verify( $idToken, self::jwks() );
		} catch ( SsoException $e ) {
			if ( ! in_array( $e->getMessage(), [ 'token_key', 'token_signature' ], true ) ) {
				throw $e;
			}

			return Jwt::verify( $idToken, self::jwks( true ) );
		}
	}

	/**
	 * Exchange the authorization code (with its PKCE verifier) for tokens.
	 *
	 * @return array<string, mixed> The token response; id_token is a string.
	 * @throws SsoException
	 */
	public static function exchange( string $code, string $verifier, string $redirectUri ): array {
		$sent = self::tokenRequest( [
			'grant_type'    => 'authorization_code',
			'code'          => $code,
			'redirect_uri'  => $redirectUri,
			'code_verifier' => $verifier,
		] );
		if ( $sent['status'] !== 200 || ! isset( $sent['body']['id_token'] ) || ! is_string( $sent['body']['id_token'] ) ) {
			throw new SsoException( 'token_exchange' );
		}

		return $sent['body'];
	}

	/**
	 * Use a stored refresh token. 'invalid' only when the provider says the
	 * grant is no longer good (invalid_grant: the person was removed,
	 * disabled or signed out everywhere); a broken client, a network error
	 * or a provider outage is 'unavailable' and never offboards anyone.
	 *
	 * @return array{result:string, body:array<string, mixed>}
	 */
	public static function refresh( string $refreshToken ): array {
		try {
			$sent = self::tokenRequest( [ 'grant_type' => 'refresh_token', 'refresh_token' => $refreshToken ] );
		} catch ( SsoException $e ) {
			return [ 'result' => 'unavailable', 'body' => [] ];
		}
		if ( $sent['status'] === 200 ) {
			return [ 'result' => 'ok', 'body' => $sent['body'] ];
		}
		if ( in_array( $sent['status'], [ 400, 401 ], true ) && ( $sent['body']['error'] ?? '' ) === 'invalid_grant' ) {
			return [ 'result' => 'invalid', 'body' => $sent['body'] ];
		}

		return [ 'result' => 'unavailable', 'body' => $sent['body'] ];
	}

	/**
	 * The userinfo claims for an access token, or null when the provider
	 * has no userinfo endpoint or does not answer.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function userinfo( string $accessToken ): ?array {
		try {
			$endpoint = (string) ( self::discovery()['userinfo_endpoint'] ?? '' );
		} catch ( SsoException $e ) {
			return null;
		}
		if ( $endpoint === '' || $accessToken === '' ) {
			return null;
		}
		$response = wp_safe_remote_get( $endpoint, [ 'timeout' => self::TIMEOUT, 'redirection' => 0, 'headers' => [ 'Authorization' => 'Bearer ' . $accessToken, 'Accept' => 'application/json' ] ] );
		if ( is_wp_error( $response ) || (int) wp_remote_retrieve_response_code( $response ) !== 200 ) {
			return null;
		}
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		return is_array( $body ) ? $body : null;
	}

	/**
	 * POST to the token endpoint, authenticating the client with HTTP Basic
	 * (client_secret_basic, the default) or in the body when the provider
	 * lists only client_secret_post.
	 *
	 * @param array<string, string> $params
	 * @return array{status:int, body:array<string, mixed>}
	 * @throws SsoException When the provider cannot be reached.
	 */
	private static function tokenRequest( array $params ): array {
		$doc      = self::discovery();
		$settings = Settings::get();
		$clientId = (string) $settings['client_id'];
		$secret   = Settings::clientSecret();
		$methods  = isset( $doc['token_endpoint_auth_methods_supported'] ) && is_array( $doc['token_endpoint_auth_methods_supported'] ) ? $doc['token_endpoint_auth_methods_supported'] : [ 'client_secret_basic' ];
		$headers  = [ 'Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded' ];
		if ( in_array( 'client_secret_basic', $methods, true ) || ! in_array( 'client_secret_post', $methods, true ) ) {
			// RFC 6749 2.3.1: form-encode both before joining them.
			$headers['Authorization'] = 'Basic ' . base64_encode( rawurlencode( $clientId ) . ':' . rawurlencode( $secret ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic.
		} else {
			$params['client_id']     = $clientId;
			$params['client_secret'] = $secret;
		}

		$response = wp_safe_remote_post( (string) $doc['token_endpoint'], [
			'timeout'     => self::TIMEOUT,
			'redirection' => 0,
			'headers'     => $headers,
			'body'        => $params,
		] );
		if ( is_wp_error( $response ) ) {
			throw new SsoException( 'provider_unreachable' );
		}
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		return [ 'status' => (int) wp_remote_retrieve_response_code( $response ), 'body' => is_array( $body ) ? $body : [] ];
	}

	/**
	 * @return array<string, mixed>
	 * @throws SsoException
	 */
	private static function getJson( string $url ): array {
		$response = wp_safe_remote_get( $url, [ 'timeout' => self::TIMEOUT, 'redirection' => 2, 'headers' => [ 'Accept' => 'application/json' ] ] );
		if ( is_wp_error( $response ) ) {
			throw new SsoException( 'provider_unreachable' );
		}
		if ( (int) wp_remote_retrieve_response_code( $response ) !== 200 ) {
			throw new SsoException( 'provider_status' );
		}
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) ) {
			throw new SsoException( 'provider_json' );
		}

		return $body;
	}

	private static function isEndpoint( string $url ): bool {
		$parts = wp_parse_url( $url );

		return is_array( $parts ) && ! empty( $parts['host'] ) && ! isset( $parts['fragment'] ) && ! isset( $parts['user'] )
			&& ( strtolower( (string) ( $parts['scheme'] ?? '' ) ) === 'https' || ( strtolower( (string) ( $parts['scheme'] ?? '' ) ) === 'http' && (bool) \AgentBrain\Core\Hooks::filter( 'sso_allow_http', false ) ) );
	}

	/** Forget the cached discovery document and keys (after the settings change). */
	public static function forget( string $issuer ): void {
		delete_transient( 'ab_sso_disc_' . md5( $issuer ) );
	}
}
