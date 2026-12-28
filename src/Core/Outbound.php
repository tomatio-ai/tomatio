<?php

declare(strict_types=1);

namespace AgentBrain\Core;

use AgentBrain\Modules\OAuth\IpGuard;

/**
 * The one client for calls to an address that someone else supplied: an
 * agent, another brain, or a file (docs/outward-calls.md, rule 16). It
 * applies the rules a feature must not rebuild for itself:
 *
 *  1. https only, no user name or password, no fragment, port 443 unless
 *     the site allows another (filter tomatio/outbound_ports).
 *  2. Every address the name resolves to, A and AAAA, must be public:
 *     OAuth\IpGuard's list plus multicast and IPv4 wrapped in IPv6 (NAT64,
 *     6to4, Teredo). Local names (localhost, .local, .internal, a name
 *     without a dot) and the brain's own host are refused.
 *  3. The connection is pinned to the addresses that were checked
 *     (CURLOPT_RESOLVE), so a name cannot answer "public" to the check and
 *     "private" to the call (DNS rebinding). Where pinning is not possible
 *     the call is refused; there is no unpinned fallback.
 *  4. No redirects: a 3xx answer is a failure.
 *  5. All of it runs at every call, not when an address is saved.
 *  6. A private address is reachable only when whoever runs the server
 *     lists the host in wp-config.php (TOMATIO_OUTBOUND_ALLOW_HOSTS, a
 *     comma-separated list) or through the filter
 *     tomatio/outbound_allow_hosts. Never by a field next to the address.
 *  7. TLS is always verified.
 * 17. A short timeout (5 seconds unless the caller asks for up to 10) and
 *     a cap on the answer (64 KB unless the caller states another).
 * 19. At most PER_MINUTE calls a minute to one host.
 * 20. One audit entry per call: purpose, host, status, duration, and why
 *     it was refused. Never a body, a header, a path or a query string (a
 *     webhook's path can be its secret).
 * 21. TOMATIO_NO_OUTWARD_CALLS in wp-config.php stops every call.
 *
 * inspect() is pure apart from the resolver, which tests inject.
 */
final class Outbound {

	public const ERR_OFF          = 'turned_off';
	public const ERR_INVALID      = 'invalid_url';
	public const ERR_SCHEME       = 'https_required';
	public const ERR_USERINFO     = 'userinfo';
	public const ERR_FRAGMENT     = 'fragment';
	public const ERR_PORT         = 'port';
	public const ERR_LOCAL_NAME   = 'local_name';
	public const ERR_OWN_HOST     = 'own_host';
	public const ERR_UNRESOLVABLE = 'unresolvable';
	public const ERR_PRIVATE      = 'private_network';
	public const ERR_PINNING      = 'pin_unavailable';
	public const ERR_RATE         = 'rate_limited';
	public const ERR_REDIRECT     = 'redirect';
	public const ERR_TRANSPORT    = 'transport';

	public const TIMEOUT     = 5;
	public const MAX_TIMEOUT = 10;
	public const MAX_BODY    = 65536;
	public const PER_MINUTE  = 30;

	/**
	 * GET $url. $purpose names the feature in the audit log, such as
	 * "pcp.signing_key".
	 *
	 * @param array{headers?: array<string, string>, timeout?: int, max_bytes?: int, resolver?: callable(string): array<int, string>} $options
	 * @return array{ok: bool, status: int, body: string, headers: array<string, string>, refused: ?string, error: string, truncated: bool}
	 */
	public static function get(string $url, string $purpose, array $options = []): array {
		return self::send('GET', $url, $purpose, null, $options);
	}

	/**
	 * POST $body to $url.
	 *
	 * @param array{headers?: array<string, string>, timeout?: int, max_bytes?: int, resolver?: callable(string): array<int, string>} $options
	 * @return array{ok: bool, status: int, body: string, headers: array<string, string>, refused: ?string, error: string, truncated: bool}
	 */
	public static function post(string $url, string $purpose, string $body, array $options = []): array {
		return self::send('POST', $url, $purpose, $body, $options);
	}

