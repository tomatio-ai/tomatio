<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Memory\Routing;

/**
 * The person's linked personal-memory server (#1366), such as MultiPass:
 * its address, set by the person on their own profile.
 *
 * Stored only. The brain never fetches it, follows it or sends anything to
 * it: it is shown to the person's AI in a memory-write answer, so the AI can
 * offer to save a personal memory there, with the person's yes, through
 * that server's own tools. No keys or content of the other server are kept.
 *
 * Shown and saved only on the person's own profile: nobody else, not even an
 * administrator, links a server for them.
 */
final class PersonalMemory {

	public const META         = 'ab_personal_memory_url';
	public const FIELD        = 'ab_personal_memory_url';
	public const NONCE_ACTION = 'ab_personal_memory_save';
	public const NONCE_FIELD  = 'ab_personal_memory_nonce';
	public const MAX_LENGTH   = 500;

	public const EVENT = 'memory.personal_memory_linked';

	public static function register(): void {
		if (! function_exists('add_action')) {
			return;
		}
		add_action('show_user_profile', [ self::class, 'render' ]);
		add_action('personal_options_update', [ self::class, 'save' ]);
	}

	/** The linked address, '' when none. */
	public static function url(int $userId): string {
		if ($userId <= 0 || ! function_exists('get_user_meta')) {
			return '';
		}
		$url = (string) get_user_meta($userId, self::META, true);

		return self::valid($url) ? $url : '';
	}

	/**
	 * An https address with a host; no user name, password or fragment.
	 * Nothing is looked up: the brain never calls it.
	 */
	public static function valid(string $url): bool {
		if ($url === '' || strlen($url) > self::MAX_LENGTH || preg_match('/\s/', $url) === 1) {
			return false;
		}
		$parts = parse_url($url);

		return is_array($parts)
			&& strtolower((string) ( $parts['scheme'] ?? '' )) === 'https'
			&& (string) ( $parts['host'] ?? '' ) !== ''
			&& ! isset($parts['user'])
			&& ! isset($parts['pass'])
			&& ! isset($parts['fragment']);
	}

	/**
	 * Stores $url for $userId ('' unlinks). Only the person themself: false
	 * when the current user is someone else or the address is not valid.
	 */
	public static function set(int $userId, string $url): bool {
		$url = trim($url);
		if ($userId <= 0 || (int) get_current_user_id() !== $userId) {
			return false;
		}
		if ($url === '') {
			delete_user_meta($userId, self::META);
			self::audit($userId, false);

			return true;
		}
		if (! self::valid($url)) {
			return false;
		}
		update_user_meta($userId, self::META, $url);
		self::audit($userId, true);

		return true;
	}

	public static function render(\WP_User $user): void {
		$userId = (int) $user->ID;
		if ($userId !== (int) get_current_user_id()) {
			return;
		}

		echo '<h2>' . esc_html__('TomaTío personal memory', 'tomatio') . '</h2>';
		echo '<table class="form-table" role="presentation"><tr><th><label for="' . esc_attr(self::FIELD) . '">'
			. esc_html__('Your personal-memory server', 'tomatio') . '</label></th><td>';
		wp_nonce_field(self::NONCE_ACTION, self::NONCE_FIELD);
		echo '<input type="url" class="regular-text" name="' . esc_attr(self::FIELD) . '" id="' . esc_attr(self::FIELD) . '" value="' . esc_attr(self::url($userId)) . '" placeholder="https://" maxlength="' . esc_attr((string) self::MAX_LENGTH) . '" />';
		echo '<p class="description">' . esc_html__(
			'The address of your own personal-memory server, such as MultiPass. When an AI saves something here that is about your own life, it is told to offer saving it there instead. Nothing moves without your yes, and until you decide the brain keeps its copy in your private scope. This brain only stores the address: it never opens it or sends anything to it. Leave it empty to unlink.',
			'tomatio'
		) . '</p>';
		echo '</td></tr></table>';
	}

	public static function save(int $userId): void {
		if (! isset($_POST[ self::NONCE_FIELD ]) || ! wp_verify_nonce(sanitize_key(wp_unslash((string) $_POST[ self::NONCE_FIELD ])), self::NONCE_ACTION)) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above.
		if (! isset($_POST[ self::FIELD ])) {
			return;
		}
		self::set($userId, esc_url_raw(wp_unslash((string) $_POST[ self::FIELD ]), [ 'https' ]));
		// phpcs:enable
	}

	private static function audit(int $userId, bool $linked): void {
		\AgentBrain\Core\Hooks::action('audit', [
			'actor_id'    => $userId,
			'event'       => self::EVENT,
			'status'      => 'ok',
			'object_type' => 'user',
			'object_id'   => (string) $userId,
			'meta'        => [ 'linked' => $linked ],
		]);
	}
}
