<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Ledger;

/**
 * #1264: just enough CBOR (RFC 8949) to read what a passkey sends: the
 * WebAuthn attestation object and the COSE public key inside it.
 *
 * Maps, arrays, byte and text strings (both come back as PHP strings),
 * unsigned and negative integers, floats, true, false and null.
 * Indefinite lengths and tags are refused: authenticators do not use
 * them for these structures.
 *
 * Pure: no WordPress calls.
 */
final class Cbor {

	private const MAX_DEPTH = 16;

	/**
	 * Decodes one item that must fill all of $data.
	 *
	 * @return mixed
	 */
	public static function decode(string $data) {
		$offset = 0;
		$value  = self::decodeAt($data, $offset);
		if ($offset !== strlen($data)) {
			throw new \UnexpectedValueException('CBOR: bytes left over after the item.');
		}

		return $value;
	}

	/**
	 * Decodes the item at $offset and moves $offset past it, so a caller
	 * can read what follows (the COSE key is followed by extensions).
	 *
	 * @return mixed
	 */
	public static function decodeAt(string $data, int &$offset) {
		return self::item($data, $offset, 0);
	}

	/**
	 * @return mixed
	 */
	private static function item(string $data, int &$offset, int $depth) {
		if ($depth > self::MAX_DEPTH) {
			throw new \UnexpectedValueException('CBOR: nested too deep.');
		}

		$first = ord(self::take($data, $offset, 1));
		$major = $first >> 5;
		$info  = $first & 0x1f;

		if ($major === 7) {
			return self::simple($data, $offset, $info);
		}

		$arg = self::argument($data, $offset, $info);

		switch ($major) {
			case 0:
				return $arg;
			case 1:
				return -1 - $arg;
			case 2:
			case 3:
				return self::take($data, $offset, $arg);
			case 4:
				$list = [];
				for ($i = 0; $i < $arg; $i++) {
					$list[] = self::item($data, $offset, $depth + 1);
				}

				return $list;
			case 5:
				$map = [];
				for ($i = 0; $i < $arg; $i++) {
					$key = self::item($data, $offset, $depth + 1);
					if (! is_int($key) && ! is_string($key)) {
						throw new \UnexpectedValueException('CBOR: map keys must be integers or strings.');
					}
					$map[ $key ] = self::item($data, $offset, $depth + 1);
				}

				return $map;
			default:
				throw new \UnexpectedValueException('CBOR: tags are not supported.');
		}
	}

	private static function argument(string $data, int &$offset, int $info): int {
		if ($info < 24) {
			return $info;
		}

		switch ($info) {
			case 24:
				return ord(self::take($data, $offset, 1));
			case 25:
				return (int) unpack('n', self::take($data, $offset, 2))[1];
			case 26:
				return (int) unpack('N', self::take($data, $offset, 4))[1];
			case 27:
				$bytes = self::take($data, $offset, 8);
				if ((ord($bytes[0]) & 0x80) !== 0) {
					throw new \UnexpectedValueException('CBOR: integer too large.');
				}

				return (int) unpack('J', $bytes)[1];
			default:
				throw new \UnexpectedValueException('CBOR: indefinite lengths are not supported.');
		}
	}

	/**
	 * @return bool|float|null
	 */
	private static function simple(string $data, int &$offset, int $info) {
		switch ($info) {
			case 20:
				return false;
			case 21:
				return true;
			case 22:
			case 23:
				return null;
			case 25:
				return self::half((int) unpack('n', self::take($data, $offset, 2))[1]);
			case 26:
				return (float) unpack('G', self::take($data, $offset, 4))[1];
			case 27:
				return (float) unpack('E', self::take($data, $offset, 8))[1];
			default:
				throw new \UnexpectedValueException('CBOR: unsupported simple value.');
		}
	}

	private static function half(int $bits): float {
		$exp  = ($bits >> 10) & 0x1f;
		$mant = $bits & 0x3ff;
		if ($exp === 0) {
			$value = $mant * 2 ** -24;
		} elseif ($exp === 31) {
			$value = $mant === 0 ? INF : NAN;
		} else {
			$value = ($mant + 1024) * 2 ** ($exp - 25);
		}

		return ($bits & 0x8000) !== 0 ? -$value : $value;
	}

	private static function take(string $data, int &$offset, int $length): string {
		if ($length < 0 || $offset + $length > strlen($data)) {
			throw new \UnexpectedValueException('CBOR: the data ends too soon.');
		}

		$out     = substr($data, $offset, $length);
		$offset += $length;

		return $out;
	}
}
