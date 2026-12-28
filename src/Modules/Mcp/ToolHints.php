<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Mcp;

/**
 * What each tool is called for people, and what it does to the brain
 * (#637). Clients such as claude.ai show the title and sort tools into
 * read-only and write/delete for their "Always allow / Needs approval"
 * settings, using the MCP hints the adapter maps from an ability's
 * `meta.annotations` (`readonly`, `destructive`, `idempotent`).
 *
 * In these titles a "page" is an HTML artifact, a "document" a section
 * artifact, and a page's "data" its page store. Ability names, grants,
 * the audit log and REST are unchanged.
 */
final class ToolHints {

	/** Only reads. */
	private const READ = 'read';
	/** Adds or changes something that can be undone or restored. */
	private const WRITE = 'write';
	/** Deletes, revokes, archives or takes something away. */
	private const DESTRUCTIVE = 'destructive';

	/**
	 * Canonical ability name => [title, kind, idempotent].
	 *
	 * @var array<string, array{0: string, 1: string, 2: bool}>
	 */
	private const HINTS = [
		AbilityNames::CONTEXT_BRIEFING             => ['Start here: what this brain knows', self::READ, true],
		AbilityNames::MEMORY_SEARCH                => ['Search the brain\'s memory', self::READ, true],
		AbilityNames::MEMORY_GET                   => ['Read a memory', self::READ, true],
		AbilityNames::MEMORY_WRITE                 => ['Save a memory', self::WRITE, false],
		AbilityNames::MEMORY_UPDATE                => ['Fix a memory', self::WRITE, true],
		AbilityNames::MEMORY_DELETE                => ['Delete a memory', self::DESTRUCTIVE, true],
		AbilityNames::KNOWLEDGE_READ               => ['Read the brain\'s knowledge and procedures', self::READ, true],
		AbilityNames::HANDOFF_REQUEST_REVIEW       => ['Ask a person to review work', self::WRITE, false],
		AbilityNames::HANDOFF_READ                 => ['Read a review request', self::READ, true],
		AbilityNames::ASK                          => ['Ask the brain a question', self::READ, true],
		AbilityNames::SOURCE_REGISTER              => ['Record where something came from', self::WRITE, false],
		AbilityNames::SOURCE_GET                   => ['Read a source record', self::READ, true],
		AbilityNames::KNOWLEDGE_BLAME              => ['See who wrote each part of a knowledge entry', self::READ, true],
		AbilityNames::ITEM_DEPENDENTS              => ['See what depends on an item', self::READ, true],

		AbilityNames::ACT_AS                       => ['Choose who to act as', self::WRITE, true],
		AbilityNames::AGENT_PROPOSE                => ['Propose a new agent', self::WRITE, false],
		AbilityNames::AGENT_REGISTER               => ['Register this agent', self::WRITE, false],
		AbilityNames::AGENT_WHOAMI                 => ['Who am I connected as', self::READ, true],

		// #921: the master tools. Suspending an agent or taking a scope away
		// can be undone with agent-update, so none of them is a delete.
		AbilityNames::AGENT_LIST                   => ['See the agents, their jobs and scopes', self::READ, true],
		AbilityNames::AGENT_CREATE                 => ['Add an agent', self::WRITE, false],
		AbilityNames::AGENT_UPDATE                 => ['Change an agent\'s job, scopes, status or artifact read', self::WRITE, true],
		AbilityNames::SCOPE_CREATE                 => ['Add a scope', self::WRITE, false],
		AbilityNames::AGENT_PROPOSAL_DECIDE        => ['Approve or decline a proposed agent', self::WRITE, false],
		AbilityNames::PROXY_AGENT_SET              => ['Give a master agent a proxy policy', self::WRITE, true],
		AbilityNames::PROXY_AGENT_CLEAR            => ['Take a proxy policy away from a master agent', self::WRITE, true],
		AbilityNames::AGENT_REGISTRATION_KEY_CREATE => ['Make a one-use registration key for a proxy agent\'s child', self::WRITE, false],
		AbilityNames::PROXY_CHILD_MEMORIES         => ['List a proxy agent\'s agents\' memories', self::READ, true],
		AbilityNames::PROXY_CHILD_MEMORY_RETIRE    => ['Retire one of a proxy agent\'s agents\' memories', self::WRITE, false],
		AbilityNames::PROXY_CHILD_HANDOFF_DISMISS  => ['Close a review request one of a proxy agent\'s agents sent', self::WRITE, true],

		AbilityNames::ARTIFACT_LIST                => ['Find pages and documents', self::READ, true],
		AbilityNames::ARTIFACT_CREATE              => ['Create a page or document', self::WRITE, false],
		AbilityNames::ARTIFACT_STATUS              => ['See where a page or document stands', self::READ, true],
		AbilityNames::ARTIFACT_PUBLISH             => ['Make a page or document public', self::WRITE, true],
		AbilityNames::ARTIFACT_UNPUBLISH           => ['Make a page or document private again', self::DESTRUCTIVE, true],
		AbilityNames::ARTIFACT_ARCHIVE             => ['Archive a page or document', self::DESTRUCTIVE, true],
		AbilityNames::ARTIFACT_MEMBERS_ADDRESS_GET => ['Get the members-only link', self::READ, true],

		AbilityNames::ARTIFACT_HTML_GET            => ['Read a page', self::READ, true],
		AbilityNames::ARTIFACT_HTML_PUT            => ['Change a page\'s files', self::WRITE, false],
		AbilityNames::ARTIFACT_HTML_APPROVE        => ['Make a page version live', self::WRITE, true],

		AbilityNames::ARTIFACT_VERSION_LIST        => ['See the versions of a page or document', self::READ, true],
		AbilityNames::ARTIFACT_VERSION_GET         => ['Read an earlier version', self::READ, true],
		AbilityNames::ARTIFACT_VERSION_COMPARE     => ['Compare two versions', self::READ, true],
		AbilityNames::ARTIFACT_VERSION_RESTORE     => ['Bring back an earlier version', self::WRITE, false],

		AbilityNames::ARTIFACT_STORE_GET           => ['Read a page\'s data', self::READ, true],
		AbilityNames::ARTIFACT_STORE_SET           => ['Add or change a record in a page\'s data', self::WRITE, false],
		AbilityNames::ARTIFACT_STORE_DELETE        => ['Delete a record from a page\'s data', self::DESTRUCTIVE, true],
		AbilityNames::ARTIFACT_STORE_CONFIG        => ['Set the rules for a page\'s data', self::WRITE, true],
		AbilityNames::ARTIFACT_STORE_HISTORY       => ['See the history of a record in a page\'s data', self::READ, true],
		AbilityNames::ARTIFACT_STORE_RESTORE       => ['Bring back an earlier version of a record', self::WRITE, false],
		AbilityNames::ARTIFACT_STORE_UNDO_LINK     => ['Undo the changes made through one share link', self::DESTRUCTIVE, true],

		AbilityNames::ARTIFACT_UPLOAD_PUT          => ['Add a file or image to a page', self::WRITE, false],
		AbilityNames::ARTIFACT_UPLOAD_LIST         => ['See a page\'s files and images', self::READ, true],
		AbilityNames::ARTIFACT_UPLOAD_DELETE       => ['Delete a file from a page', self::DESTRUCTIVE, true],

		AbilityNames::ARTIFACT_SHARE_CREATE        => ['Make a share link', self::WRITE, false],
		AbilityNames::ARTIFACT_SHARE_REVOKE        => ['Turn off a share link', self::DESTRUCTIVE, true],
		AbilityNames::ARTIFACT_SHARE_LIST          => ['See the share links of a page or document', self::READ, true],
		AbilityNames::ARTIFACT_SHARE_APPROVE       => ['Make a waiting share link or page live', self::WRITE, true],
		AbilityNames::ARTIFACT_SHARE_ANALYTICS     => ['See how often share links were opened', self::READ, true],
		AbilityNames::ARTIFACT_PAGE_PUBLISH        => ['Promote a page or document to a public page', self::WRITE, false],
		AbilityNames::ARTIFACT_PAGE_UPDATE         => ['Change the address of a public page', self::WRITE, true],
		AbilityNames::ARTIFACT_PAGE_UNPUBLISH      => ['Take a public page down', self::DESTRUCTIVE, true],
		AbilityNames::OUTSIDE_SOURCES_GET          => ['See which outside hosts share pages may load from', self::READ, true],
		AbilityNames::OUTSIDE_SOURCES_SET          => ['Change which outside hosts share pages may load from', self::WRITE, true],

		AbilityNames::ARTIFACT_GET_OUTLINE         => ['See a document\'s outline', self::READ, true],
		AbilityNames::ARTIFACT_SET_OUTLINE         => ['Set a document\'s outline', self::WRITE, false],
		AbilityNames::ARTIFACT_REORDER             => ['Reorder a document\'s sections', self::WRITE, true],
		AbilityNames::ARTIFACT_COMPILE             => ['Turn a document into a draft post', self::WRITE, false],
		AbilityNames::ARTIFACT_ASSEMBLE            => ['Put a finished document together', self::WRITE, false],
		AbilityNames::SECTION_CREATE               => ['Add a section to a document', self::WRITE, false],
		AbilityNames::SECTION_ASSIGN               => ['Assign part of a document to an agent', self::WRITE, true],
		AbilityNames::SECTION_CLAIM                => ['Start editing part of a document', self::WRITE, false],
		AbilityNames::SECTION_RELEASE              => ['Stop editing part of a document', self::WRITE, false],
		AbilityNames::SECTION_GET                  => ['Read part of a document', self::READ, true],
		AbilityNames::SECTION_UPDATE               => ['Edit part of a document', self::WRITE, false],
		AbilityNames::SECTION_SUBMIT               => ['Send part of a document for review', self::WRITE, false],
		AbilityNames::SECTION_REVIEW               => ['Approve or return part of a document', self::WRITE, false],
		AbilityNames::SECTION_BLAME                => ['See who wrote each part of a document section', self::READ, true],

		AbilityNames::COMMENT_LIST                 => ['Read comments', self::READ, true],
		AbilityNames::COMMENT_ADD                  => ['Add a comment', self::WRITE, false],
		AbilityNames::COMMENT_REPLY                => ['Reply to a comment', self::WRITE, false],
		AbilityNames::COMMENT_RESOLVE              => ['Mark a comment resolved', self::WRITE, true],
		AbilityNames::COMMENT_CONVERT              => ['Turn a comment into a task or review note', self::WRITE, false],

		AbilityNames::BRAIN_APP_LINK_GET           => ['Read the link to your team\'s app', self::READ, true],
		AbilityNames::BRAIN_APP_LINK_SET           => ['Set the link to your team\'s app', self::WRITE, true],

		// #654: the person's TíoDay. Clearing an in-flight item is the
		// normal end of a piece of work and is kept in the store history,
		// so none of these asks for approval as a delete would.
		AbilityNames::TIODAY_GET                   => ['Read my TíoDay', self::READ, true],
		AbilityNames::TIODAY_TASK                  => ['Add or update a task for me', self::WRITE, true],
		AbilityNames::TIODAY_DONE                  => ['Record what got done', self::WRITE, false],
		AbilityNames::TIODAY_INFLIGHT              => ['Mark work in flight', self::WRITE, true],
		AbilityNames::TIODAY_DECIDED               => ['Record a decision', self::WRITE, false],
		AbilityNames::TIODAY_REPLY                 => ['Reply to a comment on my TíoDay', self::WRITE, false],
		AbilityNames::TIODAY_RELEASE               => ['Update a release on my TíoDay', self::WRITE, true],
		AbilityNames::TIODAY_ASSIGNED              => ['Read the TíoDay tasks assigned to me', self::READ, true],
		AbilityNames::TIODAY_CARD                  => ['Show my TíoDay as a card', self::READ, true],
		// #1317: a card page (a resource, not a tool). Read only, so the
		// read-only and observer guards leave it alone.
		AbilityNames::TIODAY_CARD_PAGE             => ['TíoDay card', self::READ, true],

		// #1060: the agent inbox and timers. Cancelling a timer removes a
		// future event, so it counts as taking something away.
		AbilityNames::INBOX_CLAIM                  => ['Take the events in my inbox', self::WRITE, false],
		AbilityNames::INBOX_DONE                   => ['Close events from my inbox', self::WRITE, true],
		AbilityNames::INBOX_PEEK                   => ['Look at my inbox', self::READ, true],
		AbilityNames::INBOX_WAKE                   => ['Set my wake address', self::WRITE, false],
		AbilityNames::TIMER_SET                    => ['Set a follow-up', self::WRITE, false],
		AbilityNames::TIMER_LIST                   => ['See my follow-ups', self::READ, true],
		AbilityNames::TIMER_CANCEL                 => ['Cancel a follow-up', self::DESTRUCTIVE, true],

		// #1002: voice profiles. voice-set can delete a profile, so it
		// counts as taking something away.
		AbilityNames::VOICE_GET                    => ['Get a writing voice', self::READ, true],
		AbilityNames::VOICE_LIST                   => ['List the writing voices kept for someone', self::READ, true],
		AbilityNames::VOICE_CHECK                  => ['Check a draft against a writing voice', self::READ, true],
		AbilityNames::VOICE_LEARN                  => ['Learn a writing voice from samples', self::WRITE, false],
		AbilityNames::VOICE_SET                    => ['Set the readable part of a writing voice', self::DESTRUCTIVE, true],
		AbilityNames::VOICE_IMPORT                 => ['Import MYNAH writing voices', self::WRITE, true],

		// #850: offboarding. hand-over takes access away, so it asks first.
		AbilityNames::HAND_OVER_LIST               => ['List what someone who leaves owns', self::READ, true],
		AbilityNames::HAND_OVER                    => ['Hand someone over and revoke their access', self::DESTRUCTIVE, false],
		// B228: the web clipper. A clip of the same address again adds a new memory row, so not idempotent.
		AbilityNames::CLIP_SAVE                    => ['Save a web page, a selection or a bookmark', self::WRITE, false],
		AbilityNames::CLIP_LOOKUP                  => ['Check whether a web page is saved already', self::READ, true],
		AbilityNames::LEDGER_ENTRY_LIST            => ['See your recorded decisions', self::READ, true],
		AbilityNames::LEDGER_PROOF_GET             => ['Get the proof for one recorded decision', self::READ, true],
		AbilityNames::LEDGER_CHECK                 => ['Check the whole ledger', self::READ, true],
		// #1443: appends an entry; only a repeat that passes the same external_ref writes nothing, so not idempotent.
		AbilityNames::LEDGER_CHANGE_LOG            => ['Record an approved change made in another app', self::WRITE, false],
		AbilityNames::PR_BRIEF_GET                 => ['Get the review brief for a pull request', self::READ, true],
		AbilityNames::PR_FINDING_ADD               => ['Report a finding in a pull request', self::WRITE, false],
		AbilityNames::PR_FINDING_LIST              => ['List the findings in a pull request', self::READ, true],
		AbilityNames::CONTEXT_PROJECT_CREATE       => ['Create a project', self::WRITE, false],
		AbilityNames::TEAM_ACCESS                  => ['See who can read and write each project', self::READ, true],
		AbilityNames::MEMORY_COVERAGE              => ['See how many conversations saved a memory', self::READ, true],
		AbilityNames::TIODAY_UNSAVED               => ['See what was not saved', self::READ, true],
		AbilityNames::TIODAY_PERMISSION_CREATE        => ['Ask the person for a permission', self::WRITE, false],
		AbilityNames::TIODAY_PERMISSION_GET        => ['Read the answer to a permission request', self::READ, true],
		// #1307: the two tools that reach what the short tool list leaves out.
		AbilityNames::TOOL_SEARCH                  => ['Find a tool of this brain', self::READ, true],
		AbilityNames::TOOL_RUN                     => ['Use a tool that is not on the list', self::WRITE, false],
		// B344: a read, so a client can set it to Always allow without also allowing writes.
		AbilityNames::TOOL_READ                    => ['Read with a tool that is not on the list', self::READ, true],

		// #891: a team's backlog. Nothing here deletes: declining or
		// archiving an item keeps it, with its log line.
		AbilityNames::PROJECT_GET                  => ['Read the team backlog', self::READ, true],
		AbilityNames::PROJECT_LOG                  => ['Log an idea or need in the backlog', self::WRITE, false],
		AbilityNames::PROJECT_RANK                 => ['Rank a backlog item', self::WRITE, true],
		AbilityNames::PROJECT_COMMENT              => ['Comment on a backlog item', self::WRITE, false],
		AbilityNames::PROJECT_STATUS               => ['Set a backlog item\'s status', self::WRITE, true],
		AbilityNames::PROJECT_EDIT                 => ['Set a backlog item\'s driver, impact, estimate, urgency, release or assignee', self::WRITE, true],
		AbilityNames::PROJECT_RELEASE              => ['Plan a release on the backlog', self::WRITE, true],
		AbilityNames::PROJECT_IDEA                 => ['Promote, reject or restore an idea', self::WRITE, true],
		// #1316: a read, so an observer and a read-only connection can check in.
		AbilityNames::WAITING_LIST                 => ['See what is waiting for you', self::READ, true],
		// #1319: with take, assigns the next item to the caller.
		AbilityNames::PROJECT_NEXT                 => ['Get the next backlog item to work on', self::WRITE, false],

		// #987: turning an extension off archives its page, never deletes it.
		AbilityNames::EXTENSION_LIST               => ['List the brain\'s extensions', self::READ, true],
		AbilityNames::EXTENSION_ENABLE             => ['Turn an extension on or off', self::WRITE, true],
		AbilityNames::EXTENSION_BIND_REQUEST       => ['Ask to bind a page to an extension', self::WRITE, false],
		// #994: turning an extension's pages off deletes nothing and is undone by turning them on.
		AbilityNames::EXTENSION_TURN_OFF           => ['Turn an extension\'s pages off or on', self::WRITE, true],
		AbilityNames::EXTENSION_ROLLBACK           => ['Roll an extension back to a kept release', self::WRITE, false],
		AbilityNames::EXTENSION_PIN                => ['Pin a page to its extension release', self::WRITE, true],

		AbilityNames::INTEGRATION_LIST             => ['List connected services', self::READ, true],
		AbilityNames::INTEGRATION_STATUS           => ['Check a connected service', self::READ, true],

		// #658: review in chat. Saying "not needed" or closing a review
		// request deletes nothing (the memories are kept), so neither is
		// marked destructive; the person's yes in chat is the approval.
		AbilityNames::REVIEW_QUEUE                 => ['See what waits for review', self::READ, true],
		AbilityNames::REVIEW_DECIDE                => ['Decide an item waiting for review', self::WRITE, false],
		AbilityNames::HANDOFF_DISMISS              => ['Close a review request without sharing', self::WRITE, true],
		AbilityNames::ARTIFACT_SETTINGS_GET        => ['Read a page or document\'s settings', self::READ, true],
		AbilityNames::ARTIFACT_SETTINGS_SET        => ['Change a page or document\'s settings', self::WRITE, true],

		// #861: the TomaTío manual, never the brain's memory.
		AbilityNames::HELP                         => ['Look something up in the TomaTío manual', self::READ, true],
		AbilityNames::ARTIFACT_REVIEW_GET          => ['Read a document\'s review page', self::READ, true],
		AbilityNames::ARTIFACT_REVIEW_SET          => ['Write a document\'s review summary and decisions', self::WRITE, true],
		AbilityNames::ARTIFACT_INVITE_CREATE       => ['Invite people to a page or document by email', self::WRITE, true],
		AbilityNames::ARTIFACT_INVITE_LIST         => ['List who is invited to a page or document', self::READ, true],
		AbilityNames::ARTIFACT_INVITE_REVOKE       => ['Remove someone\'s invite to a page or document', self::DESTRUCTIVE, true],
	];

