<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Ledger;

/**
 * #1264: COSE public keys (RFC 9053) as a passkey sends them, turned into
 * SubjectPublicKeyInfo DER, the form openssl and every outside verifier
 * read. Three kinds, the ones the registration asks for:
 *
 *   alg  -8  Ed25519  (OKP, crv 6)
 *   alg  -7  ES256    (EC2, crv 1 = P-256)
 *   alg -257 RS256    (RSA)
 *
 * Also checks a WebAuthn signature against such a key. Pure: no
 * WordPress calls.
 */
final class Cose {

	public const ALG_EDDSA = -8;

	public const ALG_ES256 = -7;

	public const ALG_RS256 = -257;

	public const ALGS = [self::ALG_EDDSA, self::ALG_ES256, self::ALG_RS256];

	/** OID 1.2.840.10045.2.1 (id-ecPublicKey). */
	private const OID_EC = "\x2a\x86\x48\xce\x3d\x02\x01";

	/** OID 1.2.840.10045.3.1.7 (prime256v1). */
	private const OID_P256 = "\x2a\x86\x48\xce\x3d\x03\x01\x07";

	/** OID 1.2.840.113549.1.1.1 (rsaEncryption). */
	private const OID_RSA = "\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01";

	/** OID 1.3.101.112 (Ed25519). */
	private const OID_ED25519 = "\x2b\x65\x70";

	/**
	 * @param array<int|string, mixed> $key a decoded COSE_Key map
	 * @return array{alg:int, der:string}
	 */
	public static function toSpki(array $key): array {
		$kty = $key[1] ?? null;
		$alg = $key[3] ?? null;

		if ($kty === 2 && $alg === self::ALG_ES256) {
			$x = $key[-2] ?? null;
			$y = $key[-3] ?? null;
			if (($key[-1] ?? null) !== 1 || ! is_string($x) || ! is_string($y) || strlen($x) !== 32 || strlen($y) !== 32) {
				throw new \UnexpectedValueException('This passkey uses an EC key that is not P-256.');
			}

			$der = self::seq(self::seq(Der::tlv(0x06, self::OID_EC) . Der::tlv(0x06, self::OID_P256)) . Der::tlv(0x03, "\x00\x04" . $x . $y));

			return ['alg' => self::ALG_ES256, 'der' => $der];
		}

		if ($kty === 3 && $alg === self::ALG_RS256) {
			$n = $key[-1] ?? null;
			$e = $key[-2] ?? null;
			if (! is_string($n) || ! is_string($e) || strlen(ltrim($n, "\x00")) < 256 || ltrim($e, "\x00") === '') {
				throw new \UnexpectedValueException('This passkey uses an RSA key shorter than 2048 bits.');
			}

			$rsa = self::seq(self::integer($n) . self::integer($e));
			$der = self::seq(self::seq(Der::tlv(0x06, self::OID_RSA) . "\x05\x00") . Der::tlv(0x03, "\x00" . $rsa));

			return ['alg' => self::ALG_RS256, 'der' => $der];
		}

		if ($kty === 1 && $alg === self::ALG_EDDSA) {
			$x = $key[-2] ?? null;
			if (($key[-1] ?? null) !== 6 || ! is_string($x) || strlen($x) !== 32) {
				throw new \UnexpectedValueException('This passkey uses an OKP key that is not Ed25519.');
			}

			$der = self::seq(self::seq(Der::tlv(0x06, self::OID_ED25519)) . Der::tlv(0x03, "\x00" . $x));

			return ['alg' => self::ALG_EDDSA, 'der' => $der];
		}

		throw new \UnexpectedValueException('This passkey uses a key type TomaTío does not accept (Ed25519, ES256 or RS256 only).');
	}

	public static function pem(string $der): string {
		return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
	}

	/**
	 * Checks $signature over $message with a key from toSpki(). ES256
	 * signatures are DER (as WebAuthn sends them), Ed25519 ones are 64 raw
	 * bytes.
	 */
	public static function verify(int $alg, string $spkiDer, string $message, string $signature): bool {
		if ($alg === self::ALG_EDDSA) {
			$prefix = self::seq(self::seq(Der::tlv(0x06, self::OID_ED25519)) . Der::tlv(0x03, "\x00" . str_repeat("\x00", 32)));
			if (strlen($spkiDer) !== strlen($prefix) || strncmp($spkiDer, $prefix, strlen($prefix) - 32) !== 0 || strlen($signature) !== 64) {
				return false;
			}
			if (! function_exists('sodium_crypto_sign_verify_detached')) {
				return false;
			}

			try {
				return sodium_crypto_sign_verify_detached($signature, $message, substr($spkiDer, -32));
			} catch (\Throwable $e) {
				return false;
			}
		}

		if ($alg !== self::ALG_ES256 && $alg !== self::ALG_RS256) {
			return false;
		}

		$key = openssl_pkey_get_public(self::pem($spkiDer));
		if ($key === false) {
			return false;
		}

		return openssl_verify($message, $signature, $key, OPENSSL_ALGO_SHA256) === 1;
	}

	private static function seq(string $content): string {
		return Der::tlv(0x30, $content);
	}

	/** A positive DER INTEGER from big-endian unsigned bytes. */
	private static function integer(string $bytes): string {
		$bytes = ltrim($bytes, "\x00");
		if ($bytes === '') {
			$bytes = "\x00";
		} elseif ((ord($bytes[0]) & 0x80) !== 0) {
			$bytes = "\x00" . $bytes;
		}

		return Der::tlv(0x02, $bytes);
	}
}
