<?php

declare(strict_types=1);

namespace AgentBrain\Modules\ReadLog;

use AgentBrain\Modules\Mcp\AbilityNames as A;

/**
 * What a read tool's call was about and what it gave back (#1532): the
 * search text from its arguments and the ids of the items in its answer.
 * Pure: it reads the arguments and the answer, never the database, and it
 * never keeps any text of an item (a title, an excerpt, a body).
 *
 * READS is the one list of the tools that return something of the brain.
 * NOT_LOGGED is the one list of read tools that do not, each with its
 * reason. ReadLogCoverageTest walks every tool marked read-only against
 * the two, so a new read tool cannot go unlogged without a reviewed line
 * here.
 *
 * A READS entry:
 *  - full:  true when the answer holds whole items, false for excerpts,
 *           titles and lists; a string names an argument that, when given,
 *           makes it whole (artifact-html-get with a path).
 *  - q:     arguments that hold search text, first non-empty one wins.
 *  - rows:  lists in the answer: [list key, kind, id key, scope key?]. A
 *           kind that starts with "@" is read from that key of each row.
 *  - in:    items named by an argument: [kind, argument].
 *  - out:   items named at the top of the answer: [kind, key].
 */
final class Extractor {

	/** @var array<string, array{full: bool|string, q?: string[], rows?: array<int, array<int, string>>, in?: array<int, array{0:string,1:string}>, out?: array<int, array{0:string,1:string}>}> */
	public const READS = [
		A::CONTEXT_BRIEFING         => ['full' => true, 'q' => ['focus'], 'rows' => [['items', '@kind', 'id']]],
		A::MEMORY_SEARCH            => ['full' => false, 'q' => ['q'], 'rows' => [['results', '@kind', 'id', 'scope_id']]],
		A::MEMORY_GET               => ['full' => true, 'out' => [['memory', 'id']]],
		A::KNOWLEDGE_READ           => ['full' => true, 'q' => ['q'], 'rows' => [['results', '@type', 'id']]],
		A::KNOWLEDGE_BLAME          => ['full' => true, 'in' => [['knowledge', 'knowledge_id']]],
		A::ITEM_DEPENDENTS          => ['full' => false, 'rows' => [['about', '@kind', 'id'], ['items', '@kind', 'id']]],
		A::ASK                      => ['full' => true, 'q' => ['question'], 'rows' => [['citations', '@kind', 'id', 'scope_id']], 'in' => [['artifact', 'artifact_id']]],
		A::HANDOFF_READ             => ['full' => true, 'rows' => [['handoffs', 'handoff', 'id']]],
		A::REVIEW_QUEUE             => ['full' => true, 'rows' => [['handoffs', 'handoff', 'handoff_id'], ['memories', 'memory', 'memory_id'], ['proposals', 'proposal', 'proposal_id']]],
		A::PROXY_CHILD_MEMORIES     => ['full' => false, 'rows' => [['memories', 'memory', 'id', 'scope_id']]],

		A::ARTIFACT_LIST            => ['full' => false, 'q' => ['query'], 'rows' => [['artifacts', 'artifact', 'id', 'scope_id']]],
		A::ARTIFACT_STATUS          => ['full' => false, 'in' => [['artifact', 'artifact_id']]],
		A::ARTIFACT_GET_OUTLINE     => ['full' => false, 'in' => [['artifact', 'artifact_id']]],
		A::SECTION_GET              => ['full' => true, 'in' => [['section', 'section_id']]],
		A::SECTION_BLAME            => ['full' => true, 'in' => [['section', 'section_id']]],
		A::COMMENT_LIST             => ['full' => true, 'in' => [['artifact', 'artifact_id']], 'rows' => [['threads', 'comment', 'id']]],
		A::ARTIFACT_HTML_GET        => ['full' => 'path', 'in' => [['artifact', 'artifact_id']]],
		A::ARTIFACT_VERSION_GET     => ['full' => true, 'in' => [['artifact', 'artifact_id']]],
		A::ARTIFACT_VERSION_COMPARE => ['full' => true, 'in' => [['artifact', 'artifact_id']]],
		A::ARTIFACT_STORE_GET       => ['full' => true, 'in' => [['artifact', 'artifact_id']]],
		A::ARTIFACT_STORE_HISTORY   => ['full' => true, 'in' => [['artifact', 'artifact_id']]],
		A::ARTIFACT_REVIEW_GET      => ['full' => true, 'in' => [['artifact', 'artifact_id']]],

		A::TIODAY_GET               => ['full' => true, 'out' => [['artifact', 'artifact_id']]],
		A::TIODAY_CARD              => ['full' => true, 'out' => [['artifact', 'artifact_id']]],
		A::TIODAY_ASSIGNED          => ['full' => true, 'rows' => [['tasks', 'artifact', 'artifact_id']]],
		A::PROJECT_GET              => ['full' => true, 'q' => ['query'], 'out' => [['artifact', 'artifact_id']]],
		A::WAITING_LIST             => ['full' => true, 'rows' => [['waiting', 'artifact', 'artifact_id']]],
		A::TIODAY_UNSAVED           => ['full' => false, 'rows' => [['held', 'memory', 'memory_id']]],

		A::VOICE_GET                => ['full' => true, 'out' => [['voice', 'profile_id']]],
		A::VOICE_LIST               => ['full' => false],
		A::VOICE_CHECK              => ['full' => false],
		A::LEDGER_PROOF_GET         => ['full' => true, 'in' => [['ledger', 'entry_id']]],
		A::PR_BRIEF_GET             => ['full' => false, 'rows' => [['decisions_and_memories', '@kind', 'id', 'scope_id'], ['conventions', '@kind', 'id', 'scope_id']]],
		A::PR_FINDING_LIST          => ['full' => true, 'rows' => [['findings', 'finding', 'finding_id', 'scope_id']]],
	];

