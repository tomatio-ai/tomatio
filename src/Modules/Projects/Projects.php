<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Projects;

use AgentBrain\Core\Hooks;
use AgentBrain\Modules\Identity\Capabilities;
use AgentBrain\Modules\Identity\Scopes;
use AgentBrain\Modules\Provenance\ScopeGuard;
use WP_Error;

/**
 * #1278: projects and the role each scope plays in one.
 *
 * Roles (docs/projects.md):
 * - shared: the project's own team scopes. Everyone on the project reads
 *   them; this is what the project knows.
 * - private: one person's own scope inside the project (their notes, their
 *   TíoDay for it). Only that person and their own agents read it.
 * - reference: a scope the project reads but does not own (a style guide,
 *   another team's decisions). It can be in any number of projects.
 *
 * Rules:
 * - A scope is shared or private in at most one project; reference in any
 *   number. So "which project is this memory in" has one answer.
 * - A private role needs a private scope (ScopeKind), at most one per
 *   person per project, and a shared or reference role needs a shared one,
 *   so a person's own scope never becomes readable by a whole project.
 * - Changing projects needs ab_grant_scopes (curators and admins), or the
 *   plugin itself (actor 0). Every change is audited.
 *
 * Who reads a shared scope is its grants; the project tools (#1279) read
 * through readableScopes(). Grants change here in three places: the
 * private scope this class creates for a person, setAccess() (someone is
 * added to a project by hand) and a project's visibility (#1311): a team
 * project gives everyone on the team its shared scopes, a private one only
 * the people added to it (Visibility).
 */
final class Projects {

	public const ROLE_SHARED    = 'shared';
	public const ROLE_PRIVATE   = 'private';
	public const ROLE_REFERENCE = 'reference';

	public const ROLES = [ self::ROLE_SHARED, self::ROLE_PRIVATE, self::ROLE_REFERENCE ];

	public const STATUS_ACTIVE   = 'active';
	public const STATUS_ARCHIVED = 'archived';

	public const SLUG_MAX = 64;
	public const NAME_MAX = 191;

	/** Term meta on a private project scope: the project it was made for. */
	public const SCOPE_PROJECT_META = 'ab_project_id';

	/* ------------------------------------------------------------------ */
	/* Reads                                                              */
	/* ------------------------------------------------------------------ */

	/**
	 * @return array{id:int, slug:string, name:string, description:string, status:string, visibility:string, created_by:int, created_at:string, updated_at:string}|null
	 */
	public static function get(int $id): ?array {
		$row = $id > 0 ? Repository::find($id) : null;

		return $row === null ? null : self::shape($row);
	}

	/**
	 * @return array{id:int, slug:string, name:string, description:string, status:string, visibility:string, created_by:int, created_at:string, updated_at:string}|null
	 */
	public static function bySlug(string $slug): ?array {
		$slug = sanitize_title($slug);
		$row  = $slug === '' ? null : Repository::findBySlug($slug);

		return $row === null ? null : self::shape($row);
	}

	/**
	 * Every project, archived ones only when asked.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function all(bool $withArchived = false): array {
		return array_map([self::class, 'shape'], Repository::all($withArchived ? null : self::STATUS_ACTIVE));
	}

	/**
	 * The scopes in a project, optionally of one role.
	 *
	 * @return array<int, array{project_id:int, scope_id:int, role:string, owner_id:int}>
	 */
	public static function scopes(int $projectId, ?string $role = null): array {
		$links = Repository::linksOf($projectId);

		return $role === null ? $links : array_values(array_filter($links, static fn (array $l): bool => $l['role'] === $role));
	}

	/**
	 * @return int[]
	 */
	public static function scopeIds(int $projectId, ?string $role = null): array {
		return array_map(static fn (array $l): int => $l['scope_id'], self::scopes($projectId, $role));
	}

