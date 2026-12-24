<?php

declare(strict_types=1);

namespace AgentBrain\Modules\MailIn;

use AgentBrain\Core\Db;
use AgentBrain\Modules\Uploads\UploadStore;

/**
 * What mail-in keeps (#1547): the brain's mail key and settings, one
 * inbound address per scope, the senders approved for it, a log of every
 * message that arrived (never its body) and the attachments of the
 * messages that were saved.
 */
final class Store {

	/** SHA-256 of the mail key. The key itself is shown once and never stored. */
	public const OPTION_KEY_HASH = 'ab_mail_in_key_hash';
	/** The domain the owner's mail provider receives for; only used to show whole addresses. */
	public const OPTION_DOMAIN = 'ab_mail_in_domain';
	/** The id (authserv-id) of the mail server whose SPF and DKIM verdicts the brain trusts. */
	public const OPTION_AUTH_SERVER = 'ab_mail_in_auth_server';
	public const OPTION_LOG_DAYS    = 'ab_mail_in_log_days';

	public const DEFAULT_LOG_DAYS = 180;
	public const TOKEN_LENGTH     = 26;

	public const STATUS_ON  = 'on';
	public const STATUS_OFF = 'off';

	public const OUT_SAVED        = 'saved';
	public const OUT_DUPLICATE    = 'duplicate';
	public const OUT_DROPPED      = 'dropped';
	public const OUT_CONFIRMATION = 'confirmation';

	public static function addresses(): string {
		return Db::table('mail_in_addresses');
	}

	public static function senders(): string {
		return Db::table('mail_in_senders');
	}

	public static function log(): string {
		return Db::table('mail_in_log');
	}

	public static function files(): string {
		return Db::table('mail_in_files');
	}

