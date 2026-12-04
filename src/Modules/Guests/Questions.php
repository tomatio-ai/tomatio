<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Guests;

use AgentBrain\Core\Db;
use AgentBrain\Modules\AskBrain\Spend;
use AgentBrain\Modules\Audit\Repository as AuditRepository;

/**
 * #1197: guests' questions in the audit log. Every answer a guest gets is a
 * `guest.ask` row (GuestAsk) with the question, the citations and the token
 * counts in its meta.
 *
 *  - costs(): the owner's page reads answers and model cost per guest from
 *    those rows (tokens at the ask price, AskBrain\Spend::pricePer1k()). The
 *    allowance counters are the exact count; the audit log is the report.
 *  - forget(): removes a guest's questions (and what they cited), keeping
 *    each row's time, outcome and token counts, so the cost stays known and
 *    nothing the guest wrote does. Forget's principal erasure of a guest
 *    account does the same (forgetCollect via Forgetter, forgetDelete), and a
 *    subject erasure already clears any row whose meta mentions the subject
 *    (Audit\Forget).
 */
final class Questions {

	/** The Forget store for guests' questions. */
	public const STORE = 'guest_questions';

	/** Meta kept on a forgotten question row. */
	private const KEEP = ['provider', 'prompt_tokens', 'completion_tokens', 'total_tokens', 'scope_id', 'project_id', 'scope_ids', 'reason', 'error'];

	/**
	 * Answers and model cost per guest row id.
	 *
	 * @param int[] $guestIds
	 * @return array<int, array{answers:int, tokens:int, usd:float}>
	 */
	public static function costs(array $guestIds): array {
		$guestIds = array_values(array_filter(array_map('intval', $guestIds), static fn (int $id): bool => $id > 0));
		$out      = [];
		foreach ($guestIds as $id) {
			$out[$id] = ['answers' => 0, 'tokens' => 0, 'usd' => 0.0];
		}
		if ($guestIds === []) {
			return $out;
		}

		$table = AuditRepository::tableName();
		$in    = implode(', ', array_fill(0, count($guestIds), '%s'));
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point.
		$rows = Db::getResults(
			"SELECT object_id, meta FROM {$table} WHERE event = %s AND status = %s AND object_type = %s AND object_id IN ({$in})",
			array_merge([GuestAsk::EVENT, 'ok', GuestAsk::OBJECT_TYPE], array_map('strval', $guestIds))
		);
		// phpcs:enable

		$price = Spend::pricePer1k();
		foreach ($rows as $row) {
			$id   = (int) $row['object_id'];
			$meta = is_string($row['meta'] ?? null) ? json_decode($row['meta'], true) : null;
			$meta = is_array($meta) ? $meta : [];
			$tokens = (int) ($meta['total_tokens'] ?? 0);
			if ($tokens <= 0) {
				$tokens = (int) ($meta['prompt_tokens'] ?? 0) + (int) ($meta['completion_tokens'] ?? 0);
			}
			if (! isset($out[$id])) {
				continue;
			}
			++$out[$id]['answers'];
			$out[$id]['tokens'] += $tokens;
		}
		foreach ($out as $id => $cost) {
			$out[$id]['usd'] = Spend::estimateUsd($cost['tokens'], $price);
		}

		return $out;
	}

	/**
	 * The audit rows that still hold a guest's questions (not yet forgotten).
	 *
	 * @return int[]
	 */
	public static function rowIds(int $guestId): array {
		$table = AuditRepository::tableName();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point.
		$rows = Db::getResults("SELECT id FROM {$table} WHERE event = %s AND object_type = %s AND object_id = %s AND meta IS NOT NULL AND meta NOT LIKE %s", [GuestAsk::EVENT, GuestAsk::OBJECT_TYPE, (string) $guestId, '%"forgotten":true%']);

		return array_map(static fn (array $row): int => (int) $row['id'], $rows);
	}

	/**
	 * The owner forgets a guest's questions. Recorded first, synchronously
	 * (as Forget does): when that record cannot be written nothing is
	 * removed. Returns how many rows were cleared, or -1 when aborted.
	 */
	public static function forget(int $guestId, int $actorId): int {
		$ids     = self::rowIds($guestId);
		$audited = \AgentBrain\Core\Hooks::filter('audit_write', false, [
			'actor_id'    => $actorId,
			'event'       => 'guest.forget',
			'status'      => 'ok',
			'object_type' => GuestAsk::OBJECT_TYPE,
			'object_id'   => (string) $guestId,
			'meta'        => ['rows' => count($ids)],
		]);
		if ($audited !== true) {
			return -1;
		}
		Repository::clearNote($guestId);

		return self::strip($ids);
	}

	/**
	 * Clears the question and citations from these rows, keeping the token
	 * counts and the outcome.
	 *
	 * @param int[] $ids
	 */
	public static function strip(array $ids): int {
		global $wpdb;

		$table   = AuditRepository::tableName();
		$cleared = 0;
		foreach (array_values(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)) as $id) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point.
			$rows = Db::getResults("SELECT meta FROM {$table} WHERE id = %d AND event = %s AND object_type = %s", [$id, GuestAsk::EVENT, GuestAsk::OBJECT_TYPE]);
			if (! isset($rows[0])) {
				continue;
			}
			$meta = is_string($rows[0]['meta'] ?? null) ? json_decode($rows[0]['meta'], true) : null;
			$kept = is_array($meta) ? array_intersect_key($meta, array_flip(self::KEEP)) : [];
			$kept['forgotten'] = true;
			$updated = $wpdb->update($table, ['meta' => wp_json_encode($kept)], ['id' => $id], ['%s'], ['%d']);
			$cleared += (int) $updated > 0 ? 1 : 0;
		}

		return $cleared;
	}

	/**
	 * Forget's principal erasure of a guest account: the rows of every guest
	 * row bound to that account.
	 *
	 * @return int[]
	 */
	public static function rowIdsForUser(int $userId): array {
		$guest = Repository::findByUser($userId);

		return $guest !== null ? self::rowIds((int) $guest['id']) : [];
	}

	/**
	 * `tomatio/forget_delete`, for our store only.
	 *
	 * @param mixed $ids
	 */
	public static function forgetDelete(string $store, $ids): void {
		if ($store === self::STORE && is_array($ids)) {
			$ids = array_values(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0));
			foreach (self::guestIdsOf($ids) as $guestId) {
				Repository::clearNote($guestId);
			}
			self::strip($ids);
		}
	}

	/**
	 * The guest rows these audit rows belong to.
	 *
	 * @param int[] $ids
	 * @return int[]
	 */
	private static function guestIdsOf(array $ids): array {
		$table  = AuditRepository::tableName();
		$guests = [];
		foreach ($ids as $id) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point.
			$rows = Db::getResults("SELECT object_id FROM {$table} WHERE id = %d AND event = %s AND object_type = %s", [$id, GuestAsk::EVENT, GuestAsk::OBJECT_TYPE]);
			$guestId = isset($rows[0]['object_id']) ? (int) $rows[0]['object_id'] : 0;
			if ($guestId > 0) {
				$guests[$guestId] = $guestId;
			}
		}

		return array_values($guests);
	}
}
