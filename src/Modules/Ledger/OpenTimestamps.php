<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Ledger;

/**
 * #1262: OpenTimestamps (https://opentimestamps.org) proofs for batch
 * seals. A calendar server takes a 32-byte digest at POST /digest and
 * answers with a serialized timestamp: the operations that lead from the
 * digest to its pending Bitcoin commitment. Wrapped in the detached
 * timestamp file header below, that answer is a standard `.ots` file:
 *
 *   magic   "\x00OpenTimestamps\x00\x00Proof\x00\xbf\x89\xe2\xe8\x84\xe8\x92\x94"
 *   version 0x01
 *   op      0x08 (SHA-256: the "file" is the seal's preimage)
 *   digest  32 bytes (the seal)
 *   ...     the calendar's answer
 *
 * Within a few hours the calendar's commitment is in a Bitcoin block;
 * `ots upgrade` then completes the file and `ots verify -d <seal>` checks
 * it, with no help from this brain. No coins, wallet or account are
 * involved, and only the seal (a hash) leaves the brain.
 *
 * Pure apart from send(), which takes the HTTP call as a callable so tests
 * never reach the network.
 */
final class OpenTimestamps {

	public const MAGIC = "\x00OpenTimestamps\x00\x00Proof\x00\xbf\x89\xe2\xe8\x84\xe8\x92\x94";

	public const MAJOR_VERSION = "\x01";

	public const OP_SHA256 = "\x08";

	public static function detachedFile(string $digestHex, string $calendarAnswer): string {
		$digest = hex2bin($digestHex);
		if ($digest === false || strlen($digest) !== 32) {
			throw new \InvalidArgumentException('The digest to stamp is a SHA-256 hash in hex.');
		}
		if ($calendarAnswer === '') {
			throw new \InvalidArgumentException('The calendar sent an empty answer.');
		}

		return self::MAGIC . self::MAJOR_VERSION . self::OP_SHA256 . $digest . $calendarAnswer;
	}

	/**
	 * The digest a detached `.ots` file commits to, in hex, or null when
	 * the bytes are not one written by detachedFile().
	 */
	public static function digestOf(string $file): ?string {
		$prefix = self::MAGIC . self::MAJOR_VERSION . self::OP_SHA256;
		if (strlen($file) <= strlen($prefix) + 32 || ! str_starts_with($file, $prefix)) {
			return null;
		}

		return bin2hex(substr($file, strlen($prefix), 32));
	}
}
