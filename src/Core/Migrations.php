<?php

declare(strict_types=1);

namespace AgentBrain\Core;

/**
 * Runs versioned per-module migrations via dbDelta, tracking applied
 * versions in a single wp_options row so re-activation and version bumps
 * are idempotent (re-running an already-applied migration is a no-op from
 * the caller's perspective; dbDelta itself is idempotent for CREATE TABLE).
 */
class Migrations {

	private const OPTION_KEY = 'agent_brain_module_versions';

	/**
	 * Seconds a request waits for another request's migrations to finish
	 * before it goes on without running them.
	 */
	public const LOCK_WAIT = 5;

	/** Option holding the last failed step (module, version, message, time). Not autoloaded. */
	public const OPTION_FAILURE = 'tomatio_migration_failure';

	/** Seconds after a failed step before boot tries the migrations again. */
	public const RETRY_AFTER = 300;

	/** Filter: the seconds to wait after a failure (RETRY_AFTER by default). */
	public const FILTER_RETRY_AFTER = 'tomatio/migration_retry_after';

	/** @var bool Set once the cause of a failed step is in the error log, so a request logs it once. */
	private static bool $logged = false;

	/**
	 * True while a failed step is being given time: the last failure is
	 * younger than RETRY_AFTER seconds and was recorded by this plugin version.
	 * Boot skips the migrations then, so a step that cannot work does not cost
	 * an ALTER on every request. A new plugin version retries at once.
	 */
	public static function inBackoff(): bool {
		$failure = get_option(self::OPTION_FAILURE);
		if (! is_array($failure)) {
			return false;
		}

		if (defined('AGENT_BRAIN_VERSION') && ($failure['plugin'] ?? null) !== AGENT_BRAIN_VERSION) {
			return false;
		}

		$wait = (int) apply_filters(self::FILTER_RETRY_AFTER, self::RETRY_AFTER);

		return (int) ($failure['time'] ?? 0) > time() - max(0, $wait);
	}

	/** Filter: the seconds to wait (LOCK_WAIT by default). */
	public const FILTER_LOCK_WAIT = 'tomatio/migration_lock_wait';

	/**
	 * Runs every module's pending migrations, one request at a time.
	 *
	 * When a new version first boots under traffic, several requests see
	 * the same pending migrations at once. Without a lock they all run
	 * them, and the slower ones fail on a column the first already added
	 * (Multipass, 26 Nov 2026: "Duplicate column name 'client_request_id'",
	 * a fatal error and WordPress's recovery-mode email). So the runner
	 * holds a MySQL named lock per site, and a request that gets it reads
	 * the applied versions fresh, so it skips what another request did
	 * while it waited.
	 *
	 * Returns false when another request kept the lock for LOCK_WAIT
	 * seconds, or when a step failed: the caller must not record the new
	 * version (the next boot checks again). A failed step is recorded in
	 * OPTION_FAILURE for the admin notice and stops only its own module
	 * (later steps may need it); the other modules still run, and nothing
	 * is thrown, so the site keeps serving. SQLite (Playground) has no
	 * named locks and serves one request at a time, so it runs unlocked.
	 *
	 * @param array<string, ModuleInterface> $modules id => module
	 */
	public static function runAll(array $modules): bool {
		$lock = self::acquireLock();
		if ($lock === false) {
			return false;
		}

		$failed = false;
		$ids    = [];
		try {
			self::forgetCachedVersions();
			foreach ($modules as $module) {
				$ids[] = $module->id();
				if (! self::runForModule($module)) {
					$failed = true;
				}
			}
		} finally {
			if (is_string($lock)) {
				self::releaseLock($lock);
			}
		}

		if (! $failed) {
			self::forgetFailureOf($ids);
		}

		return ! $failed;
	}

	/**
	 * Drops the failure record once the module it names has run clean.
	 *
	 * @param string[] $moduleIds
	 */
	private static function forgetFailureOf(array $moduleIds): void {
		$failure = get_option(self::OPTION_FAILURE);
		if (is_array($failure) && in_array($failure['module'] ?? null, $moduleIds, true)) {
			delete_option(self::OPTION_FAILURE);
		}
	}

