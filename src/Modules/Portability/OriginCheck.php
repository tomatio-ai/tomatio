<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Portability;

use AgentBrain\Core\BrainIdentity;
use AgentBrain\Core\Config;
use AgentBrain\Core\Hooks;
use AgentBrain\Core\Outbound;

/**
 * #566: is the key an archive was signed with really the key of the brain
 * it names? Asked in this order, strongest first, and the first place that
 * knows the selector decides:
 *
 *   self        the brain named is this one, and the key is its own
 *   dnssec      the DNS record, from a resolver that validated DNSSEC
 *   dns         the DNS record (<selector>._pcp.<domain>)
 *   https       the brain's /.well-known/pcp-signing-key
 *   unverified  nowhere confirmed it: the brain is offline, gone, or never
 *               published that key
 *
 * When a place publishes a different key under that selector, the archive
 * does not come from that brain: mismatch, and the import is refused.
 *
 * The domain comes from the archive, so it is an address someone else
 * supplied: the HTTPS call goes through Core\Outbound and sends nothing
 * about this brain (docs/outward-calls.md). The DNS lookups reveal only
 * the name asked for. DNSSEC needs a validating resolver over HTTPS, which
 * then sees that name: it is off unless the site names one, with
 * TOMATIO_PCP_DNSSEC_RESOLVER in wp-config.php or the filter
 * tomatio/pcp_dnssec_resolver (an address that answers DNS JSON, such as
 * https://cloudflare-dns.com/dns-query or https://dns.google/resolve). The
 * filter tomatio/pcp_origin_check turns the whole check off.
 */
final class OriginCheck {

	public const SELF       = 'self';
	public const DNSSEC     = 'dnssec';
	public const DNS        = 'dns';
	public const HTTPS      = 'https';
	public const UNVERIFIED = 'unverified';

	private const CACHE_SECONDS = 600;

	/**
	 * @return array{level: string, mismatch: bool, at: string}
	 *         level is one of the constants; mismatch says a place publishes
	 *         another key for the selector, and at names that place.
	 */
	public static function check(string $domain, string $selector, string $rawPublicKey): array {
		$unverified = ['level' => self::UNVERIFIED, 'mismatch' => false, 'at' => ''];
		if (! PublicKeys::isDomain($domain) || ! PublicKeys::isSelector($selector) || strlen($rawPublicKey) !== 32) {
			return $unverified;
		}

		$isOwn = $domain === PublicKeys::domain();
		if ($isOwn) {
			$own = BrainIdentity::find($selector);
			if ($own !== null) {
				return hash_equals($own, bin2hex($rawPublicKey))
					? ['level' => self::SELF, 'mismatch' => false, 'at' => self::SELF]
					: ['level' => self::UNVERIFIED, 'mismatch' => true, 'at' => self::SELF];
			}
		}

		if (function_exists('apply_filters') && ! Hooks::filter('pcp_origin_check', true, $domain)) {
			return $unverified;
		}

		$cacheKey = 'ab_pcp_origin_' . md5($domain . '|' . $selector . '|' . $rawPublicKey);
		$cached   = function_exists('get_transient') ? get_transient($cacheKey) : false;
		if (is_array($cached) && isset($cached['level'], $cached['mismatch'], $cached['at'])) {
			return ['level' => (string) $cached['level'], 'mismatch' => (bool) $cached['mismatch'], 'at' => (string) $cached['at']];
		}

		$result = $unverified;
		// A selector this brain no longer lists may still be in its DNS; its
		// own well-known document was already asked (BrainIdentity::find).
		foreach ($isOwn ? [self::DNSSEC, self::DNS] : [self::DNSSEC, self::DNS, self::HTTPS] as $level) {
			$found = self::lookup($level, $domain, $selector);
			if ($found === null) {
				continue;
			}

			$result = hash_equals($found, $rawPublicKey)
				? ['level' => $level, 'mismatch' => false, 'at' => $level]
				: ['level' => self::UNVERIFIED, 'mismatch' => true, 'at' => $level];
			break;
		}

		if (function_exists('set_transient')) {
			set_transient($cacheKey, $result, self::CACHE_SECONDS);
		}

		return $result;
	}

