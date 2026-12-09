<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Ledger;

use AgentBrain\Core\Db;

/**
 * #1262: the two ledger tables.
 *
 * {prefix}ab_ledger          one row per recorded write. `header` and
 *                            `content_hash` are what the leaf hash covers;
 *                            `salt` and `data` are what Forget may erase.
 *                            The other columns repeat header fields so the
 *                            log can be queried; Verifier checks they still
 *                            match the header.
 * {prefix}ab_ledger_batches  one row per sealed batch, with its timestamp
 *                            tokens.
 *
 * Nothing here updates or deletes a sealed row except Forget (salt and
 * data only) and the anchoring columns of a batch.
 */
final class Repository {

	public static function entries(): string {
		global $wpdb;

		return $wpdb->prefix . 'ab_ledger';
	}

	public static function batches(): string {
		global $wpdb;

		return $wpdb->prefix . 'ab_ledger_batches';
	}

	/**
	 * @param array<string, mixed> $header
	 */
	public static function insertEntry(array $header, string $saltHex, string $data, string $contentHash, string $leafHash, ?string $refType = null, ?int $refId = null): int {
		global $wpdb;

		$stored = $wpdb->insert(
			self::entries(),
			[
				'ts'           => (string) $header['ts_db'],
				'kind'         => (string) $header['kind'],
				'event'        => (string) $header['event'],
				'actor_id'     => (int) $header['actor'],
				'via_id'       => (int) $header['via'],
				'object_type'  => (string) $header['object_type'],
				'object_id'    => (string) $header['object_id'],
				'header'       => Canonical::encode(self::hashedHeader($header)),
				'content_hash' => $contentHash,
				'salt'         => $saltHex,
				'data'         => $data,
				'leaf_hash'    => $leafHash,
				'ref_type'     => $refType,
				'ref_id'       => $refId,
			],
			['%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d']
		);

		return ($stored === false || (int) $stored < 1) ? 0 : (int) $wpdb->insert_id;
	}

	/**
	 * The header as hashed: without the database-only `ts_db` field.
	 *
	 * @param array<string, mixed> $header
	 * @return array<string, mixed>
	 */
	public static function hashedHeader(array $header): array {
		unset($header['ts_db']);

		return $header;
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public static function unsealed(int $limit): array {
		return Db::getResults(
			'SELECT id, leaf_hash FROM ' . self::entries() . ' WHERE batch_seq IS NULL ORDER BY id ASC LIMIT %d',
			[max(1, $limit)]
		);
	}

	public static function countUnsealed(): int {
		$rows = Db::getResults('SELECT COUNT(*) AS c FROM ' . self::entries() . ' WHERE batch_seq IS NULL');

		return (int) ($rows[0]['c'] ?? 0);
	}

	public static function countEntries(): int {
		$rows = Db::getResults('SELECT COUNT(*) AS c FROM ' . self::entries());

		return (int) ($rows[0]['c'] ?? 0);
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function lastBatch(): ?array {
		$rows = Db::getResults('SELECT * FROM ' . self::batches() . ' ORDER BY seq DESC LIMIT 1');

		return $rows[0] ?? null;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function batch(int $seq): ?array {
		$rows = Db::getResults('SELECT * FROM ' . self::batches() . ' WHERE seq = %d', [$seq]);

		return $rows[0] ?? null;
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public static function batchesFrom(int $fromSeq, int $limit): array {
		return Db::getResults(
			'SELECT * FROM ' . self::batches() . ' WHERE seq >= %d ORDER BY seq ASC LIMIT %d',
			[max(1, $fromSeq), max(1, $limit)]
		);
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public static function batchEntries(int $seq): array {
		return Db::getResults(
			'SELECT * FROM ' . self::entries() . ' WHERE batch_seq = %d ORDER BY id ASC',
			[$seq]
		);
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function entry(int $id): ?array {
		$rows = Db::getResults('SELECT * FROM ' . self::entries() . ' WHERE id = %d', [$id]);

		return $rows[0] ?? null;
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public static function unanchored(int $maxAttempts, int $limit): array {
		return Db::getResults(
			'SELECT * FROM ' . self::batches() . ' WHERE anchored_at IS NULL AND anchor_attempts < %d ORDER BY seq ASC LIMIT %d',
			[$maxAttempts, max(1, $limit)]
		);
	}

	/**
	 * @return array{batches:int, anchored:int, tsa:int, ots:int}
	 */
	public static function batchCounts(): array {
		$rows = Db::getResults(
			'SELECT COUNT(*) AS b, SUM(CASE WHEN anchored_at IS NULL THEN 0 ELSE 1 END) AS a,'
			. ' SUM(CASE WHEN tsa_response IS NULL THEN 0 ELSE 1 END) AS t,'
			. ' SUM(CASE WHEN ots_proof IS NULL THEN 0 ELSE 1 END) AS o FROM ' . self::batches()
		);
		$row  = $rows[0] ?? [];

		return [
			'batches'  => (int) ($row['b'] ?? 0),
			'anchored' => (int) ($row['a'] ?? 0),
			'tsa'      => (int) ($row['t'] ?? 0),
			'ots'      => (int) ($row['o'] ?? 0),
		];
	}
}
