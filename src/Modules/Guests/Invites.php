<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Guests;

use AgentBrain\Core\RestNamespaces;
use AgentBrain\Modules\DataStore\TioDayDefault;
use AgentBrain\Modules\Extensions\Switches;
use AgentBrain\Modules\Identity\Scopes;
use AgentBrain\Modules\OAuth\AuthorizeController;
use AgentBrain\Modules\OAuth\ConsentPage;
use AgentBrain\Modules\Projects\Projects;
use WP_Error;

/**
 * #1197: invite links. The owner picks a scope (or a project, #1284) and an
 * allowance (OwnerPage) and gets a link once; only its hash is kept. The
 * link opens a page (on admin-post.php, so page caches and rewrite rules
 * never get in the way) that says what is shared and what accepting
 * means. Accepting:
 *
 *  - takes the invite atomically (Repository::claim()): of any number of
 *    simultaneous accepts exactly one wins, and the link is used from then on;
 *  - makes the guest account (role Gate::ROLE, no password anyone knows, an
 *    undeliverable .invalid address) and signs this browser in to it;
 *  - remembers this browser with a device cookie, so the same person can
 *    open the link again (or connect their AI later) and be signed back in
 *    to the same account. Anyone else who opens the link is told it is used.
 *
 * Then the page gives the MCP address to add to their AI. The AI's OAuth
 * sign-in finds the browser signed in as the guest and shows the guest
 * consent (GuestConsent). A signed-out browser with the device cookie is
 * signed back in on the authorize address (deviceLogin()).
 *
 * "More answers": the out-of-answers result carries a signed address
 * (moreUrl()) where the guest can ask the owner for more; the request shows
 * on the owner's page.
 */
final class Invites {

	public const ACTION_OPEN = 'ab_guest_invite';
	public const ACTION_MORE = 'ab_guest_more';
	public const NONCE       = 'ab_guest_invite_accept';
	public const NONCE_MORE  = 'ab_guest_more_send';
	public const COOKIE      = 'ab_guest_device';

	/** Largest allowance an invite may give. */
	public const MAX_ANSWERS = 100000;

	public static function registerHooks(): void {
		foreach (['admin_post_', 'admin_post_nopriv_'] as $prefix) {
			add_action($prefix . self::ACTION_OPEN, [self::class, 'handleOpen']);
			add_action($prefix . self::ACTION_MORE, [self::class, 'handleMore']);
		}
		// Before AuthorizeController::handleAuthorize (priority 10).
		add_action('admin_post_nopriv_' . AuthorizeController::ACTION, [self::class, 'deviceLogin'], 1);
	}

	/**
	 * A new invite. $endsAt is "Y-m-d H:i:s" UTC or null. With $projectId
	 * (#1284) it shares that project and $scopeId is ignored.
	 *
	 * @return array{id:int, token:string, url:string}|WP_Error
	 */
	public static function create(int $ownerId, int $scopeId, string $label, int $total, int $daily, ?string $endsAt, int $projectId = 0) {
		if (! Enabled::on()) {
			return new WP_Error(Gate::CODE_OFF, __('Turn on Share expertise in Settings > Extensions first.', 'tomatio'), ['status' => 409]);
		}
		if ($projectId > 0) {
			$scopeId = 0;
			if (! self::mayShareProject($ownerId, $projectId)) {
				return new WP_Error('ab_forbidden', __('You can share an active project if you can read all its shared and reference scopes yourself, and you are a curator or a manager.', 'tomatio'), ['status' => 403]);
			}
		} elseif (! self::mayShare($ownerId, $scopeId)) {
			return new WP_Error('ab_forbidden', __('You can share a scope you can read yourself, if you are a curator or a manager.', 'tomatio'), ['status' => 403]);
		}
		$label = trim(wp_strip_all_tags($label));
		if ($label === '') {
			return new WP_Error('tomatio_guest_label', __('Say who the invite is for.', 'tomatio'), ['status' => 400]);
		}
		if ($total < 1 || $total > self::MAX_ANSWERS || $daily < 1 || $daily > $total) {
			return new WP_Error('tomatio_guest_allowance', __('An allowance needs a total of at least 1 answer and a daily limit between 1 and the total.', 'tomatio'), ['status' => 400]);
		}
		if ($endsAt !== null && strtotime($endsAt . ' UTC') <= time()) {
			return new WP_Error('tomatio_guest_ends', __('The end date must be in the future.', 'tomatio'), ['status' => 400]);
		}

		$token = self::newToken();
		$id    = Repository::create($ownerId, $scopeId, $label, Repository::hashToken($token), $total, $daily, $endsAt, $projectId);
		if ($id <= 0) {
			return new WP_Error('tomatio_guest_save', __('The invite could not be saved.', 'tomatio'), ['status' => 500]);
		}

		self::audit($ownerId, $id, 'guest.invited', ['scope_id' => $scopeId, 'project_id' => $projectId, 'answers_total' => $total, 'answers_daily' => $daily, 'ends_at' => $endsAt]);

		return ['id' => $id, 'token' => $token, 'url' => self::url($token)];
	}

