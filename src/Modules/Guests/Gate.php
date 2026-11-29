<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Guests;

use AgentBrain\Modules\Mcp\AbilityNames;

/**
 * #1197: the guest gate. A guest is the account an invite made (role
 * ROLE, user meta META_GUEST). Whatever connection a guest uses (an OAuth
 * token, a browser session, an application password), they can call one
 * ability, `agent-brain/ask` (and its `tomatio/ask` spelling), and only
 * with the scope their invite fixed. Everything else is refused.
 *
 * It is the B99 ReadOnlyScope pattern turned into a one-tool allowlist,
 * and it does not depend on what the client asked for: it keys on the
 * account, never on a scope word or on input.
 *
 * Layers, each enough on its own:
 *  1. guardArgs() (`wp_register_ability_args`, outermost): every ability
 *     registered on this site, ours, core's or another plugin's, gets a
 *     permission check that refuses a guest. tools/list lists a tool only
 *     when that check passes, and tools/call runs the same check, so a guest
 *     sees `tomatio-ask` and nothing else, and calling another tool by name
 *     is refused with a clear message. For ask, a guest's check is the
 *     guest's own (askPermission()) and the run is GuestAsk's, which never
 *     reads the caller's input for a scope or an artifact.
 *  2. preExecute() (`wp_pre_execute_ability`): an ability whose own class
 *     skips the permission callback still cannot run for a guest.
 *  3. noCaps() (`user_has_cap`): a guest holds no capability at all, so no
 *     capability check anywhere in WordPress passes for them, and no scope
 *     list is ever written for them (Identity\Scopes fails closed).
 *  4. restOnlyMcp(), keepOutOfAdmin(), noAppPasswords(): a signed-in guest
 *     reaches no REST route but MCP, no admin screen but admin-post.php (the
 *     OAuth consent and the invite pages), and cannot make an application
 *     password.
 */
final class Gate {

	public const ROLE       = 'tomatio_guest';
	public const META_GUEST = 'ab_guest_id';

	/** The scope word a guest's OAuth token carries (informational: the gate keys on the account). */
	public const SCOPE_WORD = 'guest';

	public const CODE_ONLY_ASK = 'tomatio_guest_only_ask';
	public const CODE_OFF      = 'tomatio_guest_sharing_off';
	public const CODE_REVOKED  = 'tomatio_guest_revoked';
	public const CODE_OWNER_GONE = 'tomatio_guest_owner_cannot_share';
	public const CODE_NO_PASSWORD = 'tomatio_guest_no_password';

	/** The MCP endpoints, exactly: the only REST routes a guest reaches. */
	private const MCP_ROUTES = ['/agent-brain/v1/mcp', '/tomatio/v1/mcp', '/agent-brain/v1/mcp-roles', '/tomatio/v1/mcp-roles'];

	public static function registerHooks(): void {
		// Outermost: after ReadOnlyScope (PHP_INT_MAX - 5) and keepOffOtherServers (PHP_INT_MAX - 10).
		add_filter('wp_register_ability_args', [self::class, 'guardArgs'], PHP_INT_MAX - 4, 2);
		add_filter('wp_pre_execute_ability', [self::class, 'preExecute'], PHP_INT_MAX, 3);
		add_filter('user_has_cap', [self::class, 'noCaps'], PHP_INT_MAX, 4);
		add_filter('rest_pre_dispatch', [self::class, 'restOnlyMcp'], 1, 3);
		add_filter('wp_is_application_passwords_available_for_user', [self::class, 'noAppPasswords'], PHP_INT_MAX, 2);
		add_filter('show_admin_bar', [self::class, 'adminBar'], PHP_INT_MAX);
		add_action('admin_init', [self::class, 'keepOutOfAdmin'], 0);
		// A guest signs in only from the invite (and its device cookie): no
		// password sign-in and no password reset, so a guest who set a real
		// email somewhere (the network profile on a multisite) still has no
		// way in but the one the owner can revoke.
		add_filter('authenticate', [self::class, 'noPasswordLogin'], PHP_INT_MAX, 1);
		add_filter('allow_password_reset', [self::class, 'noPasswordReset'], PHP_INT_MAX, 2);
	}

	/**
	 * @param mixed $user
	 * @return mixed
	 */
	public static function noPasswordLogin($user) {
		if ($user instanceof \WP_User && self::isGuest((int) $user->ID)) {
			return new \WP_Error(self::CODE_NO_PASSWORD, __('A guest account has no password sign-in. Open your invite link again.', 'tomatio'));
		}

		return $user;
	}

	/**
	 * @param mixed $allow
	 * @param mixed $userId
	 * @return mixed
	 */
	public static function noPasswordReset($allow, $userId = 0) {
		return is_numeric($userId) && self::isGuest((int) $userId) ? false : $allow;
	}

	/** Whether $userId is a guest account. Either mark is enough (fail closed). */
	public static function isGuest(int $userId): bool {
		if ($userId <= 0 || ! function_exists('get_userdata')) {
			return false;
		}

		if ((int) get_user_meta($userId, self::META_GUEST, true) > 0) {
			return true;
		}

		$user = get_userdata($userId);

		return $user instanceof \WP_User && in_array(self::ROLE, (array) $user->roles, true);
	}

	/** Whether this request runs as a guest. */
	public static function currentIsGuest(): bool {
		return function_exists('get_current_user_id') && self::isGuest((int) get_current_user_id());
	}

	/** Whether an ability name is the one a guest may call (either spelling). */
	public static function isAsk(string $name): bool {
		return AbilityNames::canonicalFor($name) === AbilityNames::ASK;
	}

