<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Ledger;

use AgentBrain\Core\BrainIdentity;

/**
 * #1264: the ledger signs with the brain's Ed25519 key. Every batch seal is
 * signed, so a seal can be shown to come from this brain to someone who
 * holds only its public key; the timestamps (RFC 3161, OpenTimestamps)
 * still carry the proof of time.
 *
 *   signature = Ed25519( "tomatio-ledger-seal-v1" 0x00 || seal (32 bytes) )
 *
 * Evidence bundles are signed the same way under their own domain
 * ("tomatio-ledger-evidence-v1").
 *
 * Since #1310 the key is the brain's one identity key (Core\BrainIdentity),
 * which also signs exports: the ledger's own key of before was adopted as
 * that identity, so earlier seals keep verifying, and it is now stored
 * sealed. The signed bytes did not change. Each batch keeps the public key
 * that signed it, and earlier public keys stay listed.
 *
 * Needs libsodium (PHP's sodium extension). Without it, or while the key
 * cannot be opened, nothing is signed and available() says so.
 */
final class BrainKey {

	/** Where the key lives; tests clear it for a fresh key. */
	public const OPTION = BrainIdentity::OPTION;

	public const SEAL_DOMAIN = 'tomatio-ledger-seal-v1';

	public const EVIDENCE_DOMAIN = 'tomatio-ledger-evidence-v1';

	/** Whether seals can be signed now: libsodium is there and the key opens. */
	public static function available(): bool {
		return BrainIdentity::available() && BrainIdentity::usable();
	}

	public static function publicKeyHex(): string {
		return BrainIdentity::publicKeyHex();
	}

	/**
	 * Public keys this brain has signed with, current first.
	 *
	 * @return array<int, string> hex
	 */
	public static function knownKeys(): array {
		$keys = [];
		foreach (BrainIdentity::keys() as $key) {
			$keys[] = $key['public'];
		}

		return array_values(array_unique($keys));
	}

	/**
	 * Signs a seal. Returns base64, or '' when the brain cannot sign.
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
	 * Replaces the brain's key; the old public key stays known. For a key
	 * that may have leaked. Exports are signed with the same key, so they
	 * take the new one too.
	 */
	public static function rotate(): string {
		return BrainIdentity::rotate();
	}

	public static function reset(): void {
		BrainIdentity::reset();
	}

	private static function signWithDomain(string $domain, string $hashHex): string {
		$raw = strlen($hashHex) === 64 && ctype_xdigit($hashHex) ? hex2bin($hashHex) : false;
		if ($raw === false) {
			return '';
		}

		$signature = BrainIdentity::sign($domain, $raw);

		return $signature === '' ? '' : base64_encode($signature);
	}

	private static function verifyWithDomain(string $domain, string $hashHex, string $sigB64, string $pubHex): bool {
		$raw = strlen($hashHex) === 64 && ctype_xdigit($hashHex) ? hex2bin($hashHex) : false;
		$sig = base64_decode($sigB64, true);
		$pub = strlen($pubHex) === 64 && ctype_xdigit($pubHex) ? hex2bin($pubHex) : false;
		if ($raw === false || $sig === false || $pub === false) {
			return false;
		}

		return BrainIdentity::verify($domain, $raw, $sig, $pub);
	}
}
