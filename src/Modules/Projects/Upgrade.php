<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Projects;

use AgentBrain\Modules\Identity\DefaultScope;
use AgentBrain\Modules\Identity\Scopes;
use WP_Error;

/**
 * #1283: projects for brains that had none.
 *
 * The upgrade: each shared scope that is in no project yet becomes a
 * project of the same name, with that scope as its shared scope. Nothing
 * moves. Private scopes (one person's own) are left alone, and so is a
 * scope that is already a project's shared or private scope; one that is
 * only a reference somewhere still gets its own project.
 *
 * #1311: the new projects are team projects unless told otherwise, so
 * everyone on the team gets their shared scope (Visibility). The dry run
 * says who that is. A scope the dry run suggests keeping private (one
 * person and their own agents are all that hold it while the team has more
 * people, or its name sounds private) becomes a private project instead,
 * which changes nobody's access; $visibility in review() and run()
 * overrides either way. Nobody's access is ever taken away.
 *
 * #1305: "private" means only a scope carrying the private mark, which
 * no scope made before 1.11.1 has, so a person's own scope could become a
 * project. Nothing is guessed from grants (on a brain with one person
 * every scope, team scopes included, is held by that person alone): the
 * administrator names the scopes that are private (run()'s $private), the
 * dry run flags the ones worth checking (only one person and their agents
 * hold it, or its name sounds private) and lists every scope it leaves
 * alone and why. repair() undoes the old mistake for the scopes the
 * administrator names, on a brain that already ran the upgrade.
 *
 * It changes every brain, so it never runs by itself (risk noted 30 Nov):
 * an administrator turns it on, on the Projects screen or with
 * `wp tomatio projects upgrade`, after reading the dry run (plan()). The
 * setting stays on afterwards, and a shared scope added later is offered
 * as a project the same way. Idempotent: a second run finds every scope
 * in a project and creates nothing.
 *
 * A local install (WP_ENVIRONMENT_TYPE local, as the Playground install
 * sets it) starts with one project, Personal, holding the brain's team
 * scope; more come from the AI or the Projects screen.
 */
final class Upgrade {

	/** '1' once an administrator turned the upgrade on. */
	public const OPTION = 'tomatio_projects_upgrade';

	/** The last run: {at, by, created: [{project, slug, scope}], skipped: [...]}. */
	public const RESULT = 'tomatio_projects_upgrade_result';

	/**
	 * Set once a local install had its first run: the Personal project's id,
	 * or 'none' when it made none.
	 */
	public const PERSONAL = 'tomatio_projects_personal';

	public const PERSONAL_NAME = 'Personal';

	/** Why the upgrade leaves a scope alone (#1305). */
	public const SKIP_PRIVATE    = 'private';
	public const SKIP_CHOSEN     = 'chosen_private';
	public const SKIP_IN_PROJECT = 'in_project';

	public static function enabled(): bool {
		return get_option(self::OPTION, '') === '1';
	}

	/**
	 * The dry run: the projects the upgrade would create, one per shared
	 * scope in no project, in scope-name order.
	 *
	 * @return array<int, array{scope_id:int, scope:string, name:string, slug:string, check:int, hint:bool, visibility:string, gains:int[]}>
	 */
	public static function plan(): array {
		return self::review()['create'];
	}

	/**
	 * #1305: the scopes the upgrade leaves alone, with why.
	 *
	 * @return array<int, array{scope_id:int, scope:string, reason:string, owner:int, project:int}>
	 */
	public static function skipped(): array {
		return self::review()['skip'];
	}

