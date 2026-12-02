<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Ledger;

/**
 * #1264: the brain's Ed25519 key for the ledger. Every batch seal is signed
 * with it, so a seal can be shown to come from this brain to someone who
 * holds only its public key; the timestamps (RFC 3161, OpenTimestamps)
 * still carry the proof of time.
 *
 *   signature = Ed25519( "tomatio-ledger-seal-v1" 0x00 || seal (32 bytes) )
 *
 * Evidence bundles are signed the same way under their own domain
 * ("tomatio-ledger-evidence-v1"). The secret key lives in the option
 * `ab_ledger_signing_key` (autoload no) and never leaves the brain: it is
 * outside backups (which dump ab_* tables) and exports. A brain restored
 * elsewhere makes a new key; each batch keeps the public key that signed
 * it, and earlier public keys stay listed, so old seals keep verifying.
 *
 * Needs libsodium (PHP's sodium extension). Without it nothing is signed
 * and available() says so.
 */
final class BrainKey {

	public const OPTION = 'ab_ledger_signing_key';

	public const SEAL_DOMAIN = "tomatio-ledger-seal-v1\x00";

	public const EVIDENCE_DOMAIN = "tomatio-ledger-evidence-v1\x00";

	/** @var array{secret:string, public:string, retired:array<int, string>}|null */
	private static ?array $cache = null;

	public static function available(): bool {
		return function_exists('sodium_crypto_sign_keypair') && function_exists('sodium_crypto_sign_detached');
	}

	public static function publicKeyHex(): string {
		$key = self::load();

		return $key === null ? '' : $key['public'];
	}

	/**
	 * Public keys this brain has signed with, current first.
	 *
	 * @return array<int, string> hex
	 */
	public static function knownKeys(): array {
		$key = self::load();

		return $key === null ? [] : array_values(array_unique(array_merge([$key['public']], $key['retired'])));
	}

	/**
	 * Signs a seal. Returns base64, or '' when libsodium is missing.
	 */
	public static function sign(string $sealHex): string {
		return self::signWithDomain(self::SEAL_DOMAIN, $sealHex);
	}

	public static function signEvidence(string $sha256Hex): string {
		return self::signWithDomain(self::EVIDENCE_DOMAIN, $sha256Hex);
	}

	public static function verify(string $sealHex, string $sigB64, string $pubHex): bool {
		return self::verifyWithDomain(self::SEAL_DOMAIN, $sealHex, $sigB64, $pubHex);
	}

	public static function verifyEvidence(string $sha256Hex, string $sigB64, string $pubHex): bool {
		return self::verifyWithDomain(self::EVIDENCE_DOMAIN, $sha256Hex, $sigB64, $pubHex);
	}

	/**
	 * Replaces the key; the old public key stays known. For a key that may
	 * have leaked.
	 */
	public static function rotate(): string {
		$old = self::load();
		self::$cache = null;
		$new = self::generate($old === null ? [] : array_merge([$old['public']], $old['retired']));

		return $new === null ? '' : $new['public'];
	}

	public static function reset(): void {
		self::$cache = null;
	}

	private static function signWithDomain(string $domain, string $hashHex): string {
		$key = self::load();
		$raw = hex2bin($hashHex);
		if ($key === null || $raw === false || strlen($raw) !== 32) {
			return '';
		}

		return base64_encode(sodium_crypto_sign_detached($domain . $raw, (string) hex2bin($key['secret'])));
	}

	private static function verifyWithDomain(string $domain, string $hashHex, string $sigB64, string $pubHex): bool {
		if (! self::available()) {
			return false;
		}

		$raw = hex2bin($hashHex);
		$sig = base64_decode($sigB64, true);
		$pub = strlen($pubHex) === 64 && ctype_xdigit($pubHex) ? hex2bin($pubHex) : false;
		if ($raw === false || strlen($raw) !== 32 || $sig === false || strlen($sig) !== 64 || $pub === false) {
			return false;
		}

		try {
			return sodium_crypto_sign_verify_detached($sig, $domain . $raw, $pub);
		} catch (\SodiumException $e) {
			return false;
		}
	}

	/**
	 * @return array{secret:string, public:string, retired:array<int, string>}|null
	 */
	private static function load(): ?array {
		if (self::$cache !== null) {
			return self::$cache;
		}
		if (! self::available()) {
			return null;
		}

		$stored = get_option(self::OPTION, null);
		if (is_array($stored) && is_string($stored['secret'] ?? null) && is_string($stored['public'] ?? null) && strlen($stored['secret']) === 128) {
			$retired     = is_array($stored['retired'] ?? null) ? array_values(array_filter($stored['retired'], 'is_string')) : [];
			self::$cache = ['secret' => $stored['secret'], 'public' => $stored['public'], 'retired' => $retired];

			return self::$cache;
		}

		return self::generate([]);
	}

	/**
	 * @param array<int, string> $retired
	 * @return array{secret:string, public:string, retired:array<int, string>}|null
	 */
	private static function generate(array $retired): ?array {
		if (! self::available()) {
			return null;
		}

		$pair  = sodium_crypto_sign_keypair();
		$value = [
			'secret'  => bin2hex(sodium_crypto_sign_secretkey($pair)),
			'public'  => bin2hex(sodium_crypto_sign_publickey($pair)),
			'retired' => array_slice(array_values(array_unique($retired)), 0, 16),
		];

		if ($retired !== []) {
			update_option(self::OPTION, $value, false);
		} elseif (! add_option(self::OPTION, $value, '', false)) {
			// Another request may have made the key a moment ago: keep the
			// first one when it is whole, else replace what is there.
			$stored = get_option(self::OPTION, null);
			if (is_array($stored) && is_string($stored['secret'] ?? null) && is_string($stored['public'] ?? null) && strlen($stored['secret']) === 128) {
				$value = ['secret' => $stored['secret'], 'public' => $stored['public'], 'retired' => is_array($stored['retired'] ?? null) ? array_values(array_filter($stored['retired'], 'is_string')) : []];
			} else {
				update_option(self::OPTION, $value, false);
			}
		}

		self::$cache = $value;

		return $value;
	}
}
