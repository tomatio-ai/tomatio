<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Projects;

/**
 * #1328: what an AI is told about projects, in the connector instructions
 * (Mcp\ServerIdentity) and the briefing (context-briefing's projects_hint).
 *
 * Three cases:
 * - the caller is on projects: ask which one the work belongs to when it is
 *   not clear, and pass project on reads and writes;
 * - the brain has projects but the caller is on none: work without one;
 * - the brain has none: projects exist, and (for someone who may make one)
 *   offer to make one with context-project-create.
 * Each case also says that context brought in from elsewhere goes to a
 * project. A guest's AI gets none of this (it gets guest instructions).
 */
final class Guide {

	/** Project slugs named in the instructions, at most. */
	public const LIST_MAX = 12;

	/**
	 * The instructions paragraph for a connection running as $actorId with
	 * $personId behind it. '' for nobody.
	 */
	public static function instructions(int $actorId, int $personId, bool $mayCreate): string {
		if ($actorId <= 0) {
			return '';
		}
		$mine  = ProjectContext::listFor($actorId, $personId);
		$offer = $mayCreate
			? ' ' . __('When the person starts a new piece of work (a client, a launch, a product), offer to make a project for it with context-project-create, and make it when they agree.', 'tomatio')
			: '';
		$import = ' ' . __('When the person brings context in from another tool or brain, ask which project it belongs to: Bring pages in (TomaTío > Export and import), the import route and wp tomatio import take a project and put the pages in its shared scope.', 'tomatio');

		if ($mine !== []) {
			return sprintf(
				/* translators: %s: comma-separated projects, each "name (slug)". */
				__('Projects: this brain groups its scopes into projects, one per piece of work. You are on: %s. When the work belongs to one and it is not clear which, ask the person which project, then pass its slug as project on context-briefing, memory-search, knowledge-read and memory-write. memory-write with project and no scope_id saves to the person\'s own scope in that project; to share with the project, write to its shared scope with scope_id.', 'tomatio'),
				self::names($mine)
			) . $offer . $import;
		}
		if (! Starter::needed()) {
			return __('Projects: this brain groups its scopes into projects, but you are on none of them, so leave project out. A curator adds people under TomaTío > Projects.', 'tomatio') . $offer;
		}

		return __('Projects: this brain has no project yet. A project groups the scopes for one piece of work (a client, a launch, a product), so each AI reads and saves in the right place.', 'tomatio')
			. ($mayCreate ? $offer : ' ' . __('A curator can make one under TomaTío > Projects; say so if the person asks how to organise their work.', 'tomatio'))
			. $import;
	}

	/**
	 * One line for the briefing, or '' when nothing needs saying (the call
	 * already named a project).
	 */
	public static function briefingHint(int $actorId, int $personId, bool $mayCreate, bool $inProject): string {
		if ($actorId <= 0 || $inProject) {
			return '';
		}
		$mine = ProjectContext::listFor($actorId, $personId);
		if ($mine !== []) {
			return count($mine) === 1
				/* translators: %s: the project's slug. */
				? sprintf(__('You are on one project, %s. Pass it as project on reads and writes for its work; ask the person when the work may belong elsewhere.', 'tomatio'), (string) $mine[0]['slug'])
				: __('You are on several projects (listed under projects). Ask the person which one the work belongs to when it is not clear, then pass its slug as project on reads and writes.', 'tomatio');
		}
		if (! Starter::needed()) {
			return '';
		}

		return $mayCreate
			? __('This brain has no project yet. When the person starts a piece of work, offer to make a project for it with context-project-create.', 'tomatio')
			: __('This brain has no project yet. A curator can make one under TomaTío > Projects.', 'tomatio');
	}

	/** @param array<int, array<string, mixed>> $projects */
	private static function names(array $projects): string {
		$out = [];
		foreach (array_slice($projects, 0, self::LIST_MAX) as $p) {
			$out[] = sprintf('%s (%s)', (string) $p['name'], (string) $p['slug']);
		}
		if (count($projects) > self::LIST_MAX) {
			/* translators: %d: how many more projects. */
			$out[] = sprintf(__('%d more in the briefing', 'tomatio'), count($projects) - self::LIST_MAX);
		}

		return implode(', ', $out);
	}
}
