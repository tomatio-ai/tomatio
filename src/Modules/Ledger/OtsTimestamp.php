<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Ledger;

/**
 * #1264: reads and writes OpenTimestamps timestamps (the format of
 * python-opentimestamps, `opentimestamps/core/timestamp.py`), enough to
 * upgrade a pending proof into a complete one.
 *
 * A timestamp is a tree. Each node holds a message, the attestations made
 * about that message, and operations that lead to child nodes:
 *
 *   node    = ( 0xff item )* item
 *   item    = 0x00 attestation | op node
 *   op      = 0x02 sha1 | 0x03 ripemd160 | 0x08 sha256 | 0x67 keccak256
 *           | 0xf0 append <varbytes> | 0xf1 prepend <varbytes>
 *           | 0xf2 reverse | 0xf3 hexlify
 *   attestation = <8-byte tag> <varbytes payload>
 *     pending  83 df e3 0d 2e f9 0c 8e, payload = varbytes(calendar URI)
 *     bitcoin  05 88 96 0d 73 d7 19 01, payload = varuint(block height)
 *
 * Keccak-256 is not in PHP's hash(); a file using it is read but its
 * branch is left alone. Pure: no WordPress calls.
 */
final class OtsTimestamp {

	public const TAG_PENDING = "\x83\xdf\xe3\x0d\x2e\xf9\x0c\x8e";

	public const TAG_BITCOIN = "\x05\x88\x96\x0d\x73\xd7\x19\x01";

	private const MAX_DEPTH = 256;

	/**
	 * A node: ['msg' => raw bytes, 'attestations' => [['tag' => 8 bytes, 'payload' => bytes]], 'ops' => [['op' => tag byte, 'arg' => bytes, 'child' => node]]]
	 *
	 * @var array<string, mixed>
	 */
	public array $root;

	/**
	 * @param array<string, mixed> $root
	 */
	private function __construct(array $root) {
		$this->root = $root;
	}

	/**
	 * Reads a detached `.ots` file (OpenTimestamps::detachedFile()).
	 */
	public static function fromDetachedFile(string $file): self {
		$digestHex = OpenTimestamps::digestOf($file);
		if ($digestHex === null) {
			throw new \UnexpectedValueException('Not a detached OpenTimestamps file for SHA-256.');
		}

		$offset = strlen(OpenTimestamps::MAGIC) + 2 + 32;
		$ts     = self::read(substr($file, $offset), (string) hex2bin($digestHex));

		return $ts;
	}

	/**
	 * Reads a serialized timestamp for $msg (what a calendar answers).
	 */
	public static function read(string $bytes, string $msg): self {
		$pos  = 0;
		$node = self::readNode($bytes, $pos, $msg, 0);
		if ($pos !== strlen($bytes)) {
			throw new \UnexpectedValueException('Trailing bytes after the timestamp.');
		}

		return new self($node);
	}

	public function serialize(): string {
		return self::writeNode($this->root);
	}

	public function toDetachedFile(): string {
		return OpenTimestamps::detachedFile(bin2hex((string) $this->root['msg']), $this->serialize());
	}

	/**
	 * Every pending attestation: the calendar URI and the message (hex) it
	 * is waiting on.
	 *
	 * @return array<int, array{uri:string, msg:string}>
	 */
	public function pending(): array {
		$out = [];
		self::walk($this->root, static function (array $node) use (&$out): void {
			foreach ($node['attestations'] as $att) {
				if ($att['tag'] === self::TAG_PENDING) {
					$pos = 0;
					$uri = self::readVarbytes($att['payload'], $pos);
					$out[] = ['uri' => $uri, 'msg' => bin2hex((string) $node['msg'])];
				}
			}
		});

		return $out;
	}

	/**
	 * The lowest Bitcoin block height attested anywhere in the tree, with
	 * the message (hex) that block's Merkle root must equal, or null.
	 *
	 * @return array{height:int, msg:string}|null
	 */
	public function bitcoin(): ?array {
		$best = null;
		self::walk($this->root, static function (array $node) use (&$best): void {
			foreach ($node['attestations'] as $att) {
				if ($att['tag'] === self::TAG_BITCOIN) {
					$pos    = 0;
					$height = self::readVaruint($att['payload'], $pos);
					if ($best === null || $height < $best['height']) {
						$best = ['height' => $height, 'msg' => bin2hex((string) $node['msg'])];
					}
				}
			}
		});

		return $best;
	}

	/**
	 * Grafts a calendar's answer for $msgHex onto every node holding that
	 * message, as `ots upgrade` does. Returns how many nodes were found.
	 */
	public function merge(string $msgHex, self $upgrade): int {
		$msg   = (string) hex2bin($msgHex);
		$count = 0;
		$this->root = self::mergeInto($this->root, $msg, $upgrade->root, $count, 0);

		return $count;
	}

	/**
	 * @param array<string, mixed> $node
	 * @param array<string, mixed> $add
	 * @return array<string, mixed>
	 */
	private static function mergeInto(array $node, string $msg, array $add, int &$count, int $depth): array {
		if ($depth > self::MAX_DEPTH) {
			return $node;
		}

		if (hash_equals((string) $node['msg'], $msg)) {
			$count++;
			foreach ($add['attestations'] as $att) {
				if (! in_array($att, $node['attestations'], true)) {
					$node['attestations'][] = $att;
				}
			}
			foreach ($add['ops'] as $op) {
				$node['ops'][] = $op;
			}

			return $node;
		}

		foreach ($node['ops'] as $i => $op) {
			$node['ops'][$i]['child'] = self::mergeInto($op['child'], $msg, $add, $count, $depth + 1);
		}

		return $node;
	}

