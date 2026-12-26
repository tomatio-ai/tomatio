<?php

declare(strict_types=1);

namespace AgentBrain\Modules\OAuth;

use AgentBrain\Core\RestNamespaces;

/**
 * REST surface for OAuth (ID-5): metadata mirrors of the .well-known
 * documents (for clients that prefer a namespaced fetch), the token
 * endpoint (code+PKCE exchange and refresh rotation), and revocation.
 * These are all public-client endpoints - token_endpoint_auth_methods is
 * "none" - so permission_callback is __return_true and every check happens
 * inside the handler against the request body itself.
 */
final class Rest {

	public const NAMESPACE = 'agent-brain/v1';

	public static function registerRoutes(): void {
		RestNamespaces::register( '/oauth/authorization-server-metadata', [
			'methods'             => 'GET',
			'callback'            => static fn () => new \WP_REST_Response(Metadata::authorizationServer(), 200),
			'permission_callback' => '__return_true',
		]);

		RestNamespaces::register( '/oauth/protected-resource-metadata', [
			'methods'             => 'GET',
			'callback'            => static fn () => new \WP_REST_Response(Metadata::protectedResource(), 200),
			'permission_callback' => '__return_true',
		]);

		// #942: the advertised authorize address; forwards to admin-post.
		RestNamespaces::register(AuthorizeController::ROUTE, [
			'methods'             => 'GET',
			'callback'            => [AuthorizeController::class, 'handleRestAuthorize'],
			'permission_callback' => '__return_true',
		]);

		RestNamespaces::register( '/oauth/token', [
			'methods'             => 'POST',
			'callback'            => [self::class, 'handleToken'],
			'permission_callback' => '__return_true',
		]);

		RestNamespaces::register( '/oauth/revoke', [
			'methods'             => 'POST',
			'callback'            => [self::class, 'handleRevoke'],
			'permission_callback' => '__return_true',
		]);

		RestNamespaces::register(Dcr::ROUTE_BASE, [
			'methods'             => 'POST',
			'callback'            => [self::class, 'handleRegister'],
			'permission_callback' => '__return_true',
		]);

		// RFC 7592 client configuration: read (GET) and delete/revoke
		// (DELETE), both gated by the registration access token.
		RestNamespaces::register(Dcr::ROUTE_BASE . '/(?P<client_id>[a-z0-9_]{4,80})', [
			[
				'methods'             => 'GET',
				'callback'            => [self::class, 'handleRegisterRead'],
				'permission_callback' => '__return_true',
			],
			[
				'methods'             => 'DELETE',
				'callback'            => [self::class, 'handleRegisterDelete'],
				'permission_callback' => '__return_true',
			],
		]);
	}

	public const TOKEN_FAILURE_MAX    = 20;
	public const TOKEN_FAILURE_WINDOW = 300;

