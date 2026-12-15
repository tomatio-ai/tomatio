<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Projects;

use AgentBrain\Modules\Identity\DefaultScope;
use AgentBrain\Modules\Identity\Scopes;
use WP_Error;

/**
 * #1328: making a project in one step, so a new brain and its AIs start
 * with projects instead of finding them later.
 *
 * - first(): "Make your first project" on the Get started checklist, the
 *   Connect page, the Projects screen and the signed-in home page. A team
 *   project with the brain's team scope (Identity\DefaultScope) as its
 *   shared scope, offered while the brain has no project at all.
 * - create(): what the AI tool context-project-create does. A project with
 *   the scopes it names (shared or reference), and a new shared scope
 *   named after the project when it names none.
 *
 * Both use Projects::create() and Projects::attach(), so the rules are the
 * Projects screen's: the actor needs ab_grant_scopes (Projects::mayManage),
 * a scope is shared in at most one project, and a person's own scope never
 * joins a project as shared or reference. Every step is audited there.
 */
final class Starter {

	/** admin-post action of the "Make your first project" form. */
	public const ACTION = 'ab_project_first';

	/** Longest name of a scope made for a project, as on the Scopes page. */
	public const SCOPE_NAME_MAX = 100;

	/** True while the brain has no project, active or archived. */
	public static function needed(): bool {
		return Repository::all() === [];
	}

	/** Whether $userId may make the first project now. */
	public static function offeredTo(int $userId): bool {
		return $userId > 0 && self::needed() && Projects::mayManage($userId);
	}

	/**
	 * The first project: a team project named $name, with the team scope as
	 * its shared scope when the brain has one that no project owns yet.
	 *
	 * @return array{project_id:int, slug:string, team_scope:int}|WP_Error
	 */
	public static function first(int $actorId, string $name) {
		if (! Projects::mayManage($actorId) || $actorId <= 0) {
			return new WP_Error('ab_project_forbidden', __('Only a curator or an administrator can make a project.', 'tomatio'), [ 'status' => 403 ]);
		}
		if (! self::needed()) {
			return new WP_Error('ab_project_first_done', __('This brain already has a project. Add more under TomaTío > Projects.', 'tomatio'), [ 'status' => 409 ]);
		}
		$name = trim($name) !== '' ? $name : self::suggestedName();
		$id   = Projects::create($actorId, $name, '', __('The team\'s first project. Add more from your AI or TomaTío > Projects.', 'tomatio'), Visibility::TEAM);
		if (! is_int($id)) {
			return $id;
		}

		$team = DefaultScope::id();
		$used = 0;
		if ($team !== null && self::freeToShare($team)) {
			$attached = Projects::attach($actorId, $id, $team, Projects::ROLE_SHARED);
			$used     = $attached === true ? $team : 0;
		}
		$project = Projects::get($id);

		return [
			'project_id' => $id,
			'slug'       => $project !== null ? (string) $project['slug'] : '',
			'team_scope' => $used,
		];
	}

	/** The name the first-project form starts with: the brain's own name. */
	public static function suggestedName(): string {
		$name = function_exists('get_bloginfo') ? trim(html_entity_decode((string) get_bloginfo('name'), ENT_QUOTES, 'UTF-8')) : '';

		return $name !== '' ? $name : __('Our work', 'tomatio');
	}