	/**
	 * The whole dry run, in scope-name order:
	 * - create: a project per shared scope in no project. `check` is the one
	 *   person who, with their own agents, is all that holds the scope (0
	 *   for none) and `hint` says its name sounds private: both only ask
	 *   the administrator to check, they decide nothing.
	 * - skip: scopes left alone: marked private, in $private (the
	 *   administrator's choice: marked private to their one person by the
	 *   run), or already a project's.
	 * - refused: ids in $private that cannot be marked, with why.
	 *
	 * Each create row also has `visibility` (#1311: team, or private when
	 * Visibility::suggest() says so or $visibility does) and `gains`: who
	 * would get the scope when it becomes a team project.
	 *
	 * @param array<int, int>                 $private    Scope ids the administrator says are one person's own.
	 * @param string|array<int, string>|null $visibility team or private for every new project, or per scope id; null follows the suggestion.
	 * @return array{create:array<int, array{scope_id:int, scope:string, name:string, slug:string, check:int, hint:bool, visibility:string, gains:int[]}>, skip:array<int, array{scope_id:int, scope:string, reason:string, owner:int, project:int}>, refused:array<int, string>}
	 */
	public static function review(array $private = [], $visibility = null): array {
		$terms   = get_terms([ 'taxonomy' => Scopes::TAXONOMY, 'hide_empty' => false ]);
		$terms   = is_array($terms) ? $terms : [];
		$private = array_flip(array_values(array_filter(array_map('intval', $private), static fn (int $id): bool => $id > 0)));
		usort($terms, static fn ($a, $b): int => strcasecmp((string) $a->name, (string) $b->name) ?: ((int) $a->term_id <=> (int) $b->term_id));

		$grants  = ScopeKind::grants();
		$taken   = [];
		$out     = [];
		$skip    = [];
		$refused = [];
		$seen    = [];
		foreach ($terms as $term) {
			if (! $term instanceof \WP_Term) {
				continue;
			}
			$scopeId          = (int) $term->term_id;
			$seen[ $scopeId ] = true;
			// Term names are stored escapes and all ("Sales &amp; Ops").
			$label = html_entity_decode((string) $term->name, ENT_QUOTES | ENT_HTML5, 'UTF-8');
			$owner = ScopeKind::owner($scopeId);
			if ($owner > 0) {
				$skip[] = [ 'scope_id' => $scopeId, 'scope' => $label, 'reason' => self::SKIP_PRIVATE, 'owner' => $owner, 'project' => 0 ];
				continue;
			}
			$project = self::inProject($scopeId);
			if ($project > 0) {
				if (isset($private[ $scopeId ])) {
					/* translators: 1: scope name, 2: scope id */
					$refused[] = sprintf(__('%1$s (%2$d) is already a project\'s scope: repair it with repair-private instead.', 'tomatio'), $label, $scopeId);
				}
				$skip[] = [ 'scope_id' => $scopeId, 'scope' => $label, 'reason' => self::SKIP_IN_PROJECT, 'owner' => 0, 'project' => $project ];
				continue;
			}
			$check = ScopeKind::soleHolder($scopeId, $grants);
			if (isset($private[ $scopeId ])) {
				if ($check > 0) {
					$skip[] = [ 'scope_id' => $scopeId, 'scope' => $label, 'reason' => self::SKIP_CHOSEN, 'owner' => $check, 'project' => 0 ];
					continue;
				}
				/* translators: 1: scope name, 2: scope id */
				$refused[] = sprintf(__('%1$s (%2$d) is not held by one person and their own agents alone, so it has no one to be private to.', 'tomatio'), $label, $scopeId);
			}
			$name = trim(preg_replace('/\s+/u', ' ', wp_strip_all_tags($label)) ?? '');
			$base = trim(substr(sanitize_title($name !== '' ? $name : (string) $term->slug), 0, Projects::SLUG_MAX), '-');
			if ($base === '') {
				$base = 'scope-' . $scopeId;
			}
			$slug = self::freeSlug($base, $taken);
			$taken[ $slug ] = true;
			$chosen         = is_array($visibility) ? ($visibility[ $scopeId ] ?? null) : $visibility;
			$chosen         = is_string($chosen) && Visibility::valid($chosen) ? $chosen : Visibility::suggest([ $scopeId ], [ $label ], $grants)['visibility'];
			$out[]          = [
				'scope_id'   => $scopeId,
				'scope'      => $label,
				'name'       => $name !== '' ? mb_substr($name, 0, Projects::NAME_MAX) : $slug,
				'slug'       => $slug,
				'check'      => $check,
				'hint'       => ScopeKind::nameHint($label),
				'visibility' => $chosen,
				'gains'      => $chosen === Visibility::TEAM ? Visibility::gains(0, Visibility::TEAM, [ $scopeId ]) : [],
			];
		}
		foreach (array_keys($private) as $scopeId) {
			if (! isset($seen[ $scopeId ])) {
				/* translators: %d: scope id */
				$refused[] = sprintf(__('There is no scope %d.', 'tomatio'), $scopeId);
			}
		}

		return [ 'create' => $out, 'skip' => $skip, 'refused' => $refused ];
	}