	/**
	 * A pending invite gets a new link; the old one stops working.
	 *
	 * @return array{token:string, url:string}|WP_Error
	 */
	public static function renew(int $id, int $actorId) {
		$row = Repository::find($id);
		if ($row === null || $row['status'] !== Repository::STATUS_PENDING) {
			return new WP_Error('tomatio_guest_not_pending', __('Only an invite nobody has accepted yet can get a new link.', 'tomatio'), ['status' => 409]);
		}
		$token = self::newToken();
		if (! Repository::newInviteHash($id, Repository::hashToken($token))) {
			return new WP_Error('tomatio_guest_not_pending', __('Only an invite nobody has accepted yet can get a new link.', 'tomatio'), ['status' => 409]);
		}
		self::audit($actorId, $id, 'guest.invite_renewed', []);

		return ['token' => $token, 'url' => self::url($token)];
	}

	/**
	 * Who may share $scopeId: a curator or a manager who can read it. A
	 * person's own scope (marked as theirs, TioDayDefault::SCOPE_META) only
	 * that person may share, even when others were granted read on it.
	 */
	public static function mayShare(int $userId, int $scopeId): bool {
		if ($userId <= 0 || $scopeId <= 0 || Gate::isGuest($userId) || ! Switches::mayChoose($userId)) {
			return false;
		}
		$term = get_term($scopeId, Scopes::TAXONOMY);
		if (! $term instanceof \WP_Term || ! (new Scopes())->canRead($userId, $scopeId)) {
			return false;
		}
		$own = (string) get_term_meta($scopeId, TioDayDefault::SCOPE_META, true);

		return $own === '' || $own === (string) $userId;
	}

	/**
	 * #1284: who may share a project: it is active, it has a shared or
	 * reference scope, and $userId may share every one of them (mayShare()).
	 * A project's private scopes are never shared, so they do not count.
	 */
	public static function mayShareProject(int $userId, int $projectId): bool {
		$project = Projects::get($projectId);
		if ($project === null || $project['status'] !== Projects::STATUS_ACTIVE) {
			return false;
		}
		$scopes = Projects::shareableScopes($projectId);
		foreach ($scopes as $scopeId) {
			if (! self::mayShare($userId, $scopeId)) {
				return false;
			}
		}

		return $scopes !== [];
	}

	public static function url(string $token): string {
		return add_query_arg(['action' => self::ACTION_OPEN, 'invite' => rawurlencode($token)], admin_url('admin-post.php'));
	}

	/** The signed "ask for more answers" address for a guest. */
	public static function moreUrl(int $guestId): string {
		return add_query_arg(['action' => self::ACTION_MORE, 'guest' => $guestId, 'sig' => self::sign($guestId)], admin_url('admin-post.php'));
	}

	public static function sign(int $guestId): string {
		return substr(hash_hmac('sha256', 'tomatio-guest-more|' . $guestId, wp_salt('auth')), 0, 32);
	}

