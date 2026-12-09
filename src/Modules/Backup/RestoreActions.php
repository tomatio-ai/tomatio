<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Backup;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestoreFailed messages are escaped where they are shown (Notices::html(), Ui::callout()).

use AgentBrain\Modules\Admin\SettingsHub;

/**
 * #1297: the admin-post handlers behind "Restore a backup" on the Backups
 * tab. Two steps, each gated on ab_manage + manage_options (Restore::
 * canRestore()) and its own nonce:
 *
 *  1. prepare: fetch the chosen backup (a TomaTío Cloud copy, an undo
 *     backup held here, or an uploaded file with, for another brain's
 *     backup, its key), check it and show what it holds. The file waits in
 *     the private backups directory as the one pending restore (an hour at
 *     most); nothing in the brain changes.
 *  2. confirm: the administrator ticks the acknowledgement and restores.
 *     Restore::apply() takes the undo backup first.
 *
 * Results come back through a short-lived per-user message, since a
 * restore's message can be longer than a URL should carry.
 */
final class RestoreActions {

	public const ACTION_PREPARE       = 'ab_backup_restore_prepare';
	public const ACTION_CONFIRM       = 'ab_backup_restore_confirm';
	public const ACTION_CANCEL        = 'ab_backup_restore_cancel';
	public const ACTION_DOWNLOAD_UNDO = 'ab_backup_download_undo';

	public const OPTION_PENDING = 'ab_backup_restore_pending';

	public const PENDING_TTL = HOUR_IN_SECONDS;

	private const MESSAGE = 'ab_backup_restore_msg_';

	public static function register(): void {
		add_action('admin_post_' . self::ACTION_PREPARE, [self::class, 'handlePrepare']);
		add_action('admin_post_' . self::ACTION_CONFIRM, [self::class, 'handleConfirm']);
		add_action('admin_post_' . self::ACTION_CANCEL, [self::class, 'handleCancel']);
		add_action('admin_post_' . self::ACTION_DOWNLOAD_UNDO, [self::class, 'handleDownloadUndo']);
	}

	public static function handlePrepare(): void {
		$userId = self::gate(self::ACTION_PREPARE);
		self::raiseLimits();

		// One pending restore at a time: a new choice replaces the old one.
		self::discardPending();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in gate().
		$source = sanitize_key((string) wp_unslash($_POST['ab_source'] ?? ''));
		$id     = sanitize_text_field((string) wp_unslash($_POST['ab_backup_id'] ?? ''));
		// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput

		$token = bin2hex(random_bytes(16));
		$label = 'file';
		$file  = UndoBackups::dir() . '/pending-' . $token . '.tomatio-backup';
		$key   = null;

		try {
			if ($source === 'cloud') {
				$label = 'cloud:' . $id;
				self::fetchCloud($id, $file);
			} elseif ($source === 'undo') {
				$label  = 'undo:' . $id;
				$record = UndoBackups::find($id);
				if ($record === null) {
					throw new RestoreFailed('That undo backup is no longer on this server. Nothing was changed.');
				}
				if (! copy(UndoBackups::path($record), $file)) {
					throw new RestoreFailed('The undo backup could not be read. Nothing was changed.');
				}
			} elseif ($source === 'upload') {
				$label = 'file';
				$key   = self::uploaded($file);
			} else {
				throw new RestoreFailed('Choose a backup to restore. Nothing was changed.');
			}
			chmod($file, 0600);

			$summary = Restore::preview($file, $userId, $key);
		} catch (RestoreFailed $e) {
			wp_delete_file($file);
			self::finish($userId, 'error', $e->getMessage());
		}

		update_option(self::OPTION_PENDING, [
			'token'   => $token,
			'user'    => $userId,
			'file'    => basename($file),
			'label'   => $label,
			'key'     => $key !== null ? base64_encode($key) : '',
			'summary' => $summary,
			'created' => time(),
		], false);

		wp_safe_redirect(SettingsHub::url(SettingsHub::TAB_BACKUPS, ['ab_restore' => $token]) . '#ab-backup-restore');
		exit;
	}

