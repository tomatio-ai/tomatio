<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Projects;

use AgentBrain\Core\ModuleInterface;
use AgentBrain\Modules\Identity\Scopes;

/**
 * Projects module (#1278, 2.0 pillar 1): a project groups the scopes for
 * one piece of work, each with a role in it (shared, private or
 * reference), so one brain holds all of a team's projects.
 *
 * This is the object and its rules only. The AI tools that take a project
 * (#1279), the admin screen (#1280), project tabs (#1281), export (#1282),
 * the upgrade of existing brains (#1283) and sharing a project (#1284)
 * build on it. Until a project exists, nothing in the brain behaves
 * differently.
 *
 * Design: docs/projects.md.
 */
final class Module implements ModuleInterface {

	public function id(): string {
		return 'projects';
	}

	public function register(): void {
		// A deleted scope leaves every project it was in.
		add_action('delete_' . Scopes::TAXONOMY, [Repository::class, 'forgetScope'], 10, 1);

		// #1311: team projects follow the team; private ones only their members.
		Visibility::register();

		// #1280: TomaTío > Projects.
		AdminPage::register();
		// #1281: project tabs on TíoDay, the switcher on Magic Backlog.
		PageProjects::register();
		// #1328: "Make your first project" on the setup pages.
		Starter::register();
		// #1328: an AI can make a project (context-project-create).
		add_action('wp_abilities_api_init', [ Abilities::class, 'register' ]);
		// #1381: team-access-get, the Team page's model for an AI.
		add_action('wp_abilities_api_init', [ TeamAbilities::class, 'register' ]);

		// #1282: projects and scope kinds travel in a PCP export.
		add_filter('tomatio/export_extensions', [ProjectsExport::class, 'extend'], 10, 2);

		// #1283: a local install starts with a Personal project (after the
		// team scope is made, init 20); existing brains upgrade on request.
		add_action('init', [Upgrade::class, 'localFirstRun'], 30, 0);
		if (defined('WP_CLI') && constant('WP_CLI') && class_exists('\WP_CLI')) {
			\WP_CLI::add_command('tomatio projects', ProjectsCli::class);
		}
	}

	/**
	 * @return array<int, callable|string>
	 */
	public function migrations(): array {
		return [
			1 => static function (): void {
				if (! function_exists('dbDelta')) {
					require_once ABSPATH . 'wp-admin/includes/upgrade.php';
				}
				dbDelta(Repository::projectsSql());
				dbDelta(Repository::linksSql());
			},
			// #1311: a project is team or private. dbDelta adds the column
			// when it is missing and does nothing when it is there, so this
			// is safe to run twice. Projects made before it stay private:
			// nobody's access changes until an administrator chooses.
			2 => static function (): void {
				if (! function_exists('dbDelta')) {
					require_once ABSPATH . 'wp-admin/includes/upgrade.php';
				}
				dbDelta(Repository::projectsSql());
				Visibility::markExisting();
			},
		];
	}

	public function activate(): void {
	}

	public function deactivate(): void {
	}
}
