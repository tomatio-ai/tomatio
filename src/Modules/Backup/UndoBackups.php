<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Backup;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestoreFailed messages are escaped where they are shown (Notices::html(), Ui::callout()).

use AgentBrain\Modules\Portability\ExportStore;

/**
 * #1297: the backup a restore takes of the brain first, so the restore can
 * itself be undone. An ordinary encrypted snapshot (Snapshot::build(), with
 * its full archive), kept on this server in the private directory exports
 * use (ExportStore, never under uploads/) and, when the cloud is connected,
 * also sent to TomaTío Cloud like any backup. Keeping it here means undo
 * works without the cloud, and at once.
 *
 * The newest KEEP are kept; older ones are deleted when a new one is
 * taken. A completed forget deletes them all (ForgetPropagationListener),
 * as it does every cloud backup made before it.
 */
final class UndoBackups {

	public const OPTION = 'ab_backup_undo';

	public const KEEP = 3;

	private const SUBDIR = 'backups';

	private const NAME_PATTERN = '/^undo-[a-f0-9]{32}\.tomatio-backup$/';

	/**
	 * Takes the undo backup. Throws RestoreFailed when it cannot be made, or
	 * made restorable: a restore never runs without one.
	 *
	 * @return array{id:string, file:string, created:int, bytes:int, sha256:string, by:int, cloud:string}
	 */
	public static function take(int $userId): array {
		try {
			$snapshot = Snapshot::build();
		} catch (\Throwable $e) {
			throw new RestoreFailed('The undo backup of this brain could not be made, so nothing was restored: ' . $e->getMessage());
		}

		if ($snapshot['pcp'] === null) {
			wp_delete_file($snapshot['path']);
			throw new RestoreFailed('The undo backup of this brain could not hold a full archive, so it could not be restored later; nothing was restored.');
		}

		$dir = self::dir();
		$id  = bin2hex(random_bytes(16));
		$file = 'undo-' . $id . '.tomatio-backup';

		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- moving our own temp file.
		if (! @rename($snapshot['path'], $dir . '/' . $file) && ! @copy($snapshot['path'], $dir . '/' . $file)) {
			wp_delete_file($snapshot['path']);
			throw new RestoreFailed('The undo backup of this brain could not be stored on this server, so nothing was restored.');
		}
		wp_delete_file($snapshot['path']);
		chmod($dir . '/' . $file, 0600);

		$record = [
			'id'      => $id,
			'file'    => $file,
			'created' => time(),
			'bytes'   => $snapshot['bytes'],
			'sha256'  => $snapshot['sha256'],
			'by'      => $userId,
			'cloud'   => '',
		];

		// Also to the cloud when it is connected; the copy here is what undo uses.
		if (\AgentBrain\Modules\Cloud\Connector::isConnected()) {
			$cloudId = wp_generate_uuid4();
			if (UploadClient::upload($cloudId, $dir . '/' . $file, $snapshot['bytes'], $snapshot['sha256']) === true) {
				$record['cloud'] = $cloudId;
			}
		}

		$records = array_merge([$record], self::all());
		foreach (array_slice($records, self::KEEP) as $old) {
			wp_delete_file($dir . '/' . $old['file']);
		}
		update_option(self::OPTION, array_slice($records, 0, self::KEEP), false);

		return $record;
	}

	/**
	 * Newest first; entries whose file is gone are left out.
	 *
	 * @return array<int, array{id:string, file:string, created:int, bytes:int, sha256:string, by:int, cloud:string}>
	 */
	public static function all(): array {
		$records = get_option(self::OPTION, []);
		if (! is_array($records)) {
			return [];
		}

		$dir = self::dir();
		$out = [];
		foreach ($records as $record) {
			if (! is_array($record) || ! is_string($record['file'] ?? null) || preg_match(self::NAME_PATTERN, $record['file']) !== 1 || ! is_file($dir . '/' . $record['file'])) {
				continue;
			}
			$out[] = [
				'id'      => (string) ($record['id'] ?? ''),
				'file'    => $record['file'],
				'created' => (int) ($record['created'] ?? 0),
				'bytes'   => (int) ($record['bytes'] ?? 0),
				'sha256'  => (string) ($record['sha256'] ?? ''),
				'by'      => (int) ($record['by'] ?? 0),
				'cloud'   => (string) ($record['cloud'] ?? ''),
			];
		}

		return $out;
	}

	/**
	 * @return array{id:string, file:string, created:int, bytes:int, sha256:string, by:int, cloud:string}|null
	 */
	public static function find(string $id): ?array {
		foreach (self::all() as $record) {
			if (hash_equals($record['id'], $id)) {
				return $record;
			}
		}

		return null;
	}

	/**
	 * @param array{file:string} $record
	 */
	public static function path(array $record): string {
		return self::dir() . '/' . $record['file'];
	}

	/** Deletes every undo backup here (a completed forget). */
	public static function deleteAll(): int {
		$dir     = self::dir();
		$removed = 0;
		foreach ((array) glob($dir . '/undo-*.tomatio-backup') as $file) {
			if (preg_match(self::NAME_PATTERN, basename((string) $file)) === 1) {
				wp_delete_file((string) $file);
				++$removed;
			}
		}
		delete_option(self::OPTION);

		return $removed;
	}

	/** Where backups waiting to be restored, and undo backups, are held. */
	public static function dir(): string {
		$dir = rtrim(( new ExportStore() )->location()['dir'], '/') . '/' . self::SUBDIR;
		if (! is_dir($dir)) {
			wp_mkdir_p($dir);
			chmod($dir, 0700);
		}

		return $dir;
	}
}
