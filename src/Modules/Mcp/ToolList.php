<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Mcp;

use AgentBrain\Core\AuthorizedBy;
use AgentBrain\Core\Hooks;
use AgentBrain\Modules\OAuth\ReadOnlyScope;

/**
 * The short tool list (#1307).
 *
 * A connection used to be handed every tool it may use: 70 to 95 tool
 * definitions, 124 to 152 KB, in every session. Clients with several
 * connectors do not put all of that in front of the model; they search it
 * and show a ranked handful, so a model could look for "artifact", get ten
 * of thirty-seven tools, and conclude the brain cannot create a document.
 *
 * So `tools/list` returns the tools nearly every session needs (CORE), and
 * three more reach the rest: tool-search finds them, tool-run uses one,
 * and tool-read uses one that only reads (B344). No
 * tool is removed: an unlisted tool stays registered and callable by name
 * through `tools/call`, the way the `agent-brain-` spellings are (#637).
 *
 *  - Per brain: the OPTION, short unless an administrator chooses full
 *    (Settings > Onboarding).
 *  - Per person: USER_META on their profile, for their own connections and
 *    the agent connections they authorized.
 *  - A list that already fits (MAX_TOOLS or fewer: a guest, a registration
 *    key) is never cut.
 *  - A read-only connection and an observer keep the full list: tool-run
 *    is not a read, so they could not reach an unlisted tool.
 *
 * tests/integration/Mcp/ShortToolListTest pins the list, the size budget
 * and what tool-search and tool-run may reach.
 */
final class ToolList {

	public const SHORT = 'short';
	public const FULL  = 'full';

	/** Option: 'short' (default) or 'full'. */
	public const OPTION = 'ab_tool_list';

	/** User meta: 'short', 'full', or absent for the brain's choice. */
	public const USER_META = 'ab_tool_list';

	/** A list of this many tools or fewer is left whole; the short list never passes it. */
	public const MAX_TOOLS = 27;

	/**
	 * The short list's size budget, in bytes of tool definitions (JSON),
	 * for any role: 50 KB. The issue aimed at 40 KB; the core tools measured
	 * 47 to 48 KB, most of it their own descriptions and schemas
	 * (memory-write alone is several KB), against 124 to 152 KB for the
	 * full list. Trimming those descriptions is its own change; this keeps
	 * the list from growing back.
	 */
	public const MAX_BYTES = 51200;

	/**
	 * The tools `tools/list` keeps in short mode, picked from real use: a
	 * tester's 695 calls over six days went to nine of them (#1180). At
	 * most three per noun, so a search for one word finds what it needs.
	 * Each is still filtered by its own permission check.
	 *
	 * @var array<int, string>
	 */
	public const CORE = [
		// Start and recall.
		AbilityNames::CONTEXT_BRIEFING,
		AbilityNames::MEMORY_SEARCH,
		AbilityNames::MEMORY_GET,
		AbilityNames::MEMORY_WRITE,
		AbilityNames::KNOWLEDGE_READ,
		// The person's day.
		AbilityNames::TIODAY_GET,
		AbilityNames::TIODAY_TASK,
		AbilityNames::TIODAY_DONE,
		AbilityNames::TIODAY_DECIDED,
		AbilityNames::TIODAY_INFLIGHT,
		AbilityNames::TIODAY_REPLY,
		// #1317: a card renders only from a listed tool, never through tool-run.
		AbilityNames::TIODAY_CARD,
		// The backlog.
		AbilityNames::PROJECT_GET,
		AbilityNames::PROJECT_LOG,
		// #1316: what waits for the agent, the first call of every check-in.
		AbilityNames::WAITING_LIST,
		// #1328: make a project when the person starts a piece of work
		// (curators and administrators, or their own AI; listed only to them).
		AbilityNames::CONTEXT_PROJECT_CREATE,
		// Pages and documents.
		AbilityNames::ARTIFACT_LIST,
		AbilityNames::ARTIFACT_CREATE,
		AbilityNames::SECTION_GET,
		AbilityNames::SECTION_UPDATE,
		// The connection itself.
		AbilityNames::ACT_AS,
		AbilityNames::HELP,
		AbilityNames::AGENT_REGISTER,
		AbilityNames::AGENT_WHOAMI,
		// The rest of the tools.
		AbilityNames::TOOL_SEARCH,
		AbilityNames::TOOL_RUN,
		// B344: the same door for tools that only read. It is a read itself, so
		// a client that sorts tools by their hints can run it without asking.
		AbilityNames::TOOL_READ,
	];

	/** The tools that reach the rest; listed only while the list is cut. */
	public const META = [
		AbilityNames::TOOL_SEARCH,
		AbilityNames::TOOL_RUN,
		AbilityNames::TOOL_READ,
	];

