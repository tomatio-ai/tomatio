<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Portability;

use AgentBrain\Core\BrainIdentity;
use AgentBrain\Modules\Admin\Confirm;
use AgentBrain\Modules\Admin\ConnectPage;
use AgentBrain\Modules\Admin\DateFormat;
use AgentBrain\Modules\Admin\EmptyState;
use AgentBrain\Modules\Admin\Menu;
use AgentBrain\Modules\Admin\Notices;
use AgentBrain\Modules\Admin\Ui;

/**
 * "Export and import": full PCP exports for administrators (decision 6:
 * ab_manage and manage_options; curators hold only the first). Making, downloading and deleting an archive are admin-post
 * actions behind a nonce; downloads go through the access check, never a
 * public URL. Migrating a whole brain here (a full archive into an empty
 * brain, PCP's restore mode) and importing an archive's pages as proposals
 * are uploads behind the same checks; the Principals section binds what a
 * migration brought back (PrincipalsPage). Backups are another flow, on the
 * Backups page, which also restores them (#1297, Backup\Restore, through
 * the same Restores writer as a migration).
 */
final class ExportPage {

	/** The menu entry; every handler also checks Exports::canExport(). */
	public const CAPABILITY      = 'manage_options';
	public const SLUG            = 'agent-brain-export';
	public const CREATE_ACTION   = 'agent_brain_export_create';
	public const EXPORT_DOWNLOAD = 'agent_brain_export_download';
	public const DELETE_ACTION   = 'agent_brain_export_delete';
	public const SETTINGS_ACTION = 'agent_brain_export_settings';
	public const MIGRATE_ACTION  = 'agent_brain_migrate';
	public const IMPORT_ACTION   = 'agent_brain_import';
	public const MOVE_ACTION     = 'agent_brain_move';

	private const RESULT = 'ab_pcp_import_result_';

	public static function register(): void {
		add_action('admin_menu', [self::class, 'addMenu']);
		add_action('admin_post_' . self::CREATE_ACTION, [self::class, 'handleCreate']);
		add_action('admin_post_' . self::EXPORT_DOWNLOAD, [self::class, 'handleDownload']);
		add_action('admin_post_' . self::DELETE_ACTION, [self::class, 'handleDelete']);
		add_action('admin_post_' . self::SETTINGS_ACTION, [self::class, 'handleSettings']);
		add_action('admin_post_' . self::MIGRATE_ACTION, [self::class, 'handleMigrate']);
		add_action('admin_post_' . self::IMPORT_ACTION, [self::class, 'handleImport']);
		add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
		add_action('admin_post_' . self::MOVE_ACTION, [self::class, 'handleMove']);
		PrincipalsPage::register();
		ReconnectPage::register();
	}

	/** #1202: the copy button of the setup helper suggestion on the import card. */
	public static function enqueue(string $hook): void {
		if (! Menu::isPageHook($hook, self::SLUG)) {
			return;
		}

		wp_register_script('agent-brain-connect', false, [], '1', true);
		wp_enqueue_script('agent-brain-connect');
		wp_add_inline_script('agent-brain-connect', ConnectPage::copyScript());
	}

	public static function addMenu(): void {
		add_submenu_page(
			Menu::PARENT,
			__('Export and import', 'tomatio'),
			__('Export and import', 'tomatio'),
			self::CAPABILITY,
			self::SLUG,
			[self::class, 'render']
		);
	}

	public static function render(): void {
		self::guard();

		$store      = new ExportStore();
		$streamOnly = $store->streamOnly();
		$hours      = ExportStore::retentionHours();
		$records    = $streamOnly ? [] : $store->all();

		$status = $streamOnly
			? esc_html__('Archives are built and downloaded in one step', 'tomatio')
			: ($records === []
				? esc_html__('No archive kept here', 'tomatio')
				/* translators: %s: when the newest kept archive was made. */
				: sprintf(esc_html__('Newest kept archive: %s', 'tomatio'), '<b>' . esc_html(DateFormat::text((string) $records[0]['created'])) . '</b>'));

		echo '<div class="wrap ab-admin ab-admin-export">';
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui escapes what it emits.
		echo Ui::head(__('Export and import', 'tomatio'), $status, '', self::aboutHtml($hours));

		echo '<div class="ab-ui-grid">';
		self::renderExportCard($streamOnly, $hours);
		self::renderImport();
		echo '</div>';

		if (! $streamOnly) {
			self::renderHeld($records, $hours);
		}

		self::renderMigrate();
		self::renderMove();
		self::renderBackupsPointer();
		echo '<section class="ab-ui-card ab-ui-card--headed">';
		ReconnectPage::render();
		echo '</section><section class="ab-ui-card ab-ui-card--headed">';
		PrincipalsPage::render();
		echo '</section>';

		echo '</div>';
	}

	/**
	 * The long explanations that used to sit above the button (#751): what
	 * an archive holds, that it is not encrypted, the signing key, and how
	 * long a kept archive lasts.
	 */
	private static function aboutHtml(int $hours): string {
		return '<p>' . esc_html__('A full export is a portable archive of this brain in the open PCP v0.3 format: every memory, knowledge item and procedure (including proposals and rejections) with its history, the people and agents, the scopes and who can use them, the house rules, the audit log and the forget receipts. Another server that speaks PCP can read it without this one.', 'tomatio') . '</p>'
			. '<p>' . esc_html__('The archive is not encrypted and holds no passwords, tokens or keys: store it as carefully as the brain itself. Agents and connections are authorized again wherever it is migrated or imported.', 'tomatio') . '</p>'
			. self::signingHtml()
			. '<p>' . sprintf(
				/* translators: %d: hours an archive is kept. */
				esc_html__('A kept archive lasts %d hours, and on hosting without lasting storage it can disappear sooner, when the server restarts. Forget deletes every kept archive.', 'tomatio'),
				$hours
			) . '</p>';
	}