	/**
	 * #674: claude.ai starts a new connector with every tool on "Needs
	 * approval" and gives servers no way to change that, so Connect an AI
	 * tells people to set everything to Always allow except these, as the
	 * Nautilus connector is set: deletes, turning things off, and
	 * replacing a page or a record with other content.
	 */
	public const ASK_FIRST = [
		// #1421: removes a memory from every read.
		AbilityNames::MEMORY_DELETE,
		AbilityNames::ARTIFACT_ARCHIVE,
		AbilityNames::ARTIFACT_UNPUBLISH,
		AbilityNames::ARTIFACT_SHARE_REVOKE,
		// #1413: takes a public page down.
		AbilityNames::ARTIFACT_PAGE_UNPUBLISH,
		// #1415: lets outside scripts into every share page.
		AbilityNames::OUTSIDE_SOURCES_SET,
		// #1367: sends real email to people outside the brain.
		AbilityNames::ARTIFACT_INVITE_CREATE,
		AbilityNames::ARTIFACT_INVITE_REVOKE,
		AbilityNames::ARTIFACT_STORE_DELETE,
		AbilityNames::ARTIFACT_UPLOAD_DELETE,
		AbilityNames::ARTIFACT_HTML_PUT,
		AbilityNames::ARTIFACT_VERSION_RESTORE,
		AbilityNames::ARTIFACT_STORE_RESTORE,
		// #796: turns scripts, uploads, brain reads and more on or off.
		AbilityNames::ARTIFACT_SETTINGS_SET,
		// #994: takes an extension's pages off, or serves an older release to them.
		AbilityNames::EXTENSION_TURN_OFF,
		AbilityNames::EXTENSION_ROLLBACK,
		// #850: moves what someone owns and revokes their access.
		AbilityNames::HAND_OVER,
	];