	/**
	 * A project with scopes, for an AI (context-project-create).
	 *
	 * $actorId is who the change is made as: the person behind the call, or
	 * the caller when nobody is. $callerId is the account the tool runs as
	 * (an agent, or the person). Scopes are named by id or exact name and
	 * must be ones $actorId can read; a scope the actor cannot read answers
	 * exactly like one that does not exist.
	 *
	 * @param array{name?:mixed, slug?:mixed, description?:mixed, visibility?:mixed, scopes?:mixed, new_scope?:mixed} $input
	 * @return array{project:array<string, mixed>, scopes:array<int, array{scope_id:int, name:string, role:string, created:bool}>, problems:array<int, string>}|WP_Error
	 */
	public static function create(int $actorId, int $callerId, array $input) {
		if ($actorId <= 0 || ! Projects::mayManage($actorId)) {
			return new WP_Error('ab_project_forbidden', 'Only a curator or an administrator (or their own agent) can make a project. Ask one, or ask them to add it under TomaTío > Projects.', [ 'status' => 403 ]);
		}
		$name = is_string($input['name'] ?? null) ? trim($input['name']) : '';
		if ($name === '') {
			return new WP_Error('ab_project_name', 'name is required: what the project is called, such as "Website relaunch".', [ 'status' => 400 ]);
		}
		$visibility = is_string($input['visibility'] ?? null) && $input['visibility'] !== '' ? $input['visibility'] : Visibility::TEAM;
		if (! Visibility::valid($visibility)) {
			return new WP_Error('ab_project_visibility', 'visibility is team (everyone on the team) or private (only the people added).', [ 'status' => 400 ]);
		}

		$links = self::resolveScopes($input['scopes'] ?? [], $actorId);
		if ($links instanceof WP_Error) {
			return $links;
		}
		$hasShared = in_array(Projects::ROLE_SHARED, array_column($links, 'role'), true);
		$newScope  = array_key_exists('new_scope', $input) ? ($input['new_scope'] === true) : ! $hasShared;
		$scopeName = '';
		$reuse     = 0;
		if ($newScope) {
			[$scopeName, $reuse] = self::newScopeName($name, $actorId, array_column($links, 'scope_id'));
			if ($scopeName === '' && $reuse === 0) {
				return new WP_Error('ab_project_scope_name', sprintf('A scope named "%s" exists already and cannot be this project\'s shared scope. Name the scopes to use with scopes, or pass new_scope false.', $name), [ 'status' => 409 ]);
			}
		}

		$slug        = is_string($input['slug'] ?? null) ? $input['slug'] : '';
		$description = is_string($input['description'] ?? null) ? $input['description'] : '';
		$projectId   = Projects::create($actorId, $name, $slug, $description, $visibility);
		if (! is_int($projectId)) {
			return $projectId;
		}

		$out      = [];
		$problems = [];
		if ($reuse > 0) {
			array_unshift($links, [ 'scope_id' => $reuse, 'role' => Projects::ROLE_SHARED, 'created' => false ]);
		} elseif ($scopeName !== '') {
			$made = self::makeScope($scopeName, $actorId, $callerId);
			if ($made instanceof WP_Error) {
				$problems[] = $made->get_error_message();
			} else {
				array_unshift($links, [ 'scope_id' => $made, 'role' => Projects::ROLE_SHARED, 'created' => true ]);
			}
		}
		foreach ($links as $link) {
			$attached = Projects::attach($actorId, $projectId, $link['scope_id'], $link['role']);
			if ($attached instanceof WP_Error) {
				$problems[] = sprintf('Scope %d: %s', $link['scope_id'], $attached->get_error_message());
				continue;
			}
			$term  = get_term($link['scope_id'], Scopes::TAXONOMY);
			$out[] = [
				'scope_id' => $link['scope_id'],
				'name'     => $term instanceof \WP_Term ? html_entity_decode($term->name, ENT_QUOTES, 'UTF-8') : '',
				'role'     => $link['role'],
				'created'  => ! empty($link['created']),
			];
		}

		// The person who asked, and the AI working for them, are on the
		// project at once, whatever its visibility. A team project's rule
		// already did this for the team (Visibility::open()).
		if (in_array(Projects::ROLE_SHARED, array_column($out, 'role'), true)) {
			foreach (array_unique(array_filter([ $actorId, $callerId ])) as $userId) {
				if (! ProjectContext::isMember($projectId, $userId, $actorId)) {
					$access = Projects::setAccess($actorId, $projectId, (int) $userId, Projects::ACCESS_WRITE);
					if ($access instanceof WP_Error) {
						$problems[] = $access->get_error_message();
					}
				}
			}
		} else {
			$problems[] = 'The project has no shared scope yet, so nobody is on it. Add one under TomaTío > Projects.';
		}

		$project = Projects::get($projectId);

		return [
			'project'  => [
				'id'         => $projectId,
				'slug'       => $project !== null ? (string) $project['slug'] : '',
				'name'       => $project !== null ? (string) $project['name'] : $name,
				'visibility' => $visibility,
			],
			'scopes'   => $out,
			'problems' => $problems,
		];
	}

