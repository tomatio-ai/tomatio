<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Ledger;

/**
 * #1262: just enough DER (ITU-T X.690) to ask an RFC 3161 timestamp
 * authority for a token and read back what it says: the status, the hash
 * it stamped and the time. The token's signature is not checked here; an
 * outside verifier checks it with `openssl ts -verify` against the TSA's
 * certificate, which is the check that counts.
 *
 * Pure: no WordPress calls.
 */
final class Der {

	/** OID 2.16.840.1.101.3.4.2.1 (SHA-256), DER content bytes. */
	private const OID_SHA256 = "\x60\x86\x48\x01\x65\x03\x04\x02\x01";

	/** OID 1.2.840.113549.1.9.16.1.4 (id-ct-TSTInfo), DER content bytes. */
	private const OID_TSTINFO = "\x2a\x86\x48\x86\xf7\x0d\x01\x09\x10\x01\x04";

	/**
	 * TimeStampReq (RFC 3161 section 2.4.1): version 1, SHA-256 message
	 * imprint, a nonce, and certReq TRUE so the token carries the TSA's
	 * certificate and can be checked offline.
	 */
	public static function timeStampRequest(string $digestHex, string $nonce): string {
		$digest = hex2bin($digestHex);
		if ($digest === false || strlen($digest) !== 32) {
			throw new \InvalidArgumentException('The digest to stamp is a SHA-256 hash in hex.');
		}

		$algorithm = self::tlv(0x30, self::tlv(0x06, self::OID_SHA256) . self::tlv(0x05, ''));
		$imprint   = self::tlv(0x30, $algorithm . self::tlv(0x04, $digest));

		return self::tlv(0x30, self::tlv(0x02, "\x01") . $imprint . self::tlv(0x02, self::positiveInteger($nonce)) . self::tlv(0x01, "\xff"));
	}

	/**
	 * Reads a TimeStampResp (RFC 3161 section 2.4.2).
	 *
	 * @return array{status:int, imprint:?string, gen_time:?string, serial:?string}
	 *         status is the PKIStatus (0 granted, 1 granted with mods, 2+ refused);
	 *         imprint the stamped hash in hex; gen_time 'Y-m-d H:i:s' UTC.
	 */
	public static function readTimeStampResponse(string $der): array {
		$out = ['status' => -1, 'imprint' => null, 'gen_time' => null, 'serial' => null];

		$resp = self::children(self::content($der, 0, 0x30));
		if ($resp === [] || $resp[0]['tag'] !== 0x30) {
			throw new \UnexpectedValueException('Not a TimeStampResp.');
		}

		$statusInfo = self::children($resp[0]['value']);
		if ($statusInfo === [] || $statusInfo[0]['tag'] !== 0x02) {
			throw new \UnexpectedValueException('TimeStampResp without a status.');
		}
		$out['status'] = self::smallInteger($statusInfo[0]['value']);

		if (! isset($resp[1])) {
			return $out;
		}

		$tstInfo = self::findTstInfo($resp[1]['value']);
		if ($tstInfo === null) {
			throw new \UnexpectedValueException('Timestamp token without TSTInfo.');
		}

		// TSTInfo ::= SEQUENCE { version, policy, messageImprint, serialNumber, genTime, ... }
		$fields = self::children(self::content($tstInfo, 0, 0x30));
		if (count($fields) < 5 || $fields[2]['tag'] !== 0x30 || $fields[3]['tag'] !== 0x02 || $fields[4]['tag'] !== 0x18) {
			throw new \UnexpectedValueException('Malformed TSTInfo.');
		}

		$imprint = self::children($fields[2]['value']);
		if (count($imprint) === 2 && $imprint[1]['tag'] === 0x04) {
			$out['imprint'] = bin2hex($imprint[1]['value']);
		}
		$out['serial']   = bin2hex($fields[3]['value']);
		$out['gen_time'] = self::generalizedTime($fields[4]['value']);

		return $out;
	}

