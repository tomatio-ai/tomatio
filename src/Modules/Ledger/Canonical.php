<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Ledger;

/**
 * #1262: the one byte form every ledger hash is taken over, so an outside
 * verifier gets the same bytes from the same data.
 *
 * Canonical JSON here means: object keys sorted by byte order at every
 * depth, lists kept in order, no whitespace, slashes and Unicode written
 * as is (JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), floats as PHP's
 * json_encode writes them. An empty array is written as a list ([]).
 *
 * Large strings (an uploaded file in base64, a long HTML page) are not
 * copied into the ledger: reduce() replaces any string longer than
 * MAX_STRING_BYTES with {"_ledger_digest": {"sha256": ..., "bytes": n}},
 * which commits to the exact value without storing it twice.
 *
 * Pure: no WordPress calls.
 */
final class Canonical {

	public const MAX_STRING_BYTES = 65536;

	public const DIGEST_KEY = '_ledger_digest';

	/**
	 * @param mixed $value
	 */
	public static function encode($value): string {
		$encoded = json_encode(self::sort($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE);

		return $encoded === false ? 'null' : $encoded;
	}

	/**
	 * @param mixed $value
	 * @return mixed
	 */
	public static function reduce($value, int $maxBytes = self::MAX_STRING_BYTES) {
		if (is_string($value)) {
			if (strlen($value) > $maxBytes) {
				return [self::DIGEST_KEY => ['sha256' => hash('sha256', $value), 'bytes' => strlen($value)]];
			}

			return $value;
		}

		if (is_object($value)) {
			$value = get_object_vars($value);
		}

		if (! is_array($value)) {
			return is_scalar($value) || $value === null ? $value : null;
		}

		$out = [];
		foreach ($value as $key => $item) {
			$out[$key] = self::reduce($item, $maxBytes);
		}

		return $out;
	}

	/**
	 * @param mixed $value
	 * @return mixed
	 */
	private static function sort($value) {
		if (is_object($value)) {
			$value = get_object_vars($value);
		}

		if (! is_array($value)) {
			return $value;
		}

		if ($value === [] || array_is_list($value)) {
			return array_map([self::class, 'sort'], $value);
		}

		$sorted = [];
		foreach ($value as $key => $item) {
			$sorted[(string) $key] = self::sort($item);
		}
		ksort($sorted, SORT_STRING);

		return (object) $sorted;
	}
}
