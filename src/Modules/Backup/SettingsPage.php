<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Backup;

use AgentBrain\Modules\Admin\Confirm;
use AgentBrain\Modules\Admin\Notices;
use AgentBrain\Modules\Admin\SettingsHub;
use AgentBrain\Modules\Admin\Ui;
use AgentBrain\Modules\Cloud\Connector;

/**
 * Curator-facing backups screen: enable/disable the daily cron, trigger a
 * manual "Back up now", download the encryption key, and (administrators,
 * #1297) restore a backup. Follows the same ab_manage + nonce gating as
 * Cloud\Settings.
 *
 * Admin IA wave (Unit S): this used to be its own admin_options page. It
 * is now the Backups tab of SettingsHub (agent-brain-settings); the old
 * slug (ab-backups) stays registered as a hidden page under the
 * core-hidden `options.php` parent purely so old bookmarks/links redirect
 * to the hub instead of 404ing.
 */
final class SettingsPage {

	public const CAPABILITY = 'ab_manage';
	public const PAGE_SLUG  = 'ab-backups';

	public const ACTION_TOGGLE_ENABLED = 'ab_backup_toggle_enabled';

	public static function registerPage(): void {
		$hook = add_submenu_page(
			'options.php',
			__('TomaTío Backups', 'tomatio'),
			__('TomaTío Backups', 'tomatio'),
			self::CAPABILITY,
			self::PAGE_SLUG,
			[self::class, 'renderPage']
		);

		if (is_string($hook)) {
			add_action('load-' . $hook, [self::class, 'redirectToHub']);
		}
	}

	/**
	 * Fired on `load-{hook}` for the old ab-backups slug, before any
	 * output — forwards straight to the Backups tab of the settings hub,
	 * preserving whatever query args the old link carried (minus `page`).
	 */
	public static function redirectToHub(): void {
		wp_safe_redirect(self::hubRedirectUrl());
		exit;
	}

	public static function hubRedirectUrl(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect, no state change.
		$args = wp_unslash($_GET);
		unset($args['page']);

		/** @var array<string, string> $args */
		return SettingsHub::url(SettingsHub::TAB_BACKUPS, $args);
	}

	public static function registerAdminNotice(): void {
		add_action('admin_notices', [self::class, 'renderDegradedNotice']);
	}

