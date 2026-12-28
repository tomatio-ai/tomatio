<?php

declare(strict_types=1);

namespace AgentBrain\Modules\ReadLog;

use AgentBrain\Core\Db;

/**
 * Wires the read log into Forget (#1532). A row's search text is what an
 * agent typed, so it can name a person. A subject erasure finds every row
 * whose search text mentions the subject and clears that text. The row
 * stays: who read, when, with which tool and which item ids hold no
 * content.
 */
final class Forget {

	public const STORE = 'read_log_query';

	/**
	 * tomatio/forget_collect: rows whose search text mentions the subject.
	 *
	 * @param mixed $collected
	 * @return mixed
	 */
	public static function collect($collected, string $subject) {
		if (! is_array($collected) || trim($subject) === '') {
			return $collected;
		}

		global $wpdb;

		$rows = Db::getResults(
			'SELECT id FROM ' . Repository::tableName() . " WHERE query <> '' AND query LIKE %s",
			['%' . $wpdb->esc_like(trim($subject)) . '%']
		);
		foreach ($rows as $row) {
			$collected[] = ['store' => self::STORE, 'id' => (int) $row['id']];
		}

		return $collected;
	}

	/**
	 * tomatio/forget_delete: clears the search text of the rows collected.
	 *
	 * @param mixed $ids
	 */
	public static function delete(string $store, $ids): void {
		if ($store !== self::STORE || ! is_array($ids)) {
			return;
		}

		$ids = array_values(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0));
		if ($ids === []) {
			return;
		}

		global $wpdb;
		$table = Repository::tableName();

		foreach (array_chunk($ids, 500) as $chunk) {
			$in = implode(', ', array_fill(0, count($chunk), '%d'));
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point.
			$wpdb->query(Db::prepare("UPDATE {$table} SET query = '' WHERE id IN ({$in})", $chunk));
			// phpcs:enable
		}
	}
}
