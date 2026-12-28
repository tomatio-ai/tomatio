<?php

declare(strict_types=1);

namespace AgentBrain\Modules\ReadLog;

use AgentBrain\Core\Db;

/**
 * Reads and writes {$wpdb->prefix}ab_read_log (#1532): one row per read an
 * agent made. A row holds who read, through which client and connection,
 * with which tool, the search text, the scopes touched and the ids of the
 * items returned. It never holds the content of an item.
 *
 * `scopes` is the scope ids between commas (",3,7,"), so one scope is found
 * with a LIKE on ",7," whatever its place. `items` is a JSON list of
 * "kind:id" strings ("memory:12", "knowledge:40", "artifact:7").
 */
final class Repository {

	/** A list or search answer: snippets and ids. */
	public const DEPTH_EXCERPT = 'excerpt';
	/** The whole item was returned. */
	public const DEPTH_FULL = 'full';

	/** Search text kept per row at most, in characters. */
	public const QUERY_MAX = 500;

	/** Item ids kept per row at most. */
	public const ITEMS_MAX = 500;

	public static function tableName(): string {
		return Db::table('read_log');
	}

	/**
	 * Stores the rows in one statement. Returns how many were stored.
	 *
	 * @param array<int, array{ts:string, actor_id:int, via_id:int, client:?string, conn:?string, tool:string, depth:string, query:?string, scopes:int[], items:string[], returned:int}> $rows
	 */
	public static function insertMany(array $rows): int {
		if ($rows === []) {
			return 0;
		}

		global $wpdb;

		$places = [];
		$values = [];
		foreach ($rows as $row) {
			$items    = array_slice(array_values(array_unique($row['items'])), 0, self::ITEMS_MAX);
			$places[] = '(%s, %d, %d, %s, %s, %s, %s, %s, %s, %s, %d)';
			array_push(
				$values,
				$row['ts'],
				$row['actor_id'],
				$row['via_id'],
				(string) ($row['client'] ?? ''),
				(string) ($row['conn'] ?? ''),
				$row['tool'],
				$row['depth'] === self::DEPTH_FULL ? self::DEPTH_FULL : self::DEPTH_EXCERPT,
				$row['query'] !== null ? mb_substr($row['query'], 0, self::QUERY_MAX) : '',
				self::packScopes($row['scopes']),
				(string) wp_json_encode($items),
				max(0, $row['returned'])
			);
		}

		$table = self::tableName();
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point; the table name and the row placeholders only.
		$stored = $wpdb->query(Db::prepare(
			"INSERT INTO {$table} (ts, actor_id, via_id, client, conn, tool, depth, query, scopes, items, returned) VALUES " . implode(', ', $places),
			$values
		));
		// phpcs:enable

		if ($stored === false) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the table refused the write; the read itself already happened.
			error_log(sprintf('[tomatio] read log not stored: %d rows (%s)', count($rows), (string) $wpdb->last_error));

			return 0;
		}

