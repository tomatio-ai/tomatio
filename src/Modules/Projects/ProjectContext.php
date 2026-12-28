<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Projects;

use AgentBrain\Modules\AgentId\AgentMeta;
use AgentBrain\Modules\Identity\Capabilities;
use AgentBrain\Modules\Identity\Scopes;
use AgentBrain\Modules\Provenance\ScopeGuard;
use WP_Error;

/**
 * #1279: what an AI tool call means when it names a project.
 *
 * The caller is the account running the tool (usually an agent); the
 * person is whoever stands behind the connection (TioDay::person()), or
 * else the person who issued the agent. A private scope in a project
 * belongs to that person, and the agent reads and writes it as theirs.
 *
 * - Reads cover the project's shared and reference scopes the caller can
 *   read, plus the person's own private scope in it. Never another
 *   person's private scope, and never more than the caller's own grants.
 * - Writes go to the person's private scope in the project by default,
 *   made on first use. Writing to the project's shared scope is allowed
 *   when the caller can write it; the scope guard and Review Queue treat it
 *   as today (content built on a private scope is held for a curator).
 * - The caller is on a project when it can read one of its shared scopes
 *   or the project holds the person's private scope. A project the caller
 *   is not on answers exactly like one that does not exist.
 */
final class ProjectContext {

	/**
	 * The input property every project-aware tool adds.
	 *
	 * @return array<string, mixed>
	 */
	public static function inputSchema(): array {
		return [
			'type'        => [ 'string', 'integer' ],
			'description' => 'Optional project: its slug or id, from the projects list of the context briefing. With it, reads cover only that project (its shared and reference scopes and your own private scope in it). Leave it out to work across everything you can read, as before.',
		];
	}

	/**
	 * The project named by $ref, if the caller is on it.
	 *
	 * @param mixed $ref A slug or id.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function resolve($ref, int $actorId, int $personId) {
		$project = null;
		if (is_int($ref) || (is_string($ref) && ctype_digit(trim($ref)))) {
			$project = Projects::get((int) $ref);
		}
		if ($project === null && is_string($ref) && trim($ref) !== '') {
			$project = Projects::bySlug(trim($ref));
		}
		if ($project === null || ! self::isMember((int) $project['id'], $actorId, $personId)) {
			$mine = array_map(static fn (array $p): string => (string) $p['slug'], self::listFor($actorId, $personId));

			return new WP_Error(
				'ab_project_unknown',
				$mine === []
					? 'No such project, or you are not on it. You are on no project in this brain: leave project out.'
					: 'No such project, or you are not on it. Your projects: ' . implode(', ', $mine) . '.',
				[ 'status' => 404 ]
			);
		}

		return $project;
	}

	/** The person a private scope in a project belongs to, for this call. */
	public static function owner(int $actorId, int $personId): int {
		if ($personId > 0) {
			return $personId;
		}
		if ($actorId > 0 && ! Capabilities::isPureAgent($actorId)) {
			return $actorId;
		}
		$issuer = (int) get_user_meta($actorId, AgentMeta::ISSUED_BY, true);

		return $issuer > 0 ? $issuer : 0;
	}

	/**
	 * The scopes a project's reads cover for this caller.
	 *
	 * @return int[]
	 */
	public static function readScopes(int $projectId, int $actorId, int $personId): array {
		$owner  = self::owner($actorId, $personId);
		$scopes = new Scopes();
		$out    = [];
		foreach (Projects::scopes($projectId) as $link) {
			if ($link['role'] === Projects::ROLE_PRIVATE && ! self::isOwn($link['owner_id'], $actorId, $owner)) {
				continue;
			}
			if ($scopes->canRead($actorId, $link['scope_id'])) {
				$out[] = $link['scope_id'];
			}
		}

		return $out;
	}

	/**
	 * The scopes a write may name in this project: its shared scopes and the
	 * person's own private scope. Never a reference scope (the project only
	 * reads it).
	 *
	 * @return int[]
	 */
	public static function writeTargets(int $projectId, int $actorId, int $personId): array {
		$owner = self::owner($actorId, $personId);
		$out   = [];
		foreach (Projects::scopes($projectId) as $link) {
			if ($link['role'] === Projects::ROLE_SHARED || ($link['role'] === Projects::ROLE_PRIVATE && self::isOwn($link['owner_id'], $actorId, $owner))) {
				$out[] = $link['scope_id'];
			}
		}

		return $out;
	}

	/**
	 * The person's private scope in the project, made on first use, and
	 * writable by the caller when the caller is that person or their agent.
	 *
	 * @return int|WP_Error
	 */
	public static function privateScope(int $projectId, int $actorId, int $personId) {
		$owner = self::owner($actorId, $personId);
		if ($owner <= 0) {
			return new WP_Error('ab_project_no_person', 'This connection has no person behind it, so it has no private scope in a project. Name the project\'s shared scope with scope_id.', [ 'status' => 400 ]);
		}
		if (! self::isOwn($owner, $actorId, $owner)) {
			return new WP_Error('ab_project_not_own_agent', 'Only the person or an agent they issued writes their private scope in a project. Name the project\'s shared scope with scope_id.', [ 'status' => 403 ]);
		}
		$project = Projects::get($projectId);
		if ($project === null || $project['status'] !== Projects::STATUS_ACTIVE) {
			return new WP_Error('ab_project_archived', 'The project is archived: nothing new goes into it.', [ 'status' => 409 ]);
		}

		// The caller is on the project (resolve() checked), so the plugin
		// opens the person's own scope for them.
		$scopeId = Projects::privateScopeFor($projectId, $owner, true, 0);
		if (! is_int($scopeId)) {
			return $scopeId;
		}

		$scopes = new Scopes();
		if (! $scopes->canWrite($actorId, $scopeId)) {
			// An agent the person issued after their scope was made.
			$scopes->grantBySystem($actorId, 'read', $scopeId);
			$scopes->grantBySystem($actorId, 'write', $scopeId);
		}

		return $scopeId;
	}

	/**
	 * Active projects the caller is on.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function listFor(int $actorId, int $personId): array {
		return array_values(array_filter(
			Projects::all(),
			static fn (array $p): bool => self::isMember((int) $p['id'], $actorId, $personId)
		));
	}

	public static function isMember(int $projectId, int $actorId, int $personId): bool {
		if ($actorId <= 0) {
			return false;
		}
		$owner  = self::owner($actorId, $personId);
		$scopes = new Scopes();
		foreach (Projects::scopes($projectId) as $link) {
			if ($link['role'] === Projects::ROLE_SHARED && $scopes->canRead($actorId, $link['scope_id'])) {
				return true;
			}
			if ($link['role'] === Projects::ROLE_PRIVATE && self::isOwn($link['owner_id'], $actorId, $owner)) {
				return true;
			}
		}

		return false;
	}

	/** The scope's owner is the caller, or the caller's person and the caller is theirs. */
	private static function isOwn(int $scopeOwner, int $actorId, int $owner): bool {
		if ($scopeOwner <= 0) {
			return false;
		}
		if ($scopeOwner === $actorId) {
			return true;
		}

		return $scopeOwner === $owner && in_array($actorId, ScopeGuard::ownAgents($owner), true);
	}
}