	/**
	 * Accept an invite: claim it, make the guest account, bind them.
	 *
	 * @return array{guest_id:int, user_id:int, device:string}|WP_Error
	 */
	public static function accept(string $token) {
		if (! Enabled::on()) {
			return new WP_Error(Gate::CODE_OFF, __('Sharing expertise is turned off on this brain.', 'tomatio'), ['status' => 403]);
		}
		$row = $token !== '' ? Repository::findByInviteHash(Repository::hashToken($token)) : null;
		if ($row === null) {
			return new WP_Error('tomatio_guest_invite_unknown', __('This invite link does not work. Ask the owner for a new one.', 'tomatio'), ['status' => 404]);
		}
		if ($row['status'] === Repository::STATUS_REVOKED) {
			return new WP_Error(Gate::CODE_REVOKED, __('The owner has withdrawn this invite.', 'tomatio'), ['status' => 403]);
		}

		$device = bin2hex(random_bytes(32));
		if ($row['status'] !== Repository::STATUS_PENDING || ! Repository::claim((int) $row['id'], self::hashDevice($device))) {
			return new WP_Error('tomatio_guest_invite_used', __('This invite link was already used. Each link works once. Ask the owner for your own.', 'tomatio'), ['status' => 409]);
		}

		Module::ensureRole();
		$login  = 'guest-' . (int) $row['id'] . '-' . strtolower(wp_generate_password(8, false));
		$userId = wp_insert_user([
			'user_login'   => $login,
			'user_pass'    => wp_generate_password(40, true, true),
			// No real address: nothing is ever sent to a guest, and .invalid
			// (RFC 2606) can never be delivered or reset a password.
			'user_email'   => $login . '@guests.invalid',
			'display_name' => $row['label'],
			'nickname'     => $row['label'],
			'role'         => Gate::ROLE,
		]);
		if (is_wp_error($userId) || (int) $userId <= 0) {
			Repository::unclaim((int) $row['id']);

			return new WP_Error('tomatio_guest_account', __('The guest account could not be made. Try again.', 'tomatio'), ['status' => 500]);
		}
		$userId = (int) $userId;
		update_user_meta($userId, Gate::META_GUEST, (int) $row['id']);
		if (! Repository::bindUser((int) $row['id'], $userId)) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user($userId);

			return new WP_Error('tomatio_guest_invite_used', __('This invite link was already used. Each link works once. Ask the owner for your own.', 'tomatio'), ['status' => 409]);
		}

		self::audit($userId, (int) $row['id'], 'guest.accepted', []);

