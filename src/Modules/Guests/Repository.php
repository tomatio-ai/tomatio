<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Guests;

use AgentBrain\Core\Db;

/**
 * #1197: the guests table, one row per invite. A row is an invite until
 * someone accepts it (status pending), then the guest it made (active),
 * until the owner revokes it (revoked). The row holds what is shared (one
 * scope, or a project: #1284, then scope_id is 0 and project_id is set),
 * the allowance and its counters.
 *
 * The allowance is debited with ONE conditional UPDATE (debit()): the row
 * changes only while it is active, the total and today's count are under
 * their limits and the end date has not passed. MySQL locks the row for
 * the statement and checks the WHERE clause against the row as it is then,
 * so two calls at the same moment can never both take the last answer:
 * the one that runs second matches nothing. There is no read before the
 * write to go stale (AskBrain\Spend reads, then writes; this does not).
 * Nothing is ever read to decide; reasons are read afterwards, for the
 * message only.
 */
final class Repository {

	public const STATUS_PENDING = 'pending';
	public const STATUS_ACTIVE  = 'active';
	public const STATUS_REVOKED = 'revoked';

	/** Why a debit failed (reasonFor()). */
	public const OUT_TOTAL    = 'total';
	public const OUT_DAILY    = 'daily';
	public const OUT_ENDED    = 'ended';
	public const OUT_INACTIVE = 'inactive';

	public static function tableName(): string {
		return Db::table('guests');
	}