	/**
	 * True when $scopeId can become a project's shared scope: a shared kind
	 * of scope that is not shared or private in any project.
	 */
	public static function freeToShare(int $scopeId): bool {
		if (ScopeKind::owner($scopeId) > 0) {
			return false;
		}
		foreach (Repository::linksOfScope($scopeId) as $link) {
			if ($link['role'] !== Projects::ROLE_REFERENCE) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The scopes the call names, checked before anything is made, so a bad
	 * one leaves no half-made project behind.
	 *
	 * @param mixed $raw
	 * @return array<int, array{scope_id:int, role:string, created:bool}>|WP_Error
	 */
	private static function resolveScopes($raw, int $actorId) {
		if ($raw === null || $raw === '' || $raw === []) {
			return [];
		}
		if (! is_array($raw)) {
			return new WP_Error('ab_project_scopes', 'scopes is a list of {scope, role}: a scope id or exact name, and shared or reference.', [ 'status' => 400 ]);
		}
		$readable = (new Scopes())->readScopeIds($actorId);
		$out      = [];
		$seen     = [];
		foreach (array_values($raw) as $i => $entry) {
			$entry = is_array($entry) ? $entry : [ 'scope' => $entry ];
			$ref   = $entry['scope'] ?? null;
			$role  = is_string($entry['role'] ?? null) && $entry['role'] !== '' ? $entry['role'] : Projects::ROLE_SHARED;
			if (! in_array($role, [ Projects::ROLE_SHARED, Projects::ROLE_REFERENCE ], true)) {
				return new WP_Error('ab_project_role', sprintf('scopes[%d]: role is shared or reference. A person\'s private scope in a project is made for them the first time their AI writes there.', $i), [ 'status' => 400 ]);
			}
			$scopeId = self::scopeId($ref);
			if ($scopeId <= 0 || ! in_array($scopeId, $readable, true)) {
				return new WP_Error('ab_project_scope', sprintf('scopes[%d]: no such scope, or you cannot read it. The briefing lists the scopes you can read.', $i), [ 'status' => 404 ]);
			}
			if (isset($seen[ $scopeId ])) {
				continue;
			}
			$seen[ $scopeId ] = true;
			if (ScopeKind::owner($scopeId) > 0) {
				return new WP_Error('ab_project_shared_kind', sprintf('scopes[%d]: that is one person\'s own scope, so it never joins a project as shared or reference.', $i), [ 'status' => 409 ]);
			}
			if ($role === Projects::ROLE_SHARED && ! self::freeToShare($scopeId)) {
				return new WP_Error('ab_project_scope_owned', sprintf('scopes[%d]: that scope already belongs to another project; it can only be a reference here.', $i), [ 'status' => 409 ]);
			}
			$out[] = [ 'scope_id' => $scopeId, 'role' => $role, 'created' => false ];
		}

		return $out;
	}

	/** @param mixed $ref A scope id or exact name. */
	private static function scopeId($ref): int {
		if (is_int($ref) || (is_string($ref) && ctype_digit(trim($ref)))) {
			$term = get_term((int) $ref, Scopes::TAXONOMY);

			return $term instanceof \WP_Term ? (int) $term->term_id : 0;
		}
		if (! is_string($ref) || trim($ref) === '') {
			return 0;
		}
		$term = get_term_by('name', trim($ref), Scopes::TAXONOMY);

		return $term instanceof \WP_Term ? (int) $term->term_id : 0;
	}

	/**
	 * The shared scope a new project gets: [name, 0] for a new scope, or
	 * ['', id] when a scope with the project's name exists, the actor can
	 * read it and no project owns it (it is used as it is, as the projects
	 * upgrade does). ['', 0] when the name is taken by a scope that cannot be
	 * used.
	 *
	 * @param int[] $named Scopes the call already names.
	 * @return array{0:string, 1:int}
	 */
	private static function newScopeName(string $projectName, int $actorId, array $named): array {
		$base = mb_substr(trim(sanitize_text_field($projectName)), 0, self::SCOPE_NAME_MAX);
		foreach ([ $base, mb_substr(sprintf('%s (project)', $base), 0, self::SCOPE_NAME_MAX) ] as $i => $candidate) {
			$term = get_term_by('name', $candidate, Scopes::TAXONOMY);
			if (! $term instanceof \WP_Term) {
				return [ $candidate, 0 ];
			}
			$id = (int) $term->term_id;
			if ($i === 0 && ! in_array($id, $named, true) && self::freeToShare($id) && (new Scopes())->canRead($actorId, $id)) {
				return [ '', $id ];
			}
		}

		return [ '', 0 ];
	}

	/**
	 * A new shared scope for the project, read and write for the person and
	 * the AI working for them. The project's rule (team) or setAccess()
	 * (private) adds everyone else.
	 *
	 * @return int|WP_Error
	 */
	private static function makeScope(string $name, int $actorId, int $callerId) {
		$term = wp_insert_term($name, Scopes::TAXONOMY);
		if ($term instanceof WP_Error) {
			return new WP_Error('ab_project_scope_create', 'The project\'s shared scope could not be made: ' . $term->get_error_message());
		}
		$scopeId = (int) $term['term_id'];
		\AgentBrain\Core\Hooks::action('audit', [
			'actor_id'    => $actorId,
			'event'       => 'scope.created',
			'status'      => 'ok',
			'object_type' => Scopes::TAXONOMY,
			'object_id'   => (string) $scopeId,
			'meta'        => [ 'name' => $name, 'via' => 'context-project-create' ],
		]);
		$scopes = new Scopes();
		foreach (array_unique(array_filter([ $actorId, $callerId ])) as $userId) {
			$scopes->grantBySystem((int) $userId, 'read', $scopeId);
			$scopes->grantBySystem((int) $userId, 'write', $scopeId);
		}
		// #1451: and to the person an agent creating it works for.
		foreach (array_unique(array_filter([ $actorId, $callerId ])) as $userId) {
			\AgentBrain\Modules\Identity\CreatedScopes::shareWithPerson((int) $userId, $scopeId);
		}

		return $scopeId;
	}

	/* ------------------------------------------------------------------ */
	/* The first-project form                                             */
	/* ------------------------------------------------------------------ */

	public static function register(): void {
		if (! function_exists('add_action')) {
			return;
		}
		add_action('admin_post_' . self::ACTION, [ self::class, 'handle' ]);
	}

	/**
	 * The "Make your first project" form, or '' when it is not offered to
	 * the signed-in user. $where names the page it returns to.
	 */
	public static function formHtml(string $where = 'overview'): string {
		$userId = function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;
		if (! self::offeredTo($userId)) {
			return '';
		}
		$id   = 'ab-first-project-' . sanitize_key($where);
		$team = DefaultScope::id();

		return '<form method="post" class="ab-first-project" action="' . esc_url(admin_url('admin-post.php')) . '">'
			. wp_nonce_field(self::ACTION, '_wpnonce', false, false)
			. '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '" />'
			. '<input type="hidden" name="where" value="' . esc_attr(sanitize_key($where)) . '" />'
			. '<label for="' . esc_attr($id) . '">' . esc_html__('Project name', 'tomatio') . '</label> '
			. '<input type="text" id="' . esc_attr($id) . '" name="name" class="regular-text" maxlength="' . esc_attr((string) Projects::NAME_MAX) . '" value="' . esc_attr(self::suggestedName()) . '" /> '
			. '<button type="submit" class="button button-primary">' . esc_html__('Make your first project', 'tomatio') . '</button>'
			. '<br /><span class="description">' . esc_html(
				$team !== null
					? __('A team project: everyone on the team reads and writes it, with the team scope already in it. Your AIs then ask which project the work belongs to. Add more projects later from your AI or TomaTío > Projects.', 'tomatio')
					: __('A team project: everyone on the team reads and writes it. Your AIs then ask which project the work belongs to. Add more projects later from your AI or TomaTío > Projects.', 'tomatio')
			) . '</span></form>';
	}

	public static function handle(): void {
		check_admin_referer(self::ACTION);
		$userId = (int) get_current_user_id();
		if (! Projects::mayManage($userId) || $userId <= 0) {
			wp_die(esc_html__('You do not have permission to manage projects.', 'tomatio'), 403);
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked above.
		$name  = isset($_POST['name']) ? sanitize_text_field(wp_unslash((string) $_POST['name'])) : '';
		$where = isset($_POST['where']) ? sanitize_key(wp_unslash((string) $_POST['where'])) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$result = self::first($userId, $name);
		if ($result instanceof WP_Error) {
			\AgentBrain\Modules\Admin\Notices::flash('error', $result->get_error_message());
			wp_safe_redirect(wp_get_referer() ?: AdminPage::url([]));
			exit;
		}
		\AgentBrain\Modules\Admin\Notices::flash(
			'success',
			$result['team_scope'] > 0
				/* translators: %s: the project's short name. */
				? sprintf(__('Your first project is ready, with the team scope in it. Your AIs name it as "%s".', 'tomatio'), $result['slug'])
				/* translators: %s: the project's short name. */
				: sprintf(__('Your first project is ready. Add a shared scope to it so people are on it. Your AIs name it as "%s".', 'tomatio'), $result['slug'])
		);
		wp_safe_redirect($where === 'projects' || $result['team_scope'] === 0 ? AdminPage::url([ 'project' => $result['project_id'] ]) : (wp_get_referer() ?: AdminPage::url([ 'project' => $result['project_id'] ])));
		exit;
	}
}