	/** #674: left off in Claude; a page's data rules are set when it is built. */
	public const BLOCKED = [
		AbilityNames::ARTIFACT_STORE_CONFIG,
	];

	/** The people-facing title, or the name itself when it has no entry. */
	public static function title(string $name): string {
		return self::HINTS[AbilityNames::canonicalFor($name)][0] ?? $name;
	}

	/** #1192: whether the tool adds, changes or deletes something (false for reads and unknown names). */
	public static function changes(string $name): bool {
		$hint = self::HINTS[AbilityNames::canonicalFor($name)] ?? null;

		return $hint !== null && $hint[1] !== self::READ;
	}

	/** #1307: whether the tool deletes, revokes or takes something away. */
	public static function destructive(string $name): bool {
		return (self::HINTS[AbilityNames::canonicalFor($name)][1] ?? '') === self::DESTRUCTIVE;
	}

	/** #1307: 'read', 'write' or 'destructive' ('write' for a name with no entry, the careful reading). */
	public static function kind(string $name): string {
		return self::HINTS[AbilityNames::canonicalFor($name)][1] ?? self::WRITE;
	}

	/** Whether a canonical ability name has an entry (tests pin full coverage). */
	public static function has(string $name): bool {
		return isset(self::HINTS[AbilityNames::canonicalFor($name)]);
	}

	/**
	 * The ability's registration args with the people-facing title as its
	 * label and the MCP hints in `meta.annotations`, merged over whatever
	 * the module passed. An unknown name is returned unchanged.
	 *
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>
	 */
	public static function apply(string $name, array $args): array {
		$hint = self::HINTS[AbilityNames::canonicalFor($name)] ?? null;
		if ($hint === null) {
			return $args;
		}

		[$title, $kind, $idempotent] = $hint;

		$meta        = isset($args['meta']) && is_array($args['meta']) ? $args['meta'] : [];
		$annotations = isset($meta['annotations']) && is_array($meta['annotations']) ? $meta['annotations'] : [];

		$meta['annotations'] = array_merge($annotations, [
			'readonly'    => $kind === self::READ,
			'destructive' => $kind === self::DESTRUCTIVE,
			'idempotent'  => $idempotent,
		]);

		$args['label'] = $title;
		$args['meta']  = $meta;

		return $args;
	}
}
