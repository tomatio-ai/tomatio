<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Portability;

use AgentBrain\Core\Db;

/**
 * The further partitions of a page (PCP v0.4 SPEC §5.2.1 and §7.3): scopes
 * other than its owner whose readers can read it, and only read it.
 *
 * Kept in the table ab_pcp_also_in, one line per page and scope, so the
 * check sits in the data query of the PCP tools (SPEC §5.5 item 1). The
 * owner stays where it always was: `scope_id` of a memory row, the scope
 * term of a post. Only the PCP address reads this table today: the brain's
 * own tools go by the owner alone, so they show such a page to fewer
 * readers, never to more.
 */
final class AlsoIn {
	/** @var array<string, array<int, int>> "kind:id" => scope ids */
	private static array $known = [];

	public static function table(): string {
		global $wpdb;

		return $wpdb->prefix . 'ab_pcp_also_in';
	}

	public static function createTableSql(): string {
		global $wpdb;

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		return "CREATE TABLE {$table} (
			object_kind VARCHAR(16) NOT NULL,
			object_id BIGINT(20) UNSIGNED NOT NULL,
			scope_id BIGINT(20) UNSIGNED NOT NULL,
			PRIMARY KEY  (object_kind,object_id,scope_id),
			KEY scope_id (scope_id)
		) ENGINE=InnoDB {$charset};";
	}

	/**
	 * @return array<int, int> Scope ids, ascending.
	 */
	public static function of(string $kind, int $id): array {
		$key = $kind . ':' . $id;
		if (! isset(self::$known[$key])) {
			self::prime($kind, [$id]);
		}

		return self::$known[$key] ?? [];
	}

	/**
	 * Reads the lists of many pages in one query (a listing).
	 *
	 * @param array<int, int> $ids
	 */
	public static function prime(string $kind, array $ids): void {
		$ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
		if ($ids === []) {
			return;
		}
		foreach ($ids as $id) {
			self::$known[$kind . ':' . $id] = [];
		}

		$marks = implode(',', array_fill(0, count($ids), '%d'));
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name and placeholders only.
		$rows = Db::getResults('SELECT object_id, scope_id FROM ' . self::table() . " WHERE object_kind = %s AND object_id IN ({$marks}) ORDER BY scope_id ASC", array_merge([$kind], $ids));
		foreach ($rows as $row) {
			self::$known[$kind . ':' . (int) $row['object_id']][] = (int) $row['scope_id'];
		}
	}

	/**
	 * @param array<int, int> $scopeIds The whole list; empty clears it.
	 */
	public static function set(string $kind, int $id, array $scopeIds): void {
		global $wpdb;

		$scopeIds = array_values(array_unique(array_filter(array_map('intval', $scopeIds), static fn (int $s): bool => $s > 0)));
		sort($scopeIds);
		if ($scopeIds === self::of($kind, $id)) {
			return;
		}

		$wpdb->delete(self::table(), ['object_kind' => $kind, 'object_id' => $id], ['%s', '%d']);
		foreach ($scopeIds as $scopeId) {
			$wpdb->insert(self::table(), ['object_kind' => $kind, 'object_id' => $id, 'scope_id' => $scopeId], ['%s', '%d', '%d']);
		}
		self::$known[$kind . ':' . $id] = $scopeIds;
	}

	/**
	 * Pages some of these scopes hold as a further partition, newest first.
	 *
	 * @param array<int, int> $scopeIds
	 * @return array<int, array{kind:string, id:int}>
	 */
	public static function in(array $scopeIds, int $limit): array {
		$scopeIds = array_values(array_unique(array_filter(array_map('intval', $scopeIds), static fn (int $s): bool => $s > 0)));
		if ($scopeIds === []) {
			return [];
		}

		$marks = implode(',', array_fill(0, count($scopeIds), '%d'));
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name and placeholders only.
		$rows = Db::getResults('SELECT DISTINCT object_kind, object_id FROM ' . self::table() . " WHERE scope_id IN ({$marks}) ORDER BY object_id DESC LIMIT %d", array_merge($scopeIds, [$limit]));

		return array_map(static fn (array $row): array => ['kind' => (string) $row['object_kind'], 'id' => (int) $row['object_id']], $rows);
	}

	/** A scope was deleted: its name leaves every list (SPEC §7.3 item 7). */
	public static function dropScope(int $scopeId): void {
		global $wpdb;

		$wpdb->delete(self::table(), ['scope_id' => $scopeId], ['%d']);
		self::$known = [];
	}

	/** For tests, and after a restore. */
	public static function forget(): void {
		self::$known = [];
	}
}
