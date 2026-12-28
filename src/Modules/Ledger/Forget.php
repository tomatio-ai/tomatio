<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Ledger;

use AgentBrain\Core\Db;
use AgentBrain\Modules\Forget\Matcher;

/**
 * #1262: wires the ledger into Forget (docs/erasure.md). A subject
 * erasure finds every entry whose data mentions the subject and deletes
 * that entry's salt and data. Its content hash, leaf hash and header stay:
 * the chain and its timestamps still verify, and without the salt the
 * erased content cannot be recovered or confirmed by guessing.
 *
 * Page and principal erasures name no subject, so propagate() also erases
 * the data of every entry whose reference (ref_type, ref_id: the memory
 * row or post it was about) no longer exists, the same way Provenance
 * prunes links that point at nothing.
 */
final class Forget {

	public const STORE = 'ledger_data';

	private static int $propagated = 0;

	/**
	 * tomatio/forget_collect
	 *
	 * @param mixed $collected
	 * @return mixed
	 */
	public static function collect($collected, string $subject) {
		if (! is_array($collected) || trim($subject) === '') {
			return $collected;
		}

		$likes = Matcher::jsonLikes($subject);
		$or    = implode(' OR ', array_fill(0, count($likes), 'data LIKE %s'));
		$table = Repository::entries();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point.
		$rows = Db::getResults("SELECT id FROM {$table} WHERE data IS NOT NULL AND ( {$or} )", $likes);
		// phpcs:enable

		foreach ($rows as $row) {
			$collected[] = ['store' => self::STORE, 'id' => (int) $row['id']];
		}

		return $collected;
	}

	/**
	 * tomatio/forget_delete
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

		self::erase($ids);
	}

	/**
	 * @param array<int, int> $ids
	 */
	public static function erase(array $ids): int {
		global $wpdb;

		[, $now] = Recorder::now();
		$table   = Repository::entries();
		$total   = 0;

		foreach (array_chunk($ids, 500) as $chunk) {
			$in = implode(', ', array_fill(0, count($chunk), '%d'));
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point.
			$wpdb->query(Db::prepare(
				"UPDATE {$table} SET salt = NULL, data = NULL, erased_at = %s WHERE id IN ({$in})",
				array_merge([$now], $chunk)
			));
			// phpcs:enable
			$total += (int) $wpdb->rows_affected;
		}

		return $total;
	}

	/**
	 * tomatio/forget_propagate
	 */
	public static function propagate(string $subject, string $receiptId): void {
		unset($subject, $receiptId);

		self::$propagated = self::eraseOrphans();
	}

	/**
	 * tomatio/forget_propagation_result
	 *
	 * @param array<int, mixed> $results
	 * @return array<int, mixed>
	 */
	public static function propagationResult(array $results, string $receiptId): array {
		unset($receiptId);

		if (self::$propagated > 0) {
			$results[] = ['store' => self::STORE, 'deleted' => self::$propagated, 'success' => true];
		}
		self::$propagated = 0;

		return $results;
	}

	/**
	 * Erases the data of entries about a memory row or post that is gone.
	 */
	public static function eraseOrphans(): int {
		global $wpdb;

		$entries = Repository::entries();
		$memory  = $wpdb->prefix . 'ab_memory';
		$posts   = $wpdb->posts;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names only; Db::prepare() is the enforcement point.
		$rows = Db::getResults(
			"SELECT e.id FROM {$entries} e
				LEFT JOIN {$memory} m ON e.ref_type = %s AND m.id = e.ref_id
				LEFT JOIN {$posts} p ON e.ref_type = %s AND p.ID = e.ref_id
				WHERE e.data IS NOT NULL AND e.ref_id IS NOT NULL
				AND ( ( e.ref_type = %s AND m.id IS NULL ) OR ( e.ref_type = %s AND p.ID IS NULL ) )",
			['memory', 'post', 'memory', 'post']
		);
		// phpcs:enable

		$ids = array_map(static fn (array $r): int => (int) $r['id'], $rows);

		return $ids === [] ? 0 : self::erase($ids);
	}
}
