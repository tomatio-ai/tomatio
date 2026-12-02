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
 * moves and no access changes: a project only groups scopes, and grants
 * stay on the scopes. Private scopes (one person's own) are left alone,
 * and so is a scope that is already a project's shared or private scope;
 * one that is only a reference somewhere still gets its own project.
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

	public static function enabled(): bool {
		return get_option(self::OPTION, '') === '1';
	}

	/**
	 * The dry run: the projects the upgrade would create, one per shared
	 * scope in no project, in scope-name order.
	 *
	 * @return array<int, array{scope_id:int, scope:string, name:string, slug:string}>
	 */
	public static function plan(): array {
		$terms = get_terms([ 'taxonomy' => Scopes::TAXONOMY, 'hide_empty' => false ]);
		if (! is_array($terms)) {
			return [];
		}
		usort($terms, static fn ($a, $b): int => strcasecmp((string) $a->name, (string) $b->name) ?: ((int) $a->term_id <=> (int) $b->term_id));

		$taken = [];
		$out   = [];
		foreach ($terms as $term) {
			if (! $term instanceof \WP_Term || ScopeKind::of((int) $term->term_id) !== ScopeKind::SHARED || self::inProject((int) $term->term_id)) {
				continue;
			}
			// Term names are stored escapes and all ("Sales &amp; Ops").
			$label = html_entity_decode((string) $term->name, ENT_QUOTES | ENT_HTML5, 'UTF-8');
			$name  = trim(preg_replace('/\s+/u', ' ', wp_strip_all_tags($label)) ?? '');
			$base  = trim(substr(sanitize_title($name !== '' ? $name : (string) $term->slug), 0, Projects::SLUG_MAX), '-');
			if ($base === '') {
				$base = 'scope-' . (int) $term->term_id;
			}
			$slug = self::freeSlug($base, $taken);
			$taken[ $slug ] = true;
			$out[]          = [
				'scope_id' => (int) $term->term_id,
				'scope'    => $label,
				'name'     => $name !== '' ? mb_substr($name, 0, Projects::NAME_MAX) : $slug,
				'slug'     => $slug,
			];
		}

		return $out;
	}

	/**
	 * Turns the upgrade on and runs it: creates what plan() lists. Returns
	 * what was created and what was not (with why).
	 *
	 * @return array{created:array<int, array{project:int, slug:string, scope:int}>, skipped:array<int, string>}
	 */
	public static function run(int $actorId): array {
		update_option(self::OPTION, '1', false);

		$created = [];
		$skipped = [];
		foreach (self::plan() as $row) {
			$project = Projects::create($actorId, $row['name'], $row['slug']);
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
			$created[] = [ 'project' => $project, 'slug' => $row['slug'], 'scope' => $row['scope_id'] ];
		}

		update_option(self::RESULT, [ 'at' => gmdate('Y-m-d\TH:i:s\Z'), 'by' => max(0, $actorId), 'created' => $created, 'skipped' => $skipped ], false);

		return [ 'created' => $created, 'skipped' => $skipped ];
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
		$project = Projects::create(0, self::PERSONAL_NAME, 'personal', __('Your own work. Add more projects from your AI or TomaTío > Projects.', 'tomatio'));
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

	/** Whether a scope is already a project's shared or private scope. */
	private static function inProject(int $scopeId): bool {
		foreach (Repository::linksOfScope($scopeId) as $link) {
			if ($link['role'] !== Projects::ROLE_REFERENCE) {
				return true;
			}
		}

		return false;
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
