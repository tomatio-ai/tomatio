<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Guests;

use AgentBrain\Modules\Admin\Confirm;
use AgentBrain\Modules\Admin\Menu;
use AgentBrain\Modules\Admin\Ui;
use AgentBrain\Modules\Extensions\Switches;
use AgentBrain\Modules\Identity\Capabilities;
use AgentBrain\Modules\Identity\Scopes;
use AgentBrain\Modules\OAuth\TokenStore;
use AgentBrain\Modules\Projects\Projects;
use WP_Error;

/**
 * #1197: the owner's page, TomaTío > Guests, while Share expertise is on.
 * Curators and managers invite a guest (a scope they can read, or a
 * project whose shared scopes they can all read, #1284; an allowance),
 * and see every guest: answers used and left, today's count, model cost
 * from the audit log, "more answers" requests, and the actions:
 * change the allowance, revoke (the next call fails: the row is revoked,
 * the guest's OAuth connections and sessions are ended), forget their
 * questions, and a new link for an invite nobody accepted yet.
 *
 * The actions are plain methods (invite(), revoke(), …) so tests and a
 * later extension page can call them; the admin-post handlers only check
 * the nonce and the caller.
 */
final class OwnerPage {

	public const SLUG = 'agent-brain-guests';

	public const ACTION_INVITE    = 'ab_guests_invite';
	public const ACTION_ALLOWANCE = 'ab_guests_allowance';
	public const ACTION_REVOKE    = 'ab_guests_revoke';
	public const ACTION_FORGET    = 'ab_guests_forget';
	public const ACTION_RENEW     = 'ab_guests_renew';

	private const ACTIONS = [self::ACTION_INVITE, self::ACTION_ALLOWANCE, self::ACTION_REVOKE, self::ACTION_FORGET, self::ACTION_RENEW];

	public static function register(): void {
		add_action('admin_menu', [self::class, 'addPage'], 20);
		foreach (self::ACTIONS as $action) {
			add_action('admin_post_' . $action, [self::class, 'handle']);
		}
	}

	public static function addPage(): void {
		if (! Enabled::on()) {
			return;
		}
		$label = __('Guests', 'tomatio');
		add_submenu_page(Menu::PARENT, $label, $label, Capabilities::CAP_APPROVE_KNOWLEDGE, self::SLUG, [self::class, 'render']);
	}

	/**
	 * @param array<string, string|int> $args
	 */
	public static function url(array $args = []): string {
		return add_query_arg(array_merge(['page' => self::SLUG], $args), admin_url('admin.php'));
	}

	/**
	 * Who may act on a guest: its owner, or a manager.
	 *
	 * @param array<string, mixed> $guest
	 */
	public static function mayManage(int $actorId, array $guest): bool {
		return Switches::mayChoose($actorId) && ($guest['owner_id'] === $actorId || user_can($actorId, Capabilities::CAP_MANAGE));
	}

	/**
	 * @return array{id:int, token:string, url:string}|WP_Error
	 */
	public static function invite(int $actorId, int $scopeId, string $label, int $total, int $daily, string $ends = '', int $projectId = 0) {
		$endsAt = self::endsAt($ends);
		if ($endsAt instanceof WP_Error) {
			return $endsAt;
		}

		return Invites::create($actorId, $scopeId, $label, $total, $daily, $endsAt, $projectId);
	}

	/**
	 * The invite form's "What they may ask" value: "project-<id>" or
	 * "scope-<id>" (#1284), or a bare scope id from older forms.
	 *
	 * @return array{0:int, 1:int} [scope id, project id]
	 */
	public static function parseShare(string $value): array {
		if (preg_match('/^(scope|project)-(\d+)$/', $value, $m) === 1) {
			return $m[1] === 'project' ? [0, (int) $m[2]] : [(int) $m[2], 0];
		}

		return [ctype_digit($value) ? (int) $value : 0, 0];
	}

