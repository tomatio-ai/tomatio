<?php

declare(strict_types=1);

namespace AgentBrain\Modules\OAuth;

use AgentBrain\Core\Outbound;

/**
 * Client ID Metadata Document fetcher (ID-5). A CIMD client_id is itself an
 * https URL; the document at that URL declares the client's name, URI and
 * redirect_uris. Hardening here is MANDATORY (contract: OAuth/CIMD):
 *
 *  - https only, no redirects, 3s timeout, 5KB cap.
 *  - #1312 (finding F4): the fetch goes through Core\Outbound, the one
 *    implementation of rules 1 to 5 and 20 in docs/outward-calls.md. DNS
 *    is resolved here (A and AAAA, or the tomatio/oauth_cimd_resolve_host
 *    filter) and EVERY address must be public before the request is
 *    issued; the connection is pinned to those addresses; the brain's own
 *    host and local names are refused; each call writes an audit entry
 *    without its body.
 *  - required fields: client_id (must equal the fetch URL) and
 *    redirect_uris (non-empty array of strings).
 *  - cached (transient) with a TTL so repeated authorize requests for the
 *    same client don't refetch.
 */
final class Cimd {

	public const MAX_BYTES = 5 * 1024; // 5 KB
	public const TIMEOUT_SECONDS = 3;
	public const CACHE_TTL_SECONDS = 3600;

	/** Core\Outbound's audit purpose for this fetch. */
	public const PURPOSE = 'oauth.cimd';

	/**
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function fetch(string $url) {
		$cacheKey = 'ab_oauth_cimd_' . md5($url);
		$cached   = get_transient($cacheKey);
		if (is_array($cached)) {
			return $cached;
		}

		$response = self::fetchThroughOutbound($url);
		if (is_wp_error($response)) {
			return $response;
		}

		if ($response['refused'] === Outbound::ERR_REDIRECT) {
			return new \WP_Error('ab_oauth_cimd_redirect', 'Client metadata document responses may not redirect.');
		}

		$code = $response['status'];
		if ($code === 0) {
			return new \WP_Error('ab_oauth_cimd_fetch_failed', 'Could not fetch client metadata document.');
		}
		if ($code !== 200) {
			return new \WP_Error('ab_oauth_cimd_http_error', 'Client metadata document fetch returned HTTP ' . $code . '.');
		}

		if ($response['truncated'] || strlen($response['body']) > self::MAX_BYTES) {
			return new \WP_Error('ab_oauth_cimd_too_large', 'Client metadata document exceeds the 5KB size cap.');
		}

		$decoded = json_decode($response['body'], true);
		if (! is_array($decoded)) {
			return new \WP_Error('ab_oauth_cimd_invalid_json', 'Client metadata document is not valid JSON.');
		}

		$validatedDoc = self::validateDocument($decoded, $url);
		if (is_wp_error($validatedDoc)) {
			return $validatedDoc;
		}

		set_transient($cacheKey, $validatedDoc, self::CACHE_TTL_SECONDS);

		return $validatedDoc;
	}

	/**
	 * Set only while/after a real `http_api_curl` callback has actually run
	 * for the most recent fetch (the curl transport was in fact used, so
	 * Core\Outbound's CURLOPT_RESOLVE pin was applied to the handle). It is
	 * reset before every fetch and is diagnostic (lastFetchWasPinned()),
	 * not a second gate: `pre_http_request` filters legitimately skip the
	 * transport. The preflight below is what refuses an unpinned fetch.
	 */
	private static bool $pinWasApplied = false;

	/**
	 * Check the address (Core\Outbound::inspect with this class's resolver),
	 * refuse when pinning is not available (with this class's own audit
	 * event), then GET through Core\Outbound.
	 *
	 * @return array{ok: bool, status: int, body: string, headers: array<string, string>, refused: ?string, error: string, truncated: bool}|\WP_Error
	 */
	private static function fetchThroughOutbound(string $url) {
		$parts = wp_parse_url($url);
		if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
			return new \WP_Error('ab_oauth_cimd_bad_url', 'client_id must be a well-formed URL.');
		}
		if (strtolower((string) $parts['scheme']) !== 'https') {
			return new \WP_Error('ab_oauth_cimd_https_required', 'client_id must use https.');
		}