		return (int) $stored;
	}

	/**
	 * @param int[] $scopeIds
	 */
	public static function packScopes(array $scopeIds): string {
		$ids = array_values(array_unique(array_filter(array_map('intval', $scopeIds), static fn (int $id): bool => $id > 0)));
		sort($ids);
		// The column is 255 wide: a call that touched more scopes than fit keeps the first ones.
		$packed = '';
		foreach ($ids as $id) {
			if (strlen($packed) + strlen((string) $id) + 2 > 255) {
				break;
			}
			$packed .= ($packed === '' ? ',' : '') . $id . ',';
		}

		return $packed;
	}

	/**
	 * @return int[]
	 */
	public static function unpackScopes(string $packed): array {
		return array_values(array_filter(array_map('intval', explode(',', $packed)), static fn (int $id): bool => $id > 0));
	}

	/**
	 * @return string[]
	 */
	public static function unpackItems(?string $json): array {
		$items = json_decode((string) $json, true);

		return is_array($items) ? array_values(array_filter($items, 'is_string')) : [];
	}

	/**
	 * The WHERE clause for one agent's reads.
	 *
	 * @param array{from?:string, to?:string, scope?:int} $filters from and to are Y-m-d days (UTC).
	 * @return array{0:string, 1:array<int, mixed>}
	 */
	private static function where(int $actorId, array $filters): array {
		$where  = ['actor_id = %d'];
		$params = [$actorId];

		$from = (string) ($filters['from'] ?? '');
		if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) === 1) {
			$where[]  = 'ts >= %s';
			$params[] = $from . ' 00:00:00';
		}
		$to = (string) ($filters['to'] ?? '');
		if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) === 1) {
			$where[]  = 'ts <= %s';
			$params[] = $to . ' 23:59:59.999';
		}
		$scope = (int) ($filters['scope'] ?? 0);
		if ($scope > 0) {
			$where[]  = 'scopes LIKE %s';
			$params[] = '%,' . $scope . ',%';
		}

		return [implode(' AND ', $where), $params];
	}

	/**
	 * One agent's reads, newest first.
	 *
	 * @param array{from?:string, to?:string, scope?:int} $filters
	 * @return array<int, array<string, mixed>>
	 */
	public static function forAgent(int $actorId, array $filters, int $limit, int $offset = 0): array {
		[$where, $params] = self::where($actorId, $filters);
		$params[]         = max(1, min(5000, $limit));
		$params[]         = max(0, $offset);

		return Db::getResults(
			'SELECT id, ts, actor_id, via_id, client, conn, tool, depth, query, scopes, items, returned FROM '
				. self::tableName() . ' WHERE ' . $where . ' ORDER BY id DESC LIMIT %d OFFSET %d',
			$params
		);
	}

	/**
	 * @param array{from?:string, to?:string, scope?:int} $filters
	 */
	public static function countForAgent(int $actorId, array $filters): int {
		[$where, $params] = self::where($actorId, $filters);
		$rows             = Db::getResults('SELECT COUNT(*) AS c FROM ' . self::tableName() . ' WHERE ' . $where, $params);

		return isset($rows[0]['c']) ? (int) $rows[0]['c'] : 0;
	}

	/**
	 * Every item one agent was given, with how often and when last, and
	 * whether it ever got the whole item: what to ask a vendor to delete.
	 *
	 * @return array<string, array{reads:int, last:string, full:bool}> "kind:id" => facts, most read first.
	 */
	public static function itemsForAgent(int $actorId, int $scanLimit = 20000): array {
		$out    = [];
		$lastId = PHP_INT_MAX;
		$seen   = 0;
		do {
			$rows = Db::getResults(
				'SELECT id, ts, depth, items FROM ' . self::tableName() . ' WHERE actor_id = %d AND id < %d ORDER BY id DESC LIMIT 500',
				[$actorId, $lastId]
			);
			foreach ($rows as $row) {
				$lastId = (int) $row['id'];
				++$seen;
				foreach (self::unpackItems((string) $row['items']) as $item) {
					if (! isset($out[$item])) {
						$out[$item] = ['reads' => 0, 'last' => (string) $row['ts'], 'full' => false];
					}
					++$out[$item]['reads'];
					$out[$item]['full'] = $out[$item]['full'] || $row['depth'] === self::DEPTH_FULL;
				}
			}
		} while (count($rows) === 500 && $seen < $scanLimit);

		uasort($out, static fn (array $a, array $b): int => $b['reads'] <=> $a['reads']);

		return $out;
	}

	/** Reads that gave whole items, by one agent, since a UTC time ("Y-m-d H:i:s"). */
	public static function countWholeSince(int $actorId, string $since): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Db::prepare() is the enforcement point.
		return (int) $wpdb->get_var(Db::prepare('SELECT COUNT(*) FROM ' . self::tableName() . ' WHERE actor_id = %d AND ts >= %s AND depth = %s', [$actorId, $since, self::DEPTH_FULL]));
	}

	/**
	 * Deletes rows older than $days days. Returns how many were removed.
	 * The cutoff is computed in PHP (UTC), as the Audit Log's prune does:
	 * the SQLite drop-in does not translate UTC_TIMESTAMP().
	 */
	public static function pruneOlderThan(int $days): int {
		global $wpdb;

		$cutoff = gmdate('Y-m-d H:i:s', time() - (max(0, $days) * DAY_IN_SECONDS));
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Db::prepare() is the enforcement point.
		$wpdb->query(Db::prepare('DELETE FROM ' . self::tableName() . ' WHERE ts < %s', [$cutoff]));

		return (int) $wpdb->rows_affected;
	}
}
