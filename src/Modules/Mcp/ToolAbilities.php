<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Mcp;

use AgentBrain\Modules\DataStore\TioDayNeeds;
use AgentBrain\Modules\Identity\Capabilities;
use WP_Error;

/**
 * #1307: the two tools that reach what the short tool list leaves out.
 *
 *  - tool-search (read) finds tools by words or by group among the tools
 *    the caller may use, and never among the others: each candidate is
 *    kept by the same permission check `tools/list` runs.
 *  - tool-read (read, B344) runs one that only reads, by name. A client
 *    sorts tools by their MCP hints, and tool-run, which may change
 *    things, cannot honestly be a read; tool-read can, so a person sets
 *    it to "Always allow" without also allowing writes. It refuses every
 *    tool ToolHints does not call a read.
 *  - tool-run (write) runs one by name. The call goes through the
 *    ability's own permission check and execute(), so the write limiter,
 *    role switching, the read-only and observer guards, the audit record
 *    (under the real tool's name) and the "via" attribution apply exactly
 *    as on a direct call. It refuses the tools that delete, replace or
 *    turn something off (ToolList::needsFullList()): a person's per-tool
 *    "ask first" in their client means nothing for a tool reached through
 *    another one.
 *
 * A search result that is cut says so and still names every match, so a
 * model can never read part of the list as the whole of it.
 */
final class ToolAbilities {

	public const CODE_UNKNOWN     = 'ab_tool_unknown';
	public const CODE_DIRECT_ONLY = 'ab_tool_call_directly';
	public const CODE_FULL_LIST   = 'ab_tool_needs_full_list';
	public const CODE_DENIED      = 'ab_tool_denied';
	public const CODE_NOT_A_READ  = 'ab_tool_not_a_read';

	public const SEARCH_DEFAULT = 5;
	public const SEARCH_MAX     = 25;
	public const QUERY_MAX      = 200;

	public static function register(): void {
		if (! function_exists('wp_register_ability')) {
			return;
		}

		AbilityNames::registerOnce(
			AbilityNames::TOOL_SEARCH,
			[
				'label'               => __('Tool search', 'tomatio'),
				'description'         => __('Find the tools of this brain that are not on your tool list. Your list holds only the most-used tools; this brain has many more (publishing and share links, HTML pages and their data, versions, comments and review, agents and scopes, extensions, voice, the ledger and others). Call it with no arguments to see every group with its tool names. Pass query (words such as "publish", "share link", "comment") or group for the matching tools with their description and parameters. A result is never silently cut: omitted counts the matches left out and more names them. Use a found tool with the one its run_with names: tool-read for a tool that only reads, tool-run for the rest. Search here before you say this brain cannot do something.', 'tomatio'),
				'category'            => Module::CATEGORY,
				'input_schema'        => [
					'type'       => 'object',
					'properties' => [
						'query' => ['type' => 'string', 'maxLength' => self::QUERY_MAX, 'description' => 'Words to look for in tool names, titles and descriptions.'],
						'group' => ['type' => 'string', 'enum' => array_keys(ToolList::groups()), 'description' => 'Only the tools of one group.'],
						'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::SEARCH_MAX, 'description' => 'How many tools to return with full detail (default 5). The rest are still named in more.'],
					],
				],
				'output_schema'       => [
					'type'       => 'object',
					'properties' => [
						'tools'    => ['type' => 'array', 'description' => 'The matches, best first: name, title, description, group, kind (read, write or destructive), run_with (the tool that runs it: tool-read for a read, tool-run for the rest; empty when neither does), listed (already on your tool list), needs_full_list (tool-run does not run it) and input_schema.'],
						'total'    => ['type' => 'integer', 'description' => 'How many tools match.'],
						'omitted'  => ['type' => 'integer', 'description' => 'How many matches are not in tools. Zero means tools is every match.'],
						'more'     => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'The names of the matches left out of tools.'],
						'groups'   => ['type' => 'array', 'description' => 'Every group with its label and tool names, when no query or group was given.'],
						'note'     => ['type' => 'string'],
					],
					'required'   => ['tools', 'total', 'omitted', 'more'],
				],
				'permission_callback' => static fn (): bool => self::can(),
				'execute_callback'    => static fn ($input): array => self::search(is_array($input) ? $input : []),
			]
		);