	/**
	 * #566: how exports are signed, where other brains find the public key,
	 * and the optional DNS record with whether it is published.
	 */
	private static function signingHtml(): string {
		$domain = PublicKeys::domain();
		if (! BrainIdentity::usable() || $domain === '') {
			return '<p>' . sprintf(
				/* translators: 1: the signing key id, 2: its fingerprint, 3: the rotate command. */
				esc_html__('This brain cannot sign with a public key yet (it needs PHP\'s sodium extension and a host name), so every export is signed the older way, with this brain\'s own signing key (%1$s, fingerprint %2$s). When an archive comes back to this brain, the signature is checked and one altered after export is refused. Another brain cannot check that older signature, since only this brain holds the key: there the archive\'s origin is not verified, and nothing in it is approved at once. The key never leaves this server; rotate it with %3$s.', 'tomatio'),
				esc_html(SigningKey::id()),
				esc_html(SigningKey::fingerprint()),
				'<code>wp tomatio pcp-rotate-signing-key</code>'
			) . '</p>'
			. ( BrainIdentity::state() === BrainIdentity::STATE_LOCKED
				? '<p>' . esc_html__('This brain\'s public-key signing key cannot be opened, because the secret key in wp-config.php changed. Until it is restored or the key is replaced, exports are signed the older way described above.', 'tomatio') . '</p>'
				: '' );
		}

		$raw      = (string) hex2bin(BrainIdentity::publicKeyHex());
		$selector = BrainIdentity::selector();
		$status   = OriginCheck::ownDnsStatus();
		$dnsLine  = match ($status) {
			'match'    => __('The record is published and matches.', 'tomatio'),
			'mismatch' => __('A record is published under this name with a different key. Replace it with the value above, or archives from this brain will be refused elsewhere.', 'tomatio'),
			default    => __('The record is not published. That is fine: it is optional.', 'tomatio'),
		};

		return '<p>' . sprintf(
			/* translators: 1: the key's selector, 2: its fingerprint, 3: the address of the public key, 4: the rotate command. */
			esc_html__('Every export is signed with this brain\'s own key (%1$s, fingerprint %2$s). The private key never leaves this server. The public key is served at %3$s, so any brain that receives an archive can check that it was not altered and that it comes from this one. Replace the key with %4$s; archives signed before keep verifying. Archives that come in are checked the same way: one in the name of a brain that is online and does not publish its key is refused, and one whose brain cannot confirm the key is imported only when you confirm it, with nothing approved at once.', 'tomatio'),
			'<code>' . esc_html($selector) . '</code>',
			'<code>' . esc_html(BrainIdentity::fingerprintOf($raw)) . '</code>',
			'<code>' . esc_html(PublicKeys::url($domain)) . '</code>',
			'<code>wp tomatio pcp-rotate-signing-key</code>'
		) . '</p>'
		. '<p>' . esc_html__('Optional, for a stronger proof: publish the key in DNS as well. A receiving brain then trusts the record over the address above. Add this TXT record where you manage the domain; brains hosted for you get it without this step.', 'tomatio') . '</p>'
		. '<p><code>' . esc_html(PublicKeys::dnsName($selector, $domain)) . '</code><br><code>' . esc_html(PublicKeys::dnsValue($raw)) . '</code></p>'
		. '<p>' . esc_html($dnsLine) . '</p>';
	}

	/** "Take everything with you": one button and one line on how long it is kept. */
	private static function renderExportCard(bool $streamOnly, int $hours): void {
		echo '<section class="ab-ui-card"><h2 class="ab-ui-kicker">' . esc_html__('Take everything with you', 'tomatio') . '</h2>';
		echo '<p>' . esc_html__('One archive with every memory, fact, procedure, document, person and scope, in the open PCP format. Signed by this brain.', 'tomatio') . '</p>';

		echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
		wp_nonce_field(self::CREATE_ACTION);
		echo '<input type="hidden" name="action" value="' . esc_attr(self::CREATE_ACTION) . '" />';
		submit_button($streamOnly ? __('Export and download', 'tomatio') : __('Make a full export', 'tomatio'), 'primary', 'submit', false, ['id' => 'ab-export-create']);
		echo '</form>';

		if ($streamOnly) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui escapes what it emits.
			echo Ui::callout('warn', __('Nothing is kept on this server.', 'tomatio'), esc_html__('It could serve files from the private export folder to anyone, so the export is built and downloaded in one step. Ask your host to set AGENT_BRAIN_EXPORT_DIR to a folder outside the web root.', 'tomatio'));
		} else {
			echo '<p class="ab-ui-hint">' . sprintf(
				/* translators: 1: hours an archive is kept, 2: link to the setting. */
				esc_html__('Download the archive right away: it is kept here for %1$d hours. %2$s', 'tomatio'),
				absint($hours),
				'<a href="#ab-export-retention">' . esc_html__('Change', 'tomatio') . '</a>'
			) . '</p>';
		}