	/** @var array<string, string> Read tools that return nothing of the brain's content => why. */
	public const NOT_LOGGED = [
		A::TOOL_READ                    => 'A wrapper: the tool it runs is logged under its own name.',
		A::TOOL_SEARCH                  => 'Lists tool names.',
		A::HELP                         => 'The manual, not the brain.',
		A::AGENT_WHOAMI                 => 'The caller\'s own identity and scopes.',
		A::AGENT_LIST                   => 'Agents and scopes, for master agents: settings, not content.',
		A::SOURCE_GET                   => 'A source record: where something came from, never its content.',
		A::ARTIFACT_VERSION_LIST        => 'Version numbers and dates.',
		A::ARTIFACT_UPLOAD_LIST         => 'File names and sizes.',
		A::ARTIFACT_SHARE_LIST          => 'Share links of a page.',
		A::ARTIFACT_SHARE_ANALYTICS     => 'Counts of how often a link was opened.',
		A::ARTIFACT_MEMBERS_ADDRESS_GET => 'A link.',
		A::ARTIFACT_SETTINGS_GET        => 'Settings of a page.',
		A::ARTIFACT_INVITE_LIST         => 'Who is invited to a page.',
		A::OUTSIDE_SOURCES_GET          => 'A site setting.',
		A::BRAIN_APP_LINK_GET           => 'A link.',
		A::TIODAY_PERMISSION_GET        => 'Yes, no or not yet, for the hook that asked.',
		A::TIODAY_CARD_PAGE             => 'An empty page shell: tioday-card brings the data and is logged.',
		A::TEAM_ACCESS                  => 'Who reads and writes each project.',
		A::MEMORY_COVERAGE              => 'Counts of conversations per week and app, for curators: never content.',
		A::INBOX_PEEK                   => 'The agent\'s own inbox events.',
		A::TIMER_LIST                   => 'The agent\'s own follow-ups.',
		A::HAND_OVER_LIST               => 'What a person owns, for curators: ids and kinds.',
		A::CLIP_LOOKUP                  => 'Whether a web address is saved already.',
		A::LEDGER_ENTRY_LIST            => 'Ledger entries: who decided what kind of thing and when.',
		A::LEDGER_CHECK                 => 'Whether the ledger is intact.',
		A::EXTENSION_LIST               => 'Installed extensions.',
		A::INTEGRATION_LIST             => 'Connected services.',
		A::INTEGRATION_STATUS           => 'Whether a connected service answers.',
	];