	/**
	 * @return true|WP_Error
	 */
	public static function setAllowance(int $actorId, int $guestId, int $total, int $daily, string $ends = '') {
		$guest = Repository::find($guestId);
		if ($guest === null || ! self::mayManage($actorId, $guest)) {
			return new WP_Error('ab_forbidden', __('You cannot change this guest.', 'tomatio'), ['status' => 403]);
		}
		if ($total < 1 || $total > Invites::MAX_ANSWERS || $daily < 1 || $daily > $total) {
			return new WP_Error('tomatio_guest_allowance', __('An allowance needs a total of at least 1 answer and a daily limit between 1 and the total.', 'tomatio'), ['status' => 400]);
		}
		$endsAt = self::endsAt($ends, true);
		if ($endsAt instanceof WP_Error) {
			return $endsAt;
		}
		Repository::setAllowance($guestId, $total, $daily, $endsAt);
		self::audit($actorId, $guestId, 'guest.allowance_changed', ['answers_total' => $total, 'answers_daily' => $daily, 'ends_at' => $endsAt]);

		return true;
	}

	/**
	 * Revoke at once: the row first (the next debit and every check fail),
	 * then the guest's OAuth connections and browser sessions.
	 *
	 * @return true|WP_Error
	 */
	public static function revoke(int $actorId, int $guestId) {
		$guest = Repository::find($guestId);
		if ($guest === null || ! self::mayManage($actorId, $guest)) {
			return new WP_Error('ab_forbidden', __('You cannot change this guest.', 'tomatio'), ['status' => 403]);
		}
		Repository::revoke($guestId);
		$userId = (int) $guest['guest_user_id'];
		if ($userId > 0) {
			// Every token of the guest account, access and refresh alike.
			global $wpdb;
			$wpdb->update(TokenStore::tokensTable(), ['revoked' => 1], ['user_id' => $userId], ['%d'], ['%d']);
			if (class_exists(\WP_Session_Tokens::class)) {
				\WP_Session_Tokens::get_instance($userId)->destroy_all();
			}
		}
		self::audit($actorId, $guestId, 'guest.revoked', []);

		return true;
	}

	/**
	 * @return int|WP_Error rows cleared
	 */
	public static function forget(int $actorId, int $guestId) {
		$guest = Repository::find($guestId);
		if ($guest === null || ! self::mayManage($actorId, $guest)) {
			return new WP_Error('ab_forbidden', __('You cannot change this guest.', 'tomatio'), ['status' => 403]);
		}
		$cleared = Questions::forget($guestId, $actorId);
		if ($cleared < 0) {
			return new WP_Error('ab_audit_failed', __('The audit log could not record this, so nothing was forgotten.', 'tomatio'), ['status' => 500]);
		}

		return $cleared;
	}