	/** tool-run and tool-read refuse these: each is on the short list, so it is called directly. */
	public const DIRECT_ONLY = [
		AbilityNames::TOOL_SEARCH,
		AbilityNames::TOOL_RUN,
		AbilityNames::TOOL_READ,
		AbilityNames::ACT_AS,
	];

	/**
	 * Group key => [label, tool-name prefixes or whole names]. The first
	 * group whose entry matches wins, so the narrow ones come first.
	 *
	 * @var array<string, array{0: string, 1: array<int, string>}>
	 */
	private const GROUPS = [
		'memory'     => ['Memory, knowledge and sources', ['context-briefing', 'memory-', 'knowledge-', 'source-', 'item-', 'clip-', 'ask']],
		'tioday'     => ['TíoDay: the person\'s tasks, work in flight, done items and decisions', ['tioday-']],
		'backlog'    => ['Magic Backlog: the team\'s ranked work', ['project-']],
		'sharing'    => ['Share links, publishing and the members address', ['artifact-share-', 'artifact-page-', 'artifact-publish', 'artifact-unpublish', 'artifact-archive', 'artifact-members-address-', 'outside-sources-']],
		'pages'      => ['HTML pages: files, uploads, page data and settings', ['artifact-html-', 'artifact-upload-', 'artifact-store-', 'artifact-settings-']],
		'versions'   => ['Versions of a page or document', ['artifact-version-']],
		'review'     => ['Review: comments, review pages, the review queue and handoffs', ['comment-', 'artifact-review-', 'review-', 'handoff-', 'section-review']],
		'documents'  => ['Documents: outline, sections, assembling and compiling', ['artifact-', 'section-']],
		'agents'     => ['Agents, scopes, projects and roles', ['act-as', 'agent-', 'scope-', 'context-project-', 'team-access-get', 'proxy-agent-', 'proxy-child-', 'hand-over', 'hand-over-']],
		'extensions' => ['Extensions, integrations and the link to the team\'s app', ['extension-', 'integration-', 'brain-app-link-']],
		'inbox'      => ['An agent\'s inbox, timers and what waits for it', ['inbox-', 'timer-', 'waiting-list']],
		'voice'      => ['Writing voice profiles', ['voice-']],
		'ledger'     => ['The tamper-evident ledger', ['ledger-']],
		'pr'         => ['Pull request review', ['pr-']],
		'help'       => ['The TomaTío manual', ['help']],
	];

	private const OTHER = 'other';

	/** The brain's own choice: short unless an administrator stored full. */
	public static function brainDefault(): string {
		$stored = function_exists('get_option') ? get_option(self::OPTION, self::SHORT) : self::SHORT;

		return $stored === self::FULL ? self::FULL : self::SHORT;
	}

	/** $userId's own choice on their profile: 'short', 'full', or '' for the brain's. */
	public static function choiceOf(int $userId): string {
		if ($userId <= 0 || ! function_exists('get_user_meta')) {
			return '';
		}

		$stored = get_user_meta($userId, self::USER_META, true);

		return $stored === self::FULL || $stored === self::SHORT ? $stored : '';
	}

	/**
	 * Which list this request's connection gets: the choice of the person
	 * behind it, else of the connected account, else the brain's.
	 */
	public static function mode(): string {
		$userId = function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;
		$mode   = self::brainDefault();

		if (ReadOnlyScope::active() || ObserverGuard::isObserver($userId)) {
			// tool-run changes things, so neither may call it: they keep every read listed.
			$mode = self::FULL;
		} else {
			foreach (array_unique([AuthorizedBy::id(), $userId]) as $id) {
				$own = self::choiceOf((int) $id);
				if ($own !== '') {
					$mode = $own;
					break;
				}
			}
		}

		$filtered = Hooks::filter('tool_list_mode', $mode, $userId);

		return $filtered === self::FULL ? self::FULL : self::SHORT;
	}

	/**
	 * Whether a list with these tool or ability names is cut to CORE: short
	 * mode, and more tools than fit. META never counts: they exist only for
	 * a cut list.
	 *
	 * @param array<int, string> $names
	 */
	public static function cuts(array $names): bool {
		if (self::mode() !== self::SHORT) {
			return false;
		}

		$count = 0;
		foreach ($names as $name) {
			$canonical = self::abilityFor($name);
			if ($canonical !== null && ! in_array($canonical, self::META, true)) {
				$count++;
			}
		}

		return $count > self::MAX_TOOLS;
	}