		AbilityNames::registerOnce(
			AbilityNames::TOOL_RUN,
			[
				'label'               => __('Tool run', 'tomatio'),
				'description'         => __('Use a tool of this brain that is not on your tool list. Pass tool (its name from tool-search, for example tomatio-artifact-publish) and arguments (an object, exactly as the tool\'s input_schema describes). It runs with the same permissions, limits and record as a direct call, and returns the tool\'s own answer in result. A tool that is on your list is called directly instead. Tools that delete, restore or turn something off (needs_full_list in tool-search) are not run this way: for those the person switches to the full tool list on their TomaTío profile.', 'tomatio'),
				'category'            => Module::CATEGORY,
				'input_schema'        => [
					'type'       => 'object',
					'properties' => [
						'tool'      => ['type' => 'string', 'maxLength' => 120, 'description' => 'The tool\'s name, as tool-search gives it.'],
						'arguments' => ['type' => 'object', 'description' => 'The tool\'s own arguments. Leave out for a tool that takes none.'],
					],
					'required'   => ['tool'],
				],
				'output_schema'       => [
					'type'       => 'object',
					'properties' => [
						'tool'   => ['type' => 'string'],
						'result' => ['type' => ['object', 'array', 'string', 'number', 'boolean', 'null'], 'description' => 'What the tool returned.'],
					],
					'required'   => ['tool'],
				],
				'permission_callback' => static fn (): bool => self::can(),
				'execute_callback'    => static fn ($input) => self::run(is_array($input) ? $input : []),
			]
		);

		AbilityNames::registerOnce(
			AbilityNames::TOOL_READ,
			[
				'label'               => __('Tool read', 'tomatio'),
				'description'         => __('Read with a tool of this brain that is not on your tool list and only reads (kind read in tool-search). Pass tool (its name) and arguments (an object, as the tool\'s input_schema describes). Same permissions and record as a direct call; the tool\'s own answer is in result. It never changes anything: for a tool that writes, use tool-run.', 'tomatio'),
				'category'            => Module::CATEGORY,
				'input_schema'        => [
					'type'       => 'object',
					'properties' => [
						'tool'      => ['type' => 'string', 'maxLength' => 120, 'description' => 'The tool\'s name, as tool-search gives it.'],
						'arguments' => ['type' => 'object', 'description' => 'The tool\'s own arguments. Leave out for a tool that takes none.'],
					],
					'required'   => ['tool'],
				],
				'output_schema'       => [
					'type'       => 'object',
					'properties' => [
						'tool'   => ['type' => 'string'],
						'result' => ['type' => ['object', 'array', 'string', 'number', 'boolean', 'null'], 'description' => 'What the tool returned.'],
					],
					'required'   => ['tool'],
				],
				'permission_callback' => static fn (): bool => self::can(),
				'execute_callback'    => static fn ($input) => self::run(is_array($input) ? $input : [], true),
			]
		);
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	public static function search(array $input): array {
		$query = is_string($input['query'] ?? null) ? mb_substr(trim($input['query']), 0, self::QUERY_MAX) : '';
		$group = is_string($input['group'] ?? null) ? trim($input['group']) : '';
		$limit = isset($input['limit']) && is_numeric($input['limit']) ? max(1, min(self::SEARCH_MAX, (int) $input['limit'])) : self::SEARCH_DEFAULT;

		$catalog = self::catalog();

		if ($query === '' && $group === '') {
			$groups = [];
			foreach (ToolList::groups() as $key => $label) {
				$names = [];
				foreach ($catalog as $tool) {
					if ($tool['group'] === $key) {
						$names[] = $tool['name'];
					}
				}
				if ($names !== []) {
					$groups[] = ['group' => $key, 'label' => $label, 'count' => count($names), 'tools' => $names];
				}
			}

			return [
				'tools'   => [],
				'total'   => count($catalog),
				'omitted' => 0,
				'more'    => [],
				'groups'  => $groups,
				'note'    => __('These are all the tools you may use here, by group. Pass group or query for their descriptions and parameters, then use one with tool-read when it only reads, or with tool-run.', 'tomatio'),
			];
		}

		$matches = [];
		foreach ($catalog as $tool) {
			if ($group !== '' && $tool['group'] !== $group) {
				continue;
			}

			$score = $query === '' ? 1 : self::score($query, $tool);
			if ($score > 0) {
				$matches[] = [$score, $tool];
			}
		}

		// Best first; a stable order for equal scores, so the same search reads the same.
		usort($matches, static fn (array $a, array $b): int => [$b[0], $a[1]['name']] <=> [$a[0], $b[1]['name']]);

		$tools = [];
		$more  = [];
		foreach ($matches as $i => [, $tool]) {
			if ($i < $limit) {
				$tools[] = $tool;
			} else {
				$more[] = $tool['name'];
			}
		}

		$result = [
			'tools'   => $tools,
			'total'   => count($matches),
			'omitted' => count($more),
			'more'    => $more,
		];

		if ($matches === []) {
			$result['note'] = __('No tool matches. Try other words, or call tool-search with no arguments to see every group and tool.', 'tomatio');
		} elseif ($more !== []) {
			$result['note'] = sprintf(
				/* translators: 1: number of tools shown, 2: number of matches, 3: number left out. */
				__('This is %1$d of %2$d matching tools, not all of them: %3$d more are named in more. Raise limit, or search for one by name, before you conclude a tool is missing.', 'tomatio'),
				count($tools),
				count($matches),
				count($more)
			);
		}

		return $result;
	}

