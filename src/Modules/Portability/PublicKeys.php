<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Portability;

use AgentBrain\Core\BrainIdentity;
use AgentBrain\Core\Hooks;
use AgentBrain\Core\Outbound;

/**
 * #566, #1310: where another brain finds this brain's public keys.
 *
 * Always, with no setup: the document at /.well-known/pcp-signing-key
 * lists the current key and the retired ones, each under its selector.
 *
 * Optionally, as the stronger proof, DKIM-style: a DNS TXT record at
 *
 *   <selector>._pcp.<domain>     v=pcp1; k=ed25519; p=<base64 public key>
 *
 * Nothing needs the record. A provisioner that hosts brains can publish it
 * from the document's `dns` entry; a self-hoster can paste it. Retired
 * selectors should stay published so older archives keep verifying.
 *
 * Only public keys are ever read here.
 */
final class PublicKeys {

	public const PATH = '/.well-known/pcp-signing-key';

	public const VERSION = 'pcp1';

	public const ALG = 'ed25519';

	/** The DNS label between the selector and the domain. */
	public const DNS_LABEL = '_pcp';

	/**
	 * The host name this brain signs as: the host of the site's address.
	 * Filter tomatio/pcp_signing_domain for a brain known under another name.
	 */
	public static function domain(): string {
		$domain = Outbound::ownHost();
		if (function_exists('apply_filters')) {
			$filtered = Hooks::filter('pcp_signing_domain', $domain);
			$domain   = is_string($filtered) ? Outbound::normalHost($filtered) : $domain;
		}

		return self::isDomain($domain) ? $domain : '';
	}

	/**
	 * The document served at PATH.
	 *
	 * @return array{v:string, domain:string, keys:array<int, array<string, string>>, dns:array<int, array{name:string, type:string, value:string}>}
	 */
	public static function document(): array {
		$domain = self::domain();
		$keys   = [];
		$dns    = [];
		foreach (BrainIdentity::keys() as $key) {
			$raw   = (string) hex2bin($key['public']);
			$entry = [
				'selector'    => $key['selector'],
				'alg'         => self::ALG,
				'public_key'  => base64_encode($raw),
				'fingerprint' => BrainIdentity::fingerprintOf($raw),
				'status'      => $key['status'],
			];
			if ($key['created_at'] > 0) {
				$entry['created'] = gmdate('Y-m-d\TH:i:s\Z', $key['created_at']);
			}
			if ($key['retired_at'] > 0) {
				$entry['retired'] = gmdate('Y-m-d\TH:i:s\Z', $key['retired_at']);
			}
			$keys[] = $entry;

			if ($domain !== '') {
				$dns[] = ['name' => self::dnsName($key['selector'], $domain), 'type' => 'TXT', 'value' => self::dnsValue($raw)];
			}
		}

		return [
			'v'      => self::VERSION,
			'domain' => $domain,
			'keys'   => $keys,
			// The optional DNS records, for a provisioner or a person to publish.
			'dns'    => $dns,
		];
	}

	public static function url(string $domain): string {
		return 'https://' . $domain . self::PATH;
	}

	public static function dnsName(string $selector, string $domain): string {
		return $selector . '.' . self::DNS_LABEL . '.' . $domain;
	}

	/** The TXT record's value for a raw public key. */
	public static function dnsValue(string $rawPublicKey): string {
		return 'v=' . self::VERSION . '; k=' . self::ALG . '; p=' . base64_encode($rawPublicKey);
	}

	/**
	 * The raw public key in a TXT record's value, or null when it is not a
	 * pcp1 Ed25519 record. Tags may come in any order, with any spacing.
	 */
	public static function parseDns(string $value): ?string {
		$tags = [];
		foreach (explode(';', $value) as $part) {
			$pair = explode('=', trim($part), 2);
			if (count($pair) === 2) {
				$tags[strtolower(trim($pair[0]))] = trim($pair[1]);
			}
		}

		if (( $tags['v'] ?? '' ) !== self::VERSION || strtolower($tags['k'] ?? '') !== self::ALG) {
			return null;
		}

		return self::decodeKey(preg_replace('/\s+/', '', $tags['p'] ?? '') ?? '');
	}

	/**
	 * The raw public key a well-known document lists under $selector, or
	 * null when it lists none.
	 *
	 * @param array<mixed> $document
	 */
	public static function keyIn(array $document, string $selector): ?string {
		if (( $document['v'] ?? '' ) !== self::VERSION || ! is_array($document['keys'] ?? null)) {
			return null;
		}

		foreach ($document['keys'] as $key) {
			if (! is_array($key) || ( $key['selector'] ?? null ) !== $selector || ( $key['alg'] ?? null ) !== self::ALG) {
				continue;
			}

			return is_string($key['public_key'] ?? null) ? self::decodeKey($key['public_key']) : null;
		}

		return null;
	}

	/**
	 * Whether a well-known document lists at least one Ed25519 key: the
	 * brain answered with its keys (#1346), so a selector missing from it
	 * is one the brain does not have.
	 *
	 * @param array<mixed> $document
	 */
	public static function listsKeys(array $document): bool {
		if (( $document['v'] ?? '' ) !== self::VERSION || ! is_array($document['keys'] ?? null)) {
			return false;
		}

		foreach ($document['keys'] as $key) {
			if (is_array($key) && is_string($key['selector'] ?? null) && ( $key['alg'] ?? null ) === self::ALG && is_string($key['public_key'] ?? null) && self::decodeKey($key['public_key']) !== null) {
				return true;
			}
		}

		return false;
	}

	/** A raw 32-byte key from its base64 form, or null. */
	public static function decodeKey(string $base64): ?string {
		$raw = base64_decode($base64, true);

		return $raw !== false && strlen($raw) === 32 ? $raw : null;
	}

	/** A selector is one DNS label: letters, digits and hyphens, at most 63. */
	public static function isSelector(string $selector): bool {
		return preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $selector) === 1;
	}

	/** A host name, lower case, at most 253 characters. Not an IP address. */
	public static function isDomain(string $domain): bool {
		if ($domain === '' || strlen($domain) > 253 || filter_var($domain, FILTER_VALIDATE_IP) !== false) {
			return false;
		}

		return preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $domain) === 1;
	}
}