	/**
	 * Active projects $userId takes part in: they can read one of its
	 * shared scopes, or it holds their private scope.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function projectsOf(int $userId): array {
		if ($userId <= 0) {
			return [];
		}
		$readable = array_flip((new Scopes())->readScopeIds($userId));
		$out      = [];
		foreach (self::all() as $project) {
			foreach (self::scopes($project['id']) as $link) {
				$mine = $link['role'] === self::ROLE_PRIVATE
					? $link['owner_id'] === $userId
					: $link['role'] === self::ROLE_SHARED && isset($readable[ $link['scope_id'] ]);
				if ($mine) {
					$out[] = $project;
					break;
				}
			}
		}

		return $out;
	}

	/**
	 * The scopes $userId reads through this project: shared and reference
	 * scopes they hold a read grant for, plus their own private scope.
	 * Never another person's private scope, whatever the grants say.
	 *
	 * @return int[]
	 */
	public static function readableScopes(int $projectId, int $userId): array {
		if ($userId <= 0) {
			return [];
		}
		$scopes = new Scopes();
		$out    = [];
		foreach (self::scopes($projectId) as $link) {
			if ($link['role'] === self::ROLE_PRIVATE && $link['owner_id'] !== $userId && ! in_array($userId, ScopeGuard::ownAgents($link['owner_id']), true)) {
				continue;
			}
			if ($scopes->canRead($userId, $link['scope_id'])) {
				$out[] = $link['scope_id'];
			}
		}

		return $out;
	}

	/**
	 * What sharing a project (#1284, Share expertise per project) may hand
	 * out: its shared and reference scopes. Never a private scope, so a
	 * share of a project can never carry anyone's own notes.
	 *
	 * @return int[]
	 */
	public static function shareableScopes(int $projectId): array {
		$out = [];
		foreach (self::scopes($projectId) as $link) {
			if ($link['role'] !== self::ROLE_PRIVATE && ScopeKind::of($link['scope_id']) === ScopeKind::SHARED) {
				$out[] = $link['scope_id'];
			}
		}

		return $out;
	}

	/**
	 * Which project a scope belongs to (shared or private role), 0 when it
	 * is in none or only referenced.
	 */
	public static function projectOfScope(int $scopeId): int {
		foreach (Repository::linksOfScope($scopeId) as $link) {
			if ($link['role'] !== self::ROLE_REFERENCE) {
				return $link['project_id'];
			}
		}

		return 0;
	}

	/* ------------------------------------------------------------------ */
	/* Writes                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * $visibility (#1311): team or private. A caller that does not say gets
	 * a private project, the closed setting; the Projects screen, the
	 * upgrade and a move choose team unless told otherwise.
	 *
	 * @return int|WP_Error The new project's id.
	 */
	public static function create(int $actorId, string $name, string $slug = '', string $description = '', string $visibility = Visibility::PRIVATE) {
		if (! self::mayManage($actorId)) {
			return self::deny($actorId, 'project_create', 0);
		}
		$name = self::cleanName($name);
		if ($name === '') {
			return new WP_Error('ab_project_name', 'A project needs a name.');
		}
		$slug = self::cleanSlug($slug !== '' ? $slug : $name);
		if ($slug === '') {
			return new WP_Error('ab_project_slug', 'A project needs a slug made of letters, digits and hyphens.');
		}
		if (Repository::findBySlug($slug) !== null) {
			return new WP_Error('ab_project_slug_taken', sprintf('A project with the slug "%s" already exists.', $slug));
		}
		if (! Visibility::valid($visibility)) {
			return new WP_Error('ab_project_visibility', 'A project is team or private.');
		}
		$now = gmdate('Y-m-d H:i:s');
		$id  = Repository::insert([
			'slug'        => $slug,
			'name'        => $name,
			'description' => self::cleanDescription($description),
			'status'      => self::STATUS_ACTIVE,
			'visibility'  => $visibility,
			'created_by'  => max(0, $actorId),
			'created_at'  => $now,
			'updated_at'  => $now,
		]);
		if ($id <= 0) {
			return new WP_Error('ab_project_insert', 'The project could not be saved.');
		}
		self::audit($actorId, 'project_create', $id, ['slug' => $slug, 'visibility' => $visibility]);

		return $id;
	}

