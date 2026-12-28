<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Guests;

use AgentBrain\Modules\Identity\Scopes;
use AgentBrain\Modules\Projects\Projects;
use WP_Error;

/**
 * #1284: what a guest row shares. An invite names one scope (#1197) or one
 * project. For a project, what the guest's Ask reads is worked out on
 * every call, not stored:
 *
 *  - the project's shared and reference scopes (Projects::shareableScopes()),
 *    never a private one, whoever's it is;
 *  - only those the owner may still share (Invites::mayShare()), so a scope
 *    added later that the owner cannot read never reaches the guest;
 *  - a scope added to the project is asked from the next call on, and one
 *    taken out is not;
 *  - an archived project pauses the guest; restoring it resumes them.
 */
final class Shared {

	/**
	 * The project an invite shares, 0 for a scope invite.
	 *
	 * @param array<string, mixed> $row
	 */
	public static function projectId(array $row): int {
		return (int) ($row['project_id'] ?? 0);
	}

	/**
	 * What the guest may ask, by name: "Project: Apollo", or the scope's
	 * name; '' when it is gone.
	 *
	 * @param array<string, mixed> $row
	 */
	public static function name(array $row): string {
		$projectId = self::projectId($row);
		if ($projectId > 0) {
			$project = Projects::get($projectId);

			return $project === null ? '' : sprintf(
				/* translators: %s: project name */
				__('Project: %s', 'tomatio'),
				$project['name']
			);
		}
		$term = get_term((int) $row['scope_id'], Scopes::TAXONOMY);

		return $term instanceof \WP_Term ? $term->name : '';
	}

	/**
	 * The scopes the guest's Ask reads right now, or why it reads none.
	 *
	 * @param array<string, mixed> $row
	 * @return array<int, int>|WP_Error
	 */
	public static function scopeIds(array $row) {
		$ownerId   = (int) $row['owner_id'];
		$projectId = self::projectId($row);

		if ($projectId <= 0) {
			$scopeId = (int) $row['scope_id'];
			if (! get_term($scopeId, Scopes::TAXONOMY) instanceof \WP_Term) {
				return self::gone();
			}

			return Invites::mayShare($ownerId, $scopeId) ? [$scopeId] : self::ownerGone();
		}

		$project = Projects::get($projectId);
		if ($project === null) {
			return self::gone();
		}
		if ($project['status'] !== Projects::STATUS_ACTIVE) {
			return new WP_Error(Gate::CODE_PAUSED, __('The owner has archived this project, so this guest connection is paused. It works again if they restore the project.', 'tomatio'), ['status' => 403]);
		}
		$scopes = array_values(array_filter(
			Projects::shareableScopes($projectId),
			static fn (int $scopeId): bool => Invites::mayShare($ownerId, $scopeId)
		));

		return $scopes !== [] ? $scopes : self::ownerGone();
	}

	private static function gone(): WP_Error {
		return new WP_Error('tomatio_guest_scope_gone', __('What the owner shared is no longer on this brain.', 'tomatio'), ['status' => 410]);
	}

	private static function ownerGone(): WP_Error {
		return new WP_Error(Gate::CODE_OWNER_GONE, __('The owner can no longer share this, so this guest connection cannot ask anything.', 'tomatio'), ['status' => 403]);
	}
}