	/**
	 * $readsOnly is tool-read (B344): the same call, for tools that only read.
	 *
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>|WP_Error
	 */
	public static function run(array $input, bool $readsOnly = false) {
		$given     = is_string($input['tool'] ?? null) ? trim($input['tool']) : '';
		$canonical = ToolList::abilityFor($given);
		$ability   = $canonical !== null && function_exists('wp_get_ability') ? wp_get_ability($canonical) : null;

		if ($canonical === null || $ability === null) {
			return new WP_Error(
				self::CODE_UNKNOWN,
				/* translators: %s: the tool name asked for. */
				sprintf(__('This brain has no tool "%s". Find the right name with tool-search.', 'tomatio'), $given),
				['status' => 404]
			);
		}

		$name = ToolList::toolName($canonical);

		if (in_array($canonical, ToolList::DIRECT_ONLY, true)) {
			return new WP_Error(
				self::CODE_DIRECT_ONLY,
				/* translators: %s: tool name. */
				sprintf(__('Call %s directly: it is on your tool list.', 'tomatio'), $name),
				['status' => 400]
			);
		}

		// B344: tool-read is a read in every client, so it runs nothing that is
		// not one. A name with no hint counts as a write (ToolHints::kind()).
		if ($readsOnly && ToolHints::kind($canonical) !== 'read') {
			return new WP_Error(
				self::CODE_NOT_A_READ,
				/* translators: %s: tool name. */
				sprintf(__('%s changes something, so tool-read does not run it. Use tool-run.', 'tomatio'), $name),
				['status' => 400]
			);
		}

		if (ToolList::needsFullList($canonical)) {
			return new WP_Error(
				self::CODE_FULL_LIST,
				/* translators: %s: tool name. */
				sprintf(__('%s deletes, restores or turns something off, and the person approves each such call in their AI app, so tool-run does not run it. Tell the person: on their TomaTío profile they can set "Tool list" to full and reconnect this AI; you can then call it directly.', 'tomatio'), $name),
				['status' => 403]
			);
		}

		$arguments = $input['arguments'] ?? [];
		$arguments = is_array($arguments) ? $arguments : (is_object($arguments) ? (array) $arguments : []);
		// As the MCP adapter does: {} means "no arguments" for a tool with no input schema.
		$args = $arguments === [] && $ability->get_input_schema() === [] ? null : $arguments;

		// The adapter checks permission before it executes and returns the
		// ability's own explanation; execute() alone would answer a refusal
		// with a bare "invalid permissions".
		try {
			$permission = $ability->check_permissions($args);
		} catch (\Throwable $e) {
			$permission = false;
		}

		if ($permission !== true) {
			return is_wp_error($permission)
				? $permission
				: new WP_Error(self::CODE_DENIED, __('Permission denied', 'tomatio'), ['status' => 403]);
		}

		$result = $ability->execute($args);

		if (is_wp_error($result)) {
			if ($result->get_error_code() === 'ability_invalid_input') {
				return new WP_Error(
					'ability_invalid_input',
					InputErrors::message($canonical, (array) $ability->get_input_schema(), $arguments, $result->get_error_message()),
					$result->get_error_data()
				);
			}

			return $result;
		}

		// As the adapter does for a direct call: {success: false, error} is a refusal.
		if (is_array($result) && ($result['success'] ?? null) === false && is_string($result['error'] ?? null) && trim($result['error']) !== '') {
			return new WP_Error(self::CODE_DENIED, $result['error'], ['status' => 400]);
		}

		return ['tool' => $name, 'result' => $result];
	}

