<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Ledger;

/**
 * #1262: Merkle tree hashing as in RFC 6962 (Certificate Transparency),
 * section 2.1, over leaf hashes the ledger has already computed
 * (leaf = SHA-256(0x00 || leaf input)).
 *
 *   MTH({d0})      = d0 (the leaf hash itself)
 *   MTH(D[n])      = SHA-256(0x01 || MTH(D[0:k]) || MTH(D[k:n])),
 *                    k = the largest power of two smaller than n
 *
 * proof() returns the audit path of RFC 6962 section 2.1.1 and
 * verifyProof() checks one, so a single entry can be shown to be in a
 * sealed batch without revealing any other entry.
 *
 * Hashes go in and out as lowercase hex. Pure: no WordPress calls.
 */
final class Merkle {

	/**
	 * @param array<int, string> $leafHashes hex, in entry order
	 */
	public static function root(array $leafHashes): string {
		$leaves = array_values($leafHashes);
		if ($leaves === []) {
			throw new \InvalidArgumentException('A Merkle tree needs at least one leaf.');
		}

		return bin2hex(self::mth(array_map([self::class, 'raw'], $leaves)));
	}

	/**
	 * Audit path for the leaf at $index (0-based), nearest sibling first.
	 *
	 * @param array<int, string> $leafHashes hex, in entry order
	 * @return array<int, string> hex
	 */
	public static function proof(array $leafHashes, int $index): array {
		$leaves = array_map([self::class, 'raw'], array_values($leafHashes));
		if ($index < 0 || $index >= count($leaves)) {
			throw new \OutOfRangeException('Leaf index outside the tree.');
		}

		return array_map('bin2hex', self::path($index, $leaves));
	}

	/**
	 * RFC 9162 section 2.1.3.2: recompute the root from one leaf and its
	 * audit path.
	 *
	 * @param array<int, string> $path hex, nearest sibling first
	 */
	public static function verifyProof(string $leafHash, int $index, int $treeSize, array $path, string $root): bool {
		if ($index < 0 || $index >= $treeSize) {
			return false;
		}

		$fn = $index;
		$sn = $treeSize - 1;
		$r  = self::raw($leafHash);

		foreach ($path as $siblingHex) {
			$p = self::raw($siblingHex);
			if ($sn === 0) {
				return false;
			}
			if (($fn & 1) === 1 || $fn === $sn) {
				$r = self::node($p, $r);
				if (($fn & 1) === 0) {
					while ($fn !== 0 && ($fn & 1) === 0) {
						$fn >>= 1;
						$sn >>= 1;
					}
				}
			} else {
				$r = self::node($r, $p);
			}
			$fn >>= 1;
			$sn >>= 1;
		}

		return $sn === 0 && hash_equals(self::raw($root), $r);
	}

	/**
	 * @param array<int, string> $leaves raw
	 */
	private static function mth(array $leaves): string {
		$n = count($leaves);
		if ($n === 1) {
			return $leaves[0];
		}

		$k = self::split($n);

		return self::node(self::mth(array_slice($leaves, 0, $k)), self::mth(array_slice($leaves, $k)));
	}

	/**
	 * @param array<int, string> $leaves raw
	 * @return array<int, string> raw
	 */
	private static function path(int $m, array $leaves): array {
		$n = count($leaves);
		if ($n === 1) {
			return [];
		}

		$k = self::split($n);
		if ($m < $k) {
			return array_merge(self::path($m, array_slice($leaves, 0, $k)), [self::mth(array_slice($leaves, $k))]);
		}

		return array_merge(self::path($m - $k, array_slice($leaves, $k)), [self::mth(array_slice($leaves, 0, $k))]);
	}

	private static function split(int $n): int {
		$k = 1;
		while (($k << 1) < $n) {
			$k <<= 1;
		}

		return $k;
	}

	private static function node(string $left, string $right): string {
		return hash('sha256', "\x01" . $left . $right, true);
	}

	private static function raw(string $hex): string {
		if (strlen($hex) !== 64 || ! ctype_xdigit($hex)) {
			throw new \InvalidArgumentException('Expected a 64-character hex SHA-256 hash.');
		}

		return (string) hex2bin(strtolower($hex));
	}
}
