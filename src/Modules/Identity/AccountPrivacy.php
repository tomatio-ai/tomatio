<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Identity;

use AgentBrain\Modules\Sharing\Config as SharingConfig;

/**
 * Keeps a brain's sign-in names from strangers, and slows down guessing (11 Dec 2026).
 *
 * WordPress shows every author's login name to anyone: the users endpoint of the REST API, the
 * author pages (?author=1 leads to /author/<name>), the users sitemap and oEmbed. A bot that reads
 * a name then asks for password resets or guesses passwords; on Nautilus one asked for a reset of
 * the admin account. A brain has no public authors, so for visitors who are not signed in:
 *
 * - /wp/v2/users answers 401, as for any other private data (signed-in people and agents keep it);
 * - author pages are a 404, and ?author=N no longer redirects to the name;
 * - the users sitemap is gone, and oEmbed carries no author;
 * - the sign-in and lost-password forms give one answer whether the account exists or not.
 *
 * Guessing is slowed down per address (hashed, never kept as is): after FAILED_LOGINS failed
 * sign-ins in WINDOW seconds, sign-in is refused for the rest of the window; at most RESETS_PER_IP
 * reset requests per address and RESETS_PER_ACCOUNT reset emails per account in an hour.
 * The address comes from the Sharing settings (trusted proxies), as for share links.
 */
final class AccountPrivacy {

	public const FAILED_LOGINS      = 10;
	public const WINDOW             = 15 * MINUTE_IN_SECONDS;
	public const RESETS_PER_IP      = 5;
	public const RESETS_PER_ACCOUNT = 3;

	private const GENERIC_LOGIN = 'The username, email address or password is not right.';
	private const GENERIC_RESET = 'If that account exists, a link to reset its password is on its way to its email address.';

	public static function registerHooks(): void {
		if (! function_exists('add_filter')) {
			return;
		}
		add_filter('rest_pre_dispatch', [self::class, 'guardUsersRoute'], 10, 3);
		add_action('template_redirect', [self::class, 'hideAuthorPages'], 1);
		add_filter('wp_sitemaps_add_provider', [self::class, 'dropUsersSitemap'], 10, 2);
		add_filter('oembed_response_data', [self::class, 'dropOembedAuthor'], 10, 1);
		// After WordPress has checked the password (priority 20) and before Guests\Gate (PHP_INT_MAX).
		add_filter('authenticate', [self::class, 'afterPasswordCheck'], PHP_INT_MAX - 1, 1);
		add_action('wp_login_failed', [self::class, 'countFailedLogin'], 10, 0);
		add_action('lostpassword_post', [self::class, 'limitResets'], 10, 2);
	}

	/**
	 * @param mixed $result
	 * @return mixed
	 */
	public static function guardUsersRoute($result, \WP_REST_Server $server, \WP_REST_Request $request) {
		if ($result !== null || is_user_logged_in()) {
			return $result;
		}
		if (preg_match('#^/wp/v2/users(/|$)#', (string) $request->get_route()) !== 1) {
			return $result;
		}

		return new \WP_Error('rest_user_cannot_view', __('Sign in to see this brain\'s people.', 'tomatio'), ['status' => 401]);
	}

	public static function hideAuthorPages(): void {
		if (is_user_logged_in()) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only, to refuse.
		if (! is_author() && ! isset($_GET['author'])) {
			return;
		}
		global $wp_query;
		if ($wp_query instanceof \WP_Query) {
			$wp_query->set_404();
		}
		status_header(404);
		nocache_headers();
		// ?author=1 would otherwise be redirected to /author/<login name>.
		remove_action('template_redirect', 'redirect_canonical');
	}

	/**
	 * @param mixed $provider
	 * @return mixed
	 */
	public static function dropUsersSitemap($provider, string $name) {
		return $name === 'users' ? false : $provider;
	}

	/**
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	public static function dropOembedAuthor(array $data): array {
		unset($data['author_name'], $data['author_url']);

		return $data;
	}

	/**
	 * Refuses sign-in from an address with too many recent failures, and gives one answer for a wrong
	 * name and a wrong password, so the form does not tell which names exist.
	 *
	 * @param mixed $user
	 * @return mixed
	 */
	public static function afterPasswordCheck($user) {
		if (self::count('login', self::ipKey()) >= self::FAILED_LOGINS) {
			return new \WP_Error('tomatio_too_many_logins', esc_html__('Too many failed sign-ins from this address. Try again in a few minutes.', 'tomatio'));
		}
		if ($user instanceof \WP_Error && array_intersect($user->get_error_codes(), ['invalid_username', 'invalid_email', 'incorrect_password']) !== []) {
			return new \WP_Error('tomatio_login_failed', esc_html__(self::GENERIC_LOGIN, 'tomatio')); // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText -- a constant.
		}

		return $user;
	}

	public static function countFailedLogin(): void {
		self::bump('login', self::ipKey(), self::WINDOW);
	}

	/**
	 * On the lost-password form: at most RESETS_PER_IP requests per address an hour, and at most
	 * RESETS_PER_ACCOUNT emails per account an hour. An unknown name, or an account over its limit,
	 * gets the same answer as a reset that was sent (the "check your email" page), so the form
	 * tells nobody which accounts exist and a flood does not fill anyone's inbox. Resets an
	 * administrator sends from the Users screen are left alone.
	 *
	 * @param mixed $userData
	 */
	public static function limitResets(\WP_Error $errors, $userData = false): void {
		if (($GLOBALS['pagenow'] ?? '') !== 'wp-login.php') {
			return;
		}
		$ip = self::ipKey();
		if (self::count('reset-ip', $ip) >= self::RESETS_PER_IP) {
			$errors->add('tomatio_too_many_resets', esc_html__('Too many password reset requests from this address. Try again later.', 'tomatio'));

			return;
		}
		self::bump('reset-ip', $ip, HOUR_IN_SECONDS);
		if ($userData instanceof \WP_User) {
			$account = (string) $userData->ID;
			if (self::count('reset-user', $account) < self::RESETS_PER_ACCOUNT) {
				self::bump('reset-user', $account, HOUR_IN_SECONDS);

				return;
			}
		} elseif (array_diff($errors->get_error_codes(), ['invalid_email']) !== []) {
			return; // An empty entry, or another plugin's refusal: their own message is fine.
		} else {
			$errors->remove('invalid_email'); // "There is no account with that email": says which exist.
		}
		self::answerAsSent($errors);
	}

	private static function answerAsSent(\WP_Error $errors): void {
		if (apply_filters('tomatio/account_privacy_redirect', true)) {
			wp_safe_redirect(add_query_arg('checkemail', 'confirm', wp_login_url()));
			exit;
		}
		$errors->add('tomatio_reset_quiet', esc_html__(self::GENERIC_RESET, 'tomatio')); // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText -- a constant.
	}

	private static function ipKey(): string {
		return SharingConfig::ipHash(SharingConfig::clientIp());
	}

	private static function key(string $kind, string $who): string {
		return 'tomatio_acct_' . $kind . '_' . substr(hash('sha256', $who), 0, 32);
	}

	private static function count(string $kind, string $who): int {
		return (int) get_transient(self::key($kind, $who));
	}

	private static function bump(string $kind, string $who, int $ttl): void {
		$key = self::key($kind, $who);
		set_transient($key, (int) get_transient($key) + 1, $ttl);
	}
}
