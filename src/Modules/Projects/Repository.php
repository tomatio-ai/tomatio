<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Projects;

use AgentBrain\Core\Db;

/**
 * #1278: the two project tables. Only plain reads and writes live here;
 * the rules (who may, which roles, one private scope per person) are in
 * Projects.
 *
 * - `ab_projects`: one row per project (slug unique). `visibility` (#1311,
 *   migration 2) is team or private; a row that does not say is private.
 * - `ab_project_scopes`: one row per scope in a project, with its role and,
 *   for a private scope, its owner. A scope is in a project at most once.
 */
final class Repository {

	public static function projects(): string {
		return Db::table('projects');
	}

	public static function links(): string {
		return Db::table('project_scopes');
	}

	public static function projectsSql(): string {
		global $wpdb;

		$table   = self::projects();
		$charset = $wpdb->get_charset_collate();

		return "CREATE TABLE {$table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			slug VARCHAR(64) NOT NULL,
			name VARCHAR(191) NOT NULL,
			description TEXT NOT NULL,
			status VARCHAR(16) NOT NULL DEFAULT 'active',
			visibility VARCHAR(16) NOT NULL DEFAULT 'private',
			created_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY slug (slug),
			KEY status (status)
		) {$charset};";
	}

	public static function linksSql(): string {
		global $wpdb;

		$table   = self::links();
		$charset = $wpdb->get_charset_collate();

		return "CREATE TABLE {$table} (
			project_id BIGINT(20) UNSIGNED NOT NULL,
			scope_id BIGINT(20) UNSIGNED NOT NULL,
			role VARCHAR(16) NOT NULL,
			owner_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			added_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			added_at DATETIME NOT NULL,
			PRIMARY KEY  (project_id, scope_id),
			KEY scope (scope_id),
			KEY owner (project_id, owner_id)
		) {$charset};";
	}

	/** @return array<string, mixed>|null */
	public static function find(int $id): ?array {
		$rows = Db::getResults('SELECT * FROM ' . self::projects() . ' WHERE id = %d', [$id]);

		return $rows[0] ?? null;
	}

	/** @return array<string, mixed>|null */
	public static function findBySlug(string $slug): ?array {
		$rows = Db::getResults('SELECT * FROM ' . self::projects() . ' WHERE slug = %s', [$slug]);

		return $rows[0] ?? null;
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public static function all(?string $status = null): array {
		return $status === null
			? Db::getResults('SELECT * FROM ' . self::projects() . ' ORDER BY name ASC, id ASC')
			: Db::getResults('SELECT * FROM ' . self::projects() . ' WHERE status = %s ORDER BY name ASC, id ASC', [$status]);
	}

	/**
	 * @param array<string, mixed> $row
	 */
	public static function insert(array $row): int {
		global $wpdb;

		$ok = $wpdb->insert(self::projects(), $row);

		return $ok === false ? 0 : (int) $wpdb->insert_id;
	}

	/** #1283: removes a project and its links (an upgrade that could not finish one). */
	public static function delete(int $id): void {
		global $wpdb;

		$wpdb->delete(self::links(), ['project_id' => $id]);
		$wpdb->delete(self::projects(), ['id' => $id]);
	}

	/**
	 * @param array<string, mixed> $fields
	 */
	public static function update(int $id, array $fields): bool {
		global $wpdb;

		return $wpdb->update(self::projects(), $fields, ['id' => $id]) !== false;
	}

	/**
	 * The scopes of one project, or of several.
	 *
	 * @param int|array<int, int> $projectIds
	 * @return array<int, array{project_id:int, scope_id:int, role:string, owner_id:int}>
	 */
	public static function linksOf($projectIds): array {
		$ids = array_values(array_filter(array_map('intval', (array) $projectIds), static fn (int $id): bool => $id > 0));
		if ($ids === []) {
			return [];
		}
		$marks = implode(', ', array_fill(0, count($ids), '%d'));

		return array_map([self::class, 'link'], Db::getResults('SELECT project_id, scope_id, role, owner_id FROM ' . self::links() . " WHERE project_id IN ({$marks}) ORDER BY project_id ASC, added_at ASC, scope_id ASC", $ids));
	}

	/**
	 * The projects a scope is in.
	 *
	 * @return array<int, array{project_id:int, scope_id:int, role:string, owner_id:int}>
	 */
	public static function linksOfScope(int $scopeId): array {
		return array_map([self::class, 'link'], Db::getResults('SELECT project_id, scope_id, role, owner_id FROM ' . self::links() . ' WHERE scope_id = %d ORDER BY project_id ASC', [$scopeId]));
	}

	public static function addLink(int $projectId, int $scopeId, string $role, int $ownerId, int $addedBy): bool {
		global $wpdb;

		return $wpdb->insert(
			self::links(),
			[
				'project_id' => $projectId,
				'scope_id'   => $scopeId,
				'role'       => $role,
				'owner_id'   => $ownerId,
				'added_by'   => $addedBy,
				'added_at'   => gmdate('Y-m-d H:i:s'),
			]
		) !== false;
	}

	public static function removeLink(int $projectId, int $scopeId): bool {
		global $wpdb;

		return (int) $wpdb->delete(self::links(), ['project_id' => $projectId, 'scope_id' => $scopeId]) > 0;
	}

	/** delete_ab_scope: a deleted scope leaves every project. */
	public static function forgetScope(int $scopeId): void {
		global $wpdb;

		$wpdb->delete(self::links(), ['scope_id' => $scopeId]);
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array{project_id:int, scope_id:int, role:string, owner_id:int}
	 */
	private static function link(array $row): array {
		return [
			'project_id' => (int) $row['project_id'],
			'scope_id'   => (int) $row['scope_id'],
			'role'       => (string) $row['role'],
			'owner_id'   => (int) $row['owner_id'],
		];
	}
}