	/**
	 * Whether $url may be called, and the addresses to pin the call to.
	 *
	 * @param callable(string): array<int, string>|null $resolver host => IP list
	 * @return array{error: ?string, host: string, port: int, path: string, ips: array<int, string>, allowlisted: bool}
	 */
	public static function inspect(string $url, ?callable $resolver = null): array {
		$out  = ['error' => null, 'host' => '', 'port' => 443, 'path' => '', 'ips' => [], 'allowlisted' => false];
		$fail = static function (string $code) use (&$out): array {
			$out['error'] = $code;

			return $out;
		};

		if (Config::flag('NO_OUTWARD_CALLS')) {
			return $fail(self::ERR_OFF);
		}

		$parts = parse_url(trim($url));
		if (! is_array($parts) || ! isset($parts['scheme'], $parts['host']) || $parts['host'] === '') {
			return $fail(self::ERR_INVALID);
		}

		$host        = self::normalHost((string) $parts['host']);
		$out['host'] = $host;
		$out['path'] = isset($parts['path']) ? (string) $parts['path'] : '/';
		if ($host === '') {
			return $fail(self::ERR_INVALID);
		}
		if (isset($parts['user']) || isset($parts['pass'])) {
			return $fail(self::ERR_USERINFO);
		}
		if (isset($parts['fragment'])) {
			return $fail(self::ERR_FRAGMENT);
		}

		$scheme             = strtolower((string) $parts['scheme']);
		$allowlisted        = in_array($host, self::allowedHosts(), true);
		$out['allowlisted'] = $allowlisted;
		$out['port']        = isset($parts['port']) ? (int) $parts['port'] : ( $scheme === 'http' ? 80 : 443 );

		if ($allowlisted) {
			// The server's owner named this host: http and a private
			// address are theirs to allow. Nothing else is relaxed.
			return $scheme === 'https' || $scheme === 'http' ? $out : $fail(self::ERR_SCHEME);
		}

		if ($scheme !== 'https') {
			return $fail(self::ERR_SCHEME);
		}
		if (! in_array($out['port'], self::allowedPorts(), true)) {
			return $fail(self::ERR_PORT);
		}

		$isIp = filter_var($host, FILTER_VALIDATE_IP) !== false;
		if (! $isIp && self::isLocalName($host)) {
			return $fail(self::ERR_LOCAL_NAME);
		}
		if ($host === self::ownHost()) {
			return $fail(self::ERR_OWN_HOST);
		}

		$ips = $isIp ? [$host] : self::resolve($host, $resolver);
		if ($ips === []) {
			return $fail(self::ERR_UNRESOLVABLE);
		}
		foreach ($ips as $ip) {
			if (! self::isPublic($ip)) {
				return $fail(self::ERR_PRIVATE);
			}
		}

		$out['ips'] = $ips;

		return $out;
	}

	/**
	 * True only for an address on the public internet: IpGuard's answer,
	 * minus multicast, the special-purpose IPv4 blocks, and IPv6 forms that
	 * carry an IPv4 address inside (which could be a private one).
	 */
	public static function isPublic(string $ip): bool {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- not an address is the answer "no".
		$packed = @inet_pton($ip);
		if ($packed === false) {
			return false;
		}

		// IPv4 written as IPv6 (::ffff:a.b.c.d, in any spelling) is judged as
		// the IPv4 address it is.
		if (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\x00", 10) . "\xff\xff") {
			return self::isPublic((string) inet_ntop(substr($packed, 12)));
		}

		if (! IpGuard::isPublic($ip)) {
			return false;
		}

		$blocked = strlen($packed) === 4
			? ['192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4']
			: ['::/96', '64:ff9b::/96', '64:ff9b:1::/48', '2001::/32', '2001:db8::/32', '2002::/16', 'ff00::/8'];
		foreach ($blocked as $range) {
			if (self::inRange($packed, $range)) {
				return false;
			}
		}

		return true;
	}

