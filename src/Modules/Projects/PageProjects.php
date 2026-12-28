<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Projects;

use AgentBrain\Modules\Admin\HomeWorkspace;
use AgentBrain\Modules\DataStore\StoreData;
use WP_Error;

/**
 * #1281: the projects a page shows as tabs (TíoDay) or in its switcher
 * (Magic Backlog). Items carry an optional `project`, a project's short
 * name (slug). The pages cannot ask the server which projects exist, so
 * the server keeps the names they need in the page's store, in
 * meta/projects:
 *
 *   { "list": [ { "slug": "apollo", "name": "Apollo", "named": true }, … ],
 *     "default": { "slug": "nautilus", "name": "Nautilus" },   (boards only)
 *     "updated_at": "…" }
 *
 *  - A TíoDay lists its person's active projects (Projects::projectsOf())
 *    and every project an item on it was put in (named: true), so a tab
 *    shows for work an AI filed under a project. It is refreshed on every
 *    TíoDay write and when a project the person is on changes (onAudit()).
 *  - A board lists the projects its items were put in, plus its default
 *    project (the brain's, Backlog\Projects::slug()).
 *
 * Only names and slugs: what a project holds stays behind its scopes. A
 * page with one project or none shows no tabs; that is the page's rule.
 */
final class PageProjects {

	public const KEY = 'projects';

	/** At most this many projects in one list. */
	public const MAX = 50;

	public static function register(): void {
		add_action('tomatio/audit', [self::class, 'onAudit'], 30, 1);
	}

	/**
	 * A tool's optional `project`: null when left out, '' to clear, else
	 * the slug of an active project.
	 *
	 * @param array<string, mixed> $input
	 * @return string|null|WP_Error
	 */
	public static function slugOf(array $input) {
		if (! array_key_exists('project', $input) || $input['project'] === null) {
			return null;
		}
		$asked = is_string($input['project']) ? sanitize_title(trim($input['project'])) : '';
		if ($asked === '') {
			return '';
		}
		$project = Projects::bySlug($asked);
		if ($project === null || $project['status'] !== Projects::STATUS_ACTIVE) {
			$active = array_map(static fn (array $p): string => (string) $p['slug'], Projects::all());

			return new WP_Error(
				'ab_project_unknown',
				$active === []
					? __('There is no project with that short name: this brain has no active projects. Leave project out.', 'tomatio')
					/* translators: %s: comma-separated project short names */
					: sprintf(__('There is no active project with that short name. Projects: %s.', 'tomatio'), implode(', ', $active)),
				['status' => 404]
			);
		}

		return (string) $project['slug'];
	}

	/**
	 * A list row for a project.
	 *
	 * @param array<string, mixed> $project
	 * @return array{slug:string, name:string}
	 */
	public static function row(array $project): array {
		return ['slug' => (string) $project['slug'], 'name' => (string) $project['name']];
	}

	/**
	 * Keep a TíoDay's meta/projects current: its person's active projects,
	 * the ones its items were put in before, and $named. Writes only when
	 * something changed.
	 */
	public static function syncTioDay(int $artifactId, string $named = ''): void {
		$owner = (int) get_post_meta($artifactId, HomeWorkspace::META_OWNER, true);
		$rows  = [];
		foreach ($owner > 0 ? Projects::projectsOf($owner) : [] as $project) {
			$rows[ (string) $project['slug'] ] = self::row($project);
		}
		self::write($artifactId, $rows, $named, null);
	}

	/**
	 * Keep a board's meta/projects current: the projects its items were put
	 * in, $named, and its default project.
	 *
	 * @param array{slug:string, name:string} $default
	 */
	public static function syncBoard(int $artifactId, string $named, array $default): void {
		self::write($artifactId, [], $named, $default);
	}

	/**
	 * `tomatio/audit`: a change to a project refreshes the TíoDay of each
	 * person it touches (access given or taken, a private scope opened, the
	 * project renamed, archived or restored, a scope added or taken out).
	 *
	 * @param mixed $event
	 */
	public static function onAudit($event): void {
		if (! is_array($event) || ($event['object_type'] ?? '') !== 'project' || ($event['status'] ?? '') !== 'ok') {
			return;
		}
		$projectId = (int) ($event['object_id'] ?? 0);
		$meta      = is_array($event['meta'] ?? null) ? $event['meta'] : [];
		$people    = match ((string) ($event['event'] ?? '')) {
			'project_access'        => [(int) ($meta['user_id'] ?? 0)],
			'project_private_scope' => [(int) ($meta['person_id'] ?? 0)],
			// #1311: everyone who got or lost the project (an agent has no TíoDay).
			'project_visibility'    => array_map('intval', is_array($meta['user_ids'] ?? null) ? $meta['user_ids'] : []),
			'project_update', 'project_archive', 'project_restore', 'project_scope_attach', 'project_scope_detach'
				=> array_map(static fn (array $m): int => (int) $m['user_id'], array_filter(Projects::members($projectId), static fn (array $m): bool => empty($m['agent']))),
			default                 => [],
		};
		foreach (array_unique(array_filter($people)) as $personId) {
			$tioday = \AgentBrain\Modules\DataStore\TioDay::forPerson($personId);
			if ($tioday > 0) {
				self::syncTioDay($tioday);
			}
		}
	}

	/**
	 * @param array<string, array{slug:string, name:string}> $rows   The ones the page always lists.
	 * @param array{slug:string, name:string}|null           $default
	 */
	private static function write(int $artifactId, array $rows, string $named, ?array $default): void {
		$existing = StoreData::get($artifactId, 'meta', self::KEY);
		$before   = $existing !== null && is_array($existing['value']) ? $existing['value'] : [];

		// Projects items were put in stay listed while the project exists, with its current name.
		$keep = is_array($before['list'] ?? null) ? $before['list'] : [];
		foreach ($keep as $old) {
			$slug = is_array($old) && ! empty($old['named']) && is_string($old['slug'] ?? null) ? $old['slug'] : '';
			if ($slug !== '' && ! isset($rows[ $slug ])) {
				$project = Projects::bySlug($slug);
				if ($project !== null) {
					$rows[ $slug ] = self::row($project) + ['named' => true];
				}
			} elseif ($slug !== '') {
				$rows[ $slug ]['named'] = true;
			}
		}
		if ($named !== '') {
			$project = Projects::bySlug($named);
			if ($project !== null) {
				$rows[ $named ] = self::row($project) + ['named' => true];
			}
		}
		foreach ($rows as $slug => $row) {
			$project = Projects::bySlug($slug);
			if ($project !== null && $project['status'] !== Projects::STATUS_ACTIVE) {
				$rows[ $slug ]['archived'] = true;
			}
		}
		uasort($rows, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));
		$list = array_slice(array_values($rows), 0, self::MAX);

		$value = ['list' => $list];
		if ($default !== null) {
			$value['default'] = $default;
		}
		$same = ($before['list'] ?? null) === $list && ($before['default'] ?? null) === ($value['default'] ?? null);
		// A page with no projects needs no row at all.
		if ($same || ($existing === null && $list === [] && $default === null)) {
			return;
		}
		$value['updated_at'] = gmdate('Y-m-d\TH:i:s\Z');
		StoreData::set($artifactId, 'meta', self::KEY, $value, StoreData::anonymousAttribution(), null, $existing !== null ? (int) $existing['version'] : 0);
	}
}