	/**
	 * Rename, re-slug or re-describe a project. Only the given fields change.
	 *
	 * @param array{name?:string, slug?:string, description?:string} $fields
	 * @return true|WP_Error
	 */
	public static function update(int $actorId, int $projectId, array $fields) {
		$project = self::get($projectId);
		if ($project === null) {
			return self::missing($projectId);
		}
		if (! self::mayManage($actorId)) {
			return self::deny($actorId, 'project_update', $projectId);
		}
		$set = [];
		if (array_key_exists('name', $fields)) {
			$name = self::cleanName((string) $fields['name']);
			if ($name === '') {
				return new WP_Error('ab_project_name', 'A project needs a name.');
			}
			$set['name'] = $name;
		}
		if (array_key_exists('slug', $fields)) {
			$slug = self::cleanSlug((string) $fields['slug']);
			if ($slug === '') {
				return new WP_Error('ab_project_slug', 'A project needs a slug made of letters, digits and hyphens.');
			}
			$other = Repository::findBySlug($slug);
			if ($other !== null && (int) $other['id'] !== $projectId) {
				return new WP_Error('ab_project_slug_taken', sprintf('A project with the slug "%s" already exists.', $slug));
			}
			$set['slug'] = $slug;
		}
		if (array_key_exists('description', $fields)) {
			$set['description'] = self::cleanDescription((string) $fields['description']);
		}
		if ($set === []) {
			return true;
		}
		$set['updated_at'] = gmdate('Y-m-d H:i:s');
		if (! Repository::update($projectId, $set)) {
			return new WP_Error('ab_project_update', 'The project could not be saved.');
		}
		self::audit($actorId, 'project_update', $projectId, ['fields' => array_keys($set)]);

		return true;
	}

	/**
	 * Archive a project. Its scopes, memories and grants stay as they are;
	 * it only leaves the list of active projects.
	 *
	 * @return true|WP_Error
	 */
	public static function archive(int $actorId, int $projectId) {
		return self::setStatus($actorId, $projectId, self::STATUS_ARCHIVED);
	}

	/** @return true|WP_Error */
	public static function restore(int $actorId, int $projectId) {
		return self::setStatus($actorId, $projectId, self::STATUS_ACTIVE);
	}

	/**
	 * Put a scope in a project with a role.
	 *
	 * @return true|WP_Error
	 */
	public static function attach(int $actorId, int $projectId, int $scopeId, string $role) {
		if (self::get($projectId) === null) {
			return self::missing($projectId);
		}
		if (! self::mayManage($actorId)) {
			return self::deny($actorId, 'project_scope_attach', $projectId);
		}
		if (! in_array($role, self::ROLES, true)) {
			return new WP_Error('ab_project_role', sprintf('A scope\'s role in a project is one of: %s.', implode(', ', self::ROLES)));
		}
		if (! ScopeKind::exists($scopeId)) {
			return new WP_Error('ab_project_scope', 'That scope does not exist.');
		}

		$owner = ScopeKind::owner($scopeId);
		if ($role === self::ROLE_PRIVATE && $owner <= 0) {
			return new WP_Error('ab_project_private_kind', 'Only a private scope (one person\'s own) can have the private role.');
		}
		if ($role !== self::ROLE_PRIVATE && $owner > 0) {
			return new WP_Error('ab_project_shared_kind', 'A private scope can only have the private role, so one person\'s own notes never become readable by a whole project.');
		}

		foreach (Repository::linksOfScope($scopeId) as $link) {
			if ($link['project_id'] === $projectId) {
				return new WP_Error('ab_project_scope_in', sprintf('That scope is already in this project as %s.', $link['role']));
			}
			if ($role !== self::ROLE_REFERENCE && $link['role'] !== self::ROLE_REFERENCE) {
				return new WP_Error('ab_project_scope_owned', sprintf('That scope already belongs to project %d; it can only be a reference here.', $link['project_id']));
			}
		}
		if ($role === self::ROLE_PRIVATE) {
			foreach (self::scopes($projectId, self::ROLE_PRIVATE) as $link) {
				if ($link['owner_id'] === $owner) {
					return new WP_Error('ab_project_private_taken', 'That person already has a private scope in this project.');
				}
			}
		}

		if (! Repository::addLink($projectId, $scopeId, $role, $role === self::ROLE_PRIVATE ? $owner : 0, max(0, $actorId))) {
			return new WP_Error('ab_project_attach', 'The scope could not be added to the project.');
		}
		// #1311: a shared scope of a team project goes to everyone on the team.
		$opened = $role === self::ROLE_SHARED ? Visibility::open($projectId) : [];
		self::audit($actorId, 'project_scope_attach', $projectId, ['scope_id' => $scopeId, 'role' => $role, 'granted' => count($opened)]);

		return true;
	}

