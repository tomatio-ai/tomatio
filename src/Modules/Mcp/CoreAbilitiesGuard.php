<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Mcp;

use AgentBrain\Modules\Identity\Capabilities;

/**
 * #1529: WordPress 7.3 core write abilities (`core/content-*`,
 * `core/term-*`, `core/media-*`, `core/user-*`, the planned
 * `core/comment-*`) must not reach TomaTío's own data. Any MCP server on
 * the site that serves core abilities (the MCP Adapter's default server,
 * the AI plugin's Workspace) could otherwise change brain data without our
 * scope guard, review queue, provenance and audit log. Our own server is
 * not the risk: it names its tools explicitly.
 *
 * Content, term and media abilities only accept post types and taxonomies
 * registered with `show_in_abilities` (off by default; core turns it on
 * for post, page, attachment, category and post_tag only), and they
 * re-read the flag on every call. So the narrowest guard is to keep that
 * flag off for every `ab_*` post type and taxonomy, whatever another
 * plugin's `register_*_args` filter says. An upload attached to an `ab_*`
 * post then stays hidden from `core/media-query` too, since its parent's
 * type is not exposed.
 *
 * User abilities have no such switch: any user with `edit_users` /
 * `delete_users` / `promote_users` reaches every account. Agent accounts
 * (the ab_agent role) are made and changed only through TomaTío
 * (delegation, scopes, master marks, audit), and so are curators (the
 * ab_curator role: Dennis, 20 Dec 2026). So `core/user-update` and
 * `core/user-delete` refuse an agent or curator account (which also means
 * no update can take the curator role away), `core/user-create` and
 * `core/user-update` refuse to give either role, and `core/user-delete`
 * refuses to hand a person's content to an agent or a curator.
 * Administrators are left as core has them: TomaTío merges the curator
 * capabilities into the administrator role, but never gives an
 * administrator the ab_curator role. Normal posts and other accounts keep
 * working as core intends.
 */
final class CoreAbilitiesGuard {

	/** Error code of the refusal. */
	public const CODE = 'tomatio_core_ability_refused';

	/** Prefix of every TomaTío post type and taxonomy. */
	private const OUR_PREFIX = 'ab_';

	/** The core user abilities that get a wrapped permission check. */
	private const USER_ABILITIES = ['core/user-create', 'core/user-update', 'core/user-delete'];

	/** Roles that only TomaTío gives, takes away or changes accounts of. */
	private const PROTECTED_ROLES = [Capabilities::ROLE_AGENT, Capabilities::ROLE_CURATOR];

	public static function register(): void {
		if (! function_exists('add_filter')) {
			return;
		}

		add_filter('register_post_type_args', [self::class, 'hidePostType'], PHP_INT_MAX, 2);
		add_filter('register_taxonomy_args', [self::class, 'hideTaxonomy'], PHP_INT_MAX, 2);
		add_filter('wp_register_ability_args', [self::class, 'guardArgs'], PHP_INT_MAX - 3, 2);
	}

	/**
	 * `register_post_type_args`: no `ab_*` post type is exposed to abilities.
	 *
	 * @param mixed $args
	 * @param mixed $postType
	 * @return mixed
	 */
	public static function hidePostType($args, $postType) {
		return self::hide($args, $postType);
	}

	/**
	 * `register_taxonomy_args`: no `ab_*` taxonomy is exposed to abilities.
	 *
	 * @param mixed $args
	 * @param mixed $taxonomy
	 * @return mixed
	 */
	public static function hideTaxonomy($args, $taxonomy) {
		return self::hide($args, $taxonomy);
	}

	/**
	 * @param mixed $args
	 * @param mixed $name
	 * @return mixed
	 */
	private static function hide($args, $name) {
		if (! is_array($args) || ! is_string($name) || ! str_starts_with($name, self::OUR_PREFIX)) {
			return $args;
		}

		$args['show_in_abilities'] = false;

		return $args;
	}