		$resolver = static fn (string $host): array => self::resolveHost($host);
		$check    = Outbound::inspect($url, $resolver);
		if ($check['error'] !== null) {
			Outbound::recordRefusal(self::PURPOSE, $url, $check['error']);

			return self::refusal($check['error']);
		}

		if (! self::pinningWillBeApplied()) {
			Audit::emit(0, 'oauth.cimd_pin_unavailable', 'denied', [
				'url'    => $url,
				'reason' => 'pinning_preflight_failed',
			]);

			return self::refusal(Outbound::ERR_PINNING);
		}

		self::$pinWasApplied = false;
		$seen                = static function (): void {
			self::$pinWasApplied = true;
		};
		add_action('http_api_curl', $seen, 11, 0);
		try {
			$response = Outbound::get($url, self::PURPOSE, [
				'timeout'   => self::TIMEOUT_SECONDS,
				'max_bytes' => self::MAX_BYTES,
				'headers'   => ['Accept' => 'application/json'],
				'resolver'  => $resolver,
			]);
		} finally {
			remove_action('http_api_curl', $seen, 11);
		}

		if ($response['refused'] !== null && $response['refused'] !== Outbound::ERR_REDIRECT) {
			return self::refusal($response['refused']);
		}

		return $response;
	}

	/** A Core\Outbound refusal, as the error codes this class has always answered. */
	private static function refusal(string $code): \WP_Error {
		switch ($code) {
			case Outbound::ERR_INVALID:
				return new \WP_Error('ab_oauth_cimd_bad_url', 'client_id must be a well-formed URL.');
			case Outbound::ERR_SCHEME:
				return new \WP_Error('ab_oauth_cimd_https_required', 'client_id must use https.');
			case Outbound::ERR_PINNING:
				return new \WP_Error(
					'ab_oauth_cimd_pin_unavailable',
					'Client metadata document fetch refused: IP pinning against DNS rebinding is unavailable in this environment.'
				);
			case Outbound::ERR_LOCAL_NAME:
			case Outbound::ERR_OWN_HOST:
			case Outbound::ERR_PRIVATE:
			case Outbound::ERR_UNRESOLVABLE:
				return new \WP_Error('ab_oauth_cimd_ssrf_blocked', 'Client metadata document host does not resolve to a public address.');
			case Outbound::ERR_TRANSPORT:
				return new \WP_Error('ab_oauth_cimd_fetch_failed', 'Could not fetch client metadata document.');
			default:
				return new \WP_Error('ab_oauth_cimd_refused', 'Client metadata document fetch refused: ' . Outbound::message($code));
		}
	}

	/**
	 * Whether the `http_api_curl` hook actually fired (and therefore
	 * CURLOPT_RESOLVE was actually applied to a real curl handle) for the
	 * most recent fetch. False before any fetch has run in this request.
	 * Diagnostic only.
	 */
	public static function lastFetchWasPinned(): bool {
		return self::$pinWasApplied;
	}

	/**
	 * Preflight check: will pinning actually be applied to the request
	 * WordPress is about to issue? Core\Outbound's detection (curl,
	 * CURLOPT_RESOLVE, and the curl transport selected). Overridable via the
	 * `tomatio/oauth_cimd_pinning_available` filter (default null = real
	 * detection) so tests can simulate unavailability without faking the
	 * PHP curl extension itself.
	 */
	private static function pinningWillBeApplied(): bool {
		if (function_exists('apply_filters')) {
			$override = \AgentBrain\Core\Hooks::filter('oauth_cimd_pinning_available', null);
			if (is_bool($override)) {
				return $override;
			}
		}

		if (! defined('CURLOPT_RESOLVE') || ! extension_loaded('curl') || ! function_exists('curl_setopt')) {
			return false;
		}

		return self::curlTransportSelected();
	}

	/**
	 * Whether WordPress's HTTP API (the Requests library) will select its
	 * curl transport for the current request. Delegates to WP_Http_Curl's
	 * own capability probe when available; if that class doesn't exist at
	 * all (WP not loaded, or a WordPress build that dropped it) there is no
	 * curl transport to pin against, so this fails closed to false.
	 */
	private static function curlTransportSelected(): bool {
		if (! class_exists('\WP_Http_Curl') || ! method_exists('\WP_Http_Curl', 'test')) {
			return false;
		}

		return (bool) \WP_Http_Curl::test([]);
	}

	/**
	 * Machine-readable pinning-availability status, for the Ops self-check
	 * (or any other diagnostic surface) to report without duplicating the
	 * detection logic. Deliberately has no side effects and performs no
	 * network I/O.
	 *
	 * @return array{available:bool, curl_extension:bool, curlopt_resolve:bool, curl_transport_selected:bool}
	 */
	public static function pinningStatus(): array {
		$curlExtension  = extension_loaded('curl') && function_exists('curl_setopt');
		$curloptResolve = defined('CURLOPT_RESOLVE');
		$transport      = self::curlTransportSelected();

		return [
			'available'                => self::pinningWillBeApplied(),
			'curl_extension'           => $curlExtension,
			'curlopt_resolve'          => $curloptResolve,
			'curl_transport_selected'  => $transport,
		];
	}

	/**
	 * Builds the `CURLOPT_RESOLVE` entry ("host:port:ip1,ip2") that pins the
	 * TCP connection for $url to the already-validated IP address(es),
	 * without touching the TLS SNI/hostname-verification target (which
	 * still uses $url's own host). Pure/no I/O so it is directly unit
	 * testable. Core\Outbound builds the same entry for the real call.
	 *
	 * @param array<int, string> $validatedIps
	 */
	public static function buildCurlResolveEntry(string $url, array $validatedIps): string {
		$host = (string) parse_url($url, PHP_URL_HOST);
		$port = parse_url($url, PHP_URL_PORT);
		$port = is_int($port) ? $port : 443;

		return Outbound::resolveEntry($host, $port, $validatedIps);
	}

	/**
	 * The tomatio/oauth_cimd_resolve_host filter when something answers it,
	 * else Core\Outbound's resolver (A and AAAA).
	 *
	 * @return array<int, string>
	 */
	private static function resolveHost(string $host): array {
		if (function_exists('apply_filters') && \AgentBrain\Core\Hooks::has('oauth_cimd_resolve_host')) {
			$resolved = \AgentBrain\Core\Hooks::filter('oauth_cimd_resolve_host', null, $host);
			if (is_array($resolved)) {
				return array_values(array_filter($resolved, 'is_string'));
			}
		}

		return Outbound::resolve($host);
	}

	/**
	 * @param array<string, mixed> $doc
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function validateDocument(array $doc, string $fetchUrl) {
		$clientId = $doc['client_id'] ?? null;
		if (! is_string($clientId) || $clientId === '' || $clientId !== $fetchUrl) {
			return new \WP_Error('ab_oauth_cimd_client_id_mismatch', 'client_id field must exactly equal the fetch URL.');
		}

		$redirectUris = $doc['redirect_uris'] ?? null;
		if (! is_array($redirectUris) || $redirectUris === []) {
			return new \WP_Error('ab_oauth_cimd_missing_redirect_uris', 'redirect_uris is required and must be non-empty.');
		}

		foreach ($redirectUris as $uri) {
			if (! is_string($uri) || $uri === '') {
				return new \WP_Error('ab_oauth_cimd_invalid_redirect_uris', 'redirect_uris entries must be non-empty strings.');
			}
		}

		return [
			'client_id'      => $clientId,
			'redirect_uris'  => array_values($redirectUris),
			'client_name'    => isset($doc['client_name']) && is_string($doc['client_name']) ? $doc['client_name'] : $clientId,
			'client_uri'     => isset($doc['client_uri']) && is_string($doc['client_uri']) ? $doc['client_uri'] : '',
		];
	}
}
