<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Projects;

use AgentBrain\Core\WriteLimiter;
use AgentBrain\Modules\DataStore\TioDay;
use AgentBrain\Modules\Identity\Capabilities;
use AgentBrain\Modules\Mcp\AbilityNames;
use AgentBrain\Modules\Mcp\Module as McpModule;
use AgentBrain\Modules\OAuth\RoleSwitching;
use WP_Error;

/**
 * #1328: tomatio-context-project-create, so an AI can make a project when
 * the person asks ("make a project for the website relaunch").
 *
 * Named context-project-*, not project-*: the project-* tools are Magic
 * Backlog's board (#891); renaming those is #1183.
 *
 * Who may: the same rule as TomaTío > Projects (Projects::mayManage). The
 * change is made as the person behind the call (TioDay::person(): the
 * person whose connection this is, or who connected the AI as this agent);
 * with nobody behind it, as the caller itself. So acting as an agent never
 * gives a person more than they have, and an agent on its own needs the
 * capability itself, which agents do not get. Listed only for those who
 * may use it.
 */
final class Abilities {

	public static function register(): void {
		if (! function_exists('wp_register_ability')) {
			return;
		}

		AbilityNames::registerOnce(AbilityNames::CONTEXT_PROJECT_CREATE, [
			'label'               => __('Create a project', 'tomatio'),
			'description'         => __('Curators and administrators (or their own AI): make a project, the group of scopes for one piece of work, when the person asks for one or agrees to your offer. Give it a name; it is a team project (everyone on the team reads and writes it) unless visibility is private (only the people added). Name existing scopes to put in it with scopes, each {scope: id or exact name, role: shared or reference}; a shared scope is what the project knows and belongs to one project only, a reference scope is read but owned elsewhere. With no shared scope named, it gets a new shared scope with the project\'s name (or the existing scope of that name, when no project owns it). The person and you are on it at once. Then pass its slug as project on context-briefing, memory-search, knowledge-read and memory-write. Not the board: the project-* tools are Magic Backlog.', 'tomatio'),
			'category'            => McpModule::CATEGORY,
			'input_schema'        => [
				'type'                 => 'object',
				'properties'           => [
					'name'        => [ 'type' => 'string', 'maxLength' => Projects::NAME_MAX, 'description' => 'What the project is called, such as "Website relaunch".' ],
					'slug'        => [ 'type' => 'string', 'maxLength' => Projects::SLUG_MAX, 'description' => 'Optional short name AIs use for it: lowercase letters, digits and hyphens. Made from the name when left out.' ],
					'description' => [ 'type' => 'string', 'description' => 'Optional: one or two sentences on what the project is.' ],
					'visibility'  => [ 'type' => 'string', 'enum' => Visibility::ALL, 'description' => 'team (default): everyone on the team, now and when they join. private: only the person, you and the people added on the Projects screen.' ],
					'scopes'      => [
						'type'        => 'array',
						'description' => 'Optional existing scopes to put in the project. Only scopes you can read; a person\'s own scope never joins as shared or reference.',
						'items'       => [
							'type'       => 'object',
							'properties' => [
								'scope' => [ 'type' => [ 'integer', 'string' ], 'description' => 'The scope id, or its exact name.' ],
								'role'  => [ 'type' => 'string', 'enum' => [ Projects::ROLE_SHARED, Projects::ROLE_REFERENCE ], 'description' => 'shared (default) or reference.' ],
							],
							'required'   => [ 'scope' ],
						],
					],
					'new_scope'   => [ 'type' => 'boolean', 'description' => 'Make a new shared scope named after the project. Default: true when scopes names no shared scope, else false.' ],
				],
				'required'             => [ 'name' ],
				'additionalProperties' => false,
			],
			'output_schema'       => [
				'type'       => 'object',
				'properties' => [
					'project'  => [ 'type' => 'object', 'description' => '{id, slug, name, visibility}. Pass slug as project on the context tools.' ],
					'scopes'   => [ 'type' => 'array', 'description' => 'The scopes now in it: {scope_id, name, role, created}.' ],
					'problems' => [ 'type' => 'array', 'items' => [ 'type' => 'string' ], 'description' => 'What did not work; the project was made all the same. Tell the person.' ],
					'message'  => [ 'type' => 'string' ],
				],
				'required'   => [ 'project', 'scopes', 'message' ],
			],
			'permission_callback' => static fn (): bool => self::mayCreate(),
			'execute_callback'    => static function ($input) {
				$input = is_array($input) ? $input : [];
				if (! self::mayCreate()) {
					return new WP_Error('ab_project_forbidden', 'Only a curator or an administrator (or their own AI) can make a project.', [ 'status' => 403 ]);
				}
				$limiter  = new WriteLimiter();
				$acquired = $limiter->acquire();
				if ($acquired instanceof WP_Error) {
					return $acquired;
				}
				try {
					$result = Starter::create(self::actor(), self::caller(), $input);
				} finally {
					$limiter->release();
				}
				if ($result instanceof WP_Error) {
					return $result;
				}
				$slug              = (string) $result['project']['slug'];
				$result['message'] = sprintf(
					'Made the %s project %s (slug %s) with %d scope(s). Pass project "%s" on memory-write and the other context tools to work in it.',
					$result['project']['visibility'],
					(string) $result['project']['name'],
					$slug,
					count($result['scopes']),
					$slug
				);

				return $result;
			},
		]);
	}

	/** The account the tool runs as: the agent chosen with act-as, else the signed-in user. */
	public static function caller(): int {
		$active = class_exists(RoleSwitching::class) ? RoleSwitching::current() : 0;

		return $active > 0 ? $active : (int) get_current_user_id();
	}

	/** Who the change is made as: the person behind the call, else the caller. */
	public static function actor(): int {
		$person = TioDay::person();

		return $person > 0 ? $person : self::caller();
	}

	public static function mayCreate(): bool {
		$userId = (int) get_current_user_id();
		if ($userId <= 0 || ! user_can($userId, Capabilities::CAP_USE_MCP)) {
			return false;
		}
		$actor = self::actor();

		return $actor > 0 && Projects::mayManage($actor);
	}
}