	/**
	 * The names `tools/list` shows out of $names (already permission
	 * filtered): CORE when the list is cut, else everything but META.
	 *
	 * @param array<int, string> $names Tool names (tomatio-memory-search) or ability names.
	 * @return array<int, string>
	 */
	public static function listed(array $names): array {
		$cut  = self::cuts($names);
		$kept = [];
		foreach ($names as $name) {
			$canonical = self::abilityFor($name);
			if ($canonical === null) {
				// Not one of ours to judge: leave it listed.
				$kept[] = $name;
				continue;
			}

			if ($cut ? in_array($canonical, self::CORE, true) : ! in_array($canonical, self::META, true)) {
				$kept[] = $name;
			}
		}

		return $kept;
	}

	/**
	 * The canonical ability name for a tool as a caller may write it:
	 * tomatio-memory-search, memory-search, agent-brain-memory-search,
	 * tomatio/memory-search or agent-brain/memory-search. Null when the
	 * brain has no such tool.
	 */
	public static function abilityFor(string $given): ?string {
		$given = strtolower(trim($given));
		if ($given === '') {
			return null;
		}

		foreach ([AbilityNames::CANONICAL_PREFIX, AbilityNames::ALIAS_PREFIX, str_replace('/', '-', AbilityNames::CANONICAL_PREFIX), str_replace('/', '-', AbilityNames::ALIAS_PREFIX)] as $prefix) {
			if (str_starts_with($given, $prefix)) {
				$given = substr($given, strlen($prefix));
				break;
			}
		}

		$canonical = AbilityNames::CANONICAL_PREFIX . $given;

		return in_array($canonical, self::everyAbility(), true) ? $canonical : null;
	}

	/** The name a client sees for a canonical ability: tomatio-memory-search. */
	public static function toolName(string $canonical): string {
		return str_replace('/', '-', AbilityNames::aliasFor($canonical) ?? $canonical);
	}

	/** The bare verb form used in prose: memory-search. */
	public static function shortName(string $canonical): string {
		return str_starts_with($canonical, AbilityNames::CANONICAL_PREFIX) ? substr($canonical, strlen(AbilityNames::CANONICAL_PREFIX)) : $canonical;
	}

	/** @return array<int, string> */
	public static function everyAbility(): array {
		return array_merge(AbilityNames::ALL, AbilityNames::REGISTRATION);
	}

	/** The group key of a canonical ability name. */
	public static function groupOf(string $canonical): string {
		$short = self::shortName($canonical);
		foreach (self::GROUPS as $key => [, $entries]) {
			foreach ($entries as $entry) {
				if ($short === $entry || (str_ends_with($entry, '-') && str_starts_with($short, $entry))) {
					return (string) $key;
				}
			}
		}

		return self::OTHER;
	}

	/** @return array<string, string> group key => label, in display order. */
	public static function groups(): array {
		$labels = [];
		foreach (self::GROUPS as $key => [$label]) {
			$labels[(string) $key] = $label;
		}
		$labels[self::OTHER] = 'Other tools';

		return $labels;
	}

	/**
	 * Tools people keep on "Needs approval" that tool-run still runs
	 * (Dennis, 2 Dec 2026). artifact-html-put makes a new version and keeps
	 * the earlier ones, refuses a whole-file upload that would cut a file
	 * by over 90%, and share links show the version only after
	 * artifact-html-approve: the approval that matters is in the brain.
	 * Without it, an AI on the short list could not build a page.
	 *
	 * @var array<int, string>
	 */
	public const RUNS_ANYWAY = [
		AbilityNames::ARTIFACT_HTML_PUT,
	];

	/**
	 * Whether tool-run refuses $canonical, so it needs the full list: it
	 * deletes, revokes or takes something away, or it is one of the tools
	 * people are told to keep on "Needs approval" or "Blocked" in their
	 * client (ToolHints::ASK_FIRST, BLOCKED). A client asks before each
	 * call of such a tool; through tool-run, which people set to "Always
	 * allow", it would not, so the person's approval would mean nothing.
	 * RUNS_ANYWAY are the exceptions.
	 */
	public static function needsFullList(string $canonical): bool {
		$canonical = AbilityNames::canonicalFor($canonical);
		if (in_array($canonical, self::RUNS_ANYWAY, true)) {
			return false;
		}

		return ToolHints::destructive($canonical)
			|| in_array($canonical, ToolHints::ASK_FIRST, true)
			|| in_array($canonical, ToolHints::BLOCKED, true);
	}

	/** One line for the briefing and the connector instructions of a connection with the short list. */
	public static function note(): string {
		return __('Only the most-used tools are on your tool list. Every other tool of this brain is one call away: tool-search finds it (by words or by group, and with no arguments it shows every group), tool-read uses it when it only reads (kind read), tool-run uses any other. Never say this brain cannot do something before you looked with tool-search.', 'tomatio');
	}
}