	/** The lock name for this site's tables (at most 64 characters). */
	public static function lockName(): string {
		global $wpdb;

		return 'tomatio_migrate_' . md5(DB_NAME . '|' . $wpdb->prefix);
	}

	/**
	 * The lock name when held, true when the database has no named locks
	 * (run unlocked), false when another request holds it.
	 *
	 * @return string|bool
	 */
	private static function acquireLock() {
		global $wpdb;

		if (SqliteRuntime::isActive()) {
			return true;
		}

		$name = self::lockName();
		$wait = function_exists('apply_filters') ? (int) apply_filters(self::FILTER_LOCK_WAIT, self::LOCK_WAIT) : self::LOCK_WAIT;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Db::prepare() handles the values.
		$got = $wpdb->get_var(Db::prepare('SELECT GET_LOCK(%s, %d)', [$name, max(0, $wait)]));
		if ($got === '1' || $got === 1) {
			return $name;
		}

		// 0 is a timeout: another request is migrating. NULL is an error on
		// the lock itself, not a sign of a race: run as before the lock.
		return ($got === '0' || $got === 0) ? false : true;
	}

	private static function releaseLock(string $name): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Db::prepare() handles the values.
		$wpdb->query(Db::prepare('SELECT RELEASE_LOCK(%s)', [$name]));
	}

	/**
	 * Drops this request's cached copy of the applied versions, so a
	 * request that waited for the lock sees what the other one recorded.
	 */
	private static function forgetCachedVersions(): void {
		if (function_exists('wp_cache_delete')) {
			wp_cache_delete(self::OPTION_KEY, 'options');
			wp_cache_delete('alloptions', 'options');
			wp_cache_delete('notoptions', 'options');
		}
	}

	/**
	 * True when any module has a migration newer than the version recorded
	 * for it. Cheap (one autoloaded option, array keys only), so boot can
	 * apply schema changes that arrive without a plugin version bump.
	 *
	 * @param array<string, ModuleInterface> $modules id => module
	 */
	public static function hasPending(array $modules): bool {
		$applied = self::getAppliedVersions();

		foreach ($modules as $module) {
			$versions = array_keys($module->migrations());
			if ($versions !== [] && max($versions) > ($applied[$module->id()] ?? 0)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Runs one module's pending steps in order. A step that throws is not
	 * recorded as applied, its failure is recorded for the admin notice, and
	 * the module's later steps are left for the next run.
	 *
	 * @return bool false when a step failed.
	 */
	public static function runForModule(ModuleInterface $module): bool {
		$applied     = self::getAppliedVersions();
		$id          = $module->id();
		$currentVer  = $applied[$id] ?? 0;
		$migrations  = $module->migrations();

		ksort($migrations);

		foreach ($migrations as $version => $migration) {
			if ($version <= $currentVer) {
				continue;
			}

			try {
				self::apply($migration);
			} catch (\Throwable $e) {
				self::recordFailure($id, (int) $version, $e);

				return false;
			}

			$applied[$id] = $version;
			self::saveAppliedVersions($applied);
		}

		return true;
	}

	/** Keeps the cause for the admin notice and writes it to the error log once per request. */
	private static function recordFailure(string $module, int $version, \Throwable $e): void {
		update_option(self::OPTION_FAILURE, [
			'module'  => $module,
			'version' => $version,
			'message' => $e->getMessage(),
			'time'    => time(),
			'plugin'  => defined('AGENT_BRAIN_VERSION') ? AGENT_BRAIN_VERSION : '',
		], false);

		if (! self::$logged) {
			self::$logged = true;
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the only trace outside the admin notice.
			error_log(sprintf('TomaTio: migration %s step %d failed: %s', $module, $version, str_replace(["\r", "\n"], ' ', $e->getMessage())));
		}
	}

	/**
	 * @param callable|string $migration
	 */
	private static function apply($migration): void {
		if (is_callable($migration)) {
			$migration();

			return;
		}

		if (is_string($migration)) {
			self::dbDelta($migration);
		}
	}

	/**
	 * Add the per-agent memory-write idempotency key (memory migration 6).
	 *
	 * Idempotent and fail-loud: each step runs only when the schema still
	 * needs it, every ALTER result is checked, and the finished schema is
	 * verified, so a failure throws before the runner records the version
	 * and the next boot retries from wherever the last attempt stopped.
	 *
	 * The key column uses a binary collation: keys that differ only in case
	 * or accents are different keys.
	 *
	 * @throws \RuntimeException when an ALTER fails or the schema is not in place afterwards.
	 */
	public static function addMemoryClientRequestId(): void {
		global $wpdb;

		$table      = $wpdb->prefix . 'ab_memory';
		$definition = 'VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL';

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() handles values; the table, column and index names are fixed identifiers.
		$collation = self::memoryClientRequestIdCollation($table);
		if ($collation === null) {
			self::alterOrFail("ALTER TABLE {$table} ADD COLUMN client_request_id {$definition}");
		} elseif ($collation !== 'utf8mb4_bin') {
			self::alterOrFail("ALTER TABLE {$table} MODIFY COLUMN client_request_id {$definition}");
		}

		if (! self::memoryClientRequestIdIndexExists($table)) {
			self::alterOrFail("ALTER TABLE {$table} ADD UNIQUE KEY agent_client_request_id (agent_id, client_request_id)");
		}
		// phpcs:enable

		if (self::memoryClientRequestIdCollation($table) !== 'utf8mb4_bin' || ! self::memoryClientRequestIdIndexExists($table)) {
			throw new \RuntimeException(sprintf('Memory migration 6 did not leave %s.client_request_id with a binary collation and its unique index.', esc_html($table)));
		}
	}

	private static function alterOrFail(string $sql): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- schema statement built from fixed identifiers by the caller.
		if ($wpdb->query($sql) === false) {
			// Another request (or an earlier, interrupted run) already made
			// this change: MySQL errors 1060 and 1061. The caller verifies
			// the finished schema, so this is not a failure.
			if (preg_match('/Duplicate (column|key) name/i', (string) $wpdb->last_error) === 1) {
				return;
			}

			throw new \RuntimeException(sprintf('Schema change failed (%s): %s', esc_html($sql), esc_html((string) $wpdb->last_error)));
		}
	}

	/** The collation of the client_request_id column, or null when the column does not exist. */
	private static function memoryClientRequestIdCollation(string $table): ?string {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Db::prepare() is the enforcement point.
		$row = $wpdb->get_row(Db::prepare(
			'SELECT COLLATION_NAME FROM INFORMATION_SCHEMA.COLUMNS
				WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = %s',
			[DB_NAME, $table, 'client_request_id']
		));
		// phpcs:enable

		return $row === null ? null : (string) $row->COLLATION_NAME;
	}

	private static function memoryClientRequestIdIndexExists(string $table): bool {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Db::prepare() is the enforcement point.
		$row = $wpdb->get_row(Db::prepare(
			'SELECT INDEX_NAME FROM INFORMATION_SCHEMA.STATISTICS
				WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND INDEX_NAME = %s AND NON_UNIQUE = 0
				LIMIT 1',
			[DB_NAME, $table, 'agent_client_request_id']
		));
		// phpcs:enable

		return $row !== null;
	}

	private static function dbDelta(string $sql): void {
		if (! function_exists('dbDelta')) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		dbDelta($sql);
	}

	/**
	 * @return array<string, int>
	 */
	private static function getAppliedVersions(): array {
		$stored = get_option(self::OPTION_KEY, []);

		return is_array($stored) ? $stored : [];
	}

	/**
	 * @param array<string, int> $versions
	 */
	private static function saveAppliedVersions(array $versions): void {
		update_option(self::OPTION_KEY, $versions);
	}
}