	/**
	 * The token endpoint (#1246). Every response, success or error, is
	 * marked uncacheable (RFC 6749 s5.1).
	 *
	 * Credential-guessing failures are throttled (#1387) and, past the
	 * limit, answered 429 with Retry-After before the grant is attempted.
	 * A client the brain knows (it has issued a code or token to it, or it
	 * is a live registration) has its own bucket per (address, client_id),
	 * so one client's failures never block another client at the same
	 * address. A request with no client_id, or one the brain does not know,
	 * falls into one bucket per address, so unauthenticated junk is still
	 * limited and rotating client_ids buys nothing. Only invalid_grant and
	 * invalid_client count for a known client; a malformed request
	 * (invalid_request, unsupported_grant_type) guesses no credential. The
	 * address is REMOTE_ADDR unless the tomatio/oauth_dcr_client_ip filter
	 * overrides it; behind a reverse proxy set that filter to the real
	 * client address, or all clients share the proxy's address.
	 *
	 * Trade-offs: the known-client lookup scans unindexed TEXT columns, so
	 * while an address is over its limit only 3 such lookups per window are
	 * allowed; a real client that is not remembered (not issued a code or
	 * token, or confirmed, within a day) is refused with the rest once they
	 * are spent. A known client's own bucket is not shared, so a client
	 * can still be locked out from its own address by its own failures. A
	 * variant of a client id (case, accent, trailing space) is not that
	 * client and shares the junk bucket.
	 */
	public static function handleToken(\WP_REST_Request $request): \WP_REST_Response {
		$ip       = self::requestIp($request);
		$clientId = self::clientIdParam($request);

		// Cheapest gate first: one transient read for the address bucket.
		$junkKey  = self::tokenFailureKey($ip);
		$junkWait = self::tokenFailureWait($ip, $junkKey);

		// The known-client lookup can hit the database, so it is skipped when
		// the address bucket is already over its limit: only a client already
		// confirmed (cached) gets past that bucket then.
		$known = $ip !== '' && $clientId !== '' && self::isKnownClient($ip, $clientId, $junkWait > 0);
		$key   = $known ? self::tokenFailureKey($ip, $clientId) : $junkKey;
		$wait  = $known ? self::tokenFailureWait($ip, $key) : $junkWait;

		if ($wait > 0) {
			Audit::emit(0, 'oauth.token', 'denied', ['reason' => 'rate_limited']);

			$response = self::errorResponse('temporarily_unavailable', 'Too many failed token requests from this address. Try again later.', 429, 'ab_oauth_token_rate_limited');
			$response->header('Retry-After', (string) $wait);

			return self::noStore($response);
		}

		$response = self::dispatchToken($request);

		if (self::countsAsTokenFailure($response, $known)) {
			self::recordTokenFailure($ip, $key);
		}

		return self::noStore($response);
	}

	/**
	 * Whether a response is a failure the limiter counts. For a known client
	 * only credential failures; for an unknown or missing client any 4xx,
	 * which is the bounded junk bucket.
	 */
	private static function countsAsTokenFailure(\WP_REST_Response $response, bool $known): bool {
		$status = $response->get_status();
		if ($status < 400 || $status >= 500) {
			return false;
		}

		if (! $known) {
			return true;
		}

		$data  = $response->get_data();
		$error = is_array($data) ? ($data['error'] ?? '') : '';

		return $error === 'invalid_grant' || $error === 'invalid_client';
	}

	/** The client_id parameter as a string; anything but a string counts as absent. */
	private static function clientIdParam(\WP_REST_Request $request): string {
		$value = $request->get_param('client_id');

		return is_string($value) ? $value : '';
	}

	/**
	 * A client the brain has seen: a live DCR registration, or a client with
	 * a stored code or token, matched exactly (byte for byte, so case, accent
	 * and trailing-space variants are not the client). Confirmed clients are
	 * remembered in a transient keyed on the exact id, so only real client
	 * ids ever get an entry.
	 *
	 * When the address bucket is already over its limit ($addressFull), the
	 * database is consulted only while the address has confirmation budget
	 * left (CONFIRM_BUDGET per window); after that only remembered clients
	 * pass and everything else is refused without a query.
	 */
	private static function isKnownClient(string $ip, string $clientId, bool $addressFull): bool {
		if (TokenStore::isClientRemembered($clientId)) {
			// A remembered registration can have expired or been revoked since
			// (#1467): re-read it by its key. This is one lookup and spends no
			// confirmation budget; other ids keep the cheap memo answer.
			if (! Dcr::isManaged($clientId)) {
				return true;
			}

			$still = Dcr::resolve($clientId);
			if (is_array($still) && hash_equals((string) $still['client_id'], $clientId)) {
				return true;
			}

			TokenStore::forgetClient($clientId);
		}

		if ($addressFull && ! self::takeConfirmation($ip)) {
			return false;
		}

		$managed = Dcr::resolve($clientId);
		if ($managed !== null) {
			// Dcr::resolve matches with the column collation; require the exact id.
			$known = ! is_wp_error($managed) && hash_equals((string) $managed['client_id'], $clientId);
		} else {
			$known = TokenStore::hasRecordsForClient($clientId);
		}

		if ($known) {
			TokenStore::rememberClient($clientId);
		}

		return $known;
	}