	/**
	 * Every tool the caller may use, except the three here: name, title,
	 * description, group, kind, listed and input_schema. Kept by the check
	 * `tools/list` itself runs (AdapterBridge::isListed() on the ability's
	 * permission at discovery), so it can never name a tool the caller
	 * would not see on the full list.
	 *
	 * @return array<int, array{name: string, title: string, description: string, group: string, kind: string, run_with: string, listed: bool, needs_full_list: bool, input_schema: array<string, mixed>}>
	 */
	public static function catalog(): array {
		if (! function_exists('wp_get_ability')) {
			return [];
		}

		$allowed = [];
		foreach (ToolList::everyAbility() as $canonical) {
			if (in_array($canonical, ToolList::META, true)) {
				continue;
			}

			$ability = wp_get_ability($canonical);
			if ($ability === null) {
				continue;
			}

			try {
				$permission = $ability->check_permissions($ability->get_input_schema() === [] ? null : []);
			} catch (\Throwable $e) {
				continue;
			}

			if (AdapterBridge::isListed($permission)) {
				$allowed[$canonical] = $ability;
			}
		}

		$cut  = ToolList::cuts(array_keys($allowed));
		$rows = [];
		foreach ($allowed as $canonical => $ability) {
			$schema   = (array) $ability->get_input_schema();
			$required = TioDayNeeds::listedRequired($canonical, (array) ($schema['required'] ?? []));
			if ($required !== []) {
				$schema['required'] = $required;
			}
			$rows[] = [
				'name'            => ToolList::toolName($canonical),
				'title'           => ToolHints::title($canonical),
				'description'     => (string) $ability->get_description(),
				'group'           => ToolList::groupOf($canonical),
				'kind'            => ToolHints::kind($canonical),
				'run_with'        => self::runWith($canonical),
				'listed'          => ! $cut || in_array($canonical, ToolList::CORE, true),
				'needs_full_list' => ToolList::needsFullList($canonical),
				'input_schema'    => $schema,
			];
		}

		return $rows;
	}

	/**
	 * How well $tool matches $query: every word counts where it is found,
	 * the name most, then the title, then the description. Zero when no
	 * word is found anywhere. Case and accents are ignored.
	 *
	 * @param array{name: string, title: string, description: string, group: string} $tool
	 */
	public static function score(string $query, array $tool): int {
		$name  = self::fold(str_replace('tomatio-', '', $tool['name']));
		$title = self::fold($tool['title']);
		$text  = self::fold($tool['description']);

		// The whole name, with or without the tomatio- prefix, is an exact hit.
		$whole = self::fold(str_replace('tomatio-', '', trim($query)));
		$score = $whole !== '' && $whole === $name ? 100 : 0;

		$words = preg_split('/[^\p{L}\p{N}]+/u', self::fold($query), -1, PREG_SPLIT_NO_EMPTY);
		foreach (is_array($words) ? array_unique($words) : [] as $word) {
			if (mb_strlen($word) < 2) {
				continue;
			}
			if (str_contains($name, $word)) {
				$score += 6;
			}
			if (str_contains($title, $word)) {
				$score += 3;
			}
			if (str_contains($text, $word)) {
				$score += 1;
			}
		}

		return $score;
	}

	/** B344: the tool that runs $canonical for a connection on the short list ('' when neither does). */
	public static function runWith(string $canonical): string {
		if (in_array($canonical, ToolList::DIRECT_ONLY, true) || ToolList::needsFullList($canonical)) {
			return '';
		}

		return ToolList::toolName(ToolHints::kind($canonical) === 'read' ? AbilityNames::TOOL_READ : AbilityNames::TOOL_RUN);
	}

	private static function fold(string $text): string {
		$text = function_exists('remove_accents') ? remove_accents($text) : $text;

		return mb_strtolower($text);
	}

	private static function can(): bool {
		$actorId = function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;

		return $actorId > 0 && user_can($actorId, Capabilities::CAP_USE_MCP);
	}
}