	/**
	 * ContentInfo { contentType signedData, [0] SignedData { version,
	 * digestAlgorithms, encapContentInfo { id-ct-TSTInfo, [0] OCTET STRING } ... } }
	 * Returns the TSTInfo DER.
	 */
	private static function findTstInfo(string $contentInfoBody): ?string {
		$contentInfo = self::children($contentInfoBody);
		if (count($contentInfo) < 2 || $contentInfo[1]['tag'] !== 0xa0) {
			return null;
		}

		$signedData = self::children($contentInfo[1]['value']);
		if ($signedData === [] || $signedData[0]['tag'] !== 0x30) {
			return null;
		}

		foreach (self::children($signedData[0]['value']) as $field) {
			if ($field['tag'] !== 0x30) {
				continue;
			}
			$encap = self::children($field['value']);
			if (count($encap) === 2 && $encap[0]['tag'] === 0x06 && $encap[0]['value'] === self::OID_TSTINFO && $encap[1]['tag'] === 0xa0) {
				$octets = self::children($encap[1]['value']);

				return ($octets !== [] && $octets[0]['tag'] === 0x04) ? $octets[0]['value'] : null;
			}
		}

		return null;
	}

	private static function generalizedTime(string $value): ?string {
		// YYYYMMDDHHMMSS[.fff]Z
		if (preg_match('/^(\d{4})(\d{2})(\d{2})(\d{2})(\d{2})(\d{2})(?:[.,]\d+)?Z$/', $value, $m) !== 1) {
			return null;
		}

		return sprintf('%s-%s-%s %s:%s:%s', $m[1], $m[2], $m[3], $m[4], $m[5], $m[6]);
	}

	private static function smallInteger(string $bytes): int {
		$n = 0;
		foreach (str_split($bytes) as $byte) {
			$n = ($n << 8) | ord($byte);
		}

		return $n;
	}

	/**
	 * DER INTEGER content for a non-negative number given as raw bytes:
	 * leading zero bytes dropped, one zero byte added back when the top bit
	 * is set.
	 */
	private static function positiveInteger(string $bytes): string {
		$bytes = ltrim($bytes, "\x00");
		if ($bytes === '') {
			return "\x00";
		}

		return (ord($bytes[0]) & 0x80) !== 0 ? "\x00" . $bytes : $bytes;
	}

	public static function tlv(int $tag, string $value): string {
		$len = strlen($value);
		if ($len < 0x80) {
			return chr($tag) . chr($len) . $value;
		}

		$lenBytes = ltrim(pack('N', $len), "\x00");

		return chr($tag) . chr(0x80 | strlen($lenBytes)) . $lenBytes . $value;
	}

	/**
	 * The value of the single TLV at $offset, which must have $tag.
	 */
	private static function content(string $der, int $offset, int $tag): string {
		$item = self::readAt($der, $offset);
		if ($item === null || $item['tag'] !== $tag) {
			throw new \UnexpectedValueException('Unexpected DER structure.');
		}

		return $item['value'];
	}

	/**
	 * @return array<int, array{tag:int, value:string}>
	 */
	private static function children(string $body): array {
		$out    = [];
		$offset = 0;
		$length = strlen($body);

		while ($offset < $length) {
			$item = self::readAt($body, $offset);
			if ($item === null) {
				throw new \UnexpectedValueException('Truncated DER.');
			}
			$out[]  = ['tag' => $item['tag'], 'value' => $item['value']];
			$offset = $item['next'];
		}

		return $out;
	}

	/**
	 * @return array{tag:int, value:string, next:int}|null
	 */
	private static function readAt(string $der, int $offset): ?array {
		$total = strlen($der);
		if ($offset + 2 > $total) {
			return null;
		}

		$tag = ord($der[$offset]);
		if (($tag & 0x1f) === 0x1f) {
			return null; // High tag numbers never occur in these structures.
		}

		$len = ord($der[$offset + 1]);
		$pos = $offset + 2;
		if (($len & 0x80) !== 0) {
			$count = $len & 0x7f;
			if ($count === 0 || $count > 4 || $pos + $count > $total) {
				return null;
			}
			$len = 0;
			for ($i = 0; $i < $count; $i++) {
				$len = ($len << 8) | ord($der[$pos + $i]);
			}
			$pos += $count;
		}

		if ($pos + $len > $total) {
			return null;
		}

		return ['tag' => $tag, 'value' => substr($der, $pos, $len), 'next' => $pos + $len];
	}
}
