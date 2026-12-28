<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Ledger;

/**
 * #1262: the three hashes of the ledger, written out so anyone can redo
 * them from an export with nothing but SHA-256 and canonical JSON
 * (Canonical::encode()).
 *
 *  content = SHA-256( "tomatio-ledger-content-v1" 0x00 || salt (32 bytes) || canonical(data) )
 *            The salt is random per entry, so content that is short or
 *            guessable (a title, a yes/no verdict) cannot be found by
 *            trying values. Forget deletes the salt and the data and keeps
 *            this hash: the chain still verifies, the content is gone.
 *
 *  leaf    = SHA-256( 0x00 || canonical(header + {"content": content}) )
 *            The header is what stays readable after an erasure: when,
 *            which kind of write, who, on whose behalf, which object.
 *
 *  seal    = SHA-256( 0x02 || canonical(batch header) )
 *            The batch header holds the batch's sequence number, the
 *            previous batch's seal, the Merkle root of its leaves
 *            (Merkle::root(), RFC 6962), the entry count and range and
 *            the time it was sealed. The seal is what goes to the
 *            timestamp authority and to OpenTimestamps.
 *
 * 0x00 and 0x01 are RFC 6962's leaf and node prefixes; 0x02 keeps a seal
 * from ever being read as either. Pure: no WordPress calls.
 */
final class Hashing {

	public const VERSION = 1;

	public const CONTENT_DOMAIN = "tomatio-ledger-content-v1\x00";

	public const GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';

	/**
	 * @param mixed $data
	 */
	public static function content(string $saltHex, $data): string {
		return self::contentOfJson($saltHex, Canonical::encode($data));
	}

	/**
	 * The content hash over data already in canonical JSON, byte for byte
	 * as stored (what a verifier should use: no decode and re-encode).
	 */
	public static function contentOfJson(string $saltHex, string $canonicalJson): string {
		return hash('sha256', self::CONTENT_DOMAIN . self::raw($saltHex) . $canonicalJson);
	}

	/**
	 * @param array<string, mixed> $header
	 */
	public static function leaf(array $header, string $contentHash): string {
		return hash('sha256', "\x00" . self::leafInput($header, $contentHash));
	}

	/**
	 * The exact bytes the leaf hash covers, for an export or a proof.
	 *
	 * @param array<string, mixed> $header
	 */
	public static function leafInput(array $header, string $contentHash): string {
		$header['content'] = strtolower($contentHash);

		return Canonical::encode($header);
	}

	/**
	 * @param array<string, mixed> $batchHeader
	 */
	public static function seal(array $batchHeader): string {
		return hash('sha256', "\x02" . Canonical::encode($batchHeader));
	}

	public static function newSalt(): string {
		return bin2hex(random_bytes(32));
	}

	public static function isHash(?string $value): bool {
		return is_string($value) && strlen($value) === 64 && ctype_xdigit($value);
	}

	private static function raw(string $hex): string {
		if (! self::isHash($hex)) {
			throw new \InvalidArgumentException('A salt is 32 bytes in hex.');
		}

		return (string) hex2bin(strtolower($hex));
	}
}