	/** Kinds an item id may have; anything else is dropped. */
	private const KIND = '/^[a-z][a-z0-9_]{0,31}$/';

	/**
	 * @param mixed $input
	 * @param mixed $result
	 * @return array{full:bool, query:?string, items:string[], scopes:int[], returned:int}|null null when the tool is not a logged read.
	 */
	public static function extract(string $tool, $input, $result): ?array {
		$spec = self::READS[$tool] ?? null;
		if ($spec === null || ! is_array($result)) {
			return null;
		}
		$input = is_array($input) ? $input : [];

		$query = null;
		foreach ($spec['q'] ?? [] as $key) {
			if (isset($input[$key]) && is_string($input[$key]) && trim($input[$key]) !== '') {
				$query = trim($input[$key]);
				break;
			}
		}

		$items    = [];
		$scopes   = [];
		$returned = 0;
		foreach ($spec['in'] ?? [] as [$kind, $key]) {
			self::add($items, $kind, $input[$key] ?? null);
		}
		foreach ($spec['out'] ?? [] as [$kind, $key]) {
			self::add($items, $kind, $result[$key] ?? null);
		}
		foreach ($spec['rows'] ?? [] as $rowSpec) {
			$rows = $result[$rowSpec[0]] ?? null;
			if (! is_array($rows)) {
				continue;
			}
			foreach ($rows as $row) {
				if (! is_array($row)) {
					continue;
				}
				++$returned;
				$kind = str_starts_with($rowSpec[1], '@') ? ($row[substr($rowSpec[1], 1)] ?? null) : $rowSpec[1];
				self::add($items, is_string($kind) ? $kind : '', $row[$rowSpec[2]] ?? null);
				if (isset($rowSpec[3], $row[$rowSpec[3]]) && is_numeric($row[$rowSpec[3]]) && (int) $row[$rowSpec[3]] > 0) {
					$scopes[] = (int) $row[$rowSpec[3]];
				}
			}
		}
		if (isset($result['scope_id']) && is_numeric($result['scope_id']) && (int) $result['scope_id'] > 0) {
			$scopes[] = (int) $result['scope_id'];
		}

		$items = array_values(array_unique($items));
		$full  = $spec['full'];

		return [
			'full'     => is_string($full) ? isset($input[$full]) && $input[$full] !== '' && $input[$full] !== null : $full,
			'query'    => $query,
			'items'    => $items,
			'scopes'   => array_values(array_unique($scopes)),
			'returned' => isset($spec['rows']) ? $returned : count($items),
		];
	}

	/**
	 * Adds "kind:id" when the id is a positive number or a short opaque
	 * key (a UUID, "B12"); a path, a title or any free text is never an id.
	 *
	 * @param string[] $items
	 * @param mixed    $id
	 */
	private static function add(array &$items, string $kind, $id): void {
		if (preg_match(self::KIND, $kind) !== 1) {
			return;
		}
		if (is_int($id) || (is_string($id) && ctype_digit($id))) {
			if ((int) $id > 0) {
				$items[] = $kind . ':' . (int) $id;
			}

			return;
		}
		if (is_string($id) && preg_match('/^[A-Za-z0-9-]{1,64}$/', $id) === 1) {
			$items[] = $kind . ':' . $id;
		}
	}
}
