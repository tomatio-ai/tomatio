<?php

declare(strict_types=1);

namespace AgentBrain\Core;

/**
 * #1310 (B78): the brain's identity, one Ed25519 key pair per brain.
 *
 * Everything the brain signs is signed with this key: ledger seals and
 * evidence (#1264), export manifests (#566), and later the requests one
 * brain sends another. Each use has its own domain, and the signed bytes
 * are
 *
 *   domain 0x00 message
 *
 * so a signature made for one purpose is never valid for another. A domain
 * is lower-case letters, digits, dots and hyphens, so it cannot hold the
 * 0x00 that ends it.
 *
 * The private key never leaves the brain (docs/outward-calls.md, rules 8 to
 * 10). It is stored sealed with Core\SecretBox in the option
 * `ab_brain_identity_key` (autoload no), which no backup, export or API
 * answer reads, and it is opened only to sign. A brain restored or migrated
 * elsewhere makes its own key. Public keys are not secret: the current one
 * and the retired ones stay listed, so signatures made before a rotation
 * keep verifying.
 *
 * A key is named by its selector: "k" and the first 16 hex characters of
 * the SHA-256 of the public key. It is a valid DNS label, and a verifier
 * can recompute it from the key.
 *
 * Before this class the ledger kept its own key in `ab_ledger_signing_key`,
 * in clear text. The first load adopts that key as the identity (sealed)
 * and removes the old option, so a brain has one key pair and seals signed
 * before keep verifying.
 *
 * Needs libsodium. When the sealed key cannot be opened (the secret key in
 * wp-config.php changed) nothing is signed and nothing is overwritten:
 * restore the secret key, or rotate() to a new key.
 */
final class BrainIdentity {

	public const OPTION = 'ab_brain_identity_key';

	/** The ledger's own key before #1310, adopted on first load. */
	public const LEGACY_LEDGER_OPTION = 'ab_ledger_signing_key';

	/** SecretBox purpose of the sealed private key. */
	public const PURPOSE = 'brain-identity';

	/** Retired public keys kept listed, newest first. */
	public const MAX_RETIRED = 16;

	public const STATE_OK        = 'ok';
	public const STATE_NO_SODIUM = 'no_sodium';
	public const STATE_LOCKED    = 'locked';

	/** @var array{secret:string, public:string, created_at:int, retired:array<int, array{public:string, retired_at:int}>}|null */
	private static ?array $cache = null;

	/** Whether this PHP can sign at all (libsodium). */
	public static function available(): bool {
		return function_exists('sodium_crypto_sign_keypair')
			&& function_exists('sodium_crypto_sign_detached')
			&& function_exists('sodium_crypto_secretbox');
	}

	/** Whether the brain has a key it can sign with now. Makes the key on first use. */
	public static function usable(): bool {
		return self::load() !== null;
	}

	/** ok, no_sodium, or locked (the sealed key cannot be opened). */
	public static function state(): string {
		if (! self::available()) {
			return self::STATE_NO_SODIUM;
		}

		return self::load() === null ? self::STATE_LOCKED : self::STATE_OK;
	}

	/** The current public key, 64 hex characters, or '' when there is none. */
	public static function publicKeyHex(): string {
		$key = self::load();

		return $key === null ? '' : $key['public'];
	}

	/** The current public key's selector, or ''. */
	public static function selector(): string {
		$hex = self::publicKeyHex();

		return $hex === '' ? '' : self::selectorFor((string) hex2bin($hex));
	}

	/** "k" and the fingerprint: how a key is named in documents and DNS. */
	public static function selectorFor(string $rawPublicKey): string {
		return 'k' . self::fingerprintOf($rawPublicKey);
	}

	/** The first 16 hex characters of the SHA-256 of a raw public key. */
	public static function fingerprintOf(string $rawPublicKey): string {
		return substr(hash('sha256', $rawPublicKey), 0, 16);
	}

	/**
	 * Every public key of this brain, the current one first.
	 *
	 * @return array<int, array{selector:string, public:string, status:string, created_at:int, retired_at:int}>
	 *         public is 64 hex characters; a time that is not known is 0.
	 */
	public static function keys(): array {
		$known = self::load() ?? self::publicParts();
		if ($known === null) {
			return [];
		}

		$out = [];
		if ($known['public'] !== '') {
			$out[] = [
				'selector'   => self::selectorFor((string) hex2bin($known['public'])),
				'public'     => $known['public'],
				'status'     => 'current',
				'created_at' => $known['created_at'],
				'retired_at' => 0,
			];
		}
		foreach ($known['retired'] as $retired) {
			$out[] = [
				'selector'   => self::selectorFor((string) hex2bin($retired['public'])),
				'public'     => $retired['public'],
				'status'     => 'retired',
				'created_at' => 0,
				'retired_at' => $retired['retired_at'],
			];
		}

		return $out;
	}

	/** The public key (hex) this brain has under $selector, current or retired, or null. */
	public static function find(string $selector): ?string {
		foreach (self::keys() as $key) {
			if (hash_equals($key['selector'], $selector)) {
				return $key['public'];
			}
		}

		return null;
	}