	public static function renderDegradedNotice(): void {
		if (! current_user_can(self::CAPABILITY)) {
			return;
		}

		$warning = get_option(MarkdownStage::OPTION_LAST_WARNING);
		if (! is_string($warning) || $warning === '') {
			return;
		}

		printf(
			'<div class="notice notice-warning" role="status"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: %s: warning message. */
					__('TomaTío Backups: %s', 'tomatio'),
					$warning
				)
			)
		);
	}

	public static function renderPage(): void {
		if (! current_user_can(self::CAPABILITY)) {
			wp_die(esc_html__('You do not have permission to manage backups.', 'tomatio'), 403);
		}

		echo '<div class="wrap"><h1>' . esc_html__('TomaTío Backups', 'tomatio') . '</h1>';
		self::renderBody();
		echo '</div>';
	}

	/**
	 * The tab body, without the outer `<div class="wrap"><h1>` — called by
	 * SettingsHub for the Backups tab (capability already checked there).
	 * #751: one row per setting or action, one Save bar for the switch.
	 */
	public static function renderBody(): void {
		self::renderResultNotice();

		$connected = Connector::isConnected();
		$enabled   = (bool) get_option(Cron::OPTION_ENABLED, false);
		$hasKey    = KeyManager::exists();
		$post      = esc_url(admin_url('admin-post.php'));

		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui escapes what it emits.
		if (! $connected) {
			echo Ui::callout(
				'warn',
				__('Connect the cloud first.', 'tomatio'),
				esc_html__('Backups go to the cloud (Settings > Summarising), so the daily backup, Back up now and the backup key wait until this site is connected.', 'tomatio'),
				'<a class="button" href="' . esc_url(SettingsHub::url(SettingsHub::TAB_CLOUD)) . '">' . esc_html__('Go to Summarising', 'tomatio') . '</a>'
			);
		}

		if (! $enabled) {
			$now = esc_html__('Off: no automatic backups.', 'tomatio');
		} elseif ($connected) {
			$now = esc_html__('On: an encrypted copy goes to the cloud once a day.', 'tomatio');
		} else {
			$now = esc_html__('On, but waiting until the cloud is connected.', 'tomatio');
		}

		echo '<section class="ab-ui-card"><h3 class="ab-ui-kicker">' . esc_html__('Daily backup', 'tomatio') . '</h3>';
		echo '<form method="post" action="' . $post . '">';
		wp_nonce_field(self::ACTION_TOGGLE_ENABLED);
		echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION_TOGGLE_ENABLED) . '" />';
		echo Ui::setting(__('Back up every day', 'tomatio'), $now, Ui::toggle('ab_backup_enabled', 'ab_backup_enabled', $enabled), 'ab_backup_enabled');
		echo Ui::saveBar('ab_backup_save');
		echo '</form></section>';

		$button = static function (string $action, string $name, string $label, bool $disabled): string {
			return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
				. wp_nonce_field($action, '_wpnonce', true, false)
				. '<input type="hidden" name="action" value="' . esc_attr($action) . '" />'
				. '<button type="submit" name="' . esc_attr($name) . '" value="1" class="button"' . ($disabled ? ' disabled="disabled"' : '') . '>' . esc_html($label) . '</button></form>';
		};

		echo '<section class="ab-ui-card"><h3 class="ab-ui-kicker">' . esc_html__('Now and the key', 'tomatio') . '</h3>';
		echo Ui::setting(
			__('Back up now', 'tomatio'),
			esc_html__('Sends an encrypted copy to the cloud right away. A large site keeps going in the background.', 'tomatio'),
			$button(AdminActions::ACTION_BACKUP_NOW, 'ab_backup_now', __('Back up now', 'tomatio'), ! $connected)
		);
		echo Ui::setting(
			__('Backup key', 'tomatio'),
			$hasKey
				? esc_html__('Made. Keep a copy somewhere safe: backups can only ever be decrypted with it, and the cloud never has one.', 'tomatio')
				: esc_html__('Not made yet. Backups can only ever be decrypted with it, and the cloud never has a copy.', 'tomatio'),
			$button(AdminActions::ACTION_DOWNLOAD_KEY, 'ab_backup_key', $hasKey ? __('Download backup key', 'tomatio') : __('Generate and download backup key', 'tomatio'), ! $connected && ! $hasKey)
		);
		echo '</section>';
		// phpcs:enable

		self::renderRestore($connected);
	}

	// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- $post is esc_url()'d once; Confirm::attr() escapes; Ui escapes what it emits.

	/**
	 * #1297: "Restore a backup". Lists what can be restored (undo backups
	 * kept here, TomaTío Cloud copies, an uploaded file) or, once one is
	 * chosen, what it holds and the confirmation.
	 */
	private static function renderRestore(bool $connected): void {
		$userId = get_current_user_id();
		$post   = esc_url(admin_url('admin-post.php'));

		echo '<section class="ab-ui-card" id="ab-backup-restore"><h3 class="ab-ui-kicker">' . esc_html__('Restore a backup', 'tomatio') . '</h3>';

		$message = RestoreActions::takeMessage($userId);
		if ($message !== null) {
			echo Notices::html($message['type'], $message['text'], false); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Notices::html() escapes.
		}

		if (! Restore::canRestore($userId)) {
			echo '<p>' . esc_html__('Only administrators can restore a backup.', 'tomatio') . '</p></section>';

			return;
		}

		$pending = RestoreActions::pending();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: which pending restore to show.
		$token = sanitize_key((string) wp_unslash($_GET['ab_restore'] ?? ''));
		if ($pending !== null && $token !== '' && hash_equals($pending['token'], $token)) {
			self::renderPreview($pending, $post);
			echo '</section>';

			return;
		}

		echo '<p>' . esc_html__('Restoring puts this brain back to a backup: its memories, pages, documents, scopes and projects are replaced by the backup\'s. A backup of the brain as it is now is taken first, so a restore can itself be undone. You see what a backup holds before anything changes.', 'tomatio') . '</p>';

		$restoreButton = static function (string $source, string $id, string $label) use ($post): string {
			return '<form method="post" action="' . $post . '">'
				. wp_nonce_field(RestoreActions::ACTION_PREPARE, '_wpnonce', true, false)
				. '<input type="hidden" name="action" value="' . esc_attr(RestoreActions::ACTION_PREPARE) . '" />'
				. '<input type="hidden" name="ab_source" value="' . esc_attr($source) . '" />'
				. '<input type="hidden" name="ab_backup_id" value="' . esc_attr($id) . '" />'
				. '<button type="submit" class="button" aria-label="' . esc_attr($label) . '">' . esc_html__('Check and restore…', 'tomatio') . '</button></form>';
		};

		foreach (UndoBackups::all() as $undo) {
			$when = wp_date((string) get_option('date_format') . ' ' . (string) get_option('time_format'), $undo['created']);
			$download = '<form method="post" action="' . $post . '">'
				. wp_nonce_field(RestoreActions::ACTION_DOWNLOAD_UNDO, '_wpnonce', true, false)
				. '<input type="hidden" name="action" value="' . esc_attr(RestoreActions::ACTION_DOWNLOAD_UNDO) . '" />'
				. '<input type="hidden" name="ab_backup_id" value="' . esc_attr($undo['id']) . '" />'
				. '<button type="submit" class="button-link">' . esc_html__('Download', 'tomatio') . '</button></form>';
			echo Ui::setting(
				/* translators: %s: date and time. */
				sprintf(__('Undo backup, %s', 'tomatio'), (string) $when),
				esc_html(sprintf(
					/* translators: %s: file size. */
					__('The brain as it was just before a restore, kept on this server (%s, encrypted).', 'tomatio'),
					size_format($undo['bytes'])
				)),
				$restoreButton('undo', $undo['id'], sprintf(__('Restore the undo backup of %s', 'tomatio'), (string) $when)) . $download
			);
		}

		if ($connected) {
			$cloud = UploadClient::listBackups();
			if (is_wp_error($cloud)) {
				echo Ui::callout('warn', __('TomaTío Cloud did not list the backups.', 'tomatio'), esc_html($cloud->get_error_message()));
			} else {
				$complete = array_values(array_filter($cloud, static fn (array $backup): bool => $backup['status'] === 'complete'));
				usort($complete, static fn (array $a, array $b): int => (int) $b['created'] <=> (int) $a['created']);
				if ($complete === []) {
					echo Ui::setting(__('TomaTío Cloud', 'tomatio'), esc_html__('No finished backups yet. Back up now to make one.', 'tomatio'), '');
				}
				foreach ($complete as $backup) {
					$when = wp_date((string) get_option('date_format') . ' ' . (string) get_option('time_format'), (int) $backup['created']);
					echo Ui::setting(
						/* translators: %s: date and time. */
						sprintf(__('Cloud backup, %s', 'tomatio'), (string) $when),
						esc_html(sprintf(
							/* translators: %s: file size. */
							__('In TomaTío Cloud, %s, encrypted with this brain\'s backup key.', 'tomatio'),
							size_format((int) $backup['bytes'])
						)),
						$restoreButton('cloud', (string) $backup['backup_id'], sprintf(__('Restore the cloud backup of %s', 'tomatio'), (string) $when))
					);
				}
			}
		}

		echo '<form method="post" action="' . $post . '" enctype="multipart/form-data" class="ab-ui-set">';
		wp_nonce_field(RestoreActions::ACTION_PREPARE);
		echo '<input type="hidden" name="action" value="' . esc_attr(RestoreActions::ACTION_PREPARE) . '" />';
		echo '<input type="hidden" name="ab_source" value="upload" />';
		echo '<div class="ab-ui-set-text"><label class="ab-ui-set-title" for="ab_backup_file">' . esc_html__('From a backup file', 'tomatio') . '</label>';
		echo '<span class="ab-ui-set-now">' . esc_html__('A backup of this brain restores over it. A backup of another brain needs its backup key and an empty brain: it is migrated here, like Migrate a brain here.', 'tomatio') . '</span></div>';
		echo '<div class="ab-ui-set-control"><input type="file" id="ab_backup_file" name="ab_backup_file" required="required" /> ';
		echo '<label for="ab_backup_key_file">' . esc_html__('Backup key (another brain\'s only)', 'tomatio') . '</label> <input type="file" id="ab_backup_key_file" name="ab_backup_key_file" accept=".txt" /> ';
		echo '<button type="submit" class="button">' . esc_html__('Check and restore…', 'tomatio') . '</button></div>';
		echo '</form>';

		echo '</section>';
	}

	/**
	 * What the chosen backup holds, its problems, and the confirmation.
	 *
	 * @param array{token:string, label:string, summary:array<string, mixed>} $pending
	 */
	private static function renderPreview(array $pending, string $post): void {
		$summary = $pending['summary'];
		$taken   = strtotime((string) ($summary['exported_at'] ?? ''));
		$errors  = array_values(array_map('strval', (array) ($summary['errors'] ?? [])));
		$same    = ! empty($summary['same_brain']);

		$facts = [
			__('Made', 'tomatio')                    => $taken !== false ? esc_html((string) wp_date((string) get_option('date_format') . ' ' . (string) get_option('time_format'), $taken)) : esc_html__('unknown', 'tomatio'),
			__('From', 'tomatio')                    => $same ? esc_html__('this brain', 'tomatio') : esc_html__('another brain (its key was given)', 'tomatio'),
			__('Memories', 'tomatio')                => esc_html(number_format_i18n((int) ($summary['memories'] ?? 0))),
			__('Knowledge and procedures', 'tomatio') => esc_html(number_format_i18n((int) ($summary['pages'] ?? 0))),
			__('Documents', 'tomatio')               => esc_html(number_format_i18n((int) ($summary['documents'] ?? 0))),
			__('Scopes', 'tomatio')                  => esc_html(number_format_i18n((int) ($summary['scopes'] ?? 0))),
			__('People', 'tomatio')                  => esc_html(number_format_i18n((int) ($summary['people'] ?? 0))),
			__('Agents', 'tomatio')                  => esc_html(number_format_i18n((int) ($summary['agents'] ?? 0))),
		];

		echo '<h4>' . esc_html__('What this backup holds', 'tomatio') . '</h4>';
		echo Ui::facts($facts);

		if ($errors !== []) {
			echo Ui::callout('bad', __('This backup cannot be restored here.', 'tomatio'), esc_html(implode(' ', array_slice($errors, 0, 5))) . ' ' . esc_html__('Nothing was changed.', 'tomatio'));
		} else {
			foreach ((array) ($summary['notes'] ?? []) as $note) {
				echo '<p>' . esc_html((string) $note) . '</p>';
			}
		}

		if ($errors === []) {
			echo '<form method="post" action="' . $post . '"' . Confirm::attr(Confirm::message(
				$same ? __('Replace this brain\'s content with this backup', 'tomatio') : __('Migrate this backup into this brain', 'tomatio'),
				__('A backup of the brain as it is now is taken first: restore it to undo this', 'tomatio')
			)) . '>';
			wp_nonce_field(RestoreActions::ACTION_CONFIRM);
			echo '<input type="hidden" name="action" value="' . esc_attr(RestoreActions::ACTION_CONFIRM) . '" />';
			echo '<input type="hidden" name="ab_restore_token" value="' . esc_attr($pending['token']) . '" />';
			echo '<p><label><input type="checkbox" name="ab_understand" value="1" required="required" /> ';
			echo esc_html($same
				? __('I understand: a backup of this brain as it is now is taken first, then its memories, pages, documents, scopes and projects are replaced by this backup\'s.', 'tomatio')
				: __('I understand: this backup is migrated into this empty brain.', 'tomatio'));
			echo '</label></p>';
			echo '<p><button type="submit" class="button button-primary">' . esc_html__('Restore this backup', 'tomatio') . '</button></p>';
			echo '</form>';
		}

		echo '<form method="post" action="' . $post . '">';
		wp_nonce_field(RestoreActions::ACTION_CANCEL);
		echo '<input type="hidden" name="action" value="' . esc_attr(RestoreActions::ACTION_CANCEL) . '" />';
		echo '<button type="submit" class="button">' . esc_html__('Cancel', 'tomatio') . '</button></form>';
	}

	// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped

	/**
	 * Confirms the outcome of the Save / Back up now actions (their
	 * admin-post handlers redirect back here with one of these flags).
	 */
	private static function renderResultNotice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only result flags set by our own redirects.
		if (isset($_GET['ab_backup_saved'])) {
			$notice = ['success', __('Backup settings saved.', 'tomatio')];
		} elseif (isset($_GET['ab_backup_ok'])) {
			$notice = ['success', __('Backup finished and was sent to the cloud.', 'tomatio')];
		} elseif (isset($_GET['ab_backup_started'])) {
			$notice = ['info', __('Backup started. A large site keeps going in the background; check back shortly.', 'tomatio')];
		} elseif (isset($_GET['ab_backup_error'])) {
			$notice = ['error', __('The backup ran but reported a problem. See the warning above or the Health tab.', 'tomatio')];
		} else {
			return;
		}
		// phpcs:enable

		echo Notices::html($notice[0], $notice[1]); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Notices::html() escapes.
	}

	public static function handleToggleEnabled(): void {
		if (! current_user_can(self::CAPABILITY)) {
			wp_die(esc_html__('You do not have permission to manage backups.', 'tomatio'), 403);
		}

		check_admin_referer(self::ACTION_TOGGLE_ENABLED);

		$enabled = isset($_POST['ab_backup_enabled']) && $_POST['ab_backup_enabled'] === '1';
		update_option(Cron::OPTION_ENABLED, $enabled);

		wp_safe_redirect(SettingsHub::url(SettingsHub::TAB_BACKUPS, ['ab_backup_saved' => '1']));
		exit;
	}
}