	public static function handleConfirm(): void {
		$userId = self::gate(self::ACTION_CONFIRM);
		self::raiseLimits();

		$pending = self::pending();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in gate().
		$token      = sanitize_key((string) wp_unslash($_POST['ab_restore_token'] ?? ''));
		$understood = isset($_POST['ab_understand']) && $_POST['ab_understand'] === '1';
		// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput

		if ($pending === null || ! hash_equals($pending['token'], $token)) {
			self::finish($userId, 'error', __('That restore is no longer waiting (it expired or another one replaced it). Nothing was changed.', 'tomatio'));
		}
		if (! $understood) {
			self::finish($userId, 'error', __('Tick the box to confirm that this brain\'s content will be replaced. Nothing was changed.', 'tomatio'), ['ab_restore' => $token]);
		}
		if ($pending['summary']['errors'] !== []) {
			self::finish($userId, 'error', __('This backup cannot be restored here. Nothing was changed.', 'tomatio'), ['ab_restore' => $token]);
		}

		$file = UndoBackups::dir() . '/' . $pending['file'];
		$key  = $pending['key'] !== '' ? base64_decode($pending['key'], true) : null;

		try {
			$result = Restore::apply($file, $userId, $key === false ? '' : $key, $pending['label']);
		} catch (RestoreFailed $e) {
			self::discardPending();
			self::finish($userId, 'error', $e->getMessage());
		}
		self::discardPending();

		$message = sprintf(
			/* translators: 1: memories, 2: knowledge and procedures, 3: documents, 4: scopes. */
			__('The backup is restored: %1$d memories, %2$d knowledge and procedure pages, %3$d documents, %4$d scopes.', 'tomatio'),
			$result['counts']['memories'],
			$result['counts']['pages'],
			$result['counts']['documents'],
			$result['counts']['scopes']
		);
		if ($result['undo'] !== null) {
			$message .= ' ' . __('The brain as it was just before is kept as an undo backup at the top of the list: restore it to undo this.', 'tomatio');
		}
		self::finish($userId, 'success', $message);
	}

	public static function handleCancel(): void {
		$userId = self::gate(self::ACTION_CANCEL);
		self::discardPending();
		self::finish($userId, 'info', __('Restore cancelled. Nothing was changed.', 'tomatio'));
	}

	public static function handleDownloadUndo(): void {
		self::gate(self::ACTION_DOWNLOAD_UNDO);

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in gate().
		$record = UndoBackups::find(sanitize_key((string) wp_unslash($_POST['ab_backup_id'] ?? '')));
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ($record === null) {
			wp_die(esc_html__('That undo backup is no longer on this server.', 'tomatio'), 404);
		}

		$path = UndoBackups::path($record);
		nocache_headers();
		header('Content-Type: application/octet-stream');
		header('Content-Disposition: attachment; filename="tomatio-undo-backup-' . gmdate('Y-m-d-His', $record['created']) . '.tomatio-backup"');
		header('Content-Length: ' . (string) filesize($path));
		readfile($path); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streaming an encrypted file to an administrator.
		exit;
	}

	/**
	 * The pending restore, when there is one and it has not expired.
	 *
	 * @return array{token:string, user:int, file:string, label:string, key:string, summary:array<string, mixed>, created:int}|null
	 */
	public static function pending(): ?array {
		$pending = get_option(self::OPTION_PENDING);
		if (! is_array($pending) || ! is_string($pending['token'] ?? null) || ! is_string($pending['file'] ?? null) || ! is_array($pending['summary'] ?? null)) {
			return null;
		}
		if ((int) ($pending['created'] ?? 0) < time() - self::PENDING_TTL || ! is_file(UndoBackups::dir() . '/' . basename($pending['file']))) {
			self::discardPending();

			return null;
		}

		return [
			'token'   => $pending['token'],
			'user'    => (int) ($pending['user'] ?? 0),
			'file'    => basename($pending['file']),
			'label'   => (string) ($pending['label'] ?? 'file'),
			'key'     => (string) ($pending['key'] ?? ''),
			'summary' => $pending['summary'] + ['errors' => []],
			'created' => (int) $pending['created'],
		];
	}