	/**
	 * @param array<string, mixed> $node
	 */
	private static function walk(array $node, callable $visit, int $depth = 0): void {
		if ($depth > self::MAX_DEPTH) {
			return;
		}
		$visit($node);
		foreach ($node['ops'] as $op) {
			self::walk($op['child'], $visit, $depth + 1);
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function readNode(string $bytes, int &$pos, string $msg, int $depth): array {
		if ($depth > self::MAX_DEPTH) {
			throw new \UnexpectedValueException('Timestamp too deep.');
		}

		$node = ['msg' => $msg, 'attestations' => [], 'ops' => []];
		$tag  = self::readByte($bytes, $pos);
		while ($tag === 0xff) {
			self::readItem($bytes, $pos, self::readByte($bytes, $pos), $node, $depth);
			$tag = self::readByte($bytes, $pos);
		}
		self::readItem($bytes, $pos, $tag, $node, $depth);

		return $node;
	}

	/**
	 * @param array<string, mixed> $node
	 * @param-out array<string, mixed> $node
	 */
	private static function readItem(string $bytes, int &$pos, int $tag, array &$node, int $depth): void {
		if ($tag === 0x00) {
			$attTag  = self::readBytes($bytes, $pos, 8);
			$payload = self::readVarbytes($bytes, $pos);
			$node['attestations'][] = ['tag' => $attTag, 'payload' => $payload];

			return;
		}

		$arg = '';
		if ($tag === 0xf0 || $tag === 0xf1) {
			$arg = self::readVarbytes($bytes, $pos);
		} elseif (! in_array($tag, [0x02, 0x03, 0x08, 0x67, 0xf2, 0xf3], true)) {
			throw new \UnexpectedValueException(sprintf('Unknown operation 0x%02x.', (int) $tag));
		}

		$result         = self::apply($tag, $arg, (string) $node['msg']);
		$node['ops'][]  = ['op' => $tag, 'arg' => $arg, 'child' => self::readNode($bytes, $pos, $result, $depth + 1)];
	}

	/**
	 * The message an operation turns $msg into. Keccak-256 is not
	 * available in PHP; its result is marked so nothing merges under it.
	 */
	public static function apply(int $op, string $arg, string $msg): string {
		switch ($op) {
			case 0x02:
				return hash('sha1', $msg, true);
			case 0x03:
				return hash('ripemd160', $msg, true);
			case 0x08:
				return hash('sha256', $msg, true);
			case 0x67:
				return "\x00keccak256-unsupported\x00" . hash('sha256', $msg, true);
			case 0xf0:
				return $msg . $arg;
			case 0xf1:
				return $arg . $msg;
			case 0xf2:
				return strrev($msg);
			case 0xf3:
				return bin2hex($msg);
		}

		throw new \UnexpectedValueException(sprintf('Unknown operation 0x%02x.', (int) $op));
	}

	/**
	 * @param array<string, mixed> $node
	 */
	private static function writeNode(array $node): string {
		$items = [];
		foreach ($node['attestations'] as $att) {
			$items[] = "\x00" . $att['tag'] . self::writeVarbytes((string) $att['payload']);
		}
		foreach ($node['ops'] as $op) {
			$arg     = ($op['op'] === 0xf0 || $op['op'] === 0xf1) ? self::writeVarbytes((string) $op['arg']) : '';
			$items[] = chr((int) $op['op']) . $arg . self::writeNode($op['child']);
		}
		if ($items === []) {
			throw new \UnexpectedValueException('A timestamp node needs an attestation or an operation.');
		}

		$last = array_pop($items);
		$out  = '';
		foreach ($items as $item) {
			$out .= "\xff" . $item;
		}

		return $out . $last;
	}

	private static function readByte(string $bytes, int &$pos): int {
		if ($pos >= strlen($bytes)) {
			throw new \UnexpectedValueException('Truncated timestamp.');
		}

		return ord($bytes[$pos++]);
	}

	private static function readBytes(string $bytes, int &$pos, int $n): string {
		if ($n < 0 || $pos + $n > strlen($bytes)) {
			throw new \UnexpectedValueException('Truncated timestamp.');
		}
		$out  = substr($bytes, $pos, $n);
		$pos += $n;

		return $out;
	}

	public static function readVaruint(string $bytes, int &$pos): int {
		$value = 0;
		$shift = 0;
		do {
			if ($shift > 56) {
				throw new \UnexpectedValueException('Varuint too long.');
			}
			$b      = self::readByte($bytes, $pos);
			$value |= ($b & 0x7f) << $shift;
			$shift += 7;
		} while (($b & 0x80) !== 0);

		return $value;
	}

	private static function readVarbytes(string $bytes, int &$pos): string {
		$len = self::readVaruint($bytes, $pos);
		if ($len > 65536) {
			throw new \UnexpectedValueException('Field too long.');
		}

		return self::readBytes($bytes, $pos, $len);
	}

	public static function writeVaruint(int $value): string {
		$out = '';
		do {
			$b      = $value & 0x7f;
			$value >>= 7;
			$out   .= chr($value > 0 ? $b | 0x80 : $b);
		} while ($value > 0);

		return $out;
	}

	private static function writeVarbytes(string $value): string {
		return self::writeVaruint(strlen($value)) . $value;
	}
}