		return ['guest_id' => (int) $row['id'], 'user_id' => $userId, 'device' => $device];
	}

	/**
	 * The guest row a device secret signs in to: $row, when it is an active
	 * guest with an account and the secret matches; null otherwise.
	 *
	 * @param array<string, mixed>|null $row
	 * @return array<string, mixed>|null
	 */
	public static function guestForDevice(string $secret, ?array $row): ?array {
		if ($row === null || $secret === '' || strlen($secret) > 128) {
			return null;
		}
		if ($row['status'] !== Repository::STATUS_ACTIVE || $row['guest_user_id'] <= 0 || $row['device_hash'] === '' || ! hash_equals($row['device_hash'], self::hashDevice($secret))) {
			return null;
		}

		return $row;
	}

	/**
	 * The device cookie, "<guest id>.<secret>", split; null when absent or malformed.
	 *
	 * @return array{id:int, secret:string}|null
	 */
	public static function deviceCookie(): ?array {
		$value = isset($_COOKIE[self::COOKIE]) && is_string($_COOKIE[self::COOKIE]) ? sanitize_text_field(wp_unslash($_COOKIE[self::COOKIE])) : '';
		$parts = explode('.', $value, 2);
		if (count($parts) !== 2 || ! ctype_digit($parts[0]) || ! ctype_xdigit($parts[1])) {
			return null;
		}

		return ['id' => (int) $parts[0], 'secret' => $parts[1]];
	}

	public static function hashDevice(string $device): string {
		return hash('sha256', 'tomatio-guest-device|' . $device);
	}

	/** admin-post: GET shows the invite, POST accepts it. */
	public static function handleOpen(): void {
		nocache_headers();
		// phpcs:disable WordPress.Security.NonceVerification -- the token is the credential; POST is nonce-checked below.
		$token = isset($_REQUEST['invite']) && is_string($_REQUEST['invite']) ? rawurldecode(sanitize_text_field(wp_unslash($_REQUEST['invite']))) : '';
		$post  = isset($_SERVER['REQUEST_METHOD']) && strtoupper((string) $_SERVER['REQUEST_METHOD']) === 'POST';
		// phpcs:enable

		if ($post) {
			if (! isset($_POST['_wpnonce']) || ! wp_verify_nonce(sanitize_text_field(wp_unslash((string) $_POST['_wpnonce'])), self::NONCE)) {
				self::send(403, ConsentPage::page(__('Invite', 'tomatio'), self::notice(__('The page expired. Open the invite link again.', 'tomatio'))));
			}
			if (! self::sameOrigin()) {
				self::send(403, self::errorPage(__('Open the invite link yourself and accept it on this page.', 'tomatio')));
			}
			$accepted = self::accept($token);
			if ($accepted instanceof WP_Error) {
				self::send((int) ($accepted->get_error_data()['status'] ?? 400), self::errorPage($accepted->get_error_message()));
			}
			self::signIn($accepted['user_id'], $accepted['device']);
			$row = Repository::find($accepted['guest_id']);
			self::send(200, self::connectPage($row ?? []));
		}

		self::send(200, self::openPage($token));
	}

	/**
	 * Accepting signs the browser in, so another site must not be able to
	 * post the form for a visitor (login CSRF): the nonce of a signed-out
	 * visitor is the same for everyone. Browsers send Origin on a
	 * cross-site POST; without it, Referer must be this site.
	 */
	public static function sameOrigin(): bool {
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput -- compared as hosts only.
		$origin  = isset($_SERVER['HTTP_ORIGIN']) ? (string) wp_unslash($_SERVER['HTTP_ORIGIN']) : '';
		$referer = isset($_SERVER['HTTP_REFERER']) ? (string) wp_unslash($_SERVER['HTTP_REFERER']) : '';
		// phpcs:enable
		$from = $origin !== '' && $origin !== 'null' ? $origin : $referer;
		if ($from === '') {
			return false;
		}
		$host = wp_parse_url($from, PHP_URL_HOST);
		$ours = [wp_parse_url(home_url(), PHP_URL_HOST), wp_parse_url(site_url(), PHP_URL_HOST), wp_parse_url(admin_url(), PHP_URL_HOST)];

		return is_string($host) && $host !== '' && in_array(strtolower($host), array_map('strtolower', array_filter($ours, 'is_string')), true);
	}

	/**
	 * What GET shows for a token. Pure apart from signing a known device back in.
	 */
	public static function openPage(string $token): string {
		if (! Enabled::on()) {
			return self::errorPage(__('Sharing expertise is turned off on this brain.', 'tomatio'));
		}
		$row = $token !== '' ? Repository::findByInviteHash(Repository::hashToken($token)) : null;
		if ($row === null) {
			return self::errorPage(__('This invite link does not work. Ask the owner for a new one.', 'tomatio'));
		}
		if ($row['status'] === Repository::STATUS_REVOKED) {
			return self::errorPage(__('The owner has withdrawn this invite.', 'tomatio'));
		}
		if ($row['status'] === Repository::STATUS_ACTIVE) {
			$current = (int) get_current_user_id();
			if ($current > 0 && $current === $row['guest_user_id']) {
				return self::connectPage($row);
			}
			$device = self::deviceCookie();
			if ($current === 0 && $device !== null && $device['id'] === $row['id'] && self::guestForDevice($device['secret'], $row) !== null) {
				self::signIn($row['guest_user_id'], null);

				return self::connectPage($row);
			}

			return self::errorPage(__('This invite link was already used. Each link works once. Ask the owner for your own.', 'tomatio'));
		}

		return self::welcomePage($row, $token);
	}

	/**
	 * `admin_post_nopriv_ab_oauth_authorize`, before the handler: a browser
	 * that accepted an invite and was signed out is signed back in to its
	 * guest account, so its AI's sign-in reaches the guest consent.
	 */
	public static function deviceLogin(): void {
		if (is_user_logged_in() || ! Enabled::on()) {
			return;
		}
		$device = self::deviceCookie();
		if ($device === null) {
			return;
		}
		$row = self::guestForDevice($device['secret'], Repository::find($device['id']));
		if ($row !== null) {
			self::signIn($row['guest_user_id'], null);
		}
	}

	/**
	 * admin-post: the "more answers" page. GET shows a short form, POST
	 * records the request for the owner's page.
	 */
	public static function handleMore(): void {
		nocache_headers();
		// phpcs:disable WordPress.Security.NonceVerification -- the signature is the credential; POST is nonce-checked below.
		$guestId = isset($_REQUEST['guest']) ? absint(wp_unslash($_REQUEST['guest'])) : 0;
		$sig     = isset($_REQUEST['sig']) && is_string($_REQUEST['sig']) ? sanitize_text_field(wp_unslash($_REQUEST['sig'])) : '';
		$post    = isset($_SERVER['REQUEST_METHOD']) && strtoupper((string) $_SERVER['REQUEST_METHOD']) === 'POST';
		// phpcs:enable
		$row = $guestId > 0 && hash_equals(self::sign($guestId), $sig) ? Repository::find($guestId) : null;
		if ($row === null || $row['status'] !== Repository::STATUS_ACTIVE || ! Enabled::on()) {
			self::send(404, self::errorPage(__('This address does not work any more.', 'tomatio')));
		}

		if ($post) {
			if (! isset($_POST['_wpnonce']) || ! wp_verify_nonce(sanitize_text_field(wp_unslash((string) $_POST['_wpnonce'])), self::NONCE_MORE . $guestId)) {
				self::send(403, self::errorPage(__('The page expired. Open the address again.', 'tomatio')));
			}
			$note = isset($_POST['note']) ? sanitize_textarea_field(wp_unslash((string) $_POST['note'])) : '';
			self::requestMore($guestId, $note);
			self::send(200, ConsentPage::page(__('Asked for more answers', 'tomatio'), '<h1>' . esc_html__('Asked', 'tomatio') . '</h1>' . self::notice(__('The owner sees your request on their page. When they add answers, your AI can ask again.', 'tomatio'))));
		}

		$form  = '<h1>' . esc_html__('Ask for more answers', 'tomatio') . '</h1>';
		$form .= '<p>' . esc_html(sprintf(
			/* translators: %s: the guest's name as the owner wrote it */
			__('For %s. The owner decides; nothing is paid here.', 'tomatio'),
			$row['label']
		)) . '</p>';
		$form .= '<form method="post" action="' . esc_url(self::moreUrl($guestId)) . '">' . wp_nonce_field(self::NONCE_MORE . $guestId, '_wpnonce', false, false);
		$form .= '<p><label for="ab-guest-note">' . esc_html__('A note for the owner (optional)', 'tomatio') . '</label><br><textarea id="ab-guest-note" name="note" rows="3" maxlength="500" style="width:100%;font:inherit"></textarea></p>';
		$form .= '<div class="ab-actions"><button class="ab-btn ab-btn-primary" type="submit">' . esc_html__('Ask the owner', 'tomatio') . '</button></div></form>';
		self::send(200, ConsentPage::page(__('Ask for more answers', 'tomatio'), $form));
	}

	public static function requestMore(int $guestId, string $note): bool {
		$row = Repository::find($guestId);
		if ($row === null || ! Repository::requestMore($guestId, $note)) {
			return false;
		}
		self::audit($row['guest_user_id'], $guestId, 'guest.more_requested', []);

		return true;
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private static function welcomePage(array $row, string $token): string {
		$scope = Shared::name($row);
		$owner = get_userdata((int) $row['owner_id']);
		$brain = trim(wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES));

		$html  = '<h1>' . sprintf(
			/* translators: 1: the owner's name, 2: the brain's name */
			esc_html__('%1$s invites your AI to ask %2$s', 'tomatio'),
			'<span class="ab-em">' . esc_html($owner instanceof \WP_User ? $owner->display_name : $brain) . '</span>',
			'<span class="ab-em">' . esc_html($scope !== '' ? $brain . ': ' . $scope : $brain) . '</span>'
		) . '</h1>';
		$html .= self::meaning($row);
		$html .= '<form method="post" action="' . esc_url(self::url($token)) . '">' . wp_nonce_field(self::NONCE, '_wpnonce', false, false);
		$html .= '<div class="ab-actions"><button class="ab-btn ab-btn-primary" type="submit">' . esc_html__('Accept the invite', 'tomatio') . '</button></div></form>';
		$html .= '<p class="ab-fine">' . esc_html__('The link works once. Accepting makes a guest account for you on this brain and signs this browser in to it.', 'tomatio') . '</p>';

		return ConsentPage::page(__('Invite', 'tomatio'), $html);
	}

	/**
	 * What a guest gets and what they agree to, said the same way on the
	 * invite and on the consent screen.
	 *
	 * @param array<string, mixed> $row
	 */
	public static function meaning(array $row): string {
		$items = [
			sprintf(
				/* translators: 1: answers in all, 2: answers a day */
				__('Your AI can ask questions: %1$d answers in all, at most %2$d a day.', 'tomatio'),
				(int) $row['answers_total'],
				(int) $row['answers_daily']
			),
			__('It can only ask. It cannot search, list or open anything on this brain.', 'tomatio'),
			__('Answers come from the owner\'s notes, written by the owner\'s AI, with sources. They are not advice.', 'tomatio'),
			__('Your questions are stored in the owner\'s log. The owner sees them and can delete them.', 'tomatio'),
			__('The owner can withdraw this access at any time.', 'tomatio'),
		];
		if ($row['ends_at'] !== null) {
			$items[] = sprintf(
				/* translators: %s: a date */
				__('It ends on %s.', 'tomatio'),
				wp_date((string) get_option('date_format', 'Y-m-d'), (int) strtotime($row['ends_at'] . ' UTC'))
			);
		}

		return '<div class="ab-readonly"><ul>' . implode('', array_map(static fn (string $item): string => '<li>' . esc_html($item) . '</li>', $items)) . '</ul></div>';
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private static function connectPage(array $row): string {
		$mcp   = RestNamespaces::mcpUrl();
		$html  = '<h1>' . esc_html__('You are in. Now connect your AI', 'tomatio') . '</h1>';
		$html .= '<p>' . esc_html__('Add this address to your AI as a connector (in Claude: Settings > Connectors > Add custom connector; in ChatGPT: a connector or an MCP server). When it asks you to sign in, allow it from this browser.', 'tomatio') . '</p>';
		$html .= '<p><code style="word-break:break-all;font-size:15px">' . esc_html($mcp) . '</code></p>';
		if ($row !== []) {
			$left  = Repository::left($row);
			$html .= '<p class="ab-fine">' . esc_html(sprintf(
				/* translators: 1: answers left, 2: answers left today */
				__('%1$d answers left, %2$d today.', 'tomatio'),
				$left['left'],
				$left['today']
			)) . '</p>';
		}

		return ConsentPage::page(__('Connect your AI', 'tomatio'), $html);
	}

	private static function errorPage(string $message): string {
		return ConsentPage::page(__('Invite', 'tomatio'), '<h1>' . esc_html__('This link does not open', 'tomatio') . '</h1>' . self::notice($message));
	}

	private static function notice(string $message): string {
		return '<p class="ab-error">' . esc_html($message) . '</p>';
	}

	/** Sign the browser in as the guest and, on accept, remember the device. */
	private static function signIn(int $userId, ?string $device): void {
		wp_set_current_user($userId);
		if (headers_sent()) {
			return;
		}
		wp_set_auth_cookie($userId, true, is_ssl());
		if ($device !== null) {
			$row = Repository::findByUser($userId);
			setcookie(self::COOKIE, ($row !== null ? (int) $row['id'] : 0) . '.' . $device, [
				'expires'  => time() + YEAR_IN_SECONDS,
				'path'     => defined('COOKIEPATH') && (string) constant('COOKIEPATH') !== '' ? (string) constant('COOKIEPATH') : '/',
				'domain'   => defined('COOKIE_DOMAIN') && constant('COOKIE_DOMAIN') !== false ? (string) constant('COOKIE_DOMAIN') : '',
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			]);
		}
	}

	private static function send(int $status, string $html): void {
		status_header($status);
		header('Content-Type: text/html; charset=utf-8');
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
		exit;
	}

	private static function newToken(): string {
		return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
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