	/**
	 * @return array<int, string> CREATE TABLE statements for dbDelta().
	 */
	public static function schema(): array {
		global $wpdb;

		$c = $wpdb->get_charset_collate();

		return [
			'CREATE TABLE ' . self::addresses() . " (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				scope_id BIGINT(20) UNSIGNED NOT NULL,
				token VARCHAR(64) NOT NULL,
				status VARCHAR(16) NOT NULL DEFAULT 'on',
				owner_id BIGINT(20) UNSIGNED NOT NULL,
				created DATETIME NOT NULL,
				changed DATETIME NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY scope_id (scope_id),
				KEY token (token)
			) {$c};",
			'CREATE TABLE ' . self::senders() . " (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				address_id BIGINT(20) UNSIGNED NOT NULL,
				email VARCHAR(191) NOT NULL,
				added_by BIGINT(20) UNSIGNED NOT NULL,
				created DATETIME NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY address_email (address_id, email)
			) {$c};",
			'CREATE TABLE ' . self::log() . " (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				ts DATETIME NOT NULL,
				address_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				scope_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				outcome VARCHAR(16) NOT NULL,
				reason VARCHAR(64) NOT NULL DEFAULT '',
				sender VARCHAR(191) NOT NULL DEFAULT '',
				mid_hash CHAR(64) NOT NULL DEFAULT '',
				memory_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				files INT(11) NOT NULL DEFAULT 0,
				detail TEXT NULL,
				PRIMARY KEY  (id),
				KEY address_ts (address_id, ts),
				KEY scope_mid (scope_id, mid_hash),
				KEY ts (ts)
			) {$c};",
			'CREATE TABLE ' . self::files() . " (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				memory_id BIGINT(20) UNSIGNED NOT NULL,
				scope_id BIGINT(20) UNSIGNED NOT NULL,
				name VARCHAR(190) NOT NULL,
				stored_name VARCHAR(64) NOT NULL,
				mime VARCHAR(100) NOT NULL,
				size BIGINT(20) UNSIGNED NOT NULL,
				created DATETIME NOT NULL,
				PRIMARY KEY  (id),
				KEY memory_id (memory_id)
			) {$c};",
		];
	}

	// -----------------------------------------------------------------
	// The mail key and settings
	// -----------------------------------------------------------------

	public static function hasKey(): bool {
		return (string) get_option(self::OPTION_KEY_HASH, '') !== '';
	}

	/** Makes a new mail key, replacing any earlier one, and returns it once. */
	public static function newKey(): string {
		$key = 'tmk_' . bin2hex(random_bytes(24));
		update_option(self::OPTION_KEY_HASH, hash('sha256', $key), false);

		return $key;
	}

	public static function keyMatches(string $given): bool {
		$hash = (string) get_option(self::OPTION_KEY_HASH, '');

		return $hash !== '' && $given !== '' && hash_equals($hash, hash('sha256', $given));
	}

	public static function domain(): string {
		return strtolower(trim((string) get_option(self::OPTION_DOMAIN, '')));
	}

	public static function authServer(): string {
		return strtolower(trim((string) get_option(self::OPTION_AUTH_SERVER, '')));
	}

	/** A host name such as in.example.com, or '' when it is not one. */
	public static function cleanHost(string $value): string {
		$value = strtolower(trim($value));

		return preg_match('/^(?=.{1,253}$)[a-z0-9-]+(?:\.[a-z0-9-]+)+$/', $value) === 1 ? $value : '';
	}

	// -----------------------------------------------------------------
	// Addresses
	// -----------------------------------------------------------------

	public static function newToken(): string {
		$alphabet = 'abcdefghijklmnopqrstuvwxyz234567';
		$token    = '';
		foreach (str_split(random_bytes(self::TOKEN_LENGTH)) as $byte) {
			$token .= $alphabet[ord($byte) & 31];
		}

		return $token;
	}

	/**
	 * The tokens named in recipient addresses: the last run of
	 * TOKEN_LENGTH token characters in each local part.
	 *
	 * @param array<int, string> $recipients Email addresses.
	 * @return array<int, string>
	 */
	public static function tokensIn(array $recipients): array {
		$found = [];
		foreach ($recipients as $address) {
			$local = strtolower((string) strstr($address . '@', '@', true));
			if (preg_match('/(?:^|[^a-z0-9])([a-z2-7]{' . self::TOKEN_LENGTH . '})$/', $local, $m) === 1) {
				$found[] = $m[1];
			}
		}

		return array_values(array_unique($found));
	}

	/** The whole address to forward to, or only its local part when no domain is set. */
	public static function addressText(string $token): string {
		$domain = self::domain();

		return 'brain-' . $token . ($domain !== '' ? '@' . $domain : '');
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function addressForScope(int $scopeId): ?array {
		$rows = Db::getResults('SELECT * FROM ' . self::addresses() . ' WHERE scope_id = %d', [$scopeId]);

		return $rows[0] ?? null;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function addressForToken(string $token): ?array {
		$rows = Db::getResults('SELECT * FROM ' . self::addresses() . ' WHERE token = %s', [$token]);
		foreach ($rows as $row) {
			if (hash_equals((string) $row['token'], $token)) {
				return $row;
			}
		}

		return null;
	}

	/**
	 * @return array<int, array<string, mixed>> Keyed by scope id.
	 */
	public static function allAddresses(): array {
		$out = [];
		foreach (Db::getResults('SELECT * FROM ' . self::addresses()) as $row) {
			$out[(int) $row['scope_id']] = $row;
		}

		return $out;
	}

	/** Gives the scope an address, or a new one in place of the one it had. Returns the token. */
	public static function setAddress(int $scopeId, int $ownerId): string {
		global $wpdb;

		$token = self::newToken();
		$now   = gmdate('Y-m-d H:i:s');
		if (self::addressForScope($scopeId) === null) {
			$wpdb->insert(self::addresses(), ['scope_id' => $scopeId, 'token' => $token, 'status' => self::STATUS_ON, 'owner_id' => $ownerId, 'created' => $now], ['%d', '%s', '%s', '%d', '%s']);
		} else {
			$wpdb->update(self::addresses(), ['token' => $token, 'owner_id' => $ownerId, 'changed' => $now], ['scope_id' => $scopeId], ['%s', '%d', '%s'], ['%d']);
		}

		return $token;
	}

	public static function setStatus(int $scopeId, string $status): void {
		global $wpdb;

		$wpdb->update(self::addresses(), ['status' => $status === self::STATUS_ON ? self::STATUS_ON : self::STATUS_OFF, 'changed' => gmdate('Y-m-d H:i:s')], ['scope_id' => $scopeId], ['%s', '%s'], ['%d']);
	}

	// -----------------------------------------------------------------
	// Approved senders
	// -----------------------------------------------------------------

	/**
	 * @return array<int, string> Lower-case addresses.
	 */
	public static function sendersOf(int $addressId): array {
		return array_map(
			static fn (array $row): string => (string) $row['email'],
			Db::getResults('SELECT email FROM ' . self::senders() . ' WHERE address_id = %d ORDER BY email', [$addressId])
		);
	}

	public static function addSender(int $addressId, string $email, int $by): bool {
		global $wpdb;

		$email = strtolower(trim($email));
		if (! is_email($email) || strlen($email) > 191 || in_array($email, self::sendersOf($addressId), true)) {
			return false;
		}

		return (bool) $wpdb->insert(self::senders(), ['address_id' => $addressId, 'email' => $email, 'added_by' => $by, 'created' => gmdate('Y-m-d H:i:s')], ['%d', '%s', '%d', '%s']);
	}

	public static function removeSender(int $addressId, string $email): bool {
		global $wpdb;

		return (bool) $wpdb->delete(self::senders(), ['address_id' => $addressId, 'email' => strtolower(trim($email))], ['%d', '%s']);
	}

	// -----------------------------------------------------------------
	// The log
	// -----------------------------------------------------------------

	/**
	 * @param array{address_id?: int, scope_id?: int, outcome: string, reason?: string, sender?: string, mid_hash?: string, memory_id?: int, files?: int, detail?: string} $row
	 */
	public static function logRow(array $row): void {
		global $wpdb;

		$wpdb->insert(
			self::log(),
			[
				'ts'         => gmdate('Y-m-d H:i:s'),
				'address_id' => (int) ($row['address_id'] ?? 0),
				'scope_id'   => (int) ($row['scope_id'] ?? 0),
				'outcome'    => $row['outcome'],
				'reason'     => substr((string) ($row['reason'] ?? ''), 0, 64),
				'sender'     => substr((string) ($row['sender'] ?? ''), 0, 191),
				'mid_hash'   => (string) ($row['mid_hash'] ?? ''),
				'memory_id'  => (int) ($row['memory_id'] ?? 0),
				'files'      => (int) ($row['files'] ?? 0),
				'detail'     => isset($row['detail']) && $row['detail'] !== '' ? $row['detail'] : null,
			],
			['%s', '%d', '%d', '%s', '%s', '%s', '%s', '%d', '%d', '%s']
		);
	}

	/** The memory a message was already saved as in this scope, or 0. */
	public static function savedAs(int $scopeId, string $midHash): int {
		$rows = Db::getResults('SELECT memory_id FROM ' . self::log() . ' WHERE scope_id = %d AND mid_hash = %s AND outcome = %s LIMIT 1', [$scopeId, $midHash, self::OUT_SAVED]);

		return (int) ($rows[0]['memory_id'] ?? 0);
	}

	/**
	 * @return array<int, array<string, mixed>> Newest first.
	 */
	public static function recent(int $addressId, int $limit = 50): array {
		return Db::getResults('SELECT * FROM ' . self::log() . ' WHERE address_id = %d ORDER BY id DESC LIMIT %d', [$addressId, max(1, $limit)]);
	}

	public static function logDays(): int {
		$days = (int) get_option(self::OPTION_LOG_DAYS, self::DEFAULT_LOG_DAYS);

		return $days > 0 ? $days : self::DEFAULT_LOG_DAYS;
	}

	/** Deletes log rows older than the days kept. Saved rows stay: they are what stops a second copy. */
	public static function prune(): int {
		global $wpdb;

		$table = self::log();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point.
		return (int) $wpdb->query(Db::prepare("DELETE FROM {$table} WHERE ts < %s AND outcome <> %s", [gmdate('Y-m-d H:i:s', time() - self::logDays() * DAY_IN_SECONDS), self::OUT_SAVED]));
	}

	// -----------------------------------------------------------------
	// Attachments
	// -----------------------------------------------------------------

	public static function filesDir(int $scopeId): string {
		return dirname(UploadStore::baseDir()) . '/mail-in/' . $scopeId;
	}

	/**
	 * Keeps one attachment's bytes under a random name and returns its id, or 0.
	 */
	public static function keepFile(int $memoryId, int $scopeId, string $name, string $mime, string $raw): int {
		global $wpdb;

		$dir = self::filesDir($scopeId);
		if (! UploadStore::ensureDir($dir)) {
			return 0;
		}

		$stored = bin2hex(random_bytes(16));
		$path   = $dir . '/' . $stored;
		if (file_put_contents($path, $raw) === false) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- binary bytes.
			return 0;
		}
		chmod($path, 0600);

		$ok = $wpdb->insert(
			self::files(),
			['memory_id' => $memoryId, 'scope_id' => $scopeId, 'name' => self::cleanName($name), 'stored_name' => $stored, 'mime' => substr($mime, 0, 100), 'size' => strlen($raw), 'created' => gmdate('Y-m-d H:i:s')],
			['%d', '%d', '%s', '%s', '%s', '%d', '%s']
		);
		if (! $ok) {
			unlink($path); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- rolling back a file we just wrote.

			return 0;
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function file(int $id): ?array {
		$rows = Db::getResults('SELECT * FROM ' . self::files() . ' WHERE id = %d', [$id]);

		return $rows[0] ?? null;
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public static function filesOf(int $memoryId): array {
		return Db::getResults('SELECT * FROM ' . self::files() . ' WHERE memory_id = %d ORDER BY id', [$memoryId]);
	}

	/** Deletes the attachments of memories, rows and bytes. */
	public static function deleteFilesOf(int $memoryId): void {
		global $wpdb;

		foreach (self::filesOf($memoryId) as $row) {
			$path = self::filesDir((int) $row['scope_id']) . '/' . basename((string) $row['stored_name']);
			if (is_file($path)) {
				unlink($path); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- our own stored attachment.
			}
		}
		$wpdb->delete(self::files(), ['memory_id' => $memoryId], ['%d']);
	}

	/** A file name safe to show and to send as a download name. */
	public static function cleanName(string $name): string {
		$name = (string) preg_replace('/[\x00-\x1f\x7f"\\\\\/:*?<>|]+/', '_', basename(str_replace('\\', '/', $name)));
		$name = trim($name, " .\t");

		return $name === '' ? 'attachment' : mb_substr($name, 0, 150);
	}
}