	/**
	 * Take a scope out of a project. The scope, its memories and its grants
	 * stay; only the link goes.
	 *
	 * @return true|WP_Error
	 */
	public static function detach(int $actorId, int $projectId, int $scopeId) {
		if (self::get($projectId) === null) {
			return self::missing($projectId);
		}
		if (! self::mayManage($actorId)) {
			return self::deny($actorId, 'project_scope_detach', $projectId);
		}
		if (! Repository::removeLink($projectId, $scopeId)) {
			return new WP_Error('ab_project_scope_out', 'That scope is not in this project.');
		}
		// #1311: the grants stay; the team rule no longer counts them as its own.
		Visibility::forgetScope($scopeId);
		self::audit($actorId, 'project_scope_detach', $projectId, ['scope_id' => $scopeId]);

		return true;
	}

	/**
	 * $personId's private scope in a project. With $create, a missing one is
	 * made on first use: a new scope marked as theirs, read and write for
	 * them and their own agents, in the project with the private role.
	 *
	 * Creating it needs no curator: a person on the project (or the plugin,
	 * actor 0) may open their own notes in it. Returns 0 when there is none
	 * and $create is false.
	 *
	 * @return int|WP_Error
	 */
	public static function privateScopeFor(int $projectId, int $personId, bool $create = false, int $actorId = 0) {
		$project = self::get($projectId);
		if ($project === null) {
			return self::missing($projectId);
		}
		foreach (self::scopes($projectId, self::ROLE_PRIVATE) as $link) {
			if ($link['owner_id'] === $personId) {
				return $link['scope_id'];
			}
		}
		if (! $create) {
			return 0;
		}
		if ($personId <= 0 || ! get_userdata($personId)) {
			return new WP_Error('ab_project_person', 'That person does not exist.');
		}
		if ($project['status'] !== self::STATUS_ACTIVE) {
			return new WP_Error('ab_project_archived', 'The project is archived.');
		}
		if ($actorId !== 0 && $actorId !== $personId && ! self::mayManage($actorId)) {
			return self::deny($actorId, 'project_private_scope', $projectId);
		}
		$onProject = $actorId !== $personId || self::onProject($projectId, $personId);
		if (! $onProject) {
			return new WP_Error('ab_project_not_member', 'Only a person on the project can open their own scope in it.');
		}

		$user = get_userdata($personId);
		$name = sprintf('%s: %s (private)', $project['name'], $user->display_name);
		$term = wp_insert_term(
			mb_substr($name, 0, 190),
			Scopes::TAXONOMY,
			['slug' => sanitize_title('project-' . $project['slug'] . '-private-' . $personId)]
		);
		if (is_wp_error($term)) {
			return new WP_Error('ab_project_private_scope', 'The private scope could not be created: ' . $term->get_error_message());
		}
		$scopeId = (int) $term['term_id'];
		ScopeKind::markPrivate($scopeId, $personId);
		update_term_meta($scopeId, self::SCOPE_PROJECT_META, (string) $projectId);

		$scopes = new Scopes();
		foreach (array_merge([ $personId ], ScopeGuard::ownAgents($personId)) as $userId) {
			$scopes->grantBySystem($userId, 'read', $scopeId);
			$scopes->grantBySystem($userId, 'write', $scopeId);
		}

		if (! Repository::addLink($projectId, $scopeId, self::ROLE_PRIVATE, $personId, max(0, $actorId))) {
			return new WP_Error('ab_project_attach', 'The private scope was created but could not be added to the project.');
		}
		self::audit($actorId, 'project_private_scope', $projectId, ['scope_id' => $scopeId, 'person_id' => $personId]);

		return $scopeId;
	}

	/* ------------------------------------------------------------------ */
	/* Internals                                                          */
	/* ------------------------------------------------------------------ */

	/** Curators and admins (ab_grant_scopes), or the plugin itself (actor 0). */
	public static function mayManage(int $actorId): bool {
		return $actorId === 0 || ($actorId > 0 && user_can($actorId, Capabilities::CAP_GRANT_SCOPES));
	}

	/* ------------------------------------------------------------------ */
	/* Members (#1280)                                                    */
	/* ------------------------------------------------------------------ */