	public static function createTableSql(): string {
		global $wpdb;

		$table   = self::tableName();
		$charset = $wpdb->get_charset_collate();

		return "CREATE TABLE {$table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			owner_id BIGINT(20) UNSIGNED NOT NULL,
			scope_id BIGINT(20) UNSIGNED NOT NULL,
			project_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			label VARCHAR(191) NOT NULL,
			invite_hash CHAR(64) NOT NULL,
			status VARCHAR(16) NOT NULL DEFAULT 'pending',
			guest_user_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			device_hash CHAR(64) NOT NULL DEFAULT '',
			client_id VARCHAR(191) NOT NULL DEFAULT '',
			answers_total INT(10) UNSIGNED NOT NULL,
			answers_daily INT(10) UNSIGNED NOT NULL,
			ends_at DATETIME NULL,
			used_total INT(10) UNSIGNED NOT NULL DEFAULT 0,
			used_day INT(10) UNSIGNED NOT NULL DEFAULT 0,
			day CHAR(8) NOT NULL DEFAULT '',
			more_requested_at DATETIME NULL,
			more_note VARCHAR(500) NOT NULL DEFAULT '',
			created_at DATETIME NOT NULL,
			claimed_at DATETIME NULL,
			revoked_at DATETIME NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY invite_hash (invite_hash),
			KEY guest_user_id (guest_user_id),
			KEY status (status),
			KEY project_id (project_id)
		) {$charset};";
	}

	/** The invite token's stored form: only a hash is kept. */
	public static function hashToken(string $token): string {
		return hash('sha256', 'tomatio-guest-invite|' . $token);
	}

	/**
	 * A new invite, for one scope or (with $projectId, #1284) a project.
	 * Returns the row id, or 0 when the insert failed.
	 */
	public static function create(int $ownerId, int $scopeId, string $label, string $inviteHash, int $total, int $daily, ?string $endsAt, int $projectId = 0): int {
		global $wpdb;

		$ok = $wpdb->insert(
			self::tableName(),
			[
				'owner_id'      => $ownerId,
				'scope_id'      => $scopeId,
				'project_id'    => $projectId,
				'label'         => mb_substr($label, 0, 191),
				'invite_hash'   => $inviteHash,
				'status'        => self::STATUS_PENDING,
				'answers_total' => $total,
				'answers_daily' => $daily,
				'ends_at'       => $endsAt,
				'created_at'    => gmdate('Y-m-d H:i:s'),
			],
			['%d', '%d', '%d', '%s', '%s', '%s', '%d', '%d', '%s', '%s']
		);

		return $ok === false ? 0 : (int) $wpdb->insert_id;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function find(int $id): ?array {
		if ($id <= 0) {
			return null;
		}

		$table = self::tableName();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point.
		$rows = Db::getResults("SELECT * FROM {$table} WHERE id = %d", [$id]);

		return isset($rows[0]) ? self::shape($rows[0]) : null;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function findByInviteHash(string $hash): ?array {
		$table = self::tableName();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point.
		$rows = Db::getResults("SELECT * FROM {$table} WHERE invite_hash = %s", [$hash]);

		return isset($rows[0]) ? self::shape($rows[0]) : null;
	}

	/**
	 * The guest row a user account belongs to, whatever its status.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function findByUser(int $userId): ?array {
		if ($userId <= 0) {
			return null;
		}

		$table = self::tableName();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point.
		$rows = Db::getResults("SELECT * FROM {$table} WHERE guest_user_id = %d ORDER BY id DESC LIMIT 1", [$userId]);

		return isset($rows[0]) ? self::shape($rows[0]) : null;
	}

	/**
	 * Every row, newest first.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function all(): array {
		$table = self::tableName();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- no caller values.
		$rows = Db::getResults("SELECT * FROM {$table} ORDER BY id DESC LIMIT 500");

		return array_map([self::class, 'shape'], $rows);
	}

	/**
	 * #1284: the invites and guests sharing a project, newest first.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function forProject(int $projectId): array {
		if ($projectId <= 0) {
			return [];
		}
		$table = self::tableName();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point.
		$rows = Db::getResults("SELECT * FROM {$table} WHERE project_id = %d ORDER BY id DESC LIMIT 500", [$projectId]);

		return array_map([self::class, 'shape'], $rows);
	}

	/**
	 * Takes a pending invite for one claimer, atomically: true for exactly
	 * one of any number of simultaneous accepts.
	 */
	public static function claim(int $id, string $deviceHash): bool {
		global $wpdb;

		$table = self::tableName();
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point.
		$changed = $wpdb->query(Db::prepare(
			"UPDATE {$table} SET status = %s, device_hash = %s, claimed_at = %s WHERE id = %d AND status = %s AND guest_user_id = 0",
			[self::STATUS_ACTIVE, $deviceHash, gmdate('Y-m-d H:i:s'), $id, self::STATUS_PENDING]
		));
		// phpcs:enable

		return (int) $changed === 1;
	}

	/** A claim whose account could not be made goes back to pending. */
	public static function unclaim(int $id): void {
		global $wpdb;

		$wpdb->update(self::tableName(), ['status' => self::STATUS_PENDING, 'device_hash' => '', 'claimed_at' => null], ['id' => $id, 'guest_user_id' => 0], ['%s', '%s', '%s'], ['%d', '%d']);
	}

	public static function bindUser(int $id, int $userId): bool {
		global $wpdb;

		$changed = $wpdb->update(self::tableName(), ['guest_user_id' => $userId], ['id' => $id, 'guest_user_id' => 0], ['%d'], ['%d', '%d']);

		return (int) $changed === 1;
	}

	/** The first AI client a guest connected, for the owner's page. */
	public static function noteClient(int $id, string $clientId): void {
		global $wpdb;

		$table = self::tableName();
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point.
		$wpdb->query(Db::prepare("UPDATE {$table} SET client_id = %s WHERE id = %d AND client_id = ''", [mb_substr($clientId, 0, 191), $id]));
		// phpcs:enable
	}

	public static function newInviteHash(int $id, string $hash): bool {
		global $wpdb;

		$changed = $wpdb->update(self::tableName(), ['invite_hash' => $hash], ['id' => $id, 'status' => self::STATUS_PENDING], ['%s'], ['%d', '%s']);

		return (int) $changed === 1;
	}

	/** Revoked from now on: the next debit matches nothing. */
	public static function revoke(int $id): bool {
		global $wpdb;

		$table = self::tableName();
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point.
		$changed = $wpdb->query(Db::prepare(
			"UPDATE {$table} SET status = %s, revoked_at = %s WHERE id = %d AND status <> %s",
			[self::STATUS_REVOKED, gmdate('Y-m-d H:i:s'), $id, self::STATUS_REVOKED]
		));
		// phpcs:enable

		return (int) $changed === 1;
	}

	/**
	 * The owner changes the allowance. A "more answers" request is answered
	 * by this, so it is cleared.
	 */
	public static function setAllowance(int $id, int $total, int $daily, ?string $endsAt): bool {
		global $wpdb;

		$changed = $wpdb->update(
			self::tableName(),
			['answers_total' => $total, 'answers_daily' => $daily, 'ends_at' => $endsAt, 'more_requested_at' => null, 'more_note' => ''],
			['id' => $id],
			['%d', '%d', '%s', '%s', '%s'],
			['%d']
		);

		return $changed !== false;
	}

	/** Forget: the guest's "more answers" note is their own words, so it goes too. */
	public static function clearNote(int $id): void {
		global $wpdb;

		$wpdb->update(self::tableName(), ['more_note' => ''], ['id' => $id], ['%s'], ['%d']);
	}

	public static function requestMore(int $id, string $note): bool {
		global $wpdb;

		$changed = $wpdb->update(
			self::tableName(),
			['more_requested_at' => gmdate('Y-m-d H:i:s'), 'more_note' => mb_substr($note, 0, 500)],
			['id' => $id, 'status' => self::STATUS_ACTIVE],
			['%s', '%s'],
			['%d', '%s']
		);

		return (int) $changed === 1;
	}

	/**
	 * Takes one answer from the allowance, or nothing. One statement, so it
	 * is exact under concurrent calls (see the class comment). MySQL runs the
	 * SET list left to right: used_day reads the old `day` before `day` is
	 * moved to today.
	 */
	public static function debit(int $id, ?int $now = null): bool {
		global $wpdb;

		$now   = $now ?? time();
		$today = gmdate('Ymd', $now);
		$table = self::tableName();
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point.
		$changed = $wpdb->query(Db::prepare(
			"UPDATE {$table}
				SET used_day = IF(day = %s, used_day + 1, 1),
					day = %s,
					used_total = used_total + 1
				WHERE id = %d
					AND status = %s
					AND used_total < answers_total
					AND (day <> %s OR used_day < answers_daily)
					AND (ends_at IS NULL OR ends_at > %s)",
			[$today, $today, $id, self::STATUS_ACTIVE, $today, gmdate('Y-m-d H:i:s', $now)]
		));
		// phpcs:enable

		return (int) $changed === 1;
	}

	/**
	 * Gives back an answer that was debited but not given (the provider
	 * failed, or the owner's site cap stopped it).
	 */
	public static function refund(int $id, ?int $now = null): void {
		global $wpdb;

		$today = gmdate('Ymd', $now ?? time());
		$table = self::tableName();
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point.
		$wpdb->query(Db::prepare(
			"UPDATE {$table}
				SET used_total = IF(used_total > 0, used_total - 1, 0),
					used_day = IF(day = %s AND used_day > 0, used_day - 1, used_day)
				WHERE id = %d",
			[$today, $id]
		));
		// phpcs:enable
	}

	/**
	 * Why a row takes no more answers right now (after a debit failed), or
	 * null when it would take one. For the message only.
	 *
	 * @param array<string, mixed> $row
	 */
	public static function reasonFor(array $row, ?int $now = null): ?string {
		$now = $now ?? time();
		if ($row['status'] !== self::STATUS_ACTIVE) {
			return self::OUT_INACTIVE;
		}
		if ($row['ends_at'] !== null && strtotime($row['ends_at'] . ' UTC') <= $now) {
			return self::OUT_ENDED;
		}
		if ($row['used_total'] >= $row['answers_total']) {
			return self::OUT_TOTAL;
		}
		if ($row['day'] === gmdate('Ymd', $now) && $row['used_day'] >= $row['answers_daily']) {
			return self::OUT_DAILY;
		}

		return null;
	}

	/**
	 * Answers left in total and today, as the guest and the owner see them.
	 *
	 * @param array<string, mixed> $row
	 * @return array{left:int, today:int}
	 */
	public static function left(array $row, ?int $now = null): array {
		$left      = max(0, $row['answers_total'] - $row['used_total']);
		$usedToday = $row['day'] === gmdate('Ymd', $now ?? time()) ? $row['used_day'] : 0;

		return ['left' => $left, 'today' => min($left, max(0, $row['answers_daily'] - $usedToday))];
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	private static function shape(array $row): array {
		foreach (['id', 'owner_id', 'scope_id', 'project_id', 'guest_user_id', 'answers_total', 'answers_daily', 'used_total', 'used_day'] as $int) {
			$row[$int] = (int) ($row[$int] ?? 0);
		}
		foreach (['label', 'invite_hash', 'status', 'device_hash', 'client_id', 'day', 'more_note', 'created_at'] as $string) {
			$row[$string] = (string) ($row[$string] ?? '');
		}
		foreach (['ends_at', 'more_requested_at', 'claimed_at', 'revoked_at'] as $date) {
			$row[$date] = isset($row[$date]) && $row[$date] !== '' && $row[$date] !== '0000-00-00 00:00:00' ? (string) $row[$date] : null;
		}

		return $row;
	}
}