		echo '</section>';
	}

	/**
	 * @param array<int, array<string, mixed>> $records
	 */
	private static function renderHeld(array $records, int $hours): void {
		echo '<section class="ab-ui-card"><h2 class="ab-ui-kicker">' . esc_html__('Kept archives', 'tomatio') . '</h2>';

		if ($records === []) {
			EmptyState::render(
				__('None kept', 'tomatio'),
				__('A full export shows up here until it expires or you delete it.', 'tomatio'),
				null
			);
		} else {
			self::renderHeldTable($records);
		}

		self::renderSettings($hours);
		echo '</section>';
	}

	/**
	 * @param array<int, array<string, mixed>> $records
	 */
	private static function renderHeldTable(array $records): void {

		echo '<div class="ab-table-wrap"><table class="widefat striped"><thead><tr>'
			. '<th scope="col">' . esc_html__('Made', 'tomatio') . '</th>'
			. '<th scope="col">' . esc_html__('Expires', 'tomatio') . '</th>'
			. '<th scope="col">' . esc_html__('Pages', 'tomatio') . '</th>'
			. '<th scope="col">' . esc_html__('Size', 'tomatio') . '</th>'
			. '<th scope="col">' . esc_html__('SHA-256', 'tomatio') . '</th>'
			. '<th scope="col">' . esc_html__('Left out', 'tomatio') . '</th>'
			. '<th scope="col"><span class="screen-reader-text">' . esc_html__('Actions', 'tomatio') . '</span></th>'
			. '</tr></thead><tbody>';

		foreach ($records as $record) {
			$id       = (string) $record['id'];
			$download = wp_nonce_url(
				add_query_arg(['action' => self::EXPORT_DOWNLOAD, 'export' => $id], admin_url('admin-post.php')),
				self::EXPORT_DOWNLOAD . '_' . $id
			);
			$omitted = 0;
			foreach ((array) $record['omitted'] as $item) {
				$omitted += is_array($item) ? (int) ($item['count'] ?? 0) : 0;
			}

			echo '<tr>'
				. '<td>' . DateFormat::html((string) $record['created']) . '</td>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- DateFormat::html() escapes.
				. '<td>' . DateFormat::html((string) $record['expires_at']) . '</td>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- DateFormat::html() escapes.
				. '<td>' . esc_html(number_format_i18n((int) $record['page_count'])) . '</td>'
				. '<td>' . esc_html(size_format((int) $record['bytes'])) . '</td>'
				. '<td><code title="' . esc_attr((string) $record['sha256']) . '">' . esc_html(substr((string) $record['sha256'], 0, 12)) . '</code></td>'
				. '<td>' . esc_html(number_format_i18n($omitted)) . '</td>'
				. '<td><a class="button button-primary" href="' . esc_url($download) . '">' . esc_html__('Download', 'tomatio') . '</a> ';

			$confirm = Confirm::attr(Confirm::message(__('Delete this archive from the server; copies you downloaded are not affected', 'tomatio')));
			echo '<form method="post" style="display:inline" action="' . esc_url(admin_url('admin-post.php')) . '"' . $confirm . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Confirm::attr() escapes.
			echo '<input type="hidden" name="action" value="' . esc_attr(self::DELETE_ACTION) . '" />';
			echo '<input type="hidden" name="export" value="' . esc_attr($id) . '" />';
			wp_nonce_field(self::DELETE_ACTION . '_' . $id);
			echo '<button type="submit" class="button">' . esc_html__('Delete', 'tomatio') . '</button></form></td></tr>';
		}

		echo '</tbody></table></div>';
	}

	/** How long archives are kept, as one row with a Save bar (#751). */
	private static function renderSettings(int $hours): void {
		echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
		wp_nonce_field(self::SETTINGS_ACTION);
		echo '<input type="hidden" name="action" value="' . esc_attr(self::SETTINGS_ACTION) . '" />';
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui escapes what it emits.
		echo Ui::setting(
			__('Keep archives for (hours)', 'tomatio'),
			esc_html(sprintf(
				/* translators: %d: hours */
				_n('%d hour, then the archive is deleted.', '%d hours, then the archive is deleted.', $hours, 'tomatio'),
				$hours
			)),
			'<input type="number" class="small-text" id="ab-export-retention" name="ab_export_retention_hours" min="1" max="' . esc_attr((string) ExportStore::MAX_RETENTION_HOURS) . '" value="' . esc_attr((string) $hours) . '" />',
			'ab-export-retention',
			'<p>' . esc_html__('From 1 hour to 7 days (168 hours). Expired archives are deleted every hour.', 'tomatio') . '</p>'
		);
		echo Ui::saveBar('ab_export_settings_submit', __('Save', 'tomatio'));
		// phpcs:enable
		echo '</form>';
	}

	private static function renderMigrate(): void {
		echo '<section class="ab-ui-card" id="migrate"><h2 class="ab-ui-kicker">' . esc_html__('Migrate a brain here', 'tomatio') . '</h2>';
		echo '<p>' . esc_html__('Bring a whole brain from its full export into this empty one.', 'tomatio') . '</p>';
		echo '<details class="ab-ui-set-more"><summary>' . esc_html__('What moves', 'tomatio') . '</summary><div><p>' . esc_html__('Migrating moves a whole brain to this site from its full PCP export: its memory, knowledge and procedures with their ids, paths and history, its documents and HTML artifacts, its scopes and who can use them, its house rules, its audit log and forget receipts. It only works on an empty brain, and it is all or nothing: if anything fails, nothing is kept. Passwords, tokens and connections never travel, so every person and agent comes back unbound until you bind them below.', 'tomatio') . '</p></div></details>';

		self::renderResult(ImportRest::MODE_RESTORE);

		$problems = Restores::notEmpty();
		if ($problems !== []) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui escapes what it emits.
			echo Ui::callout('info', __('This brain is not empty.', 'tomatio'), esc_html(sprintf(
				/* translators: %s: why the brain is not empty. */
				__('A whole brain can only be migrated into an empty one (%s).', 'tomatio'),
				implode('; ', $problems)
			)));
			echo '</section>';

			return;
		}

		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url(admin_url('admin-post.php')) . '">';
		wp_nonce_field(self::MIGRATE_ACTION);
		echo '<input type="hidden" name="action" value="' . esc_attr(self::MIGRATE_ACTION) . '" />';
		echo '<p><label for="ab-migrate-archive">' . esc_html__('Full export of the brain (.pcp.zip, .tar or .tar.gz)', 'tomatio') . '</label><br />';
		echo '<input type="file" id="ab-migrate-archive" name="archive" required accept=".zip,.tar,.gz,.tgz" /></p>';
		echo '<p><label for="ab-migrate-bind">' . esc_html__('Bind me to this person of the archive (optional)', 'tomatio') . '</label><br />';
		echo '<input type="text" id="ab-migrate-bind" name="bind_as" class="regular-text code" placeholder="human:" value="" /></p>';
		echo '<p class="description">' . esc_html__('Your account then carries that person\'s principal id, scopes and history. Leave it empty to keep your own id.', 'tomatio') . '</p>';
		echo '<fieldset><legend>' . esc_html__('Leave some behind (optional)', 'tomatio') . '</legend>';
		echo '<p class="description">' . esc_html__('For example demo scopes and demo logins. Run a dry run first: it lists every scope and person of the archive.', 'tomatio') . '</p>';
		echo '<p><label for="ab-migrate-keep-scopes">' . esc_html__('Bring only these scopes (partition names, comma-separated)', 'tomatio') . '</label><br />';
		echo '<input type="text" id="ab-migrate-keep-scopes" name="keep_scopes" class="regular-text code" value="" /></p>';
		echo '<p><label for="ab-migrate-leave-scopes">' . esc_html__('Or leave these scopes behind', 'tomatio') . '</label><br />';
		echo '<input type="text" id="ab-migrate-leave-scopes" name="leave_scopes" class="regular-text code" value="" /></p>';
		echo '<p><label for="ab-migrate-leave-people">' . esc_html__('Leave these people and agents behind (principal ids; human:try-* matches every id that starts so)', 'tomatio') . '</label><br />';
		echo '<input type="text" id="ab-migrate-leave-people" name="leave_people" class="regular-text code" value="" /></p>';
		echo '</fieldset>';
		echo '<p><label><input type="checkbox" name="adopt_accounts" value="1" /> ' . esc_html__('Let accounts here take over their archive identity: an account that already holds a principal id of the archive becomes that person (it keeps its login, password and role). The dry run lists each one.', 'tomatio') . '</label></p>';
		echo '<p><label><input type="checkbox" name="dry_run" value="1" checked /> ' . esc_html__('Dry run: check the archive and show what would be migrated, without writing anything', 'tomatio') . '</label></p>';
		submit_button(__('Check or migrate', 'tomatio'), 'primary', 'submit', false, ['id' => 'ab-migrate-submit']);
		echo '</form></section>';
	}

	/** #550: chosen scopes of an archive into this brain, which may be in use. */
	private static function renderMove(): void {
		echo '<section class="ab-ui-card" id="move"><h2 class="ab-ui-kicker">' . esc_html__('Move scopes here', 'tomatio') . '</h2>';
		echo '<p>' . esc_html__('Bring chosen scopes of another brain\'s export into this one, even while it is in use.', 'tomatio') . '</p>';
		echo '<details class="ab-ui-set-more"><summary>' . esc_html__('What moves', 'tomatio') . '</summary><div><p>' . esc_html__('Moving brings chosen scopes of another brain\'s export into this one, in use or not: the scopes and who can use them, their memories, knowledge and procedures with history and provenance, their documents and HTML artifacts with versions, page store data, seats and uploads, and their handoffs, and the projects they are in. People new here get accounts that are unbound until you invite them. Unless you keep approvals, everything waits for review here. A dry run shows what would happen; running it again skips what came before.', 'tomatio') . '</p></div></details>';

		self::renderResult('move');

		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url(admin_url('admin-post.php')) . '">';
		wp_nonce_field(self::MOVE_ACTION);
		echo '<input type="hidden" name="action" value="' . esc_attr(self::MOVE_ACTION) . '" />';
		echo '<p><label for="ab-move-archive">' . esc_html__('Archive (.pcp.zip, .tar or .tar.gz)', 'tomatio') . '</label><br />';
		echo '<input type="file" id="ab-move-archive" name="archive" required accept=".zip,.tar,.gz,.tgz" /></p>';
		echo '<p><label for="ab-move-scopes">' . esc_html__('Scopes to move (partition names of the archive, comma-separated)', 'tomatio') . '</label><br />';
		echo '<input type="text" id="ab-move-scopes" name="scopes" class="regular-text code" value="" /></p>';
		echo '<p><label for="ab-move-project">' . esc_html__('Or a whole project (its short name in the archive): its shared and reference scopes, the private scope of whoever made the export, and the project itself', 'tomatio') . '</label><br />';
		echo '<input type="text" id="ab-move-project" name="project" class="regular-text code" value="" placeholder="apollo" /></p>';
		echo '<p class="description">' . esc_html__('An export of one project (from its page under TomaTío > Projects) needs neither: leave both empty and the project moves.', 'tomatio') . '</p>';
		echo '<p><label for="ab-move-map">' . esc_html__('Into existing scopes: one "archive partition = scope here" per line (optional; others keep their name)', 'tomatio') . '</label><br />';
		echo '<textarea id="ab-move-map" name="scope_map" rows="2" class="large-text code" placeholder="project = nautilus-project"></textarea></p>';
		echo '<p><label for="ab-move-umap">' . esc_html__('Principal map: one "archive principal = principal here" per line (optional; others are the same id here, or new unbound accounts)', 'tomatio') . '</label><br />';
		echo '<textarea id="ab-move-umap" name="principal_map" rows="2" class="large-text code" placeholder="human:dennis = human:dk"></textarea></p>';
		echo '<p><label><input type="checkbox" name="keep_approved" value="1" /> ' . esc_html__('Keep approved what the source had approved (as the controller), when the archive\'s origin is verified; otherwise everything waits for review', 'tomatio') . '</label></p>';
		echo '<p><label><input type="checkbox" name="confirm" value="1" /> ' . esc_html__('I have read the dry run\'s warnings (another controller, or wider access) and want to move', 'tomatio') . '</label></p>';
		echo self::confirmUnverifiedField(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
		echo '<p><label><input type="checkbox" name="dry_run" value="1" checked /> ' . esc_html__('Dry run: check the archive and show what would be moved, without writing anything', 'tomatio') . '</label></p>';
		submit_button(__('Check or move', 'tomatio'), 'primary', 'submit_move', false);
		echo '</form></section>';
	}

	public static function handleMove(): void {
		self::guard();
		check_admin_referer(self::MOVE_ACTION);

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- an uploaded file's temporary path, checked with is_uploaded_file().
		$file  = isset($_FILES['archive']['tmp_name']) ? (string) $_FILES['archive']['tmp_name'] : '';
		$error = isset($_FILES['archive']['error']) ? (int) $_FILES['archive']['error'] : UPLOAD_ERR_NO_FILE;
		if ($error !== UPLOAD_ERR_OK || $file === '' || ! is_uploaded_file($file)) {
			Notices::flash('error', __('The archive did not upload. Check its size against the upload limit, or move with WP-CLI (wp tomatio move-scopes).', 'tomatio'));
			self::redirect();
		}

		if (function_exists('set_time_limit')) {
			set_time_limit(0);
		}

		try {
			$result         = ImportRest::run(ImportRest::MODE_MOVE, $file, get_current_user_id(), [
				'dry_run'       => ! empty($_POST['dry_run']),
				'confirm'       => ! empty($_POST['confirm']),
				'keep_approved' => ! empty($_POST['keep_approved']),
				'confirm_unverified' => ! empty($_POST['confirm_unverified']),
				'scopes'        => isset($_POST['scopes']) ? sanitize_text_field(wp_unslash($_POST['scopes'])) : '',
				'project'       => isset($_POST['project']) ? sanitize_title(wp_unslash($_POST['project'])) : '',
				'scope_map'     => self::pairs(isset($_POST['scope_map']) ? sanitize_textarea_field(wp_unslash($_POST['scope_map'])) : ''),
				'principal_map' => self::pairs(isset($_POST['principal_map']) ? sanitize_textarea_field(wp_unslash($_POST['principal_map'])) : ''),
				'client'        => 'wp-admin',
			]);
			$result['flow'] = 'move';
			set_transient(self::RESULT . get_current_user_id(), $result, 600);
		} catch (ImportFailed $e) {
			Notices::flash('error', $e->getMessage());
		}

		wp_safe_redirect(add_query_arg(['page' => self::SLUG], admin_url('admin.php')) . '#move');
		exit;
	}

	/** Backups are not exports: say where they are made and restored. */
	private static function renderBackupsPointer(): void {
		echo '<section class="ab-ui-card" id="backups"><h2 class="ab-ui-kicker">' . esc_html__('Backups', 'tomatio') . '</h2>';
		echo '<p>' . sprintf(
			/* translators: %s: link to the Backups page. */
			esc_html__('Migrating and importing move context between brains. Encrypted backups of this brain are made, and restored, on %s. A restore takes a backup of the brain as it is first, so it can be undone.', 'tomatio'),
			'<a href="' . esc_url(admin_url('admin.php?page=' . \AgentBrain\Modules\Backup\SettingsPage::PAGE_SLUG)) . '">' . esc_html__('Backups', 'tomatio') . '</a>'
		) . '</p></section>';
	}

	private static function renderImport(): void {
		echo '<section class="ab-ui-card" id="import"><h2 class="ab-ui-kicker">' . esc_html__('Bring pages in', 'tomatio') . '</h2>';
		echo '<details class="ab-ui-set-more"><summary>' . esc_html__('What an import does', 'tomatio') . '</summary><div><p>' . esc_html__('Importing adds the pages of a PCP archive (from another brain or another PCP tool) to this brain as proposals in the Review Queue, marked as imported. Nothing else changes: scopes, people and access stay as they are. Running the same import again skips what it already imported.', 'tomatio') . '</p></div></details>';

		self::renderResult('import');
		// #1202: someone bringing context in gets the setup helper offered too.
		echo ConnectPage::helperHtml(ConnectPage::HELPER_ON_IMPORT); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- helperHtml() escapes.

		$scopes = [];
		foreach (Partitions::all() as $row) {
			if ($row['name'] !== null) {
				$term                  = get_term($row['term_id'], \AgentBrain\Modules\Identity\Scopes::TAXONOMY);
				$scopes[$row['name']] = $term instanceof \WP_Term ? $term->name : $row['name'];
			}
		}
		if ($scopes === []) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui escapes what it emits.
			echo Ui::callout('info', __('This brain has no scopes yet.', 'tomatio'), esc_html__('Create one first: imported pages go into an existing scope.', 'tomatio'));
			echo '</section>';

			return;
		}

		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url(admin_url('admin-post.php')) . '">';
		wp_nonce_field(self::IMPORT_ACTION);
		echo '<input type="hidden" name="action" value="' . esc_attr(self::IMPORT_ACTION) . '" />';
		echo '<div class="ab-ui-drop"><label for="ab-import-archive">' . esc_html__('Drop a .pcp.zip, .tar or .tar.gz archive here, or choose one', 'tomatio') . '</label>';
		echo '<input type="file" id="ab-import-archive" name="archive" required accept=".zip,.tar,.gz,.tgz" />';
		echo '<small>' . esc_html__('Everything arrives as proposals for Review. Nothing goes live on its own.', 'tomatio') . '</small></div>';
		self::renderImportProject();
		echo '<details class="ab-ui-set-more"><summary>' . esc_html__('Options', 'tomatio') . '</summary><div>';

		echo '<p><label for="ab-import-partition">' . esc_html__('Scope for pages whose partition is not mapped below (with no project chosen)', 'tomatio') . '</label><br /><select id="ab-import-partition" name="partition">';
		foreach ($scopes as $name => $label) {
			echo '<option value="' . esc_attr($name) . '"' . selected($name, 'default', false) . '>' . esc_html($label . ' (' . $name . ')') . '</option>';
		}
		echo '</select></p>';

		echo '<p><label for="ab-import-pmap">' . esc_html__('Partition map: one "archive partition = scope here" per line (optional)', 'tomatio') . '</label><br />';
		echo '<textarea id="ab-import-pmap" name="partition_map" rows="3" class="large-text code" placeholder="team-notes = research-desk-private"></textarea></p>';
		echo '<p><label for="ab-import-umap">' . esc_html__('Principal map: one "archive principal = principal here" per line (optional; others become you)', 'tomatio') . '</label><br />';
		echo '<textarea id="ab-import-umap" name="principal_map" rows="3" class="large-text code" placeholder="human:dana = human:dennis"></textarea></p>';

		echo '<p><label for="ab-import-conflict">' . esc_html__('When a path is already taken', 'tomatio') . '</label><br /><select id="ab-import-conflict" name="on_conflict">'
			. '<option value="rename">' . esc_html__('Keep both: import as <path>-imported-<n>', 'tomatio') . '</option>'
			. '<option value="skip">' . esc_html__('Skip the imported page', 'tomatio') . '</option>'
			. '<option value="replace">' . esc_html__('Replace the page here', 'tomatio') . '</option>'
			. '</select></p>';

		if (Exports::canExport(get_current_user_id())) {
			echo '<p><label><input type="checkbox" name="approve_all" value="1" /> ' . esc_html__('Approve at once the pages the source had approved (as the controller), when the archive\'s origin is verified; the rest wait in the Review Queue', 'tomatio') . '</label></p>';
			echo '<p><label><input type="checkbox" name="as_reference" value="1" /> ' . esc_html__('Import as reference (for a Notion or other tool\'s export): approved once as the controller, and pages land as dated reference that search finds after current knowledge, with no review per page', 'tomatio') . '</label></p>';
		}
		echo '</div></details>';
		echo '<p><label><input type="checkbox" name="confirm" value="1" /> ' . esc_html__('I have read the dry run\'s warnings (another controller, or wider access) and want to import', 'tomatio') . '</label></p>';
		echo self::confirmUnverifiedField(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
		echo '<p><label><input type="checkbox" name="dry_run" value="1" checked /> ' . esc_html__('Dry run: check the archive and show what would be imported, without writing anything', 'tomatio') . '</label></p>';
		submit_button(__('Check or import', 'tomatio'), 'primary', 'submit', false, ['id' => 'ab-import-submit']);
		echo '</form></section>';
	}

	/**
	 * #1328: "Which project does this belong to?" on Bring pages in: the
	 * active projects with a shared scope that the person is on (every one
	 * for someone who sees every scope). Choosing one sends every page to
	 * its shared scope. Nothing when there is no such project; the brain's
	 * first project is offered instead to whoever may make it.
	 */
	private static function renderImportProject(): void {
		if (! class_exists(\AgentBrain\Modules\Projects\Projects::class)) {
			return;
		}
		$userId  = (int) get_current_user_id();
		$seesAll = Exports::canExport($userId) || user_can($userId, \AgentBrain\Modules\Identity\Capabilities::CAP_APPROVE_KNOWLEDGE);
		$choices = [];
		foreach (\AgentBrain\Modules\Projects\Projects::all() as $project) {
			$id = (int) $project['id'];
			if (\AgentBrain\Modules\Projects\Projects::scopeIds($id, \AgentBrain\Modules\Projects\Projects::ROLE_SHARED) === []) {
				continue;
			}
			if ($seesAll || \AgentBrain\Modules\Projects\ProjectContext::isMember($id, $userId, $userId)) {
				$choices[ (string) $project['slug'] ] = (string) $project['name'];
			}
		}
		if ($choices === []) {
			$first = \AgentBrain\Modules\Projects\Starter::offeredTo($userId)
				? ' <a href="' . esc_url(admin_url('admin.php?page=' . \AgentBrain\Modules\Projects\AdminPage::SLUG . '#ab-project-first')) . '">' . esc_html__('Make your first project', 'tomatio') . '</a>'
				: '';
			echo '<p class="description">' . esc_html__('No project to bring this into yet: pages go to the scope chosen under Options.', 'tomatio') . $first . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.

			return;
		}
		echo '<p><label for="ab-import-project">' . esc_html__('Which project does this belong to?', 'tomatio') . '</label><br /><select id="ab-import-project" name="project" aria-describedby="ab-import-project-help">';
		echo '<option value="">' . esc_html__('No project: use the scope under Options', 'tomatio') . '</option>';
		foreach ($choices as $slug => $name) {
			echo '<option value="' . esc_attr($slug) . '"' . selected(count($choices) === 1, true, false) . '>' . esc_html($name . ' (' . $slug . ')') . '</option>';
		}
		echo '</select><br /><span id="ab-import-project-help" class="description">' . esc_html__('Every page goes to the project\'s shared scope, and the partition map is not used.', 'tomatio') . '</span></p>';
	}

	public static function handleImport(): void {
		self::guard();
		check_admin_referer(self::IMPORT_ACTION);

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- an uploaded file's temporary path, checked with is_uploaded_file().
		$file  = isset($_FILES['archive']['tmp_name']) ? (string) $_FILES['archive']['tmp_name'] : '';
		$error = isset($_FILES['archive']['error']) ? (int) $_FILES['archive']['error'] : UPLOAD_ERR_NO_FILE;
		if ($error !== UPLOAD_ERR_OK || $file === '' || ! is_uploaded_file($file)) {
			Notices::flash('error', __('The archive did not upload. Check its size against the upload limit, or import with WP-CLI (wp tomatio import).', 'tomatio'));
			self::redirect();
		}

		$options = [
			'dry_run'       => ! empty($_POST['dry_run']),
			'confirm'       => ! empty($_POST['confirm']),
			'approve_all'   => ! empty($_POST['approve_all']),
			'confirm_unverified' => ! empty($_POST['confirm_unverified']),
			'as'            => ! empty($_POST['as_reference']) ? 'reference' : 'proposals',
			'on_conflict'   => isset($_POST['on_conflict']) ? sanitize_key(wp_unslash($_POST['on_conflict'])) : 'rename',
			'partition'     => isset($_POST['partition']) ? sanitize_text_field(wp_unslash($_POST['partition'])) : 'default',
			'partition_map' => self::pairs(isset($_POST['partition_map']) ? sanitize_textarea_field(wp_unslash($_POST['partition_map'])) : ''),
			'principal_map' => self::pairs(isset($_POST['principal_map']) ? sanitize_textarea_field(wp_unslash($_POST['principal_map'])) : ''),
			// #1328: a project here; its shared scope takes every page.
			'project'       => isset($_POST['project']) ? sanitize_title(wp_unslash($_POST['project'])) : '',
			'client'        => 'wp-admin',
		];

		if (function_exists('set_time_limit')) {
			set_time_limit(0);
		}

		try {
			$result         = ImportRest::run('import', $file, get_current_user_id(), $options);
			$result['mode'] = 'import';
			set_transient(self::RESULT . get_current_user_id(), $result, 600);
		} catch (ImportFailed $e) {
			Notices::flash('error', $e->getMessage());
		}

		wp_safe_redirect(add_query_arg(['page' => self::SLUG], admin_url('admin.php')) . '#import');
		exit;
	}

	/**
	 * "a = b" lines to a map. Pure.
	 *
	 * @return array<string, string>
	 */
	public static function pairs(string $text): array {
		$out = [];
		foreach (preg_split('/\R/', $text) ?: [] as $line) {
			$parts = array_map('trim', explode('=', $line, 2));
			if (count($parts) === 2 && $parts[0] !== '' && $parts[1] !== '') {
				$out[$parts[0]] = $parts[1];
			}
		}

		return $out;
	}

	/** #1346: the separate tick box an archive of unverified origin needs. */
	private static function confirmUnverifiedField(): string {
		return '<p><label><input type="checkbox" name="confirm_unverified" value="1" /> ' . esc_html__('The archive\'s origin is not verified (the dry run says so), and I trust this file anyway', 'tomatio') . '</label></p>';
	}

	/**
	 * #1346: the origin check of an import or a move as its own line, above
	 * the report: verified (and how), not verified (a warning), unsigned, or
	 * refused. Empty when the result has none (a migration, an archive that
	 * could not be read).
	 *
	 * @param array<string, mixed> $result
	 */
	public static function originHtml(array $result): string {
		$origin = is_string($result['origin'] ?? null) ? $result['origin'] : '';
		$domain = is_array($result['signature'] ?? null) && is_string($result['signature']['domain'] ?? null) ? $result['signature']['domain'] : '';

		switch ($origin) {
			case OriginCheck::SELF:
				return Ui::callout('ok', __('Origin verified.', 'tomatio'), esc_html__('This brain signed the archive.', 'tomatio'));
			case OriginCheck::DNSSEC:
				/* translators: %s: the brain's domain. */
				return Ui::callout('ok', __('Origin verified.', 'tomatio'), esc_html(sprintf(__('Signed by %s, confirmed by its DNS record with DNSSEC.', 'tomatio'), $domain)));
			case OriginCheck::DNS:
				/* translators: %s: the brain's domain. */
				return Ui::callout('ok', __('Origin verified.', 'tomatio'), esc_html(sprintf(__('Signed by %s, confirmed by its DNS record.', 'tomatio'), $domain)));
			case OriginCheck::HTTPS:
				/* translators: %s: the brain's domain. */
				return Ui::callout('ok', __('Origin verified.', 'tomatio'), esc_html(sprintf(__('Signed by %s, confirmed at its well-known address.', 'tomatio'), $domain)));
			case OriginCheck::UNVERIFIED:
				/* translators: %1$s: the brain's domain. */
				$named = __('The archive is signed in the name of %1$s, but %1$s did not confirm the key. It may come from a brain that is offline or gone, or it may be forged. Nothing in it is approved at once, and it goes ahead only with the "origin is not verified" box ticked.', 'tomatio');
				$older = __('The archive was signed by another brain, which only that brain can check. Nothing in it is approved at once.', 'tomatio');

				return Ui::callout('warn', __('Origin not verified.', 'tomatio'), esc_html($domain !== '' ? sprintf($named, $domain) : $older));
			case 'unsigned':
				return Ui::callout('info', __('Origin unknown.', 'tomatio'), esc_html__('The archive is not signed, so where it comes from cannot be verified. Nothing in it is approved at once.', 'tomatio'));
			case 'refused':
				return Ui::callout('bad', __('Origin refused.', 'tomatio'), esc_html__('The archive was altered, or it does not come from the brain it names. Nothing was written.', 'tomatio'));
			default:
				return '';
		}
	}

	/** The last migration or import report of this user, once, in its own section. */
	private static function renderResult(string $mode): void {
		$key    = self::RESULT . get_current_user_id();
		$result = get_transient($key);
		if (! is_array($result) || ! is_array($result['report'] ?? null) || (string) ($result['flow'] ?? $result['report']['mode'] ?? '') !== $mode) {
			return;
		}
		delete_transient($key);

		$report = $result['report'];
		$counts = [];
		foreach ((array) $report['counts'] as $outcome => $count) {
			$counts[] = $outcome . ': ' . number_format_i18n((int) $count);
		}

		$title = match (true) {
			$report['status'] === 'rejected' => __('Rejected. Nothing was written.', 'tomatio'),
			! empty($report['dry_run'])      => __('Dry run passed. Nothing was written yet; untick "Dry run" to go ahead.', 'tomatio'),
			default                          => __('Done.', 'tomatio'),
		};

		echo self::originHtml($result); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui escapes what it emits.
		echo '<div class="notice notice-' . esc_attr($report['status'] === 'rejected' ? 'error' : 'success') . ' ab-notice"><p><strong>' . esc_html($title) . '</strong> ' . esc_html(implode(', ', $counts)) . '</p>';
		foreach (array_merge((array) ($result['errors'] ?? []), (array) ($result['notes'] ?? [])) as $line) {
			echo '<p>' . esc_html((string) $line) . '</p>';
		}
		echo '</div>';
	}

	public static function handleMigrate(): void {
		self::guard();
		check_admin_referer(self::MIGRATE_ACTION);

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- an uploaded file's temporary path, checked with is_uploaded_file().
		$file   = isset($_FILES['archive']['tmp_name']) ? (string) $_FILES['archive']['tmp_name'] : '';
		$error  = isset($_FILES['archive']['error']) ? (int) $_FILES['archive']['error'] : UPLOAD_ERR_NO_FILE;
		$bindAs = isset($_POST['bind_as']) ? sanitize_text_field(wp_unslash($_POST['bind_as'])) : '';
		$dryRun = ! empty($_POST['dry_run']);

		if ($error !== UPLOAD_ERR_OK || $file === '' || ! is_uploaded_file($file)) {
			Notices::flash('error', __('The archive did not upload. Check its size against the upload limit, or migrate with WP-CLI (wp tomatio migrate).', 'tomatio'));
			self::redirect();
		}

		if (function_exists('set_time_limit')) {
			set_time_limit(0);
		}

		try {
			$result = ImportRest::run(ImportRest::MODE_MIGRATE, $file, get_current_user_id(), [
				'dry_run'      => $dryRun,
				'bind_as'      => $bindAs,
				'keep_scopes'  => isset($_POST['keep_scopes']) ? sanitize_text_field(wp_unslash($_POST['keep_scopes'])) : '',
				'leave_scopes' => isset($_POST['leave_scopes']) ? sanitize_text_field(wp_unslash($_POST['leave_scopes'])) : '',
				'leave_people' => isset($_POST['leave_people']) ? sanitize_text_field(wp_unslash($_POST['leave_people'])) : '',
				'adopt_accounts' => ! empty($_POST['adopt_accounts']),
			]);
			set_transient(self::RESULT . get_current_user_id(), $result, 600);
		} catch (ImportFailed $e) {
			Notices::flash('error', $e->getMessage());
		}

		wp_safe_redirect(add_query_arg(['page' => self::SLUG], admin_url('admin.php')) . '#migrate');
		exit;
	}

	public static function handleCreate(): void {
		self::guard();
		check_admin_referer(self::CREATE_ACTION);

		$exports = new Exports();

		try {
			if ($exports->store()->streamOnly()) {
				$file = $exports->createFile(get_current_user_id());
				ExportStore::sendFile($file['path'], $file['name'], $file['sha256']);
				wp_delete_file($file['path']);
				exit;
			}

			$exports->create(get_current_user_id());
			Notices::flash('success', __('The export is ready. Download it now.', 'tomatio'));
		} catch (ExportFailed $e) {
			Notices::flash('error', $e->getMessage());
		}

		self::redirect();
	}

	public static function handleDownload(): void {
		self::guard();

		$id = isset($_GET['export']) ? sanitize_key(wp_unslash($_GET['export'])) : '';
		check_admin_referer(self::EXPORT_DOWNLOAD . '_' . $id);

		$store  = new ExportStore();
		$record = $id !== '' ? $store->get($id) : null;
		if ($record === null) {
			wp_die(esc_html__('This archive has expired or was deleted. Make a new export.', 'tomatio'), 404);
		}

		$store->send($record);
		exit;
	}

	public static function handleDelete(): void {
		self::guard();

		$id = isset($_POST['export']) ? sanitize_key(wp_unslash($_POST['export'])) : '';
		check_admin_referer(self::DELETE_ACTION . '_' . $id);

		if ($id !== '' && ( new ExportStore() )->delete($id)) {
			Notices::flash('success', __('The archive was deleted from the server.', 'tomatio'));
		}

		self::redirect();
	}

	public static function handleSettings(): void {
		self::guard();
		check_admin_referer(self::SETTINGS_ACTION);

		$hours = isset($_POST['ab_export_retention_hours']) ? absint(wp_unslash($_POST['ab_export_retention_hours'])) : ExportStore::DEFAULT_RETENTION_HOURS;
		update_option(ExportStore::OPTION_RETENTION, max(1, min(ExportStore::MAX_RETENTION_HOURS, $hours)), false);
		Notices::flash('success', __('Saved. The new period applies to archives made from now on.', 'tomatio'));

		self::redirect();
	}

	private static function guard(): void {
		if (! Exports::canExport(get_current_user_id())) {
			wp_die(esc_html__('You do not have permission to export this brain.', 'tomatio'), 403);
		}
	}

	private static function redirect(): void {
		wp_safe_redirect(add_query_arg(['page' => self::SLUG], admin_url('admin.php')));
		exit;
	}
}
