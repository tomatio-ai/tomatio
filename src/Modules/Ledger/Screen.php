<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Ledger;

use AgentBrain\Modules\Admin\EventLabels;
use AgentBrain\Modules\Admin\SettingsHub;
use AgentBrain\Modules\Admin\Ui;
use AgentBrain\Modules\Identity\Capabilities;

/**
 * #1264: the ledger in wp-admin.
 *
 *  - Settings > Ledger (curators who manage the brain): recording and
 *    anchoring switches, the timestamp services, where the chain stands,
 *    the latest seal to keep somewhere else, and Seal now / Verify now.
 *  - Users > My ledger (every signed-in person, not agents): their
 *    passkeys, what they did or what was done on their behalf, signing
 *    entries off with a passkey, and their evidence download.
 *
 * Passkey steps run over admin-ajax (JSON in, JSON out, one nonce);
 * the browser half is assets/ledger-passkey.js.
 */
final class Screen {

	public const SLUG = 'tomatio-my-ledger';

	public const ACTION_SAVE = 'tomatio_ledger_settings';

	public const ACTION_SEAL = 'tomatio_ledger_seal_now';

	public const ACTION_VERIFY = 'tomatio_ledger_verify_now';

	public const ACTION_PASSKEY = 'tomatio_ledger_passkey';

	public const AJAX_NONCE = 'tomatio_ledger_ajax';

	/** admin-ajax action => handler. */
	public const AJAX = [
		'tomatio_ledger_pk_reg_begin'  => 'ajaxRegisterBegin',
		'tomatio_ledger_pk_reg_finish' => 'ajaxRegisterFinish',
		'tomatio_ledger_sign_begin'    => 'ajaxSignBegin',
		'tomatio_ledger_sign_finish'   => 'ajaxSignFinish',
	];

	public const PER_PAGE = 50;

	private const VERIFY_TRANSIENT = 'ab_ledger_verify_';

	private static string $hook = '';

	public static function register(): void {
		add_action('admin_menu', [self::class, 'addPage'], 20);
		add_action('admin_post_' . self::ACTION_SAVE, [self::class, 'handleSave']);
		add_action('admin_post_' . self::ACTION_SEAL, [self::class, 'handleSeal']);
		add_action('admin_post_' . self::ACTION_VERIFY, [self::class, 'handleVerify']);
		add_action('admin_post_' . self::ACTION_PASSKEY, [self::class, 'handlePasskey']);
		foreach (self::AJAX as $action => $method) {
			add_action('wp_ajax_' . $action, [self::class, $method]);
		}
		add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
	}

	/** A signed-in person, not an agent account. */
	public static function isPerson(int $userId): bool {
		if ($userId <= 0) {
			return false;
		}

		$user = get_userdata($userId);

		return $user instanceof \WP_User && ! in_array(Capabilities::ROLE_AGENT, (array) $user->roles, true);
	}

	public static function addPage(): void {
		if (! self::isPerson(get_current_user_id())) {
			return;
		}

		$hook       = add_users_page(__('My ledger', 'tomatio'), __('My ledger', 'tomatio'), 'read', self::SLUG, [self::class, 'renderPersonal']);
		self::$hook = is_string($hook) ? $hook : '';
	}

	/**
	 * @param array<string, string> $args
	 */
	public static function personalUrl(array $args = []): string {
		$base = current_user_can('edit_users') ? 'users.php' : 'profile.php';

		return add_query_arg(array_merge(['page' => self::SLUG], $args), admin_url($base));
	}

	/**
	 * @param mixed $hook
	 */
	public static function enqueue($hook): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page check.
		$page = isset($_GET['page']) ? sanitize_key(wp_unslash((string) $_GET['page'])) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page check.
		$tab  = isset($_GET['tab']) ? sanitize_key(wp_unslash((string) $_GET['tab'])) : '';
		$mine = $page === self::SLUG || (self::$hook !== '' && $hook === self::$hook);
		if ((! $mine && ! ($page === SettingsHub::PAGE_SLUG && $tab === SettingsHub::TAB_LEDGER)) || ! defined('AGENT_BRAIN_PLUGIN_FILE')) {
			return;
		}