	public const ACCESS_NONE  = 'none';
	public const ACCESS_READ  = 'read';
	public const ACCESS_WRITE = 'write';

	/**
	 * Give a person or an agent access to a project, or take it away. This
	 * sets grants on the project's scopes:
	 * - read: read on every shared and reference scope;
	 * - write: read on those, write on the shared scopes (a project never
	 *   writes a reference scope);
	 * - none: revokes read and write on the shared scopes. Reference reads
	 *   stay, since another project or grant may rely on them.
	 * A private scope is never granted to anyone but its owner.
	 *
	 * #1334: a team member the rule keeps on the project (a team project, or
	 * a private one when administrators are on every private project) can
	 * be made read only, or let write again, but not taken off it. Read
	 * only lasts: the rule never gives them, or their agents, write on this
	 * project again until someone sets write here.
	 *
	 * @return true|WP_Error
	 */
	public static function setAccess(int $actorId, int $projectId, int $userId, string $level) {
		$project = self::get($projectId);
		if ($project === null) {
			return self::missing($projectId);
		}
		if (! self::mayManage($actorId)) {
			return self::deny($actorId, 'project_access', $projectId);
		}
		if (! in_array($level, [ self::ACCESS_NONE, self::ACCESS_READ, self::ACCESS_WRITE ], true)) {
			return new WP_Error('ab_project_access', 'Access is none, read or write.');
		}
		if ($userId <= 0 || ! get_userdata($userId)) {
			return new WP_Error('ab_project_person', 'That person or agent does not exist.');
		}
		if ($level !== self::ACCESS_NONE && $project['status'] !== self::STATUS_ACTIVE) {
			return new WP_Error('ab_project_archived', 'The project is archived: restore it before giving anyone access.');
		}
		$shared    = self::scopeIds($projectId, self::ROLE_SHARED);
		$reference = self::scopeIds($projectId, self::ROLE_REFERENCE);
		if ($level !== self::ACCESS_NONE && $shared === []) {
			return new WP_Error('ab_project_no_shared', 'Add a shared scope to the project first: access is granted on its scopes.');
		}
		$scopes = new Scopes();
		// #1311: the rule keeps a team member on the project, so they cannot
		// be taken off it. #1334: they can read only, and that lasts.
		if (Visibility::isTeamPerson($userId) && Visibility::covers($project, $userId)) {
			if ($level === self::ACCESS_NONE) {
				return $project['visibility'] === Visibility::TEAM
					? new WP_Error('ab_project_team_member', 'Everyone on the team is on a team project. Make them read only, or make the project private to choose who is on it.')
					: new WP_Error('ab_project_team_member', 'Administrators are on every private project on this brain. Make them read only, or turn that off on the Projects screen to take one off.');
			}
			$result = Visibility::setLevel($projectId, $userId, $level === self::ACCESS_READ ? Visibility::READ : Visibility::WRITE);
			if ($level === self::ACCESS_READ) {
				// Write given by hand goes too: they were made read only.
				foreach ($shared as $scopeId) {
					if (in_array($scopeId, $scopes->writeScopeIds($userId), true)) {
						$scopes->revoke($actorId, $userId, 'write', $scopeId);
					}
				}
			}
			self::audit($actorId, 'project_access', $projectId, [
				'user_id' => $userId,
				'level'   => $level,
				'by_rule' => true,
				'granted' => count($result['granted']),
				'revoked' => count($result['revoked']),
			]);

			return true;
		}

		$grant  = static function (string $list, int $scopeId) use ($scopes, $actorId, $userId): void {
			$held = $list === 'read' ? $scopes->canRead($userId, $scopeId) : $scopes->canWrite($userId, $scopeId);
			if ($held) {
				return;
			}
			if ($actorId === 0) {
				$scopes->grantBySystem($userId, $list, $scopeId);
			} else {
				$scopes->grant($actorId, $userId, $list, $scopeId);
			}
		};
		$revoke = static function (string $list, int $scopeId) use ($scopes, $actorId, $userId): void {
			$held = $list === 'read' ? in_array($scopeId, $scopes->readScopeIds($userId), true) : in_array($scopeId, $scopes->writeScopeIds($userId), true);
			if ($held) {
				$scopes->revoke($actorId, $userId, $list, $scopeId);
			}
		};

		if ($level === self::ACCESS_NONE) {
			foreach ($shared as $scopeId) {
				$revoke('write', $scopeId);
				$revoke('read', $scopeId);
			}
		} else {
			foreach (array_merge($shared, $reference) as $scopeId) {
				$grant('read', $scopeId);
			}
			foreach ($shared as $scopeId) {
				if ($level === self::ACCESS_WRITE) {
					$grant('write', $scopeId);
				} else {
					$revoke('write', $scopeId);
				}
			}
		}
		// Their access is now what a person chose: the team rule never takes it back.
		Visibility::byHand($userId, $shared);
		self::audit($actorId, 'project_access', $projectId, [ 'user_id' => $userId, 'level' => $level ]);

		return true;
	}