	/**
	 * One skipped() row in words, for the dry run and the Projects screen.
	 *
	 * @param array{scope_id:int, scope:string, reason:string, owner:int, project:int} $row
	 */
	public static function reason(array $row): string {
		switch ($row['reason']) {
			case self::SKIP_PRIVATE:
				/* translators: %s: a person's name */
				return sprintf(__('private to %s', 'tomatio'), self::personName($row['owner']));
			case self::SKIP_CHOSEN:
				/* translators: %s: a person's name */
				return sprintf(__('you said it is private: it will be marked private to %s', 'tomatio'), self::personName($row['owner']));
			default:
				$project = Repository::find($row['project']);

				/* translators: %s: a project's short name */
				return sprintf(__('already in the project %s', 'tomatio'), $project !== null ? (string) $project['slug'] : '#' . $row['project']);
		}
	}

	/**
	 * A plan() row's note for the administrator: who alone holds the scope
	 * and whether its name sounds private. '' when there is nothing to check.
	 *
	 * @param array{check:int, hint:bool} $row
	 */
	public static function checkNote(array $row): string {
		if ($row['check'] <= 0) {
			return $row['hint'] ? __('its name sounds private, but more than one person holds it', 'tomatio') : '';
		}
		$note = sprintf(
			/* translators: %s: a person's name */
			__('only %s and their own agents can read it', 'tomatio'),
			self::personName($row['check'])
		);

		return $row['hint'] ? $note . __('; its name sounds private', 'tomatio') : $note;
	}

	/**
	 * Turns the upgrade on and runs it: marks the scopes in $private as
	 * their one person's own (#1305), then creates what plan() lists.
	 * Refuses everything when an id in $private cannot be marked. Each new
	 * project gets the visibility review() lists for it (#1311): a team
	 * project gives everyone on the team its scope, each grant audited.
	 *
	 * @param array<int, int>                 $private
	 * @param string|array<int, string>|null $visibility See review().
	 * @return array{created:array<int, array{project:int, slug:string, scope:int, visibility:string}>, skipped:array<int, string>, marked:array<int, array{scope:int, owner:int}>}
	 */
	public static function run(int $actorId, array $private = [], $visibility = null): array {
		$review = self::review($private, $visibility);
		if ($review['refused'] !== []) {
			return [ 'created' => [], 'skipped' => $review['refused'], 'marked' => [] ];
		}
		update_option(self::OPTION, '1', false);

		$marked  = [];
		$created = [];
		$skipped = [];
		foreach ($review['skip'] as $row) {
			if ($row['reason'] !== self::SKIP_CHOSEN) {
				continue;
			}
			if (ScopeKind::markPrivate($row['scope_id'], $row['owner'])) {
				$marked[] = [ 'scope' => $row['scope_id'], 'owner' => $row['owner'] ];
				self::audit($actorId, 'scope_marked_private', $row['scope_id'], [ 'owner' => $row['owner'], 'via' => 'projects_upgrade' ]);
			} else {
				/* translators: %s: scope name */
				$skipped[] = sprintf(__('%s: could not be marked private.', 'tomatio'), $row['scope']);
			}
		}
		foreach ($review['create'] as $row) {
			$project = Projects::create($actorId, $row['name'], $row['slug'], '', $row['visibility']);
			if ($project instanceof WP_Error) {
				$skipped[] = sprintf('%s: %s', $row['scope'], $project->get_error_message());
				continue;
			}
			$attached = Projects::attach($actorId, $project, $row['scope_id'], Projects::ROLE_SHARED);
			if ($attached instanceof WP_Error) {
				// No empty project left behind.
				Repository::delete($project);
				$skipped[] = sprintf('%s: %s', $row['scope'], $attached->get_error_message());
				continue;
			}
			$created[] = [ 'project' => $project, 'slug' => $row['slug'], 'scope' => $row['scope_id'], 'visibility' => $row['visibility'] ];
		}

		update_option(self::RESULT, [ 'at' => gmdate('Y-m-d\TH:i:s\Z'), 'by' => max(0, $actorId), 'created' => $created, 'skipped' => $skipped, 'marked' => $marked ], false);

		return [ 'created' => $created, 'skipped' => $skipped, 'marked' => $marked ];
	}