		wp_enqueue_script('tomatio-ledger-passkey', plugins_url('assets/ledger-passkey.js', AGENT_BRAIN_PLUGIN_FILE), [], \AgentBrain\Core\AssetVersion::of('assets/ledger-passkey.js'), true);
		wp_add_inline_script('tomatio-ledger-passkey', 'window.tomatioLedger = ' . wp_json_encode(self::scriptConfig()) . ';', 'before');
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function scriptConfig(): array {
		return [
			'ajaxUrl' => admin_url('admin-ajax.php'),
			'nonce'   => wp_create_nonce(self::AJAX_NONCE),
			'text'    => [
				'unsupported' => __('This browser cannot use passkeys here. Passkeys need a secure (https) site and a recent browser.', 'tomatio'),
				'working'     => __('Follow your browser or device to use your passkey.', 'tomatio'),
				'added'       => __('Passkey added. Reloading…', 'tomatio'),
				'signed'      => __('Signed. Reloading…', 'tomatio'),
				'none'        => __('Choose at least one entry to sign.', 'tomatio'),
				'cancelled'   => __('Cancelled. Nothing was saved.', 'tomatio'),
				'failed'      => __('That did not work:', 'tomatio'),
				'copied'      => __('Copied.', 'tomatio'),
			],
		];
	}

	// ---------------------------------------------------------------------
	// Settings > Ledger.

	public static function renderSettingsBody(): void {
		self::settingsNotices();

		$enabled   = Recorder::enabled();
		$anchoring = Anchorer::enabled();
		$tsa       = (string) get_option(Tsa::OPTION_TSA_URLS, '');
		$ots       = (string) get_option(Tsa::OPTION_OTS_CALENDARS, '');

		echo '<section class="ab-ui-card">';
		echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
		wp_nonce_field(self::ACTION_SAVE);
		echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION_SAVE) . '" />';

		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui escapes what it emits.
		echo Ui::setting(
			__('Record who did or decided what', 'tomatio'),
			$enabled
				? esc_html__('On: every write is added to the ledger.', 'tomatio')
				: esc_html__('Off: nothing new is added. What is there stays sealed.', 'tomatio'),
			Ui::toggle(Recorder::OPTION_ENABLED, 'ab_ledger_enabled', $enabled),
			'ab_ledger_enabled',
			'<p>' . esc_html__('On by default. Each write by a person or an agent gets a ledger entry. Entries are sealed into a chain every few minutes, so a change to an old entry shows.', 'tomatio') . '</p>'
		);
		echo Ui::setting(
			__('Timestamp each seal with outside services', 'tomatio'),
			$anchoring
				? esc_html__('On: each seal is sent to the services below.', 'tomatio')
				: esc_html__('Off: seals are kept only in this brain.', 'tomatio'),
			Ui::toggle(Anchorer::OPTION_ENABLED, 'ab_ledger_anchoring', $anchoring),
			'ab_ledger_anchoring',
			'<p>' . esc_html__('Off by default. Only the seal (a 64-character hash) leaves this site, never content. An outside timestamp proves the record existed at that time, which this site alone cannot prove.', 'tomatio') . '</p>'
		);
		echo Ui::setting(
			__('Timestamp services (RFC 3161), one per line', 'tomatio'),
			$tsa === '' ? esc_html__('Using the defaults.', 'tomatio') : esc_html__('Using your list.', 'tomatio'),
			'<textarea class="large-text code" rows="3" id="ab_ledger_tsa_urls" name="' . esc_attr(Tsa::OPTION_TSA_URLS) . '" placeholder="' . esc_attr(implode("\n", Tsa::DEFAULT_TSA_URLS)) . '">' . esc_textarea($tsa) . '</textarea>',
			'ab_ledger_tsa_urls',
			'<p>' . esc_html__('Leave empty to use the defaults shown. The first that answers is used.', 'tomatio') . '</p>'
			. '<p>' . esc_html__('For court use in the EU, add a qualified timestamp service from the EU Trusted List (eIDAS). A qualified timestamp is presumed accurate by law in every EU country. Most charge a fee.', 'tomatio') . '</p>',
			true
		);
		echo Ui::setting(
			__('OpenTimestamps calendars (Bitcoin), one per line', 'tomatio'),
			$ots === '' ? esc_html__('Using the defaults.', 'tomatio') : esc_html__('Using your list.', 'tomatio'),
			'<textarea class="large-text code" rows="3" id="ab_ledger_ots_calendars" name="' . esc_attr(Tsa::OPTION_OTS_CALENDARS) . '" placeholder="' . esc_attr(implode("\n", Tsa::DEFAULT_OTS_CALENDARS)) . '">' . esc_textarea($ots) . '</textarea>',
			'ab_ledger_ots_calendars',
			'<p>' . esc_html__('Leave empty to use the defaults shown. Free. The proof is complete once the Bitcoin block is mined, a few hours later.', 'tomatio') . '</p>',
			true
		);
		echo Ui::saveBar('ab_ledger_save');
		// phpcs:enable
		echo '</form></section>';

