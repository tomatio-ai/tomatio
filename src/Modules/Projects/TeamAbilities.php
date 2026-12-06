<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Projects;

use AgentBrain\Modules\Identity\Capabilities;
use AgentBrain\Modules\Mcp\AbilityNames;
use AgentBrain\Modules\Mcp\Module as McpModule;

/**
 * #1381: tomatio-team-access-get, so an AI can answer "who can write to
 * project X?" from the same model the Team page shows (TeamAccess).
 *
 * It answers as the person behind the call (Abilities::actor(): the person
 * whose connection it is, or who connected the AI), so an AI sees what its
 * person sees on /a/team; an agent with nobody behind it answers for
 * itself and sees only what it reads. Read only. Not on the short tool
 * list (ToolList::CORE): tool-search finds it, which keeps the list small.
 */
final class TeamAbilities {

	public static function register(): void {
		if (! function_exists('wp_register_ability')) {
			return;
		}

		AbilityNames::registerOnce(AbilityNames::TEAM_ACCESS, [
			'label'               => __('See who can read and write each project', 'tomatio'),
			'description'         => __('Who is on each project, people and agents, and what each one can read and write: the same answer as the Team page (/a/team). Use it for "who can write to project X?" or "is this agent read only?". Pass project (a short name) for one project; leave it out for all the projects you can see. You see only the projects and scopes you can read; curators see all of them. Read only: changes are made in wp-admin.', 'tomatio'),
			'category'            => McpModule::CATEGORY,
			'input_schema'        => [
				'type'                 => 'object',
				'properties'           => [
					'project' => [ 'type' => 'string', 'maxLength' => Projects::SLUG_MAX, 'description' => 'Optional: a project\'s short name. The brain\'s own name is the scopes outside every project.' ],
				],
				'additionalProperties' => false,
			],
			'output_schema'       => [
				'type'       => 'object',
				'properties' => [
					'projects' => [ 'type' => 'array', 'description' => 'Each {project, name, visibility, scopes [{name, role}], people [{name, kind human|agent, role, for, read_only, status, reads [scope names], writes [scope names]}]}.' ],
					'message'  => [ 'type' => 'string' ],
				],
				'required'   => [ 'projects', 'message' ],
			],
			'permission_callback' => static fn (): bool => self::may(),
			'execute_callback'    => static function ($input) {
				$input = is_array($input) ? $input : [];
				if (! self::may()) {
					return new \WP_Error('ab_team_forbidden', 'Sign in to see who is on each project.', [ 'status' => 403 ]);
				}
				$slug     = is_string($input['project'] ?? null) ? sanitize_title(trim($input['project'])) : '';
				$projects = TeamAccess::summary(Abilities::actor(), $slug);
				$message  = $projects === []
					? ($slug !== '' ? 'There is no project with that short name that you can see.' : 'You are on no project you can see.')
					: sprintf('%d project(s). Each person or agent lists the scopes they read and the ones they write.', count($projects));

				return [ 'projects' => $projects, 'message' => $message ];
			},
		]);
	}

	public static function may(): bool {
		$userId = (int) get_current_user_id();

		return $userId > 0 && user_can($userId, Capabilities::CAP_USE_MCP);
	}
}
