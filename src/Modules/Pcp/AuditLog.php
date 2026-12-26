<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Pcp;

use AgentBrain\Core\Db;
use AgentBrain\Modules\Audit\Repository as AuditRepository;
use AgentBrain\Modules\Portability\AuditMapper;
use AgentBrain\Modules\Portability\Partitions;
use AgentBrain\Modules\Portability\PrincipalMap;
use AgentBrain\Modules\Portability\Restores;

/**
 * `audit_list` (PCP SPEC §6.2, §7.5): the access log, newest first, as
 * PCP audit entries (Portability\AuditMapper, the mapping the export
 * uses).
 *
 * Who sees what: the controller (an administrator of the brain) sees
 * every entry; any other principal sees its own. An entry holds
 * categories, counts and opaque ids, never content, paths or partition
 * names, so there is nothing in one that its own principal could not
 * read (SPEC §7.5 last paragraph). Since #1532 a read's entry also names
 * the partitions it touched: its own principal read them, and the
 * controller sees every partition anyway.
 */
final class AuditLog {

	private const BATCH = 200;

	/** Rows looked at in one call at most; a filter that matches little gives a cursor to go on. */
	private const SCAN = 4000;

	private const TIME = '/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2}:\d{2})(\.\d{1,9})?Z$/';

	/**
	 * @param array<string, mixed> $args
	 * @return array{entries:array<int, array<string, mixed>>, next_cursor:?string}
	 */
	public static function list(array $args, int $userId, int $limit): array {
		$since     = self::time($args, 'since');
		$until     = self::time($args, 'until');
		$category  = self::text($args, 'category', '/^[a-z][a-z0-9_.]{0,80}$/');
		$principal = self::text($args, 'principal', '/^(human|agent|org|service):[A-Za-z0-9._@+\/-]{1,128}$/');
		$before    = self::cursor($args);

		$principals = new PrincipalMap();
		$idFor      = static fn (int $id): ?string => $principals->idFor($id);
		$byFqdn     = static fn (string $fqdn): ?string => $principals->idForFqdn($fqdn);
		$controller = user_can($userId, 'manage_options');
		$table      = AuditRepository::tableName();

		$entries = [];
		$scanned = 0;
		$more    = false;
		do {
			$where  = ['1 = 1'];
			$values = [];
			if ($before > 0) {
				$where[]  = 'id < %d';
				$values[] = $before;
			}
			if (! $controller) {
				$where[]  = 'actor_id = %d';
				$values[] = $userId;
			}
			if ($since !== null) {
				$where[]  = 'ts >= %s';
				$values[] = $since;
			}
			if ($until !== null) {
				$where[]  = 'ts <= %s';
				$values[] = $until;
			}
			$values[] = self::BATCH;

			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point; the table name and the fixed clauses only.
			$rows = Db::getResults(
				"SELECT id, ts, actor_id, event, status, object_type, object_id, meta, duration_ms FROM {$table} WHERE " . implode(' AND ', $where) . ' ORDER BY id DESC LIMIT %d',
				$values
			);
			// phpcs:enable

			foreach ($rows as $row) {
				$row    = (array) $row;
				$before = (int) $row['id'];
				++$scanned;

				$entry = self::entry($row, $idFor, $byFqdn);
				if ($entry === null
					|| ($category !== null && ! in_array($category, (array) ($entry['categories'] ?? []), true))
					|| ($principal !== null && ($entry['principal'] ?? null) !== $principal)) {
					continue;
				}

				if (count($entries) === $limit) {
					$more = true;
					break 2;
				}
				$entries[] = $entry;
				$last      = $before;
			}

			if (count($rows) === self::BATCH && $scanned >= self::SCAN) {
				// Not at the end, and enough looked at: the next call goes on from here.
				return ['entries' => $entries, 'next_cursor' => self::cursorFor($before)];
			}
		} while (count($rows) === self::BATCH);

		return ['entries' => $entries, 'next_cursor' => $more && isset($last) ? self::cursorFor($last) : null];
	}

	/**
	 * @param array<string, mixed> $row
	 * @param callable(int): ?string    $idFor
	 * @param callable(string): ?string $byFqdn
	 * @return array<string, mixed>|null
	 */
	private static function entry(array $row, callable $idFor, callable $byFqdn): ?array {
		if (($row['object_type'] ?? '') === Restores::RESTORED_AUDIT_TYPE) {
			// Restored from an archive: the entry as it came (SPEC §8.8).
			$entry = json_decode(trim((string) $row['meta']), true);

			return is_array($entry) && isset($entry['id'], $entry['at'], $entry['action']) ? $entry : null;
		}

		return AuditMapper::entry($row, $idFor, $byFqdn, static fn (int $scopeId): ?string => Partitions::nameFor($scopeId));
	}

	/**
	 * @param array<string, mixed> $args
	 */
	private static function time(array $args, string $key): ?string {
		if (! isset($args[$key])) {
			return null;
		}
		if (! is_string($args[$key]) || preg_match(self::TIME, $args[$key], $m) !== 1) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the argument's name, from this file.
			throw Failure::invalidInput($key . ' is a UTC date-time such as 2026-01-31T09:00:00Z');
		}

		// The log's own format: UTC, to the millisecond.
		return $m[1] . ' ' . $m[2] . substr(($m[3] ?? '') . '', 0, 4);
	}

	/**
	 * @param array<string, mixed> $args
	 */
	private static function text(array $args, string $key, string $pattern): ?string {
		if (! isset($args[$key])) {
			return null;
		}
		if (! is_string($args[$key]) || preg_match($pattern, $args[$key]) !== 1) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the argument's name, from this file.
			throw Failure::invalidInput($key . ' is not a valid value');
		}

		return $args[$key];
	}

	/**
	 * @param array<string, mixed> $args
	 */
	private static function cursor(array $args): int {
		if (! isset($args['cursor'])) {
			return 0;
		}
		$cursor = $args['cursor'];
		if (! is_string($cursor) || preg_match('/^a1\.([1-9][0-9]{0,17})$/', $cursor, $m) !== 1) {
			throw Failure::invalidInput('that cursor is not one this server issued');
		}

		return (int) $m[1];
	}

	private static function cursorFor(int $id): string {
		return 'a1.' . $id;
	}
}
