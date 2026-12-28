<?php

declare(strict_types=1);

namespace AgentBrain\Modules\MailIn;

use AgentBrain\Core\Hooks;
use AgentBrain\Modules\Admin\DateFormat;
use AgentBrain\Modules\Admin\Menu;
use AgentBrain\Modules\Admin\MenuGroups;
use AgentBrain\Modules\Admin\Ui;
use AgentBrain\Modules\Identity\Capabilities;
use AgentBrain\Modules\Identity\Scopes;
use AgentBrain\Modules\ScopesAdmin\Page as ScopesPage;

/**
 * TomaTío > Scopes > Mail-in (#1547): the brain's mail key and mail
 * settings, and for one scope its inbound address, the senders approved
 * for it and what arrived.
 *
 * Capability: ab_grant_scopes, the people who decide what a scope holds
 * and who reads it. The mail key and the mail settings are the whole
 * brain's, so they need ab_manage.
 */
final class Page {

	public const SLUG       = 'tomatio-mail-in';
	public const CAPABILITY = Capabilities::CAP_GRANT_SCOPES;

	public const ACTION_KEY      = 'tomatio_mail_in_key';
	public const ACTION_SETTINGS = 'tomatio_mail_in_settings';
	public const ACTION_ADDRESS  = 'tomatio_mail_in_address';
	public const ACTION_SENDER   = 'tomatio_mail_in_sender';
	public const ACTION_FILE     = 'tomatio_mail_in_file';

	private const KEY_ONCE = 'ab_mail_in_key_once_';

	public static function register(): void {
		if (! function_exists('add_action')) {
			return;
		}

		add_action('admin_menu', [self::class, 'addPage']);
		add_action('admin_menu', [self::class, 'hideRow'], 1000);
		foreach ([self::ACTION_KEY => 'saveKey', self::ACTION_SETTINGS => 'saveSettings', self::ACTION_ADDRESS => 'saveAddress', self::ACTION_SENDER => 'saveSender', self::ACTION_FILE => 'download'] as $action => $method) {
			add_action('admin_post_' . $action, [self::class, $method]);
		}
	}

	public static function addPage(): void {
		$label = __('Mail-in', 'tomatio');
		$hook  = add_submenu_page(Menu::PARENT, $label, $label, self::CAPABILITY, self::SLUG, [self::class, 'render']);
		if (is_string($hook) && $hook !== '') {
			add_action('load-' . $hook, static function () use ($label): void {
				$GLOBALS['title'] = $label; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the title of our own hidden page.
			});
		}
	}

	/** The page is reached from Scopes, never from the menu. */
	public static function hideRow(): void {
		global $submenu;

		foreach ((array) ($submenu[Menu::PARENT] ?? []) as $i => $item) {
			if ((string) ($item[2] ?? '') === self::SLUG) {
				$submenu[Menu::PARENT][$i][4] = trim((string) ($item[4] ?? '') . ' ' . MenuGroups::HIDDEN_CLASS); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- our own row.
			}
		}
	}

	/**
	 * @param array<string, string|int> $args
	 */
	public static function url(array $args = []): string {
		return add_query_arg(['page' => self::SLUG] + $args, admin_url('admin.php'));
	}