	public const CONFIRM_BUDGET = 3;

	/**
	 * Spends one database confirmation for this address in the current
	 * failure window; false when the budget is used up.
	 */
	private static function takeConfirmation(string $ip): bool {
		$limit = self::tokenFailureLimit();
		$key   = 'ab_oauth_token_confirm_' . hash('sha256', $ip);
		$state = get_transient($key);
		$now   = time();

		if (! is_array($state) || (int) ($state['start'] ?? 0) + $limit['window'] <= $now) {
			$state = ['hits' => 0, 'start' => $now];
		}

		if ((int) $state['hits'] >= self::CONFIRM_BUDGET) {
			return false;
		}

		$state['hits'] = (int) $state['hits'] + 1;
		set_transient($key, $state, max(1, (int) $state['start'] + $limit['window'] - $now));

		return true;
	}

	private static function noStore(\WP_REST_Response $response): \WP_REST_Response {
		$response->header('Cache-Control', 'no-store');
		$response->header('Pragma', 'no-cache');

		return $response;
	}

	/**
	 * Failure limit as ['max' => int, 'window' => int], overridable with the
	 * tomatio/oauth_token_failure_limit filter.
	 *
	 * @return array{max:int, window:int}
	 */
	private static function tokenFailureLimit(): array {
		$limit = \AgentBrain\Core\Hooks::filter('oauth_token_failure_limit', ['max' => self::TOKEN_FAILURE_MAX, 'window' => self::TOKEN_FAILURE_WINDOW]);
		$limit = is_array($limit) ? $limit : [];

		return [
			'max'    => max(1, (int) ($limit['max'] ?? self::TOKEN_FAILURE_MAX)),
			'window' => max(1, (int) ($limit['window'] ?? self::TOKEN_FAILURE_WINDOW)),
		];
	}

	/** One bucket per address, or per (address, client_id) when a known client is given. */
	private static function tokenFailureKey(string $ip, ?string $clientId = null): string {
		return 'ab_oauth_token_fail_' . hash('sha256', $clientId === null ? $ip : $ip . "\n" . $clientId);
	}

	/** Seconds the address must wait, 0 when it may proceed (or is unknown). */
	private static function tokenFailureWait(string $ip, string $key): int {
		if ($ip === '') {
			return 0;
		}

		$state = get_transient($key);
		if (! is_array($state)) {
			return 0;
		}

		$limit = self::tokenFailureLimit();
		if ((int) ($state['hits'] ?? 0) < $limit['max']) {
			return 0;
		}

		$remaining = (int) ($state['start'] ?? 0) + $limit['window'] - time();

		// A window that already ended no longer blocks, even if the stale
		// counter outlived it in the cache.
		return $remaining > 0 ? $remaining : 0;
	}

	private static function recordTokenFailure(string $ip, string $key): void {
		if ($ip === '') {
			return;
		}

		$limit = self::tokenFailureLimit();
		$state = get_transient($key);
		$now   = time();

		if (! is_array($state) || (int) ($state['start'] ?? 0) + $limit['window'] <= $now) {
			$state = ['hits' => 0, 'start' => $now];
		}

		$state['hits'] = (int) $state['hits'] + 1;

		set_transient($key, $state, max(1, (int) $state['start'] + $limit['window'] - $now));
	}

	private static function dispatchToken(\WP_REST_Request $request): \WP_REST_Response {
		$grantType = (string) $request->get_param('grant_type');
		$clientId  = self::clientIdParam($request);

		if ($grantType === 'authorization_code') {
			return self::handleAuthorizationCodeGrant($request, $clientId);
		}

		if ($grantType === 'refresh_token') {
			return self::handleRefreshGrant($request, $clientId);
		}

		return self::errorResponse('unsupported_grant_type', 'grant_type must be authorization_code or refresh_token.', 400);
	}