	/**
	 * Everyone on a project: whoever reads one of its shared scopes, plus
	 * people who only hold a private scope in it. level is write when they
	 * write every shared scope, else read (none for a private scope only).
	 *
	 * by_rule (#1311) is true when the team rule put them there, false
	 * when someone added them by hand. read_only (#1334) is true when the
	 * rule gives them read only on this project.
	 *
	 * @return array<int, array{user_id:int, level:string, agent:bool, private_scope:int, by_rule:bool, read_only:bool}>
	 */
	public static function members(int $projectId): array {
		$shared  = self::scopeIds($projectId, self::ROLE_SHARED);
		$private = [];
		foreach (self::scopes($projectId, self::ROLE_PRIVATE) as $link) {
			$private[ $link['owner_id'] ] = $link['scope_id'];
		}
		$scopes = new Scopes();
		$out    = [];
		$ids    = function_exists('get_users') ? get_users([ 'fields' => 'ID', 'number' => 2000, 'orderby' => 'display_name' ]) : [];
		foreach (array_map('intval', (array) $ids) as $userId) {
			$reads  = array_values(array_filter($shared, static fn (int $s): bool => $scopes->canRead($userId, $s)));
			$writes = array_values(array_filter($shared, static fn (int $s): bool => $scopes->canWrite($userId, $s)));
			if ($reads === [] && ! isset($private[ $userId ])) {
				continue;
			}
			$level  = $reads === [] ? self::ACCESS_NONE : ($shared !== [] && count($writes) === count($shared) ? self::ACCESS_WRITE : self::ACCESS_READ);
			$byRule = $reads !== [] && Visibility::byRule($projectId, $userId);
			$out[]  = [
				'user_id'       => $userId,
				'level'         => $level,
				'agent'         => Capabilities::isPureAgent($userId),
				'private_scope' => $private[ $userId ] ?? 0,
				'by_rule'       => $byRule,
				'read_only'     => $byRule && Visibility::level($projectId, $userId) === Visibility::READ,
			];
		}

		return $out;
	}

	/** A person can read one of the project's shared scopes. */
	private static function onProject(int $projectId, int $personId): bool {
		$scopes = new Scopes();
		foreach (self::scopeIds($projectId, self::ROLE_SHARED) as $scopeId) {
			if ($scopes->canRead($personId, $scopeId)) {
				return true;
			}
		}

		return false;
	}

	/** @return true|WP_Error */
	private static function setStatus(int $actorId, int $projectId, string $status) {
		$project = self::get($projectId);
		if ($project === null) {
			return self::missing($projectId);
		}
		$event = $status === self::STATUS_ARCHIVED ? 'project_archive' : 'project_restore';
		if (! self::mayManage($actorId)) {
			return self::deny($actorId, $event, $projectId);
		}
		if ($project['status'] === $status) {
			return true;
		}
		if (! Repository::update($projectId, ['status' => $status, 'updated_at' => gmdate('Y-m-d H:i:s')])) {
			return new WP_Error('ab_project_update', 'The project could not be saved.');
		}
		// #1311: people who joined the team while it was archived get it now.
		$opened = $status === self::STATUS_ACTIVE ? Visibility::open($projectId) : [];
		self::audit($actorId, $event, $projectId, $opened === [] ? [] : ['granted' => count($opened)]);

		return true;
	}