	public static function render(): void {
		if (! current_user_can(self::CAPABILITY)) {
			wp_die(esc_html__('You do not have permission to set up mail-in.', 'tomatio'), 403);
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only selection, no state change.
		$scopeId = isset($_GET['scope']) ? absint(wp_unslash($_GET['scope'])) : 0;
		$said    = isset($_GET['said']) ? sanitize_key(wp_unslash((string) $_GET['said'])) : '';
		// phpcs:enable
		$term = $scopeId > 0 ? get_term($scopeId, Scopes::TAXONOMY) : null;

		echo '<div class="wrap ab-admin ab-admin-mail-in">';
		if ($term instanceof \WP_Term) {
			echo self::scopeView($term, $said); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every piece is escaped where it is built.
		} else {
			echo self::overview($said); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every piece is escaped where it is built.
		}
		echo '</div>';
	}

	// -----------------------------------------------------------------
	// The whole brain
	// -----------------------------------------------------------------

	private static function overview(string $said): string {
		$about = '<p>' . esc_html__('Mail-in puts a copy of forwarded email into one scope, without giving anyone access to a mailbox. You forward one label or folder to a scope\'s address; the brain keeps only mail from senders you approved.', 'tomatio') . '</p>'
			. '<p>' . esc_html__('The brain does not receive email by itself. Your own mail provider or mail server receives it and hands each message to the address below with the mail key. The manual page Mail-in shows how.', 'tomatio') . '</p>';
		$out   = Ui::head(__('Mail-in', 'tomatio'), Store::hasKey() ? __('Set up: your mail provider can hand messages to this brain.', 'tomatio') : __('Not set up: no mail key yet.', 'tomatio'), '<a class="button" href="' . esc_url(admin_url('admin.php?page=' . ScopesPage::SLUG)) . '">' . esc_html__('Scopes', 'tomatio') . '</a>', $about);
		$out  .= self::notice($said);

		$once = get_transient(self::KEY_ONCE . get_current_user_id());
		if (is_string($once) && $once !== '') {
			delete_transient(self::KEY_ONCE . get_current_user_id());
			$out .= Ui::callout('warn', __('Your mail key. Copy it now: it is not shown again.', 'tomatio'), '', '<code>' . esc_html($once) . '</code>');
		}

		$manage = current_user_can(Capabilities::CAP_MANAGE);
		$body   = Ui::setting(__('Where your mail provider sends messages', 'tomatio'), '<code>' . esc_html(Route::url()) . '</code>', '', '', '<p>' . esc_html__('A POST request with the raw message as its body and the mail key in the X-Tomatio-Mail-Key header.', 'tomatio') . '</p>');
		$body  .= Ui::setting(
			__('Mail key', 'tomatio'),
			Store::hasKey() ? __('There is a key. Only your mail provider should have it.', 'tomatio') : __('None yet. Until there is one, the address above refuses everything.', 'tomatio'),
			$manage ? self::form(self::ACTION_KEY, 0, '<button type="submit" class="button">' . esc_html(Store::hasKey() ? __('Replace the mail key', 'tomatio') : __('Make a mail key', 'tomatio')) . '</button>') : '',
			'',
			'<p>' . esc_html__('Replacing the key stops the old one at once: put the new one in your mail provider\'s settings.', 'tomatio') . '</p>'
		);
		if ($manage) {
			$fields = Ui::setting(__('Mail domain', 'tomatio'), __('The domain your mail provider receives for, such as in.example.com. Only used to show whole addresses.', 'tomatio'), '<input type="text" id="ab-mail-in-domain" name="domain" class="regular-text" value="' . esc_attr(Store::domain()) . '" />', 'ab-mail-in-domain')
				. Ui::setting(
					__('Mail server the brain trusts', 'tomatio'),
					__('The name your mail server puts first in its Authentication-Results header, such as mx.example.com. The brain reads SPF and DKIM results from that server only.', 'tomatio'),
					'<input type="text" id="ab-mail-in-auth" name="auth_server" class="regular-text" value="' . esc_attr(Store::authServer()) . '" />',
					'ab-mail-in-auth',
					'<p>' . esc_html__('Leave it empty when your forwarder sends the results in the X-Tomatio-Auth header instead. With neither, no sender can be verified and every message is dropped.', 'tomatio') . '</p>'
				)
				. '<p><button type="submit" class="button button-primary">' . esc_html__('Save', 'tomatio') . '</button></p>';
			$body  .= self::form(self::ACTION_SETTINGS, 0, $fields);
		}
		$out .= Ui::card(__('This brain', 'tomatio'), $body);

		$addresses = Store::allAddresses();
		$rows      = '';
		foreach ((array) get_terms(['taxonomy' => Scopes::TAXONOMY, 'hide_empty' => false]) as $term) {
			if (! $term instanceof \WP_Term) {
				continue;
			}
			$address = $addresses[(int) $term->term_id] ?? null;
			$state   = $address === null ? __('No address', 'tomatio') : ((string) $address['status'] === Store::STATUS_ON ? __('Takes mail', 'tomatio') : __('Switched off', 'tomatio'));
			$rows   .= '<tr><th scope="row">' . esc_html($term->name) . '</th><td>' . esc_html($state) . '</td><td><a class="button button-small" href="' . esc_url(self::url(['scope' => (int) $term->term_id])) . '">' . esc_html__('Open', 'tomatio') . '</a></td></tr>';
		}
		$out .= Ui::card(
			__('Scopes', 'tomatio'),
			$rows === '' ? '<p class="ab-empty">' . esc_html__('No scopes yet.', 'tomatio') . '</p>'
				: '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__('Scope', 'tomatio') . '</th><th scope="col">' . esc_html__('Mail-in', 'tomatio') . '</th><th scope="col"><span class="screen-reader-text">' . esc_html__('Actions', 'tomatio') . '</span></th></tr></thead><tbody>' . $rows . '</tbody></table>'
		);

		return $out;
	}

	// -----------------------------------------------------------------
	// One scope
	// -----------------------------------------------------------------

	private static function scopeView(\WP_Term $term, string $said): string {
		$scopeId = (int) $term->term_id;
		$address = Store::addressForScope($scopeId);
		/* translators: %s: scope name */
		$out  = Ui::head(sprintf(__('Mail-in: %s', 'tomatio'), $term->name), '', '<a class="button" href="' . esc_url(self::url()) . '">' . esc_html__('All scopes', 'tomatio') . '</a>');
		$out .= self::notice($said);
		$out .= Ui::callout('info', __('Mail-in keeps a copy.', 'tomatio'), __('Deleting a message in your mailbox does not delete it here, and deleting it here does not touch your mailbox.', 'tomatio'));
		if (! Store::hasKey()) {
			$out .= Ui::callout('warn', __('This brain has no mail key yet.', 'tomatio'), __('Nothing can arrive until your mail provider is connected.', 'tomatio'), '<a class="button" href="' . esc_url(self::url()) . '">' . esc_html__('Set it up', 'tomatio') . '</a>');
		}

		if ($address === null) {
			return $out . Ui::card(
				__('Address', 'tomatio'),
				'<p>' . esc_html__('This scope takes no mail. Give it an address to forward mail to.', 'tomatio') . '</p>'
				. self::form(self::ACTION_ADDRESS, $scopeId, '<input type="hidden" name="do" value="make" /><button type="submit" class="button button-primary">' . esc_html__('Give this scope an address', 'tomatio') . '</button>')
			);
		}

		$addressId = (int) $address['id'];
		$on        = (string) $address['status'] === Store::STATUS_ON;
		$body      = Ui::setting(
			__('Forward mail to', 'tomatio'),
			'<code>' . esc_html(Store::addressText((string) $address['token'])) . '</code>',
			'',
			'',
			Store::domain() === '' ? '<p>' . esc_html__('This is the part before the @. Add your mail domain on the Mail-in page to see the whole address.', 'tomatio') . '</p>' : ''
		);
		$body     .= Ui::setting(
			__('Takes mail', 'tomatio'),
			$on ? __('On.', 'tomatio') : __('Off: everything sent to it is dropped.', 'tomatio'),
			self::form(self::ACTION_ADDRESS, $scopeId, '<input type="hidden" name="do" value="' . ($on ? 'off' : 'on') . '" /><button type="submit" class="button">' . esc_html($on ? __('Switch off', 'tomatio') : __('Switch on', 'tomatio')) . '</button>')
		);
		$body     .= Ui::setting(
			__('Change the address', 'tomatio'),
			__('The old address stops working at once. Update the forwarding rule in your mailbox afterwards.', 'tomatio'),
			self::form(self::ACTION_ADDRESS, $scopeId, '<input type="hidden" name="do" value="change" /><button type="submit" class="button">' . esc_html__('Change the address', 'tomatio') . '</button>')
		);
		$out      .= Ui::card(__('Address', 'tomatio'), $body);

		$list = '';
		foreach (Store::sendersOf($addressId) as $email) {
			$list .= '<li><code>' . esc_html($email) . '</code> ' . self::form(self::ACTION_SENDER, $scopeId, '<input type="hidden" name="do" value="remove" /><input type="hidden" name="email" value="' . esc_attr($email) . '" /><button type="submit" class="button-link button-link-delete">' . esc_html__('Remove', 'tomatio') . '</button>', true) . '</li>';
		}
		$out .= Ui::card(
			__('Approved senders', 'tomatio'),
			'<p>' . esc_html__('Only mail from these addresses is kept, and only when your mail server could verify the sender. Add the mailbox that forwards (your own address), not the people who write to you.', 'tomatio') . '</p>'
			. ($list !== '' ? '<ul class="ab-mail-in-senders">' . $list . '</ul>' : '<p class="ab-empty">' . esc_html__('No one yet: everything is dropped.', 'tomatio') . '</p>')
			. self::form(self::ACTION_SENDER, $scopeId, '<input type="hidden" name="do" value="add" /><label for="ab-mail-in-sender" class="screen-reader-text">' . esc_html__('Email address', 'tomatio') . '</label><input type="email" id="ab-mail-in-sender" name="email" class="regular-text" required /> <button type="submit" class="button">' . esc_html__('Approve this sender', 'tomatio') . '</button>')
		);

		return $out . Ui::card(__('What arrived', 'tomatio'), self::logTable($scopeId, $addressId));
	}

	private static function logTable(int $scopeId, int $addressId): string {
		$rows = Store::recent($addressId);
		if ($rows === []) {
			return '<p class="ab-empty">' . esc_html__('Nothing has arrived yet.', 'tomatio') . '</p>';
		}

		$approved = Store::sendersOf($addressId);
		$reasons  = [
			'sender_not_approved' => __('Dropped: the sender is not approved.', 'tomatio'),
			'not_verified'        => __('Dropped: your mail server could not verify the sender (SPF or DKIM).', 'tomatio'),
			'address_off'         => __('Dropped: the address is switched off.', 'tomatio'),
			'no_owner'            => __('Dropped: the person who made the address no longer has an account. Change the address.', 'tomatio'),
			'not_stored'          => __('Dropped: the brain could not store it.', 'tomatio'),
		];
		$out      = '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__('When', 'tomatio') . '</th><th scope="col">' . esc_html__('Sender', 'tomatio') . '</th><th scope="col">' . esc_html__('What happened', 'tomatio') . '</th></tr></thead><tbody>';
		foreach ($rows as $row) {
			$outcome = (string) $row['outcome'];
			$sender  = (string) $row['sender'];
			if ($outcome === Store::OUT_SAVED) {
				/* translators: %s: memory number */
				$what = esc_html(sprintf(__('Saved as memory %s.', 'tomatio'), (string) (int) $row['memory_id']));
				foreach (Store::filesOf((int) $row['memory_id']) as $file) {
					$what .= ' <a href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=' . self::ACTION_FILE . '&file=' . (int) $file['id']), self::ACTION_FILE . '_' . (int) $file['id'])) . '">' . esc_html((string) $file['name']) . '</a>';
				}
			} elseif ($outcome === Store::OUT_DUPLICATE) {
				/* translators: %s: memory number */
				$what = esc_html(sprintf(__('Already saved as memory %s; no second copy.', 'tomatio'), (string) (int) $row['memory_id']));
			} elseif ($outcome === Store::OUT_CONFIRMATION) {
				$what = '<strong>' . esc_html__('Your mailbox asks you to confirm forwarding to this address.', 'tomatio') . '</strong><br />' . nl2br(esc_html((string) ($row['detail'] ?? '')));
			} else {
				$what = esc_html($reasons[(string) $row['reason']] ?? __('Dropped.', 'tomatio'));
				if ((string) $row['reason'] === 'sender_not_approved' && is_email($sender) && ! in_array($sender, $approved, true)) {
					$what .= ' ' . self::form(self::ACTION_SENDER, $scopeId, '<input type="hidden" name="do" value="add" /><input type="hidden" name="email" value="' . esc_attr($sender) . '" /><button type="submit" class="button button-small">' . esc_html__('Approve this sender', 'tomatio') . '</button>', true);
				}
			}
			$out .= '<tr><td>' . DateFormat::html((string) $row['ts'], '—') . '</td><td>' . esc_html($sender) . '</td><td>' . $what . '</td></tr>';
		}

		/* translators: %s: number of days */
		return $out . '</tbody></table><p class="description">' . esc_html(sprintf(__('The last 50. The body of a dropped message is never kept. Dropped rows are deleted after %s days.', 'tomatio'), number_format_i18n(Store::logDays()))) . '</p>';
	}

	private static function notice(string $said): string {
		$words = [
			'key'      => ['ok', __('New mail key made.', 'tomatio')],
			'settings' => ['ok', __('Saved.', 'tomatio')],
			'made'     => ['ok', __('This scope has an address now. Approve a sender next.', 'tomatio')],
			'changed'  => ['ok', __('The address changed. The old one no longer works.', 'tomatio')],
			'on'       => ['ok', __('The address takes mail again.', 'tomatio')],
			'off'      => ['ok', __('The address is switched off.', 'tomatio')],
			'added'    => ['ok', __('Sender approved. Mail it already sent was dropped: forward it again.', 'tomatio')],
			'removed'  => ['ok', __('Sender removed.', 'tomatio')],
			'bad'      => ['bad', __('Not saved: that is not a valid value, or it was already there.', 'tomatio')],
		];

		return isset($words[$said]) ? Ui::callout($words[$said][0], $words[$said][1]) : '';
	}

	private static function form(string $action, int $scopeId, string $inner, bool $inline = false): string {
		return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"' . ($inline ? ' class="ab-mail-in-inline"' : '') . '>'
			. '<input type="hidden" name="action" value="' . esc_attr($action) . '" />'
			. '<input type="hidden" name="scope" value="' . esc_attr((string) $scopeId) . '" />'
			. wp_nonce_field($action . '_' . $scopeId, '_wpnonce', true, false) . $inner . '</form>';
	}

	// -----------------------------------------------------------------
	// Saving
	// -----------------------------------------------------------------

	public static function saveKey(): void {
		self::authorise(self::ACTION_KEY, Capabilities::CAP_MANAGE);
		set_transient(self::KEY_ONCE . get_current_user_id(), Store::newKey(), 5 * MINUTE_IN_SECONDS);
		self::audit('mail_in.key', 0, []);
		self::back(0, 'key');
	}

	public static function saveSettings(): void {
		self::authorise(self::ACTION_SETTINGS, Capabilities::CAP_MANAGE);
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- authorise() checked the nonce.
		$domain = isset($_POST['domain']) ? sanitize_text_field(wp_unslash((string) $_POST['domain'])) : '';
		$server = isset($_POST['auth_server']) ? sanitize_text_field(wp_unslash((string) $_POST['auth_server'])) : '';
		// phpcs:enable
		if (($domain !== '' && Store::cleanHost($domain) === '') || ($server !== '' && Store::cleanHost($server) === '')) {
			self::back(0, 'bad');
		}
		update_option(Store::OPTION_DOMAIN, Store::cleanHost($domain), false);
		update_option(Store::OPTION_AUTH_SERVER, Store::cleanHost($server), false);
		self::audit('mail_in.settings', 0, ['domain' => Store::cleanHost($domain), 'auth_server' => Store::cleanHost($server)]);
		self::back(0, 'settings');
	}

	public static function saveAddress(): void {
		$scopeId = self::authorise(self::ACTION_ADDRESS, self::CAPABILITY);
		$do      = isset($_POST['do']) ? sanitize_key(wp_unslash((string) $_POST['do'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- authorise() checked the nonce.
		$exists  = Store::addressForScope($scopeId) !== null;
		if (! get_term($scopeId, Scopes::TAXONOMY) instanceof \WP_Term || ! in_array($do, ['make', 'change', 'on', 'off'], true) || ($do !== 'make' && ! $exists)) {
			self::back($scopeId, 'bad');
		}

		if ($do === 'make' || $do === 'change') {
			Store::setAddress($scopeId, get_current_user_id());
		} else {
			Store::setStatus($scopeId, $do === 'on' ? Store::STATUS_ON : Store::STATUS_OFF);
		}
		self::audit('mail_in.address', $scopeId, ['action' => $do]);
		self::back($scopeId, $do === 'make' ? 'made' : ($do === 'change' ? 'changed' : $do));
	}

	public static function saveSender(): void {
		$scopeId = self::authorise(self::ACTION_SENDER, self::CAPABILITY);
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- authorise() checked the nonce.
		$do    = isset($_POST['do']) ? sanitize_key(wp_unslash((string) $_POST['do'])) : '';
		$email = isset($_POST['email']) ? sanitize_email(wp_unslash((string) $_POST['email'])) : '';
		// phpcs:enable
		$address = Store::addressForScope($scopeId);
		if ($address === null || $email === '') {
			self::back($scopeId, 'bad');
		}

		$ok = $do === 'remove' ? Store::removeSender((int) $address['id'], $email) : Store::addSender((int) $address['id'], $email, get_current_user_id());
		if (! $ok) {
			self::back($scopeId, 'bad');
		}
		self::audit('mail_in.sender', $scopeId, ['action' => $do === 'remove' ? 'remove' : 'add', 'sender' => strtolower($email)]);
		self::back($scopeId, $do === 'remove' ? 'removed' : 'added');
	}

	/** Sends one kept attachment as a download; never shown in the browser. */
	public static function download(): void {
		$id = isset($_GET['file']) ? absint(wp_unslash($_GET['file'])) : 0;
		if (! current_user_can(self::CAPABILITY) || ! check_admin_referer(self::ACTION_FILE . '_' . $id)) {
			wp_die(esc_html__('You do not have permission to download this file.', 'tomatio'), 403);
		}

		$file = Store::file($id);
		$path = $file === null ? '' : Store::filesDir((int) $file['scope_id']) . '/' . basename((string) $file['stored_name']);
		if ($file === null || ! is_file($path)) {
			wp_die(esc_html__('That file is no longer here.', 'tomatio'), 404);
		}

		self::audit('mail_in.file', (int) $file['scope_id'], ['file' => $id, 'memory_id' => (int) $file['memory_id']]);
		nocache_headers();
		header('Content-Type: application/octet-stream');
		header('X-Content-Type-Options: nosniff');
		header('Content-Disposition: attachment; filename="' . rawurlencode(Store::cleanName((string) $file['name'])) . '"; filename*=UTF-8\'\'' . rawurlencode(Store::cleanName((string) $file['name'])));
		header('Content-Length: ' . (string) filesize($path));
		readfile($path); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streaming our own stored attachment.
		exit;
	}

	/** Checks the capability and the nonce; returns the scope the form names. */
	private static function authorise(string $action, string $capability): int {
		$scopeId = isset($_POST['scope']) ? absint(wp_unslash($_POST['scope'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked on the next line.
		if (! current_user_can($capability) || ! current_user_can(self::CAPABILITY) || ! check_admin_referer($action . '_' . $scopeId)) {
			wp_die(esc_html__('You do not have permission to change mail-in.', 'tomatio'), 403);
		}

		return $scopeId;
	}

	/**
	 * @param array<string, mixed> $meta
	 */
	private static function audit(string $event, int $scopeId, array $meta): void {
		Hooks::action(
			'audit',
			[
				'actor_id'    => get_current_user_id(),
				'event'       => $event,
				'status'      => 'ok',
				'object_type' => $scopeId > 0 ? 'ab_scope' : 'ab_mail_in',
				'object_id'   => (string) $scopeId,
				'meta'        => $meta,
			]
		);
	}

	/**
	 * @return never
	 */
	private static function back(int $scopeId, string $said): void {
		wp_safe_redirect(self::url(($scopeId > 0 ? ['scope' => $scopeId] : []) + ['said' => $said]));
		exit;
	}
}