	/**
	 * #1305, for brains that ran the upgrade before it knew: projects that
	 * hold one scope only, in the shared role, that could be one person's
	 * own. That is a scope marked private (always wrong in the shared role)
	 * or one only a single person and their own agents hold. Only a list to
	 * check: the administrator names the scopes to repair (repairPlan()).
	 * `hint` is true for a marked scope or one whose name sounds private.
	 *
	 * @return array<int, array{project_id:int, project:string, slug:string, scope_id:int, scope:string, owner:int, hint:bool}>
	 */
	public static function repairCandidates(): array {
		$grants = ScopeKind::grants();
		$out    = [];
		foreach (Repository::all() as $project) {
			$links = Repository::linksOf((int) $project['id']);
			if (count($links) !== 1 || $links[0]['role'] !== Projects::ROLE_SHARED) {
				continue;
			}
			$scopeId = $links[0]['scope_id'];
			$marked  = ScopeKind::owner($scopeId);
			$owner   = $marked > 0 ? $marked : ScopeKind::soleHolder($scopeId, $grants);
			$term    = get_term($scopeId, Scopes::TAXONOMY);
			if ($owner <= 0 || ! $term instanceof \WP_Term) {
				continue;
			}
			$label = html_entity_decode((string) $term->name, ENT_QUOTES | ENT_HTML5, 'UTF-8');
			$out[] = self::repairRow($project, $scopeId, $label, $owner) + [ 'hint' => $marked > 0 || ScopeKind::nameHint($label) ];
		}

		return $out;
	}

	/**
	 * What repair() would do for the scopes the administrator named: each
	 * must be the only scope of a project, in the shared role, and be marked
	 * private or held by one person and their own agents alone (the person
	 * it becomes private to). Anything else is refused with why.
	 *
	 * @param array<int, int> $scopeIds
	 * @return array{repair:array<int, array{project_id:int, project:string, slug:string, scope_id:int, scope:string, owner:int}>, refused:array<int, string>}
	 */
	public static function repairPlan(array $scopeIds): array {
		$grants  = ScopeKind::grants();
		$repair  = [];
		$refused = [];
		foreach (array_values(array_unique(array_filter(array_map('intval', $scopeIds), static fn (int $id): bool => $id > 0))) as $scopeId) {
			$term = get_term($scopeId, Scopes::TAXONOMY);
			if (! $term instanceof \WP_Term) {
				/* translators: %d: scope id */
				$refused[] = sprintf(__('There is no scope %d.', 'tomatio'), $scopeId);
				continue;
			}
			$label  = html_entity_decode((string) $term->name, ENT_QUOTES | ENT_HTML5, 'UTF-8');
			$shared = array_values(array_filter(Repository::linksOfScope($scopeId), static fn (array $l): bool => $l['role'] === Projects::ROLE_SHARED));
			if ($shared === []) {
				/* translators: 1: scope name, 2: scope id */
				$refused[] = sprintf(__('%1$s (%2$d) is no project\'s shared scope: nothing to repair.', 'tomatio'), $label, $scopeId);
				continue;
			}
			$projectId = $shared[0]['project_id'];
			if (count(Repository::linksOf($projectId)) !== 1) {
				/* translators: 1: scope name, 2: scope id */
				$refused[] = sprintf(__('%1$s (%2$d) is in a project with other scopes: take it out of that project on the Projects screen instead.', 'tomatio'), $label, $scopeId);
				continue;
			}
			$owner = ScopeKind::owner($scopeId);
			$owner = $owner > 0 ? $owner : ScopeKind::soleHolder($scopeId, $grants);
			if ($owner <= 0) {
				/* translators: 1: scope name, 2: scope id */
				$refused[] = sprintf(__('%1$s (%2$d) is not held by one person and their own agents alone, so it has no one to be private to.', 'tomatio'), $label, $scopeId);
				continue;
			}
			$project = Repository::find($projectId);
			if ($project !== null) {
				$repair[] = self::repairRow($project, $scopeId, $label, $owner);
			}
		}

		return [ 'repair' => $repair, 'refused' => $refused ];
	}