	/**
	 * Whether this brain's own DNS record is published and right, for the
	 * Export and import page: "match", "mismatch" or "missing".
	 */
	public static function ownDnsStatus(): string {
		$domain   = PublicKeys::domain();
		$selector = BrainIdentity::selector();
		if ($domain === '' || $selector === '') {
			return 'missing';
		}

		// The page that shows it is opened often: one lookup in five minutes.
		$cacheKey = 'ab_pcp_own_dns_' . md5($domain . '|' . $selector);
		$cached   = function_exists('get_transient') ? get_transient($cacheKey) : false;
		if (is_string($cached) && in_array($cached, ['match', 'mismatch', 'missing'], true)) {
			return $cached;
		}

		$found  = self::fromDns($domain, $selector);
		$status = 'missing';
		if ($found !== null) {
			$status = hash_equals(BrainIdentity::publicKeyHex(), bin2hex($found)) ? 'match' : 'mismatch';
		}
		if (function_exists('set_transient')) {
			set_transient($cacheKey, $status, 5 * MINUTE_IN_SECONDS);
		}

		return $status;
	}

	/** The raw key one place publishes for the selector, or null when it has none. */
	private static function lookup(string $level, string $domain, string $selector): ?string {
		switch ($level) {
			case self::DNSSEC:
				return self::fromDnssec($domain, $selector);
			case self::DNS:
				return self::fromDns($domain, $selector);
			default:
				return self::fromWellKnown($domain, $selector);
		}
	}

	private static function fromDns(string $domain, string $selector): ?string {
		$name = PublicKeys::dnsName($selector, $domain);

		$values = null;
		if (function_exists('apply_filters') && Hooks::has('pcp_dns_txt')) {
			$values = Hooks::filter('pcp_dns_txt', null, $name);
		}
		if (! is_array($values)) {
			$values = [];
			if (function_exists('dns_get_record')) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a failed lookup is "no record".
				$records = @dns_get_record($name, DNS_TXT);
				foreach (is_array($records) ? $records : [] as $record) {
					if (isset($record['entries']) && is_array($record['entries'])) {
						$values[] = implode('', array_map('strval', $record['entries']));
					} elseif (isset($record['txt'])) {
						$values[] = (string) $record['txt'];
					}
				}
			}
		}

		return self::firstKey($values);
	}

	/**
	 * The record from a resolver that validated DNSSEC (the AD flag of a
	 * DNS-over-HTTPS JSON answer), or null when none is configured, the
	 * zone is not signed, or there is no record.
	 */
	private static function fromDnssec(string $domain, string $selector): ?string {
		$resolver = self::dnssecResolver();
		if ($resolver === '') {
			return null;
		}

		$answer = Outbound::get(
			$resolver . ( strpos($resolver, '?') === false ? '?' : '&' ) . 'name=' . rawurlencode(PublicKeys::dnsName($selector, $domain)) . '&type=TXT&do=1',
			'pcp.dnssec',
			['headers' => ['Accept' => 'application/dns-json']]
		);
		$json = $answer['ok'] ? json_decode($answer['body'], true) : null;
		if (! is_array($json) || ( $json['Status'] ?? null ) !== 0 || ( $json['AD'] ?? false ) !== true || ! is_array($json['Answer'] ?? null)) {
			return null;
		}

		$values = [];
		foreach ($json['Answer'] as $record) {
			if (is_array($record) && (int) ( $record['type'] ?? 0 ) === 16 && is_string($record['data'] ?? null)) {
				// A TXT answer is one or more quoted strings: join them.
				$values[] = preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"/', $record['data'], $m) > 0 ? stripslashes(implode('', $m[1])) : $record['data'];
			}
		}

		return self::firstKey($values);
	}

	private static function fromWellKnown(string $domain, string $selector): ?string {
		$answer = Outbound::get(PublicKeys::url($domain), 'pcp.signing_key', ['headers' => ['Accept' => 'application/json']]);
		if (! $answer['ok']) {
			return null;
		}

		$document = json_decode($answer['body'], true);

		return is_array($document) ? PublicKeys::keyIn($document, $selector) : null;
	}

	/**
	 * @param array<mixed> $values TXT values
	 */
	private static function firstKey(array $values): ?string {
		foreach ($values as $value) {
			$key = is_string($value) ? PublicKeys::parseDns($value) : null;
			if ($key !== null) {
				return $key;
			}
		}

		return null;
	}

	private static function dnssecResolver(): string {
		$resolver = Config::string('PCP_DNSSEC_RESOLVER');
		if (function_exists('apply_filters')) {
			$filtered = Hooks::filter('pcp_dnssec_resolver', $resolver);
			$resolver = is_string($filtered) ? $filtered : $resolver;
		}

		return str_starts_with($resolver, 'https://') ? $resolver : '';
	}
}