	/** localhost, a name under a local-only suffix, or a name without a dot. */
	public static function isLocalName(string $host): bool {
		if ($host === 'localhost' || strpos($host, '.') === false) {
			return true;
		}
		foreach (['.localhost', '.local', '.internal', '.home.arpa', '.lan', '.intranet'] as $suffix) {
			if (str_ends_with($host, $suffix)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The CURLOPT_RESOLVE entry ("host:port:ip1,ip2") that pins the
	 * connection to the checked addresses. TLS still checks the certificate
	 * against the host name.
	 *
	 * @param array<int, string> $ips
	 */
	public static function resolveEntry(string $host, int $port, array $ips): string {
		return sprintf('%s:%d:%s', $host, $port, implode(',', $ips));
	}

	/**
	 * @param array{headers?: array<string, string>, timeout?: int, max_bytes?: int, resolver?: callable(string): array<int, string>} $options
	 * @return array{ok: bool, status: int, body: string, headers: array<string, string>, refused: ?string, error: string, truncated: bool}
	 */
	private static function send(string $method, string $url, string $purpose, ?string $body, array $options): array {
		$started = microtime(true);
		$result  = ['ok' => false, 'status' => 0, 'body' => '', 'headers' => [], 'refused' => null, 'error' => '', 'truncated' => false];
		$check   = self::inspect($url, $options['resolver'] ?? null);

		$refuse = static function (string $code) use (&$result, $check, $purpose, $started): array {
			$result['refused'] = $code;
			$result['error']   = self::message($code);
			self::audit($purpose, $check, 'denied', 0, $code, $started);

			return $result;
		};

		if ($check['error'] !== null) {
			return $refuse($check['error']);
		}
		if (! function_exists('wp_remote_request')) {
			return $refuse(self::ERR_TRANSPORT);
		}
		if (! self::withinRate($check['host'])) {
			return $refuse(self::ERR_RATE);
		}

		$pin = null;
		if (! $check['allowlisted']) {
			if (! self::pinningAvailable()) {
				return $refuse(self::ERR_PINNING);
			}
			$entry = self::resolveEntry($check['host'], $check['port'], $check['ips']);
			$pin   = static function ($handle) use ($entry): void {
				if (defined('CURLOPT_RESOLVE')) {
					curl_setopt($handle, CURLOPT_RESOLVE, [$entry]);
				}
			};
			add_action('http_api_curl', $pin, 10, 1);
		}

		$max = max(1, min(8 * 1024 * 1024, (int) ( $options['max_bytes'] ?? self::MAX_BODY )));
		try {
			$response = wp_remote_request(
				$url,
				[
					'method'              => $method,
					'timeout'             => max(1, min(self::MAX_TIMEOUT, (int) ( $options['timeout'] ?? self::TIMEOUT ))),
					'redirection'         => 0,
					'sslverify'           => true,
					'limit_response_size' => $max,
					'headers'             => (array) ( $options['headers'] ?? [] ),
					'body'                => $body,
				]
			);
		} finally {
			if ($pin !== null) {
				remove_action('http_api_curl', $pin, 10);
			}
		}

		if (is_wp_error($response)) {
			$result['error'] = self::message(self::ERR_TRANSPORT);
			self::audit($purpose, $check, 'error', 0, self::ERR_TRANSPORT, $started);

			return $result;
		}

		$status           = (int) wp_remote_retrieve_response_code($response);
		$result['status'] = $status;
		if ($status >= 300 && $status < 400) {
			$result['refused'] = self::ERR_REDIRECT;
			$result['error']   = self::message(self::ERR_REDIRECT);
			self::audit($purpose, $check, 'denied', $status, self::ERR_REDIRECT, $started);

			return $result;
		}

		$text                = (string) wp_remote_retrieve_body($response);
		$result['truncated'] = strlen($text) > $max;
		$result['body']      = $result['truncated'] ? substr($text, 0, $max) : $text;
		$result['headers'] = self::lowerHeaders(wp_remote_retrieve_headers($response));
		$result['ok']      = $status >= 200 && $status < 300;
		self::audit($purpose, $check, $result['ok'] ? 'ok' : 'error', $status, null, $started);

		return $result;
	}

	/** Plain wording for a refusal, for a report or an error a person reads. */
	public static function message(string $code): string {
		switch ($code) {
			case self::ERR_OFF:
				return 'Outward calls are turned off on this server.';
			case self::ERR_SCHEME:
				return 'The address must use https.';
			case self::ERR_USERINFO:
				return 'The address must not hold a user name or password.';
			case self::ERR_FRAGMENT:
				return 'The address must not have a #fragment.';
			case self::ERR_PORT:
				return 'The address uses a port this server does not call.';
			case self::ERR_LOCAL_NAME:
			case self::ERR_PRIVATE:
				return 'The address is on a local or private network.';
			case self::ERR_OWN_HOST:
				return 'The address is this brain itself.';
			case self::ERR_UNRESOLVABLE:
				return 'The host name could not be resolved.';
			case self::ERR_PINNING:
				return 'This server cannot pin the connection to the checked address, so the call was not made.';
			case self::ERR_RATE:
				return 'Too many calls to this host in the last minute.';
			case self::ERR_REDIRECT:
				return 'The address answered with a redirect, which is not followed.';
			case self::ERR_TRANSPORT:
				return 'The host could not be reached.';
			default:
				return 'The address is not valid.';
		}
	}

	/**
	 * @param callable(string): array<int, string>|null $resolver
	 * @return array<int, string>
	 */
	public static function resolve(string $host, ?callable $resolver = null): array {
		if ($resolver !== null) {
			return array_values(array_filter($resolver($host), 'is_string'));
		}

		if (function_exists('apply_filters') && Hooks::has('outbound_resolve_host')) {
			$resolved = Hooks::filter('outbound_resolve_host', null, $host);
			if (is_array($resolved)) {
				return array_values(array_filter($resolved, 'is_string'));
			}
		}

		$ips = [];
		if (function_exists('dns_get_record')) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a failed lookup is an empty answer here.
			$records = @dns_get_record($host, DNS_A + DNS_AAAA);
			foreach (is_array($records) ? $records : [] as $record) {
				if (isset($record['ip'])) {
					$ips[] = (string) $record['ip'];
				} elseif (isset($record['ipv6'])) {
					$ips[] = (string) $record['ipv6'];
				}
			}
		}

		if ($ips === []) {
			$resolved = gethostbyname($host);
			if ($resolved !== $host) {
				$ips[] = $resolved;
			}
		}

		return array_values(array_unique($ips));
	}

	/**
	 * Whether the connection will really be pinned: the curl extension with
	 * CURLOPT_RESOLVE, and WordPress choosing its curl transport. Tests
	 * override it with the filter tomatio/outbound_pinning_available.
	 */
	public static function pinningAvailable(): bool {
		if (function_exists('apply_filters')) {
			$override = Hooks::filter('outbound_pinning_available', null);
			if (is_bool($override)) {
				return $override;
			}
		}

		if (! defined('CURLOPT_RESOLVE') || ! extension_loaded('curl') || ! function_exists('curl_setopt')) {
			return false;
		}
		if (! class_exists('\WP_Http_Curl') || ! method_exists('\WP_Http_Curl', 'test')) {
			return false;
		}

		return (bool) \WP_Http_Curl::test([]);
	}

	/**
	 * Hosts the server's owner allows whatever they resolve to.
	 *
	 * @return array<int, string>
	 */
	public static function allowedHosts(): array {
		$hosts = array_filter(array_map('trim', explode(',', Config::string('OUTBOUND_ALLOW_HOSTS'))));
		if (function_exists('apply_filters')) {
			$hosts = (array) Hooks::filter('outbound_allow_hosts', $hosts);
		}

		$clean = [];
		foreach ($hosts as $host) {
			if (is_string($host) && self::normalHost($host) !== '') {
				$clean[] = self::normalHost($host);
			}
		}

		return array_values(array_unique($clean));
	}

	/** Lower case, without brackets or a trailing dot. */
	public static function normalHost(string $host): string {
		return rtrim(strtolower(trim(trim($host), '[]')), '.');
	}

	/** This brain's own host name, or ''. */
	public static function ownHost(): string {
		if (! function_exists('home_url')) {
			return '';
		}
		$host = parse_url((string) home_url(), PHP_URL_HOST);

		return is_string($host) ? self::normalHost($host) : '';
	}

	/**
	 * @return array<int, int>
	 */
	private static function allowedPorts(): array {
		$ports = [443];
		if (function_exists('apply_filters')) {
			$ports = (array) Hooks::filter('outbound_ports', $ports);
		}

		return array_values(array_map('intval', $ports));
	}

	private static function withinRate(string $host): bool {
		if (! function_exists('get_transient')) {
			return true;
		}

		$key   = 'ab_outbound_' . md5($host . '|' . (string) intdiv(time(), 60));
		$count = (int) get_transient($key);
		if ($count >= self::PER_MINUTE) {
			return false;
		}
		set_transient($key, $count + 1, 2 * MINUTE_IN_SECONDS);

		return true;
	}

	/** Whether a packed address is inside a CIDR range of the same family. */
	private static function inRange(string $packed, string $cidr): bool {
		[$base, $bits] = explode('/', $cidr);
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- the ranges are literals above.
		$range         = @inet_pton($base);
		if ($range === false || strlen($range) !== strlen($packed)) {
			return false;
		}

		$bits  = (int) $bits;
		$bytes = intdiv($bits, 8);
		if ($bytes > 0 && substr($packed, 0, $bytes) !== substr($range, 0, $bytes)) {
			return false;
		}

		$rest = $bits % 8;
		if ($rest === 0) {
			return true;
		}
		$mask = 0xFF << ( 8 - $rest ) & 0xFF;

		return ( ord($packed[$bytes]) & $mask ) === ( ord($range[$bytes]) & $mask );
	}

	/**
	 * @param mixed $raw
	 * @return array<string, string>
	 */
	private static function lowerHeaders($raw): array {
		$lower   = [];
		$asArray = is_object($raw) && method_exists($raw, 'getAll') ? $raw->getAll() : (array) $raw;
		foreach ($asArray as $key => $value) {
			$lower[strtolower((string) $key)] = is_array($value) ? (string) reset($value) : (string) $value;
		}

		return $lower;
	}

	/**
	 * Rule 20 for a call that does not go through get() or post(): an
	 * administrator's address that carries a token (backlog sources, the
	 * merge log). The same entry: purpose, host, status, duration, and
	 * "redirect" when a 3xx came back (those calls set redirection to 0).
	 * Never the path, the query string, a header or the body.
	 *
	 * @param array<string, mixed>|\WP_Error $response what wp_remote_*() answered
	 */
	public static function record(string $purpose, string $url, $response, float $started): void {
		$host  = parse_url($url, PHP_URL_HOST);
		$check = ['host' => is_string($host) ? self::normalHost($host) : ''];
		if (is_wp_error($response)) {
			self::audit($purpose, $check, 'error', 0, self::ERR_TRANSPORT, $started);

			return;
		}

		$code = (int) wp_remote_retrieve_response_code($response);
		if ($code >= 300 && $code < 400) {
			self::audit($purpose, $check, 'denied', $code, self::ERR_REDIRECT, $started);

			return;
		}

		self::audit($purpose, $check, $code >= 200 && $code < 300 ? 'ok' : 'error', $code, null, $started);
	}

	/**
	 * Rule 20 for a caller that ran inspect() itself and stops on its
	 * refusal: the same "denied" entry send() writes.
	 */
	public static function recordRefusal(string $purpose, string $url, string $code): void {
		$host = parse_url(trim($url), PHP_URL_HOST);
		self::audit($purpose, ['host' => is_string($host) ? self::normalHost($host) : ''], 'denied', 0, $code, microtime(true));
	}

	/**
	 * Rule 20: one entry per call, without its content.
	 *
	 * @param array{host: string} $check
	 */
	private static function audit(string $purpose, array $check, string $status, int $code, ?string $refused, float $started): void {
		if (! function_exists('do_action')) {
			return;
		}

		Hooks::action(
			'audit',
			[
				'actor_id'    => function_exists('get_current_user_id') ? (int) get_current_user_id() : 0,
				'event'       => 'outbound.call',
				'status'      => $status,
				'object_type' => 'host',
				'object_id'   => $check['host'],
				'duration_ms' => (int) round(( microtime(true) - $started ) * 1000),
				'meta'        => array_filter(
					[
						'purpose' => $purpose,
						'code'    => $code,
						'refused' => $refused,
					],
					static fn ($value): bool => $value !== null && $value !== ''
				),
			]
		);
	}
}