	private static function handleAuthorizationCodeGrant(\WP_REST_Request $request, string $clientId): \WP_REST_Response {
		$code         = (string) $request->get_param('code');
		$redirectUri  = (string) $request->get_param('redirect_uri');
		$codeVerifier = (string) $request->get_param('code_verifier');

		if ($code === '' || $redirectUri === '' || $clientId === '' || $codeVerifier === '') {
			return self::errorResponse('invalid_request', 'code, redirect_uri, client_id and code_verifier are all required.', 400);
		}

		$consumed = TokenStore::consumeCode($code, $clientId, $redirectUri, $codeVerifier);
		if (is_wp_error($consumed)) {
			$errorData = $consumed->get_error_data();
			$reason    = is_array($errorData) && ! empty($errorData['pkce']) ? 'pkce_mismatch' : $consumed->get_error_code();
			Audit::emit(0, 'oauth.token', 'denied', ['client_id' => $clientId, 'reason' => $reason]);

			return self::wpErrorResponse($consumed);
		}

		$tokens = TokenStore::issueTokenPair($consumed['user_id'], $clientId, $consumed['scope'], $consumed['family_id'], $consumed['authorized_by'], $consumed['resource']);
		if (is_wp_error($tokens)) {
			Audit::emit($consumed['user_id'], 'oauth.token', 'error', ['client_id' => $clientId, 'reason' => $tokens->get_error_code()]);

			return self::wpErrorResponse($tokens);
		}

		Dcr::noteGrant($clientId);

		Audit::emit($consumed['user_id'], 'oauth.token', 'ok', ['client_id' => $clientId, 'grant_type' => 'authorization_code']);

		// #1492: the response says what was granted in PCP's words (SPEC §7.1).
		$tokens['scope'] = PcpScopes::publicScope((string) $tokens['scope']);

		return new \WP_REST_Response($tokens, 200);
	}

	private static function handleRefreshGrant(\WP_REST_Request $request, string $clientId): \WP_REST_Response {
		$refreshToken = (string) $request->get_param('refresh_token');

		if ($refreshToken === '' || $clientId === '') {
			return self::errorResponse('invalid_request', 'refresh_token and client_id are required.', 400);
		}

		$tokens = TokenStore::rotateRefreshToken($refreshToken, $clientId);
		if (is_wp_error($tokens)) {
			Audit::emit(0, 'oauth.token', 'denied', ['client_id' => $clientId, 'reason' => $tokens->get_error_code()]);

			return self::wpErrorResponse($tokens);
		}

		Dcr::noteGrant($clientId);

		Audit::emit(0, 'oauth.token', 'ok', ['client_id' => $clientId, 'grant_type' => 'refresh_token']);

		// #1492: the response says what was granted in PCP's words (SPEC §7.1).
		$tokens['scope'] = PcpScopes::publicScope((string) $tokens['scope']);

		return new \WP_REST_Response($tokens, 200);
	}

	public static function handleRevoke(\WP_REST_Request $request): \WP_REST_Response {
		$token    = (string) $request->get_param('token');
		$clientId = (string) $request->get_param('client_id');

		if ($token !== '') {
			// RFC 7009 2.1: only the client the token was issued to may revoke
			// it. The audit row names the token's real client; a different
			// caller-supplied client_id is recorded as metadata (bounded) only.
			$issuedTo = TokenStore::clientIdForToken($token);
			$owner    = $issuedTo !== null && $clientId !== '' && hash_equals($issuedTo, $clientId);
			$revoked  = $owner && TokenStore::revokeToken($token);
			$meta     = ['client_id' => $issuedTo !== null && $issuedTo !== '' ? $issuedTo : Audit::boundId($clientId)];
			if (! $owner && $clientId !== '') {
				$meta['supplied_client_id'] = Audit::boundId($clientId);
			}
			Audit::emit(0, 'oauth.revoke', $revoked ? 'ok' : 'denied', $meta);
		}

		// RFC 7009: always respond 200, even for an unknown/already-revoked token.
		return new \WP_REST_Response([], 200);
	}