	/** Removes the pending file and its record (and so the key of another brain's backup). */
	public static function discardPending(): void {
		$pending = get_option(self::OPTION_PENDING);
		if (is_array($pending) && is_string($pending['file'] ?? null) && preg_match('/^pending-[a-f0-9]{32}\.tomatio-backup$/', $pending['file']) === 1) {
			wp_delete_file(UndoBackups::dir() . '/' . $pending['file']);
		}
		delete_option(self::OPTION_PENDING);
	}

	/**
	 * The message for this user's last restore step, shown once.
	 *
	 * @return array{type:string, text:string}|null
	 */
	public static function takeMessage(int $userId): ?array {
		$message = get_transient(self::MESSAGE . $userId);
		if (! is_array($message) || ! is_string($message['type'] ?? null) || ! is_string($message['text'] ?? null)) {
			return null;
		}
		delete_transient(self::MESSAGE . $userId);

		return ['type' => $message['type'], 'text' => $message['text']];
	}

	private static function gate(string $action): int {
		$userId = get_current_user_id();
		if (! Restore::canRestore($userId)) {
			wp_die(esc_html__('Only administrators can restore a backup.', 'tomatio'), 403);
		}
		check_admin_referer($action);

		return $userId;
	}

	/**
	 * @throws RestoreFailed
	 */
	private static function fetchCloud(string $backupId, string $file): void {
		$list = UploadClient::listBackups();
		if (is_wp_error($list)) {
			throw new RestoreFailed('TomaTío Cloud could not list this brain\'s backups: ' . $list->get_error_message() . ' Nothing was changed.');
		}
		foreach ($list as $backup) {
			if ($backup['backup_id'] === $backupId && $backup['status'] === 'complete') {
				$result = UploadClient::download($backupId, (string) $backup['sha256'], $file);
				if (is_wp_error($result)) {
					throw new RestoreFailed($result->get_error_message() . ' Nothing was changed.');
				}

				return;
			}
		}

		throw new RestoreFailed('TomaTío Cloud has no finished backup with that id for this brain. Nothing was changed.');
	}

	/**
	 * Moves the uploaded backup into place and reads the key that came with
	 * it, if any (another brain's backup).
	 *
	 * @return string|null Raw key bytes, or null for this brain's own key.
	 * @throws RestoreFailed
	 */
	private static function uploaded(string $file): ?string {
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- checked in gate(); files are read as bytes, never echoed.
		$upload = $_FILES['ab_backup_file'] ?? null;
		if (! is_array($upload) || (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || ! is_uploaded_file((string) $upload['tmp_name'])) {
			throw new RestoreFailed('Choose a backup file to upload. Nothing was changed.');
		}
		if (! move_uploaded_file((string) $upload['tmp_name'], $file)) {
			throw new RestoreFailed('The uploaded backup could not be stored. Nothing was changed.');
		}

		$keyText = '';
		$keyFile = $_FILES['ab_backup_key_file'] ?? null;
		if (is_array($keyFile) && (int) ($keyFile['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && is_uploaded_file((string) $keyFile['tmp_name'])) {
			$keyText = (string) file_get_contents((string) $keyFile['tmp_name']);
			wp_delete_file((string) $keyFile['tmp_name']);
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput

		$keyText = trim($keyText);
		if ($keyText === '') {
			return null;
		}

		$key = base64_decode($keyText, true);
		if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES) {
			throw new RestoreFailed('That is not a backup key: a key file holds one line of base64, as "Download backup key" saves it. Nothing was changed.');
		}

		// This brain's own key means a backup of this brain.
		if (KeyManager::exists() && hash_equals(KeyManager::getOrCreateKey(), $key)) {
			return null;
		}

		return $key;
	}

	private static function raiseLimits(): void {
		if (function_exists('set_time_limit')) {
			// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- a restore can outlast the default limit.
			@set_time_limit(0);
		}
		wp_raise_memory_limit('admin');
	}

	/**
	 * @param array<string, string> $args
	 */
	private static function finish(int $userId, string $type, string $text, array $args = []): never {
		set_transient(self::MESSAGE . $userId, ['type' => $type, 'text' => $text], 10 * MINUTE_IN_SECONDS);
		wp_safe_redirect(SettingsHub::url(SettingsHub::TAB_BACKUPS, $args + ['ab_restore_done' => '1']) . '#ab-backup-restore');
		exit;
	}
}