	/**
	 * #1311: make a project team or private.
	 *
	 * Team: everyone on the team (and the agents they issued) gets read and
	 * write on its shared scopes. Private: the grants the team rule made are
	 * taken back, except from the accounts in $keep, who stay on the project
	 * as if added by hand; access someone was given by hand always stays.
	 * Visibility::gains() and loses() say who that is before you call this.
	 * Every grant and removal writes its own scope_grant or scope_revoke row.
	 *
	 * @param int[] $keep Accounts to keep on a project that goes private.
	 * @return array{granted:int, revoked:int, kept:int}|WP_Error
	 */
	public static function setVisibility(int $actorId, int $projectId, string $visibility, array $keep = []) {
		$project = self::get($projectId);
		if ($project === null) {
			return self::missing($projectId);
		}
		if (! self::mayManage($actorId)) {
			return self::deny($actorId, 'project_visibility', $projectId);
		}
		if (! Visibility::valid($visibility)) {
			return new WP_Error('ab_project_visibility', 'A project is team or private.');
		}
		if ($visibility === Visibility::TEAM && $project['status'] !== self::STATUS_ACTIVE) {
			return new WP_Error('ab_project_archived', 'The project is archived: restore it before opening it to the team.');
		}
		// Whatever was chosen, it is no longer waiting for a choice.
		Visibility::decided([$projectId]);
		if ($project['visibility'] === $visibility) {
			return ['granted' => 0, 'revoked' => 0, 'kept' => 0];
		}
		if (! Repository::update($projectId, ['visibility' => $visibility, 'updated_at' => gmdate('Y-m-d H:i:s')])) {
			return new WP_Error('ab_project_update', 'The project could not be saved.');
		}
		$result = Visibility::settle($projectId, $visibility === Visibility::PRIVATE ? $keep : []);
		$counts = ['granted' => count($result['granted']), 'revoked' => count($result['revoked']), 'kept' => count($result['kept'])];
		$people = array_values(array_unique(array_merge(
			array_column($result['granted'], 'user_id'),
			array_column($result['revoked'], 'user_id'),
			$result['kept']
		)));
		self::audit($actorId, 'project_visibility', $projectId, ['from' => $project['visibility'], 'to' => $visibility, 'user_ids' => $people] + $counts);

		return $counts;
	}

	private static function cleanName(string $name): string {
		$name = trim(preg_replace('/\s+/u', ' ', wp_strip_all_tags($name)) ?? '');

		return mb_substr($name, 0, self::NAME_MAX);
	}

	/** A slug as this brain stores it (#1282: an archive's slug must already be one). */
	public static function cleanSlugFor(string $slug): string {
		return self::cleanSlug($slug);
	}

	private static function cleanSlug(string $slug): string {
		$slug = sanitize_title($slug);

		return trim(substr($slug, 0, self::SLUG_MAX), '-');
	}

	private static function cleanDescription(string $text): string {
		return trim(sanitize_textarea_field($text));
	}

	private static function missing(int $projectId): WP_Error {
		return new WP_Error('ab_project_missing', sprintf('There is no project %d.', $projectId));
	}

	private static function deny(int $actorId, string $event, int $projectId): WP_Error {
		self::audit($actorId, $event, $projectId, [], 'denied');

		return new WP_Error('ab_project_forbidden', 'Only a curator or an admin can change projects.');
	}

	/**
	 * @param array<string, mixed> $meta
	 */
	private static function audit(int $actorId, string $event, int $projectId, array $meta, string $status = 'ok'): void {
		Hooks::action('audit', [
			'actor_id'    => max(0, $actorId),
			'event'       => $event,
			'status'      => $status,
			'object_type' => 'project',
			'object_id'   => (string) $projectId,
			'meta'        => $meta,
		]);
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array{id:int, slug:string, name:string, description:string, status:string, visibility:string, created_by:int, created_at:string, updated_at:string}
	 */
	private static function shape(array $row): array {
		return [
			'id'          => (int) $row['id'],
			'slug'        => (string) $row['slug'],
			'name'        => (string) $row['name'],
			'description' => (string) $row['description'],
			'status'      => (string) $row['status'],
			'visibility'  => Visibility::valid((string) ($row['visibility'] ?? '')) ? (string) $row['visibility'] : Visibility::PRIVATE,
			'created_by'  => (int) $row['created_by'],
			'created_at'  => (string) $row['created_at'],
			'updated_at'  => (string) $row['updated_at'],
		];
	}
}
