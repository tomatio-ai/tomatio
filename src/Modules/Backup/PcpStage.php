<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Backup;

use AgentBrain\Modules\Portability\Exports;

/**
 * #1297: the restorable half of a snapshot. Writes a full PCP archive of
 * the brain (the same archive TomaTío > Export and import makes) to
 * `pcp/brain.pcp.zip` (or `.tar` without the zip extension) inside the
 * snapshot's work directory, so a backup is restored by the same tested
 * writer that migrates a brain (Portability\Restores, RestoreWriter)
 * rather than by replaying the SQL dump. The SQL dump and the Markdown
 * pages stay in the snapshot for inspection by hand.
 *
 * Like MarkdownStage it degrades loudly, never silently: when the archive
 * cannot be built (a brain too large for one request, say), the snapshot
 * still holds the pages and the SQL, records an admin-visible warning and
 * an audit event, and the Backups page says that this backup cannot be
 * restored from the page.
 */
final class PcpStage {

	public const DIR = 'pcp';

	/** Basename without its extension (zip or tar). */
	public const BASENAME = 'brain.pcp';

	/**
	 * @return string|null The archive's path relative to $workDir, or null (warning recorded).
	 */
	public static function export(string $workDir): ?string {
		try {
			$built = ( new Exports() )->createBackupFile();
		} catch (\Throwable $exception) {
			self::warn('The full archive for restoring could not be built, so this backup cannot be restored from the Backups page: ' . $exception->getMessage());

			return null;
		}

		$extension = str_ends_with($built['path'], '.tar') ? 'tar' : 'zip';
		$relative  = self::DIR . '/' . self::BASENAME . '.' . $extension;
		$target    = rtrim($workDir, '/') . '/' . $relative;

		if (! is_dir(dirname($target)) && ! mkdir(dirname($target), 0700, true) && ! is_dir(dirname($target))) {
			wp_delete_file($built['path']);
			self::warn('The full archive for restoring could not be placed in the snapshot.');

			return null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- moving our own temp file.
		if (! @rename($built['path'], $target) && ! ( @copy($built['path'], $target) && file_exists($target) )) {
			wp_delete_file($built['path']);
			self::warn('The full archive for restoring could not be placed in the snapshot.');

			return null;
		}
		wp_delete_file($built['path']);

		return $relative;
	}

	/**
	 * The archive inside an unpacked snapshot, or null when the snapshot
	 * predates #1297 or its archive could not be built.
	 */
	public static function find(string $unpackedDir): ?string {
		foreach (['zip', 'tar'] as $extension) {
			$path = rtrim($unpackedDir, '/') . '/' . self::DIR . '/' . self::BASENAME . '.' . $extension;
			if (is_file($path)) {
				return $path;
			}
		}

		return null;
	}

	private static function warn(string $message): void {
		update_option(MarkdownStage::OPTION_LAST_WARNING, $message, false);

		\AgentBrain\Core\Hooks::action('audit', [
			'actor_id'    => function_exists('get_current_user_id') ? get_current_user_id() : 0,
			'event'       => 'backup.pcp_export_degraded',
			'status'      => 'error',
			'object_type' => 'backup',
			'object_id'   => null,
			'meta'        => ['message' => $message],
		]);
	}
}