	/**
	 * Signs $message for $domain with the current key. Returns the raw
	 * 64-byte signature, or '' when the brain cannot sign or the domain is
	 * not a valid one.
	 */
	public static function sign(string $domain, string $message): string {
		$key = self::load();
		if ($key === null || ! self::validDomain($domain)) {
			return '';
		}

		$secret = (string) hex2bin($key['secret']);
		try {
			return sodium_crypto_sign_detached($domain . "\x00" . $message, $secret);
		} catch (\SodiumException $e) {
			return '';
		} finally {
			if (function_exists('sodium_memzero')) {
				sodium_memzero($secret);
			}
		}
	}

	/**
	 * Whether $signature (raw, 64 bytes) is $rawPublicKey's signature of
	 * $message for $domain. Pure: needs no key of this brain.
	 */
	public static function verify(string $domain, string $message, string $signature, string $rawPublicKey): bool {
		if (! function_exists('sodium_crypto_sign_verify_detached') || ! self::validDomain($domain)) {
			return false;
		}
		if (strlen($signature) !== 64 || strlen($rawPublicKey) !== 32) {
			return false;
		}

		try {
			return sodium_crypto_sign_verify_detached($signature, $domain . "\x00" . $message, $rawPublicKey);
		} catch (\SodiumException $e) {
			return false;
		}
	}

	/** A domain names one use of the key: 3 to 64 of a-z, 0-9, dot and hyphen. */
	public static function validDomain(string $domain): bool {
		return preg_match('/^[a-z0-9][a-z0-9.-]{2,63}$/D', $domain) === 1;
	}

	/**
	 * Replaces the key with a new one; the old public key stays listed as
	 * retired. For a key that may have leaked, and the way out of a locked
	 * key. Returns the new public key (hex), or '' without libsodium.
	 */
	public static function rotate(): string {
		if (! self::available()) {
			return '';
		}

		$old         = self::load() ?? self::publicParts();
		self::$cache = null;
		$retired     = [];
		if ($old !== null) {
			if ($old['public'] !== '') {
				$retired[] = ['public' => $old['public'], 'retired_at' => time()];
			}
			$retired = array_merge($retired, $old['retired']);
		}

		$new     = self::generate($retired);
		$encoded = $new === null ? null : self::encode($new);
		if ($new === null || $encoded === null) {
			return '';
		}

		update_option(self::OPTION, $encoded, false);
		$stored = get_option(self::OPTION, null);
		$check  = is_array($stored) ? self::decode($stored) : null;
		if ($check === null || ! hash_equals($new['public'], $check['public'])) {
			return ''; // The write did not take: the old key stays.
		}

		self::$cache = $new;
		self::audit('brain_identity.rotate', ['selector' => self::selectorFor((string) hex2bin($new['public']))]);

		return $new['public'];
	}

	/** Forgets the cached key (tests, and after the option changes). */
	public static function reset(): void {
		self::$cache = null;
	}

	/**
	 * @return array{secret:string, public:string, created_at:int, retired:array<int, array{public:string, retired_at:int}>}|null
	 */
	private static function load(): ?array {
		if (self::$cache !== null) {
			return self::$cache;
		}
		if (! self::available() || ! function_exists('get_option')) {
			return null;
		}

		$stored = get_option(self::OPTION, null);
		if (is_array($stored)) {
			// A key is stored: use it or report it locked. Never replace it
			// here, a wrong secret key in wp-config.php must not destroy it.
			self::$cache = self::decode($stored);

			return self::$cache;
		}

		$key = self::adoptLedgerKey() ?? self::generate([]);
		if ($key === null) {
			return null;
		}

		$encoded = self::encode($key);
		if ($encoded === null) {
			return null; // No usable secret key in wp-config.php to seal with.
		}

		// add_option first, so two requests making the first key race to one winner.
		if (! add_option(self::OPTION, $encoded, '', false)) {
			wp_cache_delete(self::OPTION, 'options');
			$stored = get_option(self::OPTION, null);
			$key    = is_array($stored) ? self::decode($stored) : null;
		}

		if ($key !== null) {
			delete_option(self::LEGACY_LEDGER_OPTION);
		}
		self::$cache = $key;

		return $key;
	}

	/**
	 * The ledger's key of before #1310, as the identity: the same key pair,
	 * with the public keys it had retired.
	 *
	 * @return array{secret:string, public:string, created_at:int, retired:array<int, array{public:string, retired_at:int}>}|null
	 */
	private static function adoptLedgerKey(): ?array {
		$legacy = get_option(self::LEGACY_LEDGER_OPTION, null);
		if (! is_array($legacy) || ! self::isHex($legacy['secret'] ?? null, 128) || ! self::isHex($legacy['public'] ?? null, 64)) {
			return null;
		}

		$retired = [];
		foreach (is_array($legacy['retired'] ?? null) ? $legacy['retired'] : [] as $public) {
			if (self::isHex($public, 64) && $public !== $legacy['public']) {
				$retired[] = ['public' => strtolower((string) $public), 'retired_at' => 0];
			}
		}

		return [
			'secret'     => strtolower((string) $legacy['secret']),
			'public'     => strtolower((string) $legacy['public']),
			'created_at' => 0,
			'retired'    => array_slice($retired, 0, self::MAX_RETIRED),
		];
	}