	/**
	 * Repairs the scopes the administrator named (repairPlan()): marks each
	 * private to its person and removes the project around it (only the
	 * project and its one link go; the scope, its memories and every grant
	 * stay). With $into, a project's short name, the scope becomes that
	 * person's private scope there instead of being in no project. Does
	 * nothing when any named scope is refused.
	 *
	 * @param array<int, int> $scopeIds
	 * @return array{repaired:array<int, array{project_id:int, project:string, slug:string, scope_id:int, scope:string, owner:int}>, skipped:array<int, string>}
	 */
	public static function repair(int $actorId, array $scopeIds, string $into = ''): array {
		if (! Projects::mayManage($actorId)) {
			return [ 'repaired' => [], 'skipped' => [ __('Only a curator or an administrator can repair projects.', 'tomatio') ] ];
		}
		$plan = self::repairPlan($scopeIds);
		if ($plan['refused'] !== []) {
			return [ 'repaired' => [], 'skipped' => $plan['refused'] ];
		}
		$target = null;
		if ($into !== '') {
			$target = Projects::bySlug($into);
			if ($target === null || $target['status'] !== Projects::STATUS_ACTIVE) {
				/* translators: %s: a project's short name */
				return [ 'repaired' => [], 'skipped' => [ sprintf(__('%s is not an active project.', 'tomatio'), $into) ] ];
			}
		}

		$repaired = [];
		$skipped  = [];
		foreach ($plan['repair'] as $row) {
			if ($target !== null) {
				if ((int) $target['id'] === $row['project_id']) {
					/* translators: %s: a project's short name */
					$skipped[] = sprintf(__('%s: that is the project being removed.', 'tomatio'), $row['slug']);
					continue;
				}
				$has = Projects::privateScopeFor((int) $target['id'], $row['owner']);
				if (! is_int($has) || $has > 0) {
					/* translators: 1: a scope name, 2: a project's short name */
					$skipped[] = sprintf(__('%1$s: its person already has a private scope in %2$s.', 'tomatio'), $row['scope'], (string) $target['slug']);
					continue;
				}
			}
			if (! ScopeKind::markPrivate($row['scope_id'], $row['owner'])) {
				/* translators: %s: a scope name */
				$skipped[] = sprintf(__('%s: the scope could not be marked private.', 'tomatio'), $row['scope']);
				continue;
			}
			// #1311: a person's own scope is nobody else's. Whatever the
			// team rule gave on it goes; grants made by hand stay.
			Visibility::revokeScope($row['scope_id'], array_merge([ $row['owner'] ], Visibility::agentsOf($row['owner'])));
			// The people on it, before it goes: their TíoDay tabs list it.
			$people = array_map(static fn (array $m): int => (int) $m['user_id'], array_filter(Projects::members($row['project_id']), static fn (array $m): bool => empty($m['agent'])));
			Repository::delete($row['project_id']);
			foreach (array_unique(array_merge($people, [ $row['owner'] ])) as $personId) {
				$tioday = \AgentBrain\Modules\DataStore\TioDay::forPerson($personId);
				if ($tioday > 0) {
					PageProjects::syncTioDay($tioday);
				}
			}
			if ($target !== null) {
				$attached = Projects::attach($actorId, (int) $target['id'], $row['scope_id'], Projects::ROLE_PRIVATE);
				if ($attached instanceof WP_Error) {
					/* translators: 1: a scope name, 2: why */
					$skipped[] = sprintf(__('%1$s: marked private and out of its project, but not added to the other project: %2$s', 'tomatio'), $row['scope'], $attached->get_error_message());
				} else {
					update_term_meta($row['scope_id'], Projects::SCOPE_PROJECT_META, (string) $target['id']);
				}
			}
			self::audit($actorId, 'project_repair_private', $row['project_id'], [ 'scope_id' => $row['scope_id'], 'owner' => $row['owner'], 'into' => $target !== null ? (int) $target['id'] : 0 ]);
			$repaired[] = $row;
		}

		return [ 'repaired' => $repaired, 'skipped' => $skipped ];
	}

	/**
	 * Scope ids from a list such as "4,6" or [4, 6].
	 *
	 * @param mixed $value
	 * @return array<int, int>
	 */
	public static function ids($value): array {
		$parts = is_array($value) ? $value : preg_split('/[\s,]+/', is_scalar($value) ? (string) $value : '');

		return array_values(array_unique(array_filter(array_map('absint', is_array($parts) ? $parts : []), static fn (int $id): bool => $id > 0)));
	}