	/**
	 * RFC 7591: register a new public client. Anonymous by design; the
	 * limits live in Dcr (metadata validation, per-IP rate limit, total
	 * cap), and every outcome is audited there.
	 */
	public static function handleRegister(\WP_REST_Request $request): \WP_REST_Response {
		$metadata = json_decode((string) $request->get_body(), true);
		if (! is_array($metadata)) {
			Audit::emit(0, 'oauth.client_register', 'denied', ['reason' => 'invalid_json']);

			return self::errorResponse('invalid_request', 'The request body must be a JSON object.', 400);
		}

		$result = Dcr::register($metadata, self::requestIp($request));
		if (is_wp_error($result)) {
			$data   = $result->get_error_data();
			$status = is_array($data) && isset($data['status']) ? (int) $data['status'] : 400;

			return self::errorResponse($result->get_error_code(), $result->get_error_message(), $status);
		}

		return new \WP_REST_Response($result, 201);
	}

	/** RFC 7592 read: the client fetches its own configuration back. */
	public static function handleRegisterRead(\WP_REST_Request $request): \WP_REST_Response {
		$result = Dcr::configuration((string) $request->get_param('client_id'), self::bearerToken($request));
		if (is_wp_error($result)) {
			$data   = $result->get_error_data();
			$status = is_array($data) && isset($data['status']) ? (int) $data['status'] : 400;

			return self::errorResponse($result->get_error_code(), $result->get_error_message(), $status);
		}

		return new \WP_REST_Response($result, 200);
	}

	/** RFC 7592 delete: the client revokes its own registration. */
	public static function handleRegisterDelete(\WP_REST_Request $request): \WP_REST_Response {
		$revoked = Dcr::revoke((string) $request->get_param('client_id'), self::bearerToken($request));

		return new \WP_REST_Response([], $revoked ? 204 : 403);
	}

	/**
	 * The caller's address for the registration and token-failure rate
	 * limits. REMOTE_ADDR under a reverse proxy is a deployment concern: the
	 * proxy's address is then every caller's address, so a deployment behind
	 * one must set the real client address with the
	 * tomatio/oauth_dcr_client_ip filter (it applies to both limits; the
	 * tests use it too). An empty result disables rate limiting.
	 */
	private static function requestIp(\WP_REST_Request $request): string {
		unset($request); // The rate limit attributes by transport address, not by request body.

		return (string) \AgentBrain\Core\Hooks::filter(
			'oauth_dcr_client_ip',
			isset($_SERVER['REMOTE_ADDR']) ? (string) wp_unslash($_SERVER['REMOTE_ADDR']) : ''
		);
	}

	private static function bearerToken(\WP_REST_Request $request): string {
		$header = (string) $request->get_header('authorization');
		if (preg_match('/^Bearer\s+(.+)$/i', $header, $matches)) {
			return trim($matches[1]);
		}

		return '';
	}

	private static function errorResponse(string $error, string $description, int $status, string $detail = ''): \WP_REST_Response {
		$body = ['error' => $error, 'error_description' => $description];
		if ($detail !== '') {
			$body['ab_code'] = $detail;
		}

		return new \WP_REST_Response($body, $status);
	}

	private static function wpErrorResponse(\WP_Error $error): \WP_REST_Response {
		$data   = $error->get_error_data();
		$status = is_array($data) && isset($data['status']) ? (int) $data['status'] : 400;

		// RFC 6749 s5.2: standard error value in `error`, the detailed
		// internal code (ab_oauth_*) in `ab_code`.
		$code = $error->get_error_code();
		$rfc  = $status >= 500 ? 'server_error' : ($status === 401 ? 'invalid_client' : 'invalid_grant');

		return self::errorResponse($rfc, $error->get_error_message(), $status, (string) $code);
	}
}