		self::renderStatus();
	}

	private static function settingsNotices(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only status flags.
		$saved  = isset($_GET['ab_ledger_saved']);
		$error  = isset($_GET['ab_ledger_error']) ? sanitize_key(wp_unslash((string) $_GET['ab_ledger_error'])) : '';
		$sealed = isset($_GET['ab_ledger_sealed']) ? absint(wp_unslash((string) $_GET['ab_ledger_sealed'])) : null;
		$verify = isset($_GET['ab_ledger_verified']);
		// phpcs:enable

		if ($saved) {
			echo '<div class="notice notice-success inline" role="status"><p>' . esc_html__('Ledger settings saved.', 'tomatio') . '</p></div>';
		}
		if ($error === 'url') {
			echo '<div class="notice notice-error inline" role="alert"><p>' . esc_html__('Each service must be a web address starting with http:// or https://; nothing was saved.', 'tomatio') . '</p></div>';
		}
		if ($sealed !== null) {
			echo '<div class="notice notice-success inline" role="status"><p>' . esc_html(
				$sealed === 0
					? __('Nothing new to seal.', 'tomatio')
					/* translators: %d: number of batches sealed */
					: sprintf(_n('Sealed %d batch.', 'Sealed %d batches.', $sealed, 'tomatio'), $sealed)
			) . '</p></div>';
		}
		if ($verify) {
			$report = get_transient(self::VERIFY_TRANSIENT . get_current_user_id());
			if (is_array($report)) {
				self::renderVerifyReport($report);
			}
		}
	}

	/**
	 * @param array<string, mixed> $report Verifier::run()
	 */
	private static function renderVerifyReport(array $report): void {
		$ok    = ($report['ok'] ?? false) === true;
		$class = $ok ? 'notice-success' : 'notice-error';
		$role  = $ok ? 'status' : 'alert';
		$sum   = sprintf(
			/* translators: 1: batches checked, 2: entries checked, 3: entries not sealed yet */
			__('%1$d batches and %2$d entries checked; %3$d entries not sealed yet.', 'tomatio'),
			(int) ($report['batches'] ?? 0),
			(int) ($report['entries'] ?? 0),
			(int) ($report['unsealed'] ?? 0)
		);

		echo '<div class="notice ' . esc_attr($class) . ' inline" role="' . esc_attr($role) . '">';
		echo '<p><strong>' . esc_html($ok ? __('The ledger checks out.', 'tomatio') : __('The ledger has problems.', 'tomatio')) . '</strong> ' . esc_html($sum) . '</p>';
		foreach (['problems' => __('Problems', 'tomatio'), 'warnings' => __('Warnings', 'tomatio')] as $key => $title) {
			$items = is_array($report[ $key ] ?? null) ? $report[ $key ] : [];
			if ($items === []) {
				continue;
			}
			echo '<p>' . esc_html($title) . '</p><ul class="ul-disc">';
			foreach (array_slice($items, 0, 50) as $item) {
				echo '<li>' . esc_html((string) $item) . '</li>';
			}
			echo '</ul>';
		}
		echo '</div>';
	}

	private static function renderStatus(): void {
		$counts = Repository::batchCounts();
		$last   = Repository::lastBatch();

		$facts = [
			__('Entries', 'tomatio')            => esc_html(number_format_i18n(Repository::countEntries())),
			__('Not sealed yet', 'tomatio')     => esc_html(number_format_i18n(Repository::countUnsealed())),
			__('Sealed batches', 'tomatio')     => esc_html(number_format_i18n($counts['batches'])),
			__('Timestamped', 'tomatio')        => esc_html(sprintf(
				/* translators: 1: batches with an RFC 3161 token, 2: batches with an OpenTimestamps proof */
				__('%1$d by a timestamp service, %2$d on Bitcoin (OpenTimestamps)', 'tomatio'),
				$counts['tsa'],
				$counts['ots']
			)),
			__('Last sealed', 'tomatio')        => $last !== null
				? esc_html(sprintf(
					/* translators: 1: batch number, 2: date and time (UTC) */
					__('Batch %1$d, %2$s UTC', 'tomatio'),
					(int) $last['seq'],
					(string) $last['sealed_at']
				))
				: esc_html__('Nothing sealed yet.', 'tomatio'),
		];

		$body = Ui::facts($facts);

		if ($last !== null) {
			$body .= '<p><label for="ab-ledger-last-seal">' . esc_html__('Latest seal', 'tomatio') . '</label><br>'
				. '<input type="text" readonly="readonly" class="large-text code" id="ab-ledger-last-seal" value="' . esc_attr((string) $last['seal']) . '" /> '
				. '<button type="button" class="button" data-ab-ledger-copy="ab-ledger-last-seal">' . esc_html__('Copy', 'tomatio') . '</button></p>'
				. '<p class="description">' . esc_html__('Keep a copy of a recent seal outside the brain (an email to yourself, a note, a printout). Anyone who changed the ledger would have to change your copy too.', 'tomatio') . '</p>';
		}

		if (class_exists(BrainKey::class)) {
			$public = BrainKey::available() ? BrainKey::publicKeyHex() : '';
			if ($public !== '') {
				$body .= '<p><label for="ab-ledger-brain-key">' . esc_html__('This brain\'s public key (Ed25519)', 'tomatio') . '</label><br>'
					. '<input type="text" readonly="readonly" class="large-text code" id="ab-ledger-brain-key" value="' . esc_attr($public) . '" /> '
					. '<button type="button" class="button" data-ab-ledger-copy="ab-ledger-brain-key">' . esc_html__('Copy', 'tomatio') . '</button></p>'
					. '<p class="description">' . esc_html__('The brain signs every seal with this key. Keep a copy outside the brain too.', 'tomatio') . '</p>';
			}
		}

		$body .= '<div class="ab-ui-tools">'
			. self::buttonForm(self::ACTION_SEAL, 'ab_ledger_seal_now', __('Seal now', 'tomatio'))
			. self::buttonForm(self::ACTION_VERIFY, 'ab_ledger_verify_now', __('Verify now', 'tomatio'))
			. '</div>';

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts above.
		echo Ui::card(__('Where the ledger stands', 'tomatio'), $body, '', 3);
	}

	private static function buttonForm(string $action, string $name, string $label): string {
		return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
			. wp_nonce_field($action, '_wpnonce', true, false)
			. '<input type="hidden" name="action" value="' . esc_attr($action) . '" />'
			. '<button type="submit" class="button" name="' . esc_attr($name) . '" value="1">' . esc_html($label) . '</button>'
			. '</form>';
	}

	public static function handleSave(): void {
		self::mustManage();
		check_admin_referer(self::ACTION_SAVE);

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above.
		$error = self::save(wp_unslash($_POST));

		wp_safe_redirect(SettingsHub::url(SettingsHub::TAB_LEDGER, $error !== '' ? ['ab_ledger_error' => $error] : ['ab_ledger_saved' => '1']));
		exit;
	}

	/**
	 * Validates everything first and writes nothing unless all of it is
	 * valid. Defaults are stored as no option. Returns an error key, ''
	 * on success.
	 *
	 * @param array<string, mixed> $post unslashed form data
	 */
	public static function save(array $post): string {
		$lists = [];
		foreach ([Tsa::OPTION_TSA_URLS, Tsa::OPTION_OTS_CALENDARS] as $option) {
			$raw   = isset($post[ $option ]) && is_string($post[ $option ]) ? $post[ $option ] : '';
			$lines = preg_split('/\s+/', trim($raw));
			$urls  = [];
			foreach (is_array($lines) ? $lines : [] as $line) {
				if ($line === '') {
					continue;
				}
				if (preg_match('#^https?://[^\s]+$#i', $line) !== 1 || esc_url_raw($line) === '') {
					return 'url';
				}
				$urls[] = esc_url_raw($line);
			}
			$lists[ $option ] = array_values(array_unique($urls));
		}

		foreach ([Recorder::OPTION_ENABLED, Anchorer::OPTION_ENABLED] as $option) {
			if (isset($post[ $option ]) && $post[ $option ] === '1') {
				// Recording is on by default, so on means no option; outside
				// timestamps are off by default, so on has to be stored.
				if ($option === Anchorer::OPTION_ENABLED) {
					update_option($option, '1');
				} else {
					delete_option($option);
				}
			} else {
				update_option($option, '0');
			}
		}

		foreach ($lists as $option => $urls) {
			if ($urls === []) {
				delete_option($option);
			} else {
				update_option($option, implode("\n", $urls));
			}
		}

		return '';
	}

	public static function handleSeal(): void {
		self::mustManage();
		check_admin_referer(self::ACTION_SEAL);

		$result = Cron::run();

		wp_safe_redirect(SettingsHub::url(SettingsHub::TAB_LEDGER, ['ab_ledger_sealed' => (string) count($result['sealed'])]));
		exit;
	}

	public static function handleVerify(): void {
		self::mustManage();
		check_admin_referer(self::ACTION_VERIFY);

		set_transient(self::VERIFY_TRANSIENT . get_current_user_id(), Verifier::run(), 5 * MINUTE_IN_SECONDS);

		wp_safe_redirect(SettingsHub::url(SettingsHub::TAB_LEDGER, ['ab_ledger_verified' => '1']));
		exit;
	}

	private static function mustManage(): void {
		if (! current_user_can(SettingsHub::CAPABILITY)) {
			wp_die(esc_html__('You do not have permission to manage TomaTío settings.', 'tomatio'), 403);
		}
	}

	// ---------------------------------------------------------------------
	// Users > My ledger.

	public static function renderPersonal(): void {
		$userId = get_current_user_id();
		if (! self::isPerson($userId)) {
			wp_die(esc_html__('My ledger is for people. Agents have no passkeys to sign with.', 'tomatio'), 403);
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only status flags and paging.
		$notice = isset($_GET['ab_ledger_pk']) ? sanitize_key(wp_unslash((string) $_GET['ab_ledger_pk'])) : '';
		$paged  = isset($_GET['paged']) ? max(1, absint(wp_unslash((string) $_GET['paged']))) : 1;
		$entry  = isset($_GET['entry']) ? absint(wp_unslash((string) $_GET['entry'])) : 0;
		// phpcs:enable

		$passkeys = Passkey::credentials($userId);
		$total    = SignOff::countOf($userId);

		echo '<div class="wrap ab-admin">';
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui escapes what it emits.
		echo Ui::head(
			__('My ledger', 'tomatio'),
			esc_html(sprintf(
				/* translators: 1: number of ledger entries, 2: number of passkeys */
				__('%1$d entries by you or on your behalf · %2$d passkeys', 'tomatio'),
				$total,
				count($passkeys)
			))
		);
		echo '<p>' . esc_html__('The ledger is a sealed record of what you did in this brain and what agents did for you. Sign entries with your passkey to say, in a way you can prove later, that they are yours.', 'tomatio') . '</p>';

		$messages = [
			'removed' => __('Passkey removed.', 'tomatio'),
			'renamed' => __('Passkey renamed.', 'tomatio'),
			'missing' => __('That passkey was not found; nothing changed.', 'tomatio'),
		];
		if (isset($messages[ $notice ])) {
			$class = $notice === 'missing' ? 'notice-error' : 'notice-success';
			echo '<div class="notice ' . esc_attr($class) . ' inline" role="status"><p>' . esc_html($messages[ $notice ]) . '</p></div>';
		}

		echo '<noscript><div class="notice notice-warning inline"><p>' . esc_html__('Passkeys need JavaScript.', 'tomatio') . '</p></div></noscript>';

		if ($entry > 0) {
			self::renderEntry($userId, $entry);
		}

		self::renderPasskeys($passkeys);
		self::renderEntries($userId, $total, $paged, $passkeys !== []);

		echo '</div>';
	}

	/**
	 * @param array<int, array{id:string, alg:int, public_key:string, sign_count:int, label:string, created:string}> $passkeys
	 */
	private static function renderPasskeys(array $passkeys): void {
		$names = [Cose::ALG_EDDSA => 'Ed25519', Cose::ALG_ES256 => 'ES256 (P-256)', Cose::ALG_RS256 => 'RS256'];

		echo '<section class="ab-ui-card"><h2>' . esc_html__('Your passkeys', 'tomatio') . '</h2>';

		if ($passkeys === []) {
			echo '<p>' . esc_html__('No passkey yet. Add one to sign your entries. Your phone, laptop or a security key can hold it.', 'tomatio') . '</p>';
		} else {
			echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__('Name', 'tomatio') . '</th><th scope="col">' . esc_html__('Added', 'tomatio') . '</th><th scope="col">' . esc_html__('Key', 'tomatio') . '</th><th scope="col">' . esc_html__('Actions', 'tomatio') . '</th></tr></thead><tbody>';
			foreach (array_values($passkeys) as $i => $passkey) {
				$field = 'ab-ledger-pk-label-' . $i;
				echo '<tr><td><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
				wp_nonce_field(self::ACTION_PASSKEY, '_wpnonce', true, true);
				echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION_PASSKEY) . '" />';
				echo '<input type="hidden" name="credential" value="' . esc_attr($passkey['id']) . '" />';
				echo '<label class="screen-reader-text" for="' . esc_attr($field) . '">' . esc_html__('Passkey name', 'tomatio') . '</label>';
				echo '<input type="text" maxlength="60" id="' . esc_attr($field) . '" name="label" value="' . esc_attr($passkey['label']) . '" /> ';
				echo '<button type="submit" class="button" name="ab_ledger_pk_rename" value="1">' . esc_html__('Rename', 'tomatio') . '</button> ';
				echo '<button type="submit" class="button button-link-delete" name="ab_ledger_pk_remove" value="1">' . esc_html__('Remove', 'tomatio') . '</button>';
				echo '</form></td>';
				echo '<td>' . esc_html($passkey['created'] !== '' ? $passkey['created'] : '—') . '</td>';
				echo '<td>' . esc_html($names[ $passkey['alg'] ] ?? (string) $passkey['alg']) . '</td>';
				echo '<td>' . esc_html__('Signatures already made stay valid after you remove a passkey.', 'tomatio') . '</td></tr>';
			}
			echo '</tbody></table>';
		}

		echo '<p><label for="ab-ledger-pk-new-label">' . esc_html__('Name for a new passkey', 'tomatio') . '</label><br>';
		echo '<input type="text" maxlength="60" id="ab-ledger-pk-new-label" placeholder="' . esc_attr__('For example: work laptop', 'tomatio') . '" /> ';
		echo '<button type="button" class="button button-primary" id="ab-ledger-pk-add">' . esc_html__('Add a passkey', 'tomatio') . '</button></p>';
		echo '<p id="ab-ledger-pk-status" role="status" aria-live="polite"></p>';
		echo '</section>';
	}

	private static function renderEntries(int $userId, int $total, int $paged, bool $canSign): void {
		$pages  = max(1, (int) ceil($total / self::PER_PAGE));
		$paged  = min($paged, $pages);
		$rows   = $total > 0 ? SignOff::entriesOf($userId, self::PER_PAGE, ($paged - 1) * self::PER_PAGE) : [];
		$signed = array_flip(SignOff::signedEntryIds($userId));

		echo '<section class="ab-ui-card"><h2>' . esc_html__('Your entries', 'tomatio') . '</h2>';

		if (method_exists(Evidence::class, 'downloadUrl')) {
			echo '<p><a class="button" href="' . esc_url(Evidence::downloadUrl(['user_id' => $userId])) . '">' . esc_html__('Download my evidence', 'tomatio') . '</a> ';
			echo '<span class="description">' . esc_html__('A zip with your entries, their seals, timestamps and sign-offs, and how to check them without TomaTío.', 'tomatio') . '</span></p>';
		}

		if ($rows === []) {
			echo '<p>' . esc_html__('Nothing yet. Entries appear here as you, or agents for you, write in this brain.', 'tomatio') . '</p></section>';

			return;
		}

		echo '<form id="ab-ledger-sign-form" onsubmit="return false;">';
		echo '<table class="widefat striped"><thead><tr>';
		echo '<td class="check-column"><label class="screen-reader-text" for="ab-ledger-select-all">' . esc_html__('Select all on this page', 'tomatio') . '</label><input type="checkbox" id="ab-ledger-select-all" /></td>';
		foreach ([__('Time (UTC)', 'tomatio'), __('What', 'tomatio'), __('On', 'tomatio'), __('Sealed', 'tomatio'), __('Signed', 'tomatio')] as $title) {
			echo '<th scope="col">' . esc_html($title) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ($rows as $row) {
			$id       = (int) $row['id'];
			$isSign   = (string) $row['kind'] === SignOff::KIND;
			$box      = 'ab-ledger-entry-' . $id;
			$sealed   = $row['batch_seq'] !== null
				/* translators: %d: batch number */
				? sprintf(__('Batch %d', 'tomatio'), (int) $row['batch_seq'])
				: __('Not yet', 'tomatio');
			$what     = self::what($row);
			$onBehalf = (int) $row['actor_id'] !== $userId;

			echo '<tr><th scope="row" class="check-column">';
			if (! $isSign) {
				echo '<label class="screen-reader-text" for="' . esc_attr($box) . '">' . esc_html(sprintf(
					/* translators: %d: ledger entry id */
					__('Select entry %d', 'tomatio'),
					$id
				)) . '</label><input type="checkbox" name="entries[]" value="' . esc_attr((string) $id) . '" id="' . esc_attr($box) . '" />';
			}
			echo '</th>';
			echo '<td>' . esc_html((string) $row['ts']) . '</td>';
			echo '<td>' . esc_html($what) . ($onBehalf ? ' <span class="description">' . esc_html__('(by an agent for you)', 'tomatio') . '</span>' : '') . '</td>';
			echo '<td>' . esc_html(trim((string) $row['object_type'] . ' ' . (string) $row['object_id'])) . '</td>';
			echo '<td>' . esc_html($sealed) . '</td>';
			echo '<td>' . esc_html($isSign ? '—' : (isset($signed[ $id ]) ? __('Yes', 'tomatio') : __('No', 'tomatio'))) . '</td></tr>';
		}
		echo '</tbody></table>';

		if ($canSign) {
			echo '<p><button type="button" class="button button-primary" id="ab-ledger-sign">' . esc_html__('Sign selected with my passkey', 'tomatio') . '</button></p>';
		} else {
			echo '<p class="description">' . esc_html__('Add a passkey above to sign entries.', 'tomatio') . '</p>';
		}
		echo '<p id="ab-ledger-sign-status" role="status" aria-live="polite"></p>';
		echo '</form>';

		if ($pages > 1) {
			$links = paginate_links([
				'base'    => add_query_arg('paged', '%#%', self::personalUrl()),
				'format'  => '',
				'current' => $paged,
				'total'   => $pages,
			]);
			if (is_string($links)) {
				echo '<nav class="tablenav" aria-label="' . esc_attr__('Entry pages', 'tomatio') . '"><div class="tablenav-pages">' . wp_kses_post($links) . '</div></nav>';
			}
		}

		echo '</section>';
	}

	/**
	 * #1443: one entry, opened from a link an outside app shows ("Sealed in
	 * TomaTío"). Shown to the people it is by or for and to those who may
	 * read the brain's audit records; anyone else learns only that it is not
	 * theirs to see, the same answer as for an entry that does not exist.
	 *
	 * @param array<string, mixed> $row an ab_ledger row
	 */
	public static function canSeeEntry(int $userId, array $row): bool {
		if ((int) ($row['actor_id'] ?? 0) === $userId || (int) ($row['via_id'] ?? 0) === $userId) {
			return true;
		}

		return user_can($userId, Capabilities::CAP_VIEW_AUDIT);
	}

	private static function renderEntry(int $userId, int $id): void {
		$row = Repository::entry($id);

		echo '<section class="ab-ui-card" id="ab-ledger-entry"><h2>' . esc_html(sprintf(
			/* translators: %d: ledger entry id */
			__('Entry %d', 'tomatio'),
			$id
		)) . '</h2>';

		if ($row === null || ! self::canSeeEntry($userId, $row)) {
			echo '<p>' . esc_html__('This entry is not one you can see. Ask a curator of this brain if you need it.', 'tomatio') . '</p></section>';

			return;
		}

		$signed = in_array($id, SignOff::signedEntryIds((int) ($row['via_id'] ?? 0) > 0 ? (int) $row['via_id'] : (int) $row['actor_id']), true);
		$sealed = $row['batch_seq'] !== null
			/* translators: %d: batch number */
			? sprintf(__('Yes, in batch %d', 'tomatio'), (int) $row['batch_seq'])
			: __('Not yet: it is sealed within minutes', 'tomatio');

		$lines = [
			__('Time (UTC)', 'tomatio') => (string) $row['ts'],
			__('What', 'tomatio')       => self::what($row),
			__('On', 'tomatio')         => trim((string) $row['object_type'] . ' ' . (string) $row['object_id']),
			__('Sealed', 'tomatio')     => $sealed,
			__('Signed with a passkey', 'tomatio') => $signed ? __('Yes', 'tomatio') : __('No', 'tomatio'),
		];

		$data = null;
		if (empty($row['erased_at']) && is_string($row['data'] ?? null)) {
			$decoded = json_decode((string) $row['data'], true);
			$data    = is_array($decoded) ? $decoded : null;
		}

		echo '<table class="widefat striped"><tbody>';
		foreach ($lines as $label => $value) {
			echo '<tr><th scope="row">' . esc_html($label) . '</th><td>' . esc_html($value) . '</td></tr>';
		}
		if (is_array($data)) {
			foreach ($data as $key => $value) {
				if (! is_scalar($value)) {
					continue;
				}
				echo '<tr><th scope="row"><code>' . esc_html((string) $key) . '</code></th><td>' . esc_html((string) $value) . '</td></tr>';
			}
		} elseif (! empty($row['erased_at'])) {
			echo '<tr><th scope="row">' . esc_html__('Details', 'tomatio') . '</th><td>' . esc_html__('Erased on request. The seal and the proof remain.', 'tomatio') . '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html(sprintf(
			/* translators: %d: ledger entry id */
			__('An AI connected to this brain can give the proof with ledger-proof-get, entry_id %d.', 'tomatio'),
			$id
		)) . '</p></section>';
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private static function what(array $row): string {
		$kind = (string) $row['kind'];
		if ($kind === SignOff::KIND) {
			return __('Signed entries off with a passkey', 'tomatio');
		}
		if ($kind === 'ability') {
			return EventLabels::friendly('ability.invoked', (string) $row['object_id']);
		}

		return EventLabels::friendly((string) $row['event'], (string) $row['object_id']);
	}

	public static function handlePasskey(): void {
		$userId = get_current_user_id();
		if (! self::isPerson($userId)) {
			wp_die(esc_html__('My ledger is for people. Agents have no passkeys to sign with.', 'tomatio'), 403);
		}
		check_admin_referer(self::ACTION_PASSKEY);

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above.
		$credential = isset($_POST['credential']) ? sanitize_text_field(wp_unslash((string) $_POST['credential'])) : '';
		$label      = isset($_POST['label']) ? sanitize_text_field(wp_unslash((string) $_POST['label'])) : '';
		$remove     = isset($_POST['ab_ledger_pk_remove']);
		// phpcs:enable

		$done = $remove ? Passkey::remove($userId, $credential) : Passkey::rename($userId, $credential, $label);

		wp_safe_redirect(self::personalUrl(['ab_ledger_pk' => $done ? ($remove ? 'removed' : 'renamed') : 'missing']));
		exit;
	}

	// ---------------------------------------------------------------------
	// admin-ajax: the passkey steps.

	public static function ajaxRegisterBegin(): void {
		$userId = self::ajaxPerson();
		wp_send_json_success(Passkey::registrationOptions($userId));
	}

	public static function ajaxRegisterFinish(): void {
		$userId = self::ajaxPerson();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in ajaxPerson().
		$payload = [
			'clientDataJSON'    => isset($_POST['clientDataJSON']) ? sanitize_text_field(wp_unslash((string) $_POST['clientDataJSON'])) : '',
			'attestationObject' => isset($_POST['attestationObject']) ? sanitize_text_field(wp_unslash((string) $_POST['attestationObject'])) : '',
		];
		$label   = isset($_POST['label']) ? sanitize_text_field(wp_unslash((string) $_POST['label'])) : '';
		// phpcs:enable

		try {
			$passkey = Passkey::finishRegistration($userId, $payload, $label);
		} catch (\UnexpectedValueException $e) {
			wp_send_json_error(['message' => $e->getMessage()], 400);
		}

		wp_send_json_success(['id' => $passkey['id'], 'label' => $passkey['label']]);
	}

	public static function ajaxSignBegin(): void {
		$userId = self::ajaxPerson();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in ajaxPerson().
		$ids = isset($_POST['entries']) && is_array($_POST['entries']) ? array_map('absint', wp_unslash($_POST['entries'])) : [];

		try {
			$options = SignOff::begin($userId, $ids);
		} catch (\UnexpectedValueException $e) {
			wp_send_json_error(['message' => $e->getMessage()], 400);
		}

		wp_send_json_success($options);
	}

	public static function ajaxSignFinish(): void {
		$userId  = self::ajaxPerson();
		$payload = [];
		foreach (['id', 'clientDataJSON', 'authenticatorData', 'signature'] as $field) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in ajaxPerson().
			$payload[ $field ] = isset($_POST[ $field ]) ? sanitize_text_field(wp_unslash((string) $_POST[ $field ])) : '';
		}

		try {
			$entryId = SignOff::finish($userId, $payload);
		} catch (\UnexpectedValueException $e) {
			wp_send_json_error(['message' => $e->getMessage()], 400);
		}

		wp_send_json_success(['entry_id' => $entryId]);
	}

	private static function ajaxPerson(): int {
		check_ajax_referer(self::AJAX_NONCE, 'nonce');

		$userId = get_current_user_id();
		if (! self::isPerson($userId)) {
			wp_send_json_error(['message' => __('My ledger is for people. Agents have no passkeys to sign with.', 'tomatio')], 403);
		}

		return $userId;
	}
}