	/** admin-post: every action. */
	public static function handle(): void {
		$action = isset($_REQUEST['action']) ? sanitize_key(wp_unslash((string) $_REQUEST['action'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked below.
		$actor  = (int) get_current_user_id();
		if (! in_array($action, self::ACTIONS, true) || ! Switches::mayChoose($actor) || ! Enabled::on()) {
			wp_die(esc_html__('You do not have permission to manage guests.', 'tomatio'), 403);
		}
		check_admin_referer($action);

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above.
		$guestId = isset($_POST['guest']) ? absint(wp_unslash($_POST['guest'])) : 0;
		$total   = isset($_POST['total']) ? absint(wp_unslash($_POST['total'])) : 0;
		$daily   = isset($_POST['daily']) ? absint(wp_unslash($_POST['daily'])) : 0;
		$ends    = isset($_POST['ends']) ? sanitize_text_field(wp_unslash((string) $_POST['ends'])) : '';
		$label   = isset($_POST['label']) ? sanitize_text_field(wp_unslash((string) $_POST['label'])) : '';
		$share   = isset($_POST['share']) ? sanitize_key(wp_unslash((string) $_POST['share'])) : (isset($_POST['scope']) ? (string) absint(wp_unslash($_POST['scope'])) : '');
		// phpcs:enable
		[$scopeId, $projectId] = self::parseShare($share);

		$done = match ($action) {
			self::ACTION_INVITE    => self::invite($actor, $scopeId, $label, $total, $daily, $ends, $projectId),
			self::ACTION_ALLOWANCE => self::setAllowance($actor, $guestId, $total, $daily, $ends),
			self::ACTION_REVOKE    => self::revoke($actor, $guestId),
			self::ACTION_FORGET    => self::forget($actor, $guestId),
			default                => self::renew($actor, $guestId),
		};

		if ($done instanceof WP_Error) {
			set_transient(self::noticeKey($actor), ['error', $done->get_error_message()], 5 * MINUTE_IN_SECONDS);
		} elseif (is_array($done)) {
			// The link is shown once, to the person who made it.
			set_transient(self::noticeKey($actor), ['link', (string) $done['url']], 5 * MINUTE_IN_SECONDS);
		} else {
			set_transient(self::noticeKey($actor), ['ok', self::doneMessage($action, $done)], 5 * MINUTE_IN_SECONDS);
		}

		wp_safe_redirect(self::url());
		exit;
	}

	/**
	 * @return array{token:string, url:string}|WP_Error
	 */
	public static function renew(int $actorId, int $guestId) {
		$guest = Repository::find($guestId);
		if ($guest === null || ! self::mayManage($actorId, $guest)) {
			return new WP_Error('ab_forbidden', __('You cannot change this guest.', 'tomatio'), ['status' => 403]);
		}

		return Invites::renew($guestId, $actorId);
	}

	public static function render(): void {
		$actor = (int) get_current_user_id();
		if (! Switches::mayChoose($actor) || ! Enabled::on()) {
			wp_die(esc_html__('You do not have permission to manage guests.', 'tomatio'), 403);
		}

		echo '<div class="wrap ab-admin ab-admin-guests">';
		echo self::html($actor); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
		echo '</div>';
	}

	/** The page body, for $actor. */
	public static function html(int $actor): string {
		$about = '<p>' . esc_html__('Invite someone\'s AI (Claude, ChatGPT, an agent) to ask one scope or one project questions. Your model answers from what you shared, with sources; the guest never reads anything directly. Each guest has an allowance: a total, a daily limit and an optional end date. Every answer costs you a little on your model bill, which is why the allowance is required. Questions are kept in the audit log; you can forget them.', 'tomatio') . '</p>'
			. '<p>' . esc_html__('A guest can ask your model to quote the shared scope, so share only notes you would be happy for the guest to read in full. Nothing outside what you shared is reachable.', 'tomatio') . '</p>';
		// Each curator sees their own guests (labels, notes and the names of
		// scopes they may not read); a site administrator sees everyone's.
		$rows  = user_can($actor, 'manage_options')
			? Repository::all()
			: array_values(array_filter(Repository::all(), static fn (array $row): bool => $row['owner_id'] === $actor));
		$out   = Ui::head(
			__('Guests', 'tomatio'),
			esc_html(sprintf(
				/* translators: %d: number of guests and invites */
				_n('%d guest or invite', '%d guests or invites', count($rows), 'tomatio'),
				count($rows)
			)),
			'',
			$about
		);
		$out .= self::notice($actor);
		$out .= self::inviteForm($actor);
		$out .= self::table($actor, $rows);

		return $out;
	}

	private static function notice(int $actor): string {
		$notice = get_transient(self::noticeKey($actor));
		if (! is_array($notice) || count($notice) !== 2) {
			return '';
		}
		delete_transient(self::noticeKey($actor));
		[$kind, $text] = $notice;
		if ($kind === 'link') {
			return '<div class="notice notice-success inline" role="status"><p><strong>' . esc_html__('Send this link to your guest. It is shown only now, and it works once:', 'tomatio') . '</strong></p><p><input type="text" readonly class="large-text code" aria-label="' . esc_attr__('Invite link', 'tomatio') . '" value="' . esc_attr((string) $text) . '" onfocus="this.select()" /></p></div>';
		}

		return '<div class="notice notice-' . ($kind === 'error' ? 'error' : 'success') . ' inline" role="' . ($kind === 'error' ? 'alert' : 'status') . '"><p>' . esc_html((string) $text) . '</p></div>';
	}

	private static function inviteForm(int $actor): string {
		$scopes  = new Scopes();
		$options = '';
		foreach ($scopes->readScopeIds($actor) as $scopeId) {
			$term = get_term($scopeId, Scopes::TAXONOMY);
			if ($term instanceof \WP_Term) {
				$options .= '<option value="scope-' . esc_attr((string) $term->term_id) . '">' . esc_html($term->name) . '</option>';
			}
		}
		// #1284: projects whose shared and reference scopes the actor may all share.
		$projects = '';
		foreach (Projects::all() as $project) {
			if (Invites::mayShareProject($actor, $project['id'])) {
				$projects .= '<option value="project-' . esc_attr((string) $project['id']) . '">' . esc_html($project['name']) . '</option>';
			}
		}
		if ($options === '' && $projects === '') {
			return '<section class="ab-ui-card"><p>' . esc_html__('You can share a scope you can read. You read none yet.', 'tomatio') . '</p></section>';
		}
		if ($projects !== '') {
			$options = '<optgroup label="' . esc_attr__('Projects', 'tomatio') . '">' . $projects . '</optgroup>'
				. ($options !== '' ? '<optgroup label="' . esc_attr__('Scopes', 'tomatio') . '">' . $options . '</optgroup>' : '');
		}

		$out  = '<section class="ab-ui-card"><h2 class="ab-ui-kicker">' . esc_html__('Invite a guest', 'tomatio') . '</h2>';
		$out .= '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
		$out .= wp_nonce_field(self::ACTION_INVITE, '_wpnonce', true, false);
		$out .= '<input type="hidden" name="action" value="' . esc_attr(self::ACTION_INVITE) . '" />';
		$out .= '<p><label for="ab-guest-label">' . esc_html__('Who it is for', 'tomatio') . '</label><br><input type="text" id="ab-guest-label" name="label" class="regular-text" maxlength="191" required /></p>';
		$out .= '<p><label for="ab-guest-scope">' . esc_html__('What they may ask', 'tomatio') . '</label><br><select id="ab-guest-scope" name="share">' . $options . '</select></p>';
		if ($projects !== '') {
			$out .= '<p class="description">' . esc_html__('A project shares its shared and reference scopes, never anyone\'s private notes in it. Scopes added to the project later are shared too; archiving the project pauses the guest.', 'tomatio') . '</p>';
		}
		$out .= '<p><label for="ab-guest-total">' . esc_html__('Answers in all', 'tomatio') . '</label> <input type="number" id="ab-guest-total" name="total" value="50" min="1" max="' . esc_attr((string) Invites::MAX_ANSWERS) . '" class="small-text" required /> ';
		$out .= '<label for="ab-guest-daily">' . esc_html__('a day at most', 'tomatio') . '</label> <input type="number" id="ab-guest-daily" name="daily" value="10" min="1" class="small-text" required /> ';
		$out .= '<label for="ab-guest-ends">' . esc_html__('until (optional)', 'tomatio') . '</label> <input type="date" id="ab-guest-ends" name="ends" /></p>';
		$out .= '<p class="description">' . esc_html__('The link works once and is tied to the account the first person who opens it makes. Questions your guest asks are stored in your audit log.', 'tomatio') . '</p>';
		$out .= '<p><button type="submit" class="button button-primary" name="ab_guests_invite_submit">' . esc_html__('Make the invite link', 'tomatio') . '</button></p>';

		return $out . '</form></section>';
	}

	/**
	 * @param array<int, array<string, mixed>> $rows
	 */
	private static function table(int $actor, array $rows): string {
		if ($rows === []) {
			return '<section class="ab-ui-card"><p>' . esc_html__('No guests yet. Make an invite above.', 'tomatio') . '</p></section>';
		}

		$costs = Questions::costs(array_map(static fn (array $row): int => (int) $row['id'], $rows));
		$out   = '<table class="widefat striped ab-guests"><thead><tr>'
			. '<th scope="col">' . esc_html__('Guest', 'tomatio') . '</th>'
			. '<th scope="col">' . esc_html__('Shared', 'tomatio') . '</th>'
			. '<th scope="col">' . esc_html__('Answers', 'tomatio') . '</th>'
			. '<th scope="col">' . esc_html__('Model cost', 'tomatio') . '</th>'
			. '<th scope="col">' . esc_html__('More answers', 'tomatio') . '</th>'
			. '<th scope="col">' . esc_html__('Actions', 'tomatio') . '</th>'
			. '</tr></thead><tbody>';

		foreach ($rows as $row) {
			$id     = (int) $row['id'];
			$shared = Shared::name($row);
			$paused = Shared::scopeIds($row);
			$left   = Repository::left($row);
			$cost   = $costs[$id] ?? ['answers' => 0, 'tokens' => 0, 'usd' => 0.0];
			$status = match ($row['status']) {
				Repository::STATUS_ACTIVE  => Ui::tag(__('active', 'tomatio'), 'ok'),
				Repository::STATUS_REVOKED => Ui::tag(__('revoked', 'tomatio'), 'bad'),
				default                    => Ui::tag(__('invited', 'tomatio'), 'info'),
			};
			$client = $row['client_id'] !== '' ? '<br><small>' . esc_html((string) wp_parse_url($row['client_id'], PHP_URL_HOST) ?: $row['client_id']) . '</small>' : '';

			$out .= '<tr>';
			$out .= '<td><strong>' . esc_html($row['label']) . '</strong> ' . $status . $client . '</td>';
			$out .= '<td>' . esc_html($shared !== '' ? $shared : '—')
				. ($row['status'] === Repository::STATUS_ACTIVE && $paused instanceof WP_Error && $paused->get_error_code() === Gate::CODE_PAUSED ? ' ' . Ui::tag(__('paused: project archived', 'tomatio'), 'warn') : '')
				. '</td>';
			$out .= '<td>' . esc_html(sprintf(
				/* translators: 1: answers used, 2: answers in all, 3: answers left today, 4: answers a day */
				__('%1$d of %2$d used; %3$d of %4$d left today', 'tomatio'),
				$row['used_total'],
				$row['answers_total'],
				$left['today'],
				$row['answers_daily']
			));
			if ($row['ends_at'] !== null) {
				$out .= '<br><small>' . esc_html(sprintf(
					/* translators: %s: a date */
					__('until %s', 'tomatio'),
					wp_date((string) get_option('date_format', 'Y-m-d'), (int) strtotime($row['ends_at'] . ' UTC'))
				)) . '</small>';
			}
			$out .= '</td>';
			$out .= '<td>' . esc_html(sprintf(
				/* translators: 1: dollars, 2: tokens, 3: answers in the log */
				__('$%1$s (%2$s tokens, %3$d answers in the log)', 'tomatio'),
				number_format_i18n($cost['usd'], 4),
				number_format_i18n($cost['tokens']),
				$cost['answers']
			)) . '</td>';
			$out .= '<td>' . ($row['more_requested_at'] !== null
				? esc_html(sprintf(
					/* translators: %s: a date */
					__('Asked on %s', 'tomatio'),
					wp_date((string) get_option('date_format', 'Y-m-d'), (int) strtotime($row['more_requested_at'] . ' UTC'))
				)) . ($row['more_note'] !== '' ? '<br><q>' . esc_html($row['more_note']) . '</q>' : '')
				: '—') . '</td>';
			$out .= '<td>' . (self::mayManage($actor, $row) ? self::actions($row) : '—') . '</td>';
			$out .= '</tr>';
		}

		return $out . '</tbody></table>';
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private static function actions(array $row): string {
		$id  = (int) $row['id'];
		$out = '';
		if ($row['status'] !== Repository::STATUS_REVOKED) {
			$ends = $row['ends_at'] !== null ? gmdate('Y-m-d', (int) strtotime($row['ends_at'] . ' UTC')) : '';
			$out .= self::form(self::ACTION_ALLOWANCE, $id, '<label class="screen-reader-text" for="ab-g' . $id . '-total">' . esc_html__('Answers in all', 'tomatio') . '</label><input type="number" id="ab-g' . $id . '-total" name="total" value="' . esc_attr((string) $row['answers_total']) . '" min="1" class="small-text" /> '
				. '<label class="screen-reader-text" for="ab-g' . $id . '-daily">' . esc_html__('A day at most', 'tomatio') . '</label><input type="number" id="ab-g' . $id . '-daily" name="daily" value="' . esc_attr((string) $row['answers_daily']) . '" min="1" class="small-text" /> '
				. '<label class="screen-reader-text" for="ab-g' . $id . '-ends">' . esc_html__('Until', 'tomatio') . '</label><input type="date" id="ab-g' . $id . '-ends" name="ends" value="' . esc_attr($ends) . '" /> ', __('Save allowance', 'tomatio'));
			$out .= self::form(self::ACTION_REVOKE, $id, '', __('Revoke', 'tomatio'), Confirm::message(__('Withdraw this guest\'s access: their AI\'s next question is refused and their connections are signed out', 'tomatio'), __('Make a new invite to let them back', 'tomatio')));
		}
		if ($row['status'] === Repository::STATUS_PENDING) {
			$out .= self::form(self::ACTION_RENEW, $id, '', __('New link', 'tomatio'));
		}
		if ($row['guest_user_id'] > 0) {
			$out .= self::form(self::ACTION_FORGET, $id, '', __('Forget their questions', 'tomatio'), Confirm::message(__('Remove this guest\'s questions from the audit log; the count of answers and their cost stay', 'tomatio')));
		}

		return $out;
	}

	/** A one-button form for a guest; $confirm (Confirm::message()) asks first. */
	private static function form(string $action, int $guestId, string $fieldsHtml, string $button, string $confirm = ''): string {
		return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin:0 0 6px"' . ($confirm !== '' ? Confirm::attr($confirm) : '') . '>'
			. wp_nonce_field($action, '_wpnonce', false, false)
			. '<input type="hidden" name="action" value="' . esc_attr($action) . '" />'
			. '<input type="hidden" name="guest" value="' . esc_attr((string) $guestId) . '" />'
			. $fieldsHtml
			. '<button type="submit" class="button" name="' . esc_attr($action . '_' . $guestId) . '">' . esc_html($button) . '</button></form>';
	}

	/**
	 * "Y-m-d" (end of that day, UTC) or "" for none.
	 *
	 * @return string|null|WP_Error
	 */
	private static function endsAt(string $ends, bool $allowPast = false) {
		$ends = trim($ends);
		if ($ends === '') {
			return null;
		}
		if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $ends) !== 1 || strtotime($ends . ' 23:59:59 UTC') === false) {
			return new WP_Error('tomatio_guest_ends', __('The end date must be a date.', 'tomatio'), ['status' => 400]);
		}
		$at = $ends . ' 23:59:59';
		if (! $allowPast && strtotime($at . ' UTC') <= time()) {
			return new WP_Error('tomatio_guest_ends', __('The end date must be in the future.', 'tomatio'), ['status' => 400]);
		}

		return $at;
	}

	/**
	 * @param mixed $done
	 */
	private static function doneMessage(string $action, $done): string {
		return match ($action) {
			self::ACTION_ALLOWANCE => __('Allowance saved.', 'tomatio'),
			self::ACTION_REVOKE    => __('Revoked. The guest\'s next call fails.', 'tomatio'),
			self::ACTION_FORGET    => sprintf(
				/* translators: %d: number of questions */
				_n('Forgot %d question.', 'Forgot %d questions.', (int) $done, 'tomatio'),
				(int) $done
			),
			default                => __('Done.', 'tomatio'),
		};
	}

	private static function noticeKey(int $actor): string {
		return 'ab_guests_notice_' . $actor;
	}

	/**
	 * @param array<string, mixed> $meta
	 */
	private static function audit(int $actorId, int $guestId, string $event, array $meta): void {
		\AgentBrain\Core\Hooks::action('audit', [
			'actor_id'    => $actorId,
			'event'       => $event,
			'status'      => 'ok',
			'object_type' => GuestAsk::OBJECT_TYPE,
			'object_id'   => (string) $guestId,
			'meta'        => $meta,
		]);
	}
}