	/**
	 * @param array<int, array{public:string, retired_at:int}> $retired
	 * @return array{secret:string, public:string, created_at:int, retired:array<int, array{public:string, retired_at:int}>}|null
	 */
	private static function generate(array $retired): ?array {
		if (! self::available()) {
			return null;
		}

		$pair = sodium_crypto_sign_keypair();

		return [
			'secret'     => bin2hex(sodium_crypto_sign_secretkey($pair)),
			'public'     => bin2hex(sodium_crypto_sign_publickey($pair)),
			'created_at' => time(),
			'retired'    => array_slice($retired, 0, self::MAX_RETIRED),
		];
	}

	/**
	 * What is stored: the private key sealed, the public parts in clear.
	 *
	 * @param array{secret:string, public:string, created_at:int, retired:array<int, array{public:string, retired_at:int}>} $key
	 * @return array<string, mixed>|null null when the private key cannot be sealed.
	 */
	private static function encode(array $key): ?array {
		try {
			$sealed = SecretBox::seal($key['secret'], SecretBox::currentMaterial(), self::PURPOSE);
		} catch (SecretBoxException $e) {
			return null;
		}

		return [
			'v'       => 1,
			'current' => [
				'public'     => $key['public'],
				'secret'     => $sealed,
				'created_at' => $key['created_at'],
			],
			'retired' => $key['retired'],
		];
	}

	/**
	 * The stored key with its private key opened, or null when it cannot be
	 * opened or does not belong to the stored public key.
	 *
	 * @param array<mixed> $stored
	 * @return array{secret:string, public:string, created_at:int, retired:array<int, array{public:string, retired_at:int}>}|null
	 */
	private static function decode(array $stored): ?array {
		$parts = self::parsePublic($stored);
		$sealed = is_array($stored['current'] ?? null) ? ( $stored['current']['secret'] ?? null ) : null;
		if ($parts === null || $parts['public'] === '' || ! is_string($sealed) || $sealed === '') {
			return null;
		}

		$secret = null;
		foreach ([SecretBox::currentMaterial(), SecretBox::previousMaterial()] as $material) {
			if ($material === null) {
				continue;
			}
			try {
				$secret = SecretBox::open($sealed, $material, self::PURPOSE);
				break;
			} catch (SecretBoxException $e) {
				continue;
			}
		}

		if (! self::isHex($secret, 128)) {
			return null;
		}

		try {
			$public = bin2hex(sodium_crypto_sign_publickey_from_secretkey((string) hex2bin((string) $secret)));
		} catch (\SodiumException $e) {
			return null;
		}
		if (! hash_equals($parts['public'], $public)) {
			return null;
		}

		return ['secret' => (string) $secret] + $parts;
	}

	/**
	 * The public half of what is stored, readable also when the key is locked.
	 *
	 * @return array{public:string, created_at:int, retired:array<int, array{public:string, retired_at:int}>}|null
	 */
	private static function publicParts(): ?array {
		if (! function_exists('get_option')) {
			return null;
		}
		$stored = get_option(self::OPTION, null);

		return is_array($stored) ? self::parsePublic($stored) : null;
	}

	/**
	 * @param array<mixed> $stored
	 * @return array{public:string, created_at:int, retired:array<int, array{public:string, retired_at:int}>}|null
	 */
	private static function parsePublic(array $stored): ?array {
		$current = $stored['current'] ?? null;
		if (! is_array($current)) {
			return null;
		}

		$retired = [];
		foreach (is_array($stored['retired'] ?? null) ? $stored['retired'] : [] as $row) {
			if (is_array($row) && self::isHex($row['public'] ?? null, 64)) {
				$retired[] = ['public' => strtolower((string) $row['public']), 'retired_at' => (int) ( $row['retired_at'] ?? 0 )];
			}
		}

		return [
			'public'     => self::isHex($current['public'] ?? null, 64) ? strtolower((string) $current['public']) : '',
			'created_at' => (int) ( $current['created_at'] ?? 0 ),
			'retired'    => $retired,
		];
	}

	/** @param mixed $value */
	private static function isHex($value, int $length): bool {
		return is_string($value) && strlen($value) === $length && ctype_xdigit($value);
	}

	/**
	 * @param array<string, mixed> $meta Never key material.
	 */
	private static function audit(string $event, array $meta): void {
		if (! function_exists('do_action')) {
			return;
		}

		Hooks::action(
			'audit',
			[
				'actor_id'    => function_exists('get_current_user_id') ? (int) get_current_user_id() : 0,
				'event'       => $event,
				'status'      => 'ok',
				'object_type' => 'brain',
				'object_id'   => 'identity',
				'meta'        => $meta,
			]
		);
	}
}