	/**
	 * @param array<string, mixed> $project
	 * @return array{project_id:int, project:string, slug:string, scope_id:int, scope:string, owner:int}
	 */
	private static function repairRow(array $project, int $scopeId, string $label, int $owner): array {
		return [
			'project_id' => (int) $project['id'],
			'project'    => (string) $project['name'],
			'slug'       => (string) $project['slug'],
			'scope_id'   => $scopeId,
			'scope'      => $label,
			'owner'      => $owner,
		];
	}

	/**
	 * `init` (after the default scope is made): a local install's first run
	 * makes the Personal project. Only on a brain with no projects and no
	 * shared scope other than its team scope, so an existing local brain
	 * with its own scopes is left to the upgrade. Runs once.
	 */
	public static function localFirstRun(): void {
		if (! self::isLocal() || get_option(self::PERSONAL, '') !== '') {
			return;
		}
		update_option(self::PERSONAL, 'none', false);
		if (Repository::all() !== []) {
			return;
		}

		$team = DefaultScope::id();
		foreach (self::plan() as $row) {
			if ($row['scope_id'] !== $team) {
				return;
			}
		}
		$project = Projects::create(0, self::PERSONAL_NAME, 'personal', __('Your own work. Add more projects from your AI or TomaTío > Projects.', 'tomatio'), Visibility::TEAM);
		if (! is_int($project)) {
			return;
		}
		update_option(self::PERSONAL, (string) $project, false);
		if ($team !== null) {
			Projects::attach(0, $project, $team, Projects::ROLE_SHARED);
		}
	}

	/**
	 * The Personal project the first run made, while nobody has changed it:
	 * same name, and no scope in it but the team scope. Like the team scope
	 * itself, it does not make a brain "not empty" for a restore, and the
	 * restore removes it (removeForRestore).
	 *
	 * @return array<int, int> Its id, or nothing.
	 */
	public static function untouched(): array {
		$id      = (int) get_option(self::PERSONAL, '');
		$project = $id > 0 ? Repository::find($id) : null;
		if ($project === null || (string) $project['name'] !== self::PERSONAL_NAME || (string) $project['slug'] !== 'personal') {
			return [];
		}
		$team = DefaultScope::id();
		foreach (Repository::linksOf($id) as $link) {
			if ($link['scope_id'] !== $team || $link['role'] !== Projects::ROLE_SHARED) {
				return [];
			}
		}

		return [ $id ];
	}

	/** A restore into a new local brain: the untouched Personal project goes. */
	public static function removeForRestore(): void {
		foreach (self::untouched() as $id) {
			Repository::delete($id);
		}
	}

	/** A local install: WP_ENVIRONMENT_TYPE local (filter `tomatio/local_install`). */
	public static function isLocal(): bool {
		$local = function_exists('wp_get_environment_type') && wp_get_environment_type() === 'local';

		return (bool) \AgentBrain\Core\Hooks::filter('local_install', $local);
	}

	/** The project a scope is already the shared or private scope of; 0 for none. */
	private static function inProject(int $scopeId): int {
		foreach (Repository::linksOfScope($scopeId) as $link) {
			if ($link['role'] !== Projects::ROLE_REFERENCE) {
				return $link['project_id'];
			}
		}

		return 0;
	}

	private static function personName(int $userId): string {
		$user = $userId > 0 ? get_userdata($userId) : false;

		return $user instanceof \WP_User ? (string) $user->display_name : '#' . $userId;
	}

	/**
	 * @param array<string, mixed> $meta
	 */
	private static function audit(int $actorId, string $event, int $objectId, array $meta): void {
		\AgentBrain\Core\Hooks::action('audit', [
			'actor_id'    => max(0, $actorId),
			'event'       => $event,
			'status'      => 'ok',
			'object_type' => $event === 'scope_marked_private' ? Scopes::TAXONOMY : 'project',
			'object_id'   => (string) $objectId,
			'meta'        => $meta,
		]);
	}

	/**
	 * $base, or $base-2, -3 … : a slug no project has and this plan has not used.
	 *
	 * @param array<string, true> $taken
	 */
	private static function freeSlug(string $base, array $taken): string {
		$slug = $base;
		for ($n = 2; isset($taken[ $slug ]) || Repository::findBySlug($slug) !== null; ++$n) {
			$suffix = '-' . $n;
			$slug   = rtrim(substr($base, 0, Projects::SLUG_MAX - strlen($suffix)), '-') . $suffix;
		}

		return $slug;
	}
}