	/**
	 * `wp_register_ability_args`: wraps every ability's permission check
	 * (and ask's run) so a guest gets the gate's answer, and everyone else
	 * exactly what they got before.
	 *
	 * @param mixed $args
	 * @param mixed $name
	 * @return mixed
	 */
	public static function guardArgs($args, $name) {
		if (! is_array($args) || ! is_string($name)) {
			return $args;
		}

		$inner = $args['permission_callback'] ?? null;
		if (! is_callable($inner)) {
			// WordPress refuses to register an ability without one.
			return $args;
		}

		$ask = self::isAsk($name);

		$args['permission_callback'] = static function (mixed ...$input) use ($inner, $name, $ask): mixed {
			if (! self::currentIsGuest()) {
				return $inner(...$input);
			}

			return $ask ? self::askPermission() : self::refusal($name);
		};

		if ($ask && is_callable($args['execute_callback'] ?? null)) {
			$run = $args['execute_callback'];

			$args['execute_callback'] = static function (mixed ...$input) use ($run): mixed {
				if (! self::currentIsGuest()) {
					return $run(...$input);
				}

				return GuestAsk::run($input[0] ?? null);
			};
		}

		return $args;
	}

	/**
	 * `wp_pre_execute_ability`: a second wall. Short-circuits any ability but
	 * ask for a guest before its callbacks run.
	 *
	 * @param mixed $pre
	 * @param mixed $name
	 * @param mixed $input
	 * @return mixed
	 */
	public static function preExecute($pre, $name, $input = null) {
		unset($input);
		if (! is_string($name) || self::isAsk($name) || ! self::currentIsGuest()) {
			return $pre;
		}

		return self::refusal($name);
	}

	/**
	 * A guest's own check for ask: sharing is on and the guest is active.
	 * Running out of answers is not a refusal: GuestAsk answers it.
	 *
	 * @return true|\WP_Error
	 */
	public static function askPermission() {
		if (! Enabled::on()) {
			return new \WP_Error(self::CODE_OFF, __('Sharing expertise is turned off on this brain, so this guest connection cannot ask anything right now.', 'tomatio'), ['status' => 403]);
		}

		$guest = Repository::findByUser((int) get_current_user_id());
		if ($guest === null || $guest['status'] !== Repository::STATUS_ACTIVE) {
			return new \WP_Error(self::CODE_REVOKED, __('The owner has withdrawn this guest access.', 'tomatio'), ['status' => 403]);
		}

		// Checked on every call, not only at invite time: an owner who lost
		// read on the scope, or the right to share, no longer shares it.
		if (! Invites::mayShare((int) $guest['owner_id'], (int) $guest['scope_id'])) {
			return new \WP_Error(self::CODE_OWNER_GONE, __('The owner can no longer share this, so this guest connection cannot ask anything.', 'tomatio'), ['status' => 403]);
		}

		return true;
	}

	/** What a guest gets for any tool but ask. */
	public static function refusal(string $name): \WP_Error {
		return new \WP_Error(
			self::CODE_ONLY_ASK,
			sprintf(
				/* translators: %s: the tool name */
				__('This is a guest connection: it can only ask questions with the tomatio-ask tool. %s is not available to guests.', 'tomatio'),
				str_replace('/', '-', $name)
			),
			['status' => 403]
		);
	}

	/**
	 * `user_has_cap`: a guest has no capability, whatever role or cap a
	 * mistake might give the account.
	 *
	 * @param mixed $allcaps
	 * @param mixed $caps
	 * @param mixed $args
	 * @param mixed $user
	 * @return mixed
	 */
	public static function noCaps($allcaps, $caps = null, $args = null, $user = null) {
		unset($caps, $args);
		if (! $user instanceof \WP_User || $user->ID <= 0) {
			return $allcaps;
		}

		if (in_array(self::ROLE, (array) $user->roles, true) || (int) get_user_meta($user->ID, self::META_GUEST, true) > 0) {
			return [];
		}

		return $allcaps;
	}

	/**
	 * `rest_pre_dispatch`: a guest reaches the MCP endpoint and nothing else
	 * over REST (the WordPress REST API, the abilities API routes, every
	 * TomaTío route).
	 *
	 * @param mixed $result
	 * @param mixed $server
	 * @param mixed $request
	 * @return mixed
	 */
	public static function restOnlyMcp($result, $server = null, $request = null) {
		unset($server);
		if ($result !== null || ! is_object($request) || ! method_exists($request, 'get_route') || ! self::currentIsGuest()) {
			return $result;
		}

		if (in_array(untrailingslashit((string) $request->get_route()), self::MCP_ROUTES, true)) {
			return $result;
		}

		return new \WP_Error(self::CODE_ONLY_ASK, __('A guest account can only ask questions through its AI connection.', 'tomatio'), ['status' => 403]);
	}

	/**
	 * @param mixed $available
	 * @param mixed $user
	 * @return mixed
	 */
	public static function noAppPasswords($available, $user = null) {
		return $user instanceof \WP_User && self::isGuest((int) $user->ID) ? false : $available;
	}

	/**
	 * @param mixed $show
	 * @return mixed
	 */
	public static function adminBar($show) {
		return self::currentIsGuest() ? false : $show;
	}

	/** A guest who opens wp-admin goes back to the site (admin-post.php and AJAX stay reachable). */
	public static function keepOutOfAdmin(): void {
		if (! self::currentIsGuest() || wp_doing_ajax() || ($GLOBALS['pagenow'] ?? '') === 'admin-post.php') {
			return;
		}

		wp_safe_redirect(home_url('/'));
		exit;
	}
}