	/**
	 * `wp_register_ability_args`: wraps the permission check of the core
	 * user abilities so they refuse agent and curator accounts and roles.
	 *
	 * @param mixed $args
	 * @param mixed $name
	 * @return mixed
	 */
	public static function guardArgs($args, $name) {
		if (! is_array($args) || ! is_string($name) || ! in_array($name, self::USER_ABILITIES, true)) {
			return $args;
		}

		$inner = $args['permission_callback'] ?? null;
		if (! is_callable($inner)) {
			return $args;
		}

		$args['permission_callback'] = static function (mixed ...$input) use ($inner, $name): mixed {
			$refusal = self::refusalFor($name, $input[0] ?? null);

			return $refusal ?? $inner(...$input);
		};

		return $args;
	}

	/**
	 * The refusal for a core user ability call, or null when it does not
	 * touch an agent or curator account or role.
	 *
	 * @param mixed $input
	 */
	public static function refusalFor(string $name, mixed $input): ?\WP_Error {
		$input = is_array($input) ? $input : [];
		$where = isset($input['where']) && is_array($input['where']) ? $input['where'] : [];
		$data  = isset($input['data']) && is_array($input['data']) ? $input['data'] : [];

		$target = $name !== 'core/user-create' ? self::protectedRole($where['id'] ?? null) : null;
		if ($target === Capabilities::ROLE_AGENT) {
			return self::refusal(__('Agent accounts are managed in TomaTío, not through WordPress core abilities.', 'tomatio'));
		}
		if ($target === Capabilities::ROLE_CURATOR) {
			return self::refusal(__('Curator accounts are managed in TomaTío, not through WordPress core abilities.', 'tomatio'));
		}

		$given = $name !== 'core/user-delete' ? self::givenProtectedRole($data['roles'] ?? null) : null;
		if ($given === Capabilities::ROLE_AGENT) {
			return self::refusal(__('The TomaTío agent role is given only by TomaTío, when an agent is added to the brain.', 'tomatio'));
		}
		if ($given === Capabilities::ROLE_CURATOR) {
			return self::refusal(__('The TomaTío curator role is given only in TomaTío.', 'tomatio'));
		}

		if ($name === 'core/user-delete' && self::protectedRole($input['reassign'] ?? null) !== null) {
			return self::refusal(__('A person\'s content cannot be handed to an agent or a curator account.', 'tomatio'));
		}

		return null;
	}

	/**
	 * The TomaTío role (agent first, then curator) of the user $id, or null.
	 *
	 * @param mixed $id
	 */
	private static function protectedRole($id): ?string {
		if (is_string($id) && ctype_digit($id)) {
			$id = (int) $id;
		}
		if (! is_int($id) || $id <= 0 || ! function_exists('get_userdata')) {
			return null;
		}

		$user = get_userdata($id);
		if (! $user instanceof \WP_User) {
			return null;
		}

		foreach (self::PROTECTED_ROLES as $role) {
			if (in_array($role, (array) $user->roles, true)) {
				return $role;
			}
		}

		return null;
	}

	/**
	 * The TomaTío role (agent first, then curator) that a `roles` input gives, or null.
	 *
	 * @param mixed $roles
	 */
	private static function givenProtectedRole($roles): ?string {
		if (is_string($roles)) {
			$roles = function_exists('wp_parse_list') ? wp_parse_list($roles) : explode(',', $roles);
		}
		if (! is_array($roles)) {
			return null;
		}

		$roles = array_map(static fn($r) => is_string($r) ? trim($r) : $r, $roles);
		foreach (self::PROTECTED_ROLES as $role) {
			if (in_array($role, $roles, true)) {
				return $role;
			}
		}

		return null;
	}

	private static function refusal(string $message): \WP_Error {
		return new \WP_Error(self::CODE, $message, ['status' => 403]);
	}
}
