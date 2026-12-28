<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Mcp;

/**
 * The exact 17 ability names from the Wave 3 binding contract (plus the
 * Artifact fix wave's section-create addition)
 * (the design contracts "MCP surface"), `namespace/name`
 * form. Single source of truth consumed by both Abilities::register() and
 * AdapterBridge::registerServer()'s `tools` list, so the two can never
 * silently drift apart.
 */
final class AbilityNames {

	public const CONTEXT_BRIEFING        = 'agent-brain/context-briefing';
	public const MEMORY_SEARCH           = 'agent-brain/memory-search';
	public const MEMORY_GET              = 'agent-brain/memory-get';
	public const MEMORY_WRITE            = 'agent-brain/memory-write';
	/** #1421 (B333): fix or delete a memory in place (Memory\MemoryEdit). */
	public const MEMORY_UPDATE           = 'agent-brain/memory-update';
	public const MEMORY_DELETE           = 'agent-brain/memory-delete';
	public const KNOWLEDGE_READ          = 'agent-brain/knowledge-read';
	public const HANDOFF_REQUEST_REVIEW  = 'agent-brain/handoff-request-review';
	public const ARTIFACT_CREATE         = 'agent-brain/artifact-create';
	public const ARTIFACT_GET_OUTLINE    = 'agent-brain/artifact-get-outline';
	public const ARTIFACT_REORDER        = 'agent-brain/artifact-reorder';
	public const SECTION_ASSIGN          = 'agent-brain/section-assign';
	public const SECTION_CREATE          = 'agent-brain/section-create';
	public const SECTION_CLAIM           = 'agent-brain/section-claim';
	public const SECTION_RELEASE         = 'agent-brain/section-release';
	public const SECTION_GET             = 'agent-brain/section-get';
	public const SECTION_UPDATE          = 'agent-brain/section-update';
	public const SECTION_SUBMIT          = 'agent-brain/section-submit';
	public const ARTIFACT_COMPILE        = 'agent-brain/artifact-compile';

	/**
	 * Multi-agent authoring pipeline (outline -> draft -> revise -> assemble)
	 * fix wave, 2026-09-27 (the design contracts "Multi-agent
	 * authoring pipeline + handoff fixes").
	 */
	public const ARTIFACT_SET_OUTLINE    = 'agent-brain/artifact-set-outline';
	public const ARTIFACT_STATUS         = 'agent-brain/artifact-status';
	public const SECTION_REVIEW          = 'agent-brain/section-review';
	public const ARTIFACT_ASSEMBLE       = 'agent-brain/artifact-assemble';
	public const HANDOFF_READ            = 'agent-brain/handoff-read';
	public const ACT_AS                  = 'agent-brain/act-as';
	public const AGENT_PROPOSE           = 'agent-brain/agent-propose';

	/**
	 * Registration by key (docs/rfc/agent-id-fqdn.md section 6). Kept apart
	 * from ALL: these are the only tools a registration key can reach.
	 */
	public const AGENT_REGISTER = 'agent-brain/agent-register';
	public const AGENT_WHOAMI   = 'agent-brain/agent-whoami';

	/** @var array<int, string> */
	public const REGISTRATION = [
		self::AGENT_REGISTER,
		self::AGENT_WHOAMI,
	];

	/**
	 * Rename aliases (#184): during the alias window every canonical
	 * `agent-brain/<verb>` ability is ALSO registered under the folded
	 * `tomatio/<verb>` spelling. Both names are the same ability
	 * implementation (same execute/permission callbacks registered twice),
	 * so a grant on one spelling covers the other and no migration is ever
	 * needed. `canonicalFor()` is the alias→canonical map: the audit log
	 * records the canonical name no matter which spelling was called.
	 */
	public const CANONICAL_PREFIX = 'agent-brain/';
	public const ALIAS_PREFIX     = 'tomatio/';

	public static function aliasFor(string $name): ?string {
		if (str_starts_with($name, self::CANONICAL_PREFIX)) {
			return self::ALIAS_PREFIX . substr($name, strlen(self::CANONICAL_PREFIX));
		}

		return null;
	}

	public static function canonicalFor(string $name): string {
		if (str_starts_with($name, self::ALIAS_PREFIX)) {
			return self::CANONICAL_PREFIX . substr($name, strlen(self::ALIAS_PREFIX));
		}

		return $name;
	}

	/**
	 * Every canonical ability name plus its alias, canonical first — the
	 * tools the MCP server registers during the alias window, so either
	 * spelling can be called (#184, #225). tools/list shows only the
	 * `tomatio-` spelling (#637, see isListedToolName()).
	 *
	 * @return array<int, string>
	 */
	public static function allWithAliases(): array {
		$with = [];
		foreach (array_merge(self::ALL, self::REGISTRATION) as $name) {
			$with[] = $name;
			$alias  = self::aliasFor($name);
			if ($alias !== null) {
				$with[] = $alias;
			}
		}

		return $with;
	}

	/**
	 * Whether a tool name shows in tools/list (#637). Every tool used to be
	 * listed twice, as `agent-brain-<verb>` and `tomatio-<verb>`; now only
	 * the `tomatio-` spelling is listed. The `agent-brain-` spelling stays
	 * registered and callable, so a client or script that still uses it
	 * keeps working.
	 */
	public static function isListedToolName(string $toolName): bool {
		return ! str_starts_with($toolName, str_replace('/', '-', self::CANONICAL_PREFIX));
	}

	/** Artifact share links (Sharing module). */
	public const ARTIFACT_SHARE_CREATE    = 'agent-brain/artifact-share-create';
	public const ARTIFACT_SHARE_REVOKE    = 'agent-brain/artifact-share-revoke';
	public const ARTIFACT_SHARE_LIST      = 'agent-brain/artifact-share-list';
	/** #1441: make a waiting share link or page live. */
	public const ARTIFACT_SHARE_APPROVE   = 'agent-brain/artifact-share-approve';
	/** Anonymous per-day view analytics of an artifact's share pages (#221, Sharing module). */
	public const ARTIFACT_SHARE_ANALYTICS = 'agent-brain/artifact-share-analytics';
	/** #1413 (B335): an artifact promoted to a permanent public page at /{slug} (Sharing module). */
	public const ARTIFACT_PAGE_PUBLISH    = 'agent-brain/artifact-page-publish';
	public const ARTIFACT_PAGE_UPDATE     = 'agent-brain/artifact-page-update';
	public const ARTIFACT_PAGE_UNPUBLISH  = 'agent-brain/artifact-page-unpublish';
	/** #1415 (B334): the brain's outside sources for share pages (Sharing module). */
	public const OUTSIDE_SOURCES_GET      = 'agent-brain/outside-sources-get';
	public const OUTSIDE_SOURCES_SET      = 'agent-brain/outside-sources-set';

	/** The artifact's permanent members address (#219, Sharing module; read-only). */
	public const ARTIFACT_MEMBERS_ADDRESS_GET = 'agent-brain/artifact-members-address-get';

	/** Publish, unpublish and archive (curators only, gated by ab_publish). */
	public const ARTIFACT_PUBLISH        = 'agent-brain/artifact-publish';
	public const ARTIFACT_UNPUBLISH      = 'agent-brain/artifact-unpublish';
	public const ARTIFACT_ARCHIVE        = 'agent-brain/artifact-archive';
	/** HTML artifacts (ART-22): a set of static files with index.html as the entry point. */
	public const ARTIFACT_HTML_PUT       = 'agent-brain/artifact-html-put';
	public const ARTIFACT_HTML_GET       = 'agent-brain/artifact-html-get';
	public const ARTIFACT_HTML_APPROVE   = 'agent-brain/artifact-html-approve';

	/** Version history (#220): one list per artifact covering sections and HTML. */
	public const ARTIFACT_VERSION_LIST     = 'agent-brain/artifact-version-list';
	public const ARTIFACT_VERSION_GET      = 'agent-brain/artifact-version-get';
	public const ARTIFACT_VERSION_COMPARE  = 'agent-brain/artifact-version-compare';
	public const ARTIFACT_VERSION_RESTORE  = 'agent-brain/artifact-version-restore';

	/** Comment threads on an artifact version (ART-28, #168). */
	public const COMMENT_LIST            = 'agent-brain/comment-list';
	public const COMMENT_ADD             = 'agent-brain/comment-add';
	public const COMMENT_REPLY           = 'agent-brain/comment-reply';
	public const COMMENT_RESOLVE         = 'agent-brain/comment-resolve';
	public const COMMENT_CONVERT         = 'agent-brain/comment-convert';

	/** Per-artifact shared data store (ART-23, DataStore module). */
	public const ARTIFACT_STORE_GET      = 'agent-brain/artifact-store-get';
	public const ARTIFACT_STORE_SET      = 'agent-brain/artifact-store-set';
	public const ARTIFACT_STORE_DELETE   = 'agent-brain/artifact-store-delete';
	public const ARTIFACT_STORE_CONFIG   = 'agent-brain/artifact-store-config';
	public const ARTIFACT_STORE_HISTORY  = 'agent-brain/artifact-store-history';
	public const ARTIFACT_STORE_RESTORE  = 'agent-brain/artifact-store-restore';
	public const ARTIFACT_STORE_UNDO_LINK = 'agent-brain/artifact-store-undo-link';

	/** Asset uploads per artifact (Uploads module, ART-27). */
	public const ARTIFACT_UPLOAD_PUT     = 'agent-brain/artifact-upload-put';
	public const ARTIFACT_UPLOAD_LIST    = 'agent-brain/artifact-upload-list';
	public const ARTIFACT_UPLOAD_DELETE  = 'agent-brain/artifact-upload-delete';

	/** Ask a question about an artifact, answered with citations (ART-26, #166). */
	public const ASK                     = 'agent-brain/ask';

	/** Outside source records (PROV-3, #172): register and read where an item came from outside the brain. */
	public const SOURCE_REGISTER         = 'agent-brain/source-register';
	public const SOURCE_GET              = 'agent-brain/source-get';

	/**
	 * PROV-5 (#174): block-level blame — per-block author (actor, via,
	 * client, version, time) carried forward until the block changes.
	 */
	public const SECTION_BLAME           = 'agent-brain/section-blame';
	public const KNOWLEDGE_BLAME         = 'agent-brain/knowledge-blame';

	/** What cites, replaced or was built from an item (B383). */
	public const ITEM_DEPENDENTS         = 'agent-brain/item-dependents-get';

	/** The brain's link back to the team's own app or site (#449, Admin module; ab_manage only). */
	public const BRAIN_APP_LINK_GET      = 'agent-brain/brain-app-link-get';
	public const BRAIN_APP_LINK_SET      = 'agent-brain/brain-app-link-set';

	/** Find artifacts by title: the ones the caller may read, newest first (#627). */
	public const ARTIFACT_LIST           = 'agent-brain/artifact-list';

	/**
	 * The person's TíoDay (#654, DataStore module): read it, and keep its
	 * tasks, in-flight work, done items, decisions and comments current.
	 */
	public const TIODAY_GET              = 'agent-brain/tioday-get';
	public const TIODAY_UNSAVED          = 'agent-brain/tioday-unsaved-get';
	/** B69: the hooks on a person's computer ask for a permission and read the answer. */
	public const TIODAY_PERMISSION_CREATE   = 'agent-brain/tioday-permission-create';
	public const TIODAY_PERMISSION_GET   = 'agent-brain/tioday-permission-get';
	public const TIODAY_TASK             = 'agent-brain/tioday-task';
	public const TIODAY_DONE             = 'agent-brain/tioday-done';
	public const TIODAY_INFLIGHT         = 'agent-brain/tioday-inflight';
	public const TIODAY_DECIDED          = 'agent-brain/tioday-decided';
	public const TIODAY_REPLY            = 'agent-brain/tioday-reply';
	public const TIODAY_RELEASE          = 'agent-brain/tioday-release';

	/** #954: an agent that takes tasks reads its open tasks across every TíoDay. */
	public const TIODAY_ASSIGNED         = 'agent-brain/tioday-assigned';

	/**
	 * #1317 (B61): the person's TíoDay as a card in the chat. The tool
	 * returns a short summary; the page (a resource, McpApps) draws it.
	 */
	public const TIODAY_CARD             = 'agent-brain/tioday-card-get';
	public const TIODAY_CARD_PAGE        = 'agent-brain/tioday-card-page';

	/**
	 * Review in chat (#658, Review module; curators only): read the queue,
	 * decide a suggested fact, close a review request without sharing.
	 */
	public const REVIEW_QUEUE            = 'agent-brain/review-queue';
	public const REVIEW_DECIDE           = 'agent-brain/review-decide';
	public const HANDOFF_DISMISS         = 'agent-brain/handoff-dismiss';

	/** Every per-artifact setting of the artifact screen (#796, Sharing\ArtifactSettings). */
	public const ARTIFACT_SETTINGS_GET   = 'agent-brain/artifact-settings-get';
	public const ARTIFACT_SETTINGS_SET   = 'agent-brain/artifact-settings-set';

	/** The TomaTío manual for any connection (#861, Guide\HelpAbility). */
	public const HELP                    = 'agent-brain/help';

	/** The review page of a section artifact (#886, Sharing\ReviewAbilities). */
	public const ARTIFACT_REVIEW_GET     = 'agent-brain/artifact-review-get';
	public const ARTIFACT_REVIEW_SET     = 'agent-brain/artifact-review-set';

	/** Invite people to one artifact by email (#1367, Sharing\InviteAbilities). */
	public const ARTIFACT_INVITE_CREATE  = 'agent-brain/artifact-invite-create';
	public const ARTIFACT_INVITE_LIST    = 'agent-brain/artifact-invite-list';
	public const ARTIFACT_INVITE_REVOKE  = 'agent-brain/artifact-invite-revoke';

	/**
	 * A team's backlog (#891, Backlog module; note 643 step 1): read it, log
	 * an item into the Inbox, rank (people only), comment, set a status.
	 */
	public const PROJECT_GET             = 'agent-brain/project-get';
	public const PROJECT_LOG             = 'agent-brain/project-log';
	public const PROJECT_RANK            = 'agent-brain/project-rank';
	public const PROJECT_COMMENT         = 'agent-brain/project-comment';
	public const PROJECT_STATUS          = 'agent-brain/project-status';
	/** #985: an item's driver and impact lines (Magic Backlog). */
	public const PROJECT_EDIT            = 'agent-brain/project-edit';
	/** #986: the backlog's release plan (Magic Backlog's Roadmap). */
	public const PROJECT_RELEASE         = 'agent-brain/project-release';
	public const PROJECT_IDEA            = 'agent-brain/project-idea';
	/** #1316: what waits for the calling agent, on TíoDay and the backlog, in one call. */
	public const WAITING_LIST            = 'agent-brain/waiting-list';
	/** #1319: the next fitting backlog item, taken with compare-and-set (the board's "project-next"). */
	public const PROJECT_NEXT            = 'agent-brain/project-next-get';

	/** #987: the brain's extensions (TíoDay, Magic Backlog), for curators and managers. */
	public const EXTENSION_LIST          = 'agent-brain/extension-list';
	public const EXTENSION_ENABLE        = 'agent-brain/extension-enable';
	/** #994: ask for an existing HTML page to run an extension (a person approves in the Review queue). */
	public const EXTENSION_BIND_REQUEST  = 'agent-brain/extension-bind-request';
	/** #994: turn an extension off, roll it back, pin a page (managers who are people). */
	public const EXTENSION_TURN_OFF      = 'agent-brain/extension-turn-off';
	public const EXTENSION_ROLLBACK      = 'agent-brain/extension-rollback';
	public const EXTENSION_PIN           = 'agent-brain/extension-pin';

	/** #990: outside services (Linear, Notion). Status only; never the key. */
	public const INTEGRATION_LIST        = 'agent-brain/integration-list';
	public const INTEGRATION_STATUS      = 'agent-brain/integration-status';

	/**
	 * The master tools (#921, Mcp\MasterAbilities; masters only): see and
	 * set up the brain's agents, their jobs and scopes, and decide agent
	 * proposals.
	 */
	public const AGENT_LIST              = 'agent-brain/agent-list';
	public const AGENT_CREATE            = 'agent-brain/agent-create';
	public const AGENT_UPDATE            = 'agent-brain/agent-update';
	public const SCOPE_CREATE            = 'agent-brain/scope-create';
	public const AGENT_PROPOSAL_DECIDE   = 'agent-brain/agent-proposal-decide';
	/** #1188: give a master agent a proxy policy, or take it away (a person master only, and only while Settings > Onboarding allows proxy agents). */
	public const PROXY_AGENT_SET         = 'agent-brain/proxy-agent-set';
	public const PROXY_AGENT_CLEAR       = 'agent-brain/proxy-agent-clear';
	/** #1188: a proxy agent (or a person naming one) mints a one-use registration key for a child, inside the proxy's ceiling. */
	public const AGENT_REGISTRATION_KEY_CREATE = 'agent-brain/agent-registration-key-create';
	/** #1188: a proxy agent lists its own children's active memories (in scopes it reads), and at the curate tier retires one. */
	public const PROXY_CHILD_MEMORIES       = 'agent-brain/proxy-child-memories';
	public const PROXY_CHILD_MEMORY_RETIRE  = 'agent-brain/proxy-child-memory-retire';
	/** #1188: a proxy agent at the curate tier closes (dismisses) an open handoff one of its own direct children sent. The one review decision a proxy has; it approves and promotes nothing. */
	public const PROXY_CHILD_HANDOFF_DISMISS = 'agent-brain/proxy-child-handoff-dismiss';

	/**
	 * The agent inbox and timers (#1060, AgentInbox module; agents that take
	 * tasks only): claim the pending events as one batch, close them, look
	 * without claiming, register a wake address, and set, list and cancel
	 * follow-ups.
	 */
	public const INBOX_CLAIM             = 'agent-brain/inbox-claim';
	public const INBOX_DONE              = 'agent-brain/inbox-done';
	public const INBOX_PEEK              = 'agent-brain/inbox-peek';
	public const INBOX_WAKE              = 'agent-brain/inbox-wake';
	public const TIMER_SET               = 'agent-brain/timer-set';
	public const TIMER_LIST              = 'agent-brain/timer-list';
	public const TIMER_CANCEL            = 'agent-brain/timer-cancel';

	/**
	 * Voice (#1002, Voice module; opt-in): a writing-style profile per
	 * person and agent, by context and language. Get it before writing for
	 * someone, check a draft against it, learn from samples and edits, set
	 * the readable part, import MYNAH profiles.
	 */
	public const VOICE_GET               = 'agent-brain/voice-get';
	public const VOICE_LIST              = 'agent-brain/voice-list';
	public const VOICE_CHECK             = 'agent-brain/voice-check';
	public const VOICE_LEARN             = 'agent-brain/voice-learn';
	public const VOICE_SET               = 'agent-brain/voice-set';
	public const VOICE_IMPORT            = 'agent-brain/voice-import';

	/** When someone leaves (#850, Identity module; curators and administrators only): list what they own, then hand it over. */
	public const HAND_OVER_LIST          = 'agent-brain/hand-over-list';
	public const HAND_OVER               = 'agent-brain/hand-over';

	/** B228 web clipper (Clipper module): save a page, a selection or a bookmark; is an address saved already. */
	public const CLIP_SAVE               = 'agent-brain/clip-save';
	public const CLIP_LOOKUP             = 'agent-brain/clip-lookup';

	/** #1264 the ledger (Ledger module): your recorded decisions, the proof for one, and the whole-ledger check (audit log viewers only). */
	public const LEDGER_ENTRY_LIST       = 'agent-brain/ledger-entry-list';
	public const LEDGER_PROOF_GET        = 'agent-brain/ledger-proof-get';
	public const LEDGER_CHECK            = 'agent-brain/ledger-check';

	/** #1443 an outside app records a change a person approved there (Ledger\OutsideChanges). */
	public const LEDGER_CHANGE_LOG       = 'agent-brain/ledger-change-log';

	/** #1295 pull request review (PrReview module): the shared brief, report a finding, list the findings. */
	public const PR_BRIEF_GET            = 'agent-brain/pr-brief-get';
	public const PR_FINDING_ADD          = 'agent-brain/pr-finding-add';
	public const PR_FINDING_LIST         = 'agent-brain/pr-finding-list';

	/**
	 * #1328 projects (Projects module): make a project and put scopes in it,
	 * for curators and administrators or their own AI. context-project-*,
	 * since project-* is Magic Backlog's board (#1183 decides any rename).
	 */
	public const CONTEXT_PROJECT_CREATE  = 'agent-brain/context-project-create';
	/**
	 * #1381 the Team page's model (Projects\TeamAccess): who reads and who
	 * writes each project the caller may see. Not on the short tool list:
	 * tool-search finds it.
	 */
	public const TEAM_ACCESS             = 'agent-brain/team-access-get';
	/**
	 * B353 save coverage (Mcp\SaveCoverage): conversations per week and app
	 * that changed something and saved a memory, for audit log viewers.
	 * Not on the short tool list.
	 */
	public const MEMORY_COVERAGE         = 'agent-brain/memory-coverage-get';
	/** #1307 the short tool list (ToolAbilities): find a tool that is not on the list, and run it. */
	public const TOOL_SEARCH             = 'agent-brain/tool-search';
	public const TOOL_RUN                = 'agent-brain/tool-run';
	/** B344: runs a tool that only reads, so a client can let it run without asking. */
	public const TOOL_READ               = 'agent-brain/tool-read';

	/** @var array<int, string> */
	public const ALL = [
		self::CONTEXT_BRIEFING,
		self::MEMORY_SEARCH,
		self::MEMORY_GET,
		self::MEMORY_WRITE,
		self::MEMORY_UPDATE,
		self::MEMORY_DELETE,
		self::KNOWLEDGE_READ,
		self::HANDOFF_REQUEST_REVIEW,
		self::ARTIFACT_CREATE,
		self::ARTIFACT_GET_OUTLINE,
		self::ARTIFACT_REORDER,
		self::SECTION_ASSIGN,
		self::SECTION_CREATE,
		self::SECTION_CLAIM,
		self::SECTION_RELEASE,
		self::SECTION_GET,
		self::SECTION_UPDATE,
		self::SECTION_SUBMIT,
		self::ARTIFACT_COMPILE,
		self::ARTIFACT_SET_OUTLINE,
		self::ARTIFACT_STATUS,
		self::SECTION_REVIEW,
		self::ARTIFACT_ASSEMBLE,
		self::HANDOFF_READ,
		self::ACT_AS,
		self::AGENT_PROPOSE,
		self::ARTIFACT_SHARE_CREATE,
		self::ARTIFACT_SHARE_REVOKE,
		self::ARTIFACT_SHARE_APPROVE,
		self::ARTIFACT_SHARE_LIST,
		self::ARTIFACT_SHARE_ANALYTICS,
		self::ARTIFACT_PAGE_PUBLISH,
		self::ARTIFACT_PAGE_UPDATE,
		self::ARTIFACT_PAGE_UNPUBLISH,
		self::OUTSIDE_SOURCES_GET,
		self::OUTSIDE_SOURCES_SET,
		self::ARTIFACT_MEMBERS_ADDRESS_GET,
		self::ARTIFACT_PUBLISH,
		self::ARTIFACT_UNPUBLISH,
		self::ARTIFACT_ARCHIVE,
		self::ARTIFACT_HTML_PUT,
		self::ARTIFACT_HTML_GET,
		self::ARTIFACT_HTML_APPROVE,
		self::ARTIFACT_VERSION_LIST,
		self::ARTIFACT_VERSION_GET,
		self::ARTIFACT_VERSION_COMPARE,
		self::ARTIFACT_VERSION_RESTORE,
		self::COMMENT_LIST,
		self::COMMENT_ADD,
		self::COMMENT_REPLY,
		self::COMMENT_RESOLVE,
		self::COMMENT_CONVERT,
		self::ARTIFACT_STORE_GET,
		self::ARTIFACT_STORE_SET,
		self::ARTIFACT_STORE_DELETE,
		self::ARTIFACT_STORE_CONFIG,
		self::ARTIFACT_STORE_HISTORY,
		self::ARTIFACT_STORE_RESTORE,
		self::ARTIFACT_STORE_UNDO_LINK,
		self::ARTIFACT_UPLOAD_PUT,
		self::ARTIFACT_UPLOAD_LIST,
		self::ARTIFACT_UPLOAD_DELETE,
		self::ASK,
		self::SOURCE_REGISTER,
		self::SOURCE_GET,
		self::SECTION_BLAME,
		self::KNOWLEDGE_BLAME,
		self::ITEM_DEPENDENTS,
		self::BRAIN_APP_LINK_GET,
		self::BRAIN_APP_LINK_SET,
		self::ARTIFACT_LIST,
		self::TIODAY_GET,
		self::TIODAY_TASK,
		self::TIODAY_DONE,
		self::TIODAY_INFLIGHT,
		self::TIODAY_DECIDED,
		self::TIODAY_REPLY,
		self::TIODAY_RELEASE,
		self::TIODAY_ASSIGNED,
		self::TIODAY_CARD,
		self::REVIEW_QUEUE,
		self::REVIEW_DECIDE,
		self::HANDOFF_DISMISS,
		self::ARTIFACT_SETTINGS_GET,
		self::ARTIFACT_SETTINGS_SET,
		self::HELP,
		self::ARTIFACT_REVIEW_GET,
		self::ARTIFACT_REVIEW_SET,
		self::ARTIFACT_INVITE_CREATE,
		self::ARTIFACT_INVITE_LIST,
		self::ARTIFACT_INVITE_REVOKE,
		self::PROJECT_GET,
		self::PROJECT_LOG,
		self::PROJECT_RANK,
		self::PROJECT_COMMENT,
		self::PROJECT_STATUS,
		self::PROJECT_EDIT,
		self::PROJECT_RELEASE,
		self::PROJECT_IDEA,
		self::PROJECT_NEXT,
		self::WAITING_LIST,
		self::EXTENSION_LIST,
		self::EXTENSION_ENABLE,
		self::EXTENSION_BIND_REQUEST,
		self::EXTENSION_TURN_OFF,
		self::EXTENSION_ROLLBACK,
		self::EXTENSION_PIN,
		self::INTEGRATION_LIST,
		self::INTEGRATION_STATUS,
		self::AGENT_LIST,
		self::AGENT_CREATE,
		self::AGENT_UPDATE,
		self::SCOPE_CREATE,
		self::AGENT_PROPOSAL_DECIDE,
		self::PROXY_AGENT_SET,
		self::PROXY_AGENT_CLEAR,
		self::AGENT_REGISTRATION_KEY_CREATE,
		self::PROXY_CHILD_MEMORIES,
		self::PROXY_CHILD_MEMORY_RETIRE,
		self::PROXY_CHILD_HANDOFF_DISMISS,
		self::INBOX_CLAIM,
		self::INBOX_DONE,
		self::INBOX_PEEK,
		self::INBOX_WAKE,
		self::TIMER_SET,
		self::TIMER_LIST,
		self::TIMER_CANCEL,
		self::VOICE_GET,
		self::VOICE_LIST,
		self::VOICE_CHECK,
		self::VOICE_LEARN,
		self::VOICE_SET,
		self::VOICE_IMPORT,
		self::HAND_OVER_LIST,
		self::HAND_OVER,
		self::CLIP_SAVE,
		self::CLIP_LOOKUP,
		self::LEDGER_ENTRY_LIST,
		self::LEDGER_PROOF_GET,
		self::LEDGER_CHECK,
		self::LEDGER_CHANGE_LOG,
		self::PR_BRIEF_GET,
		self::PR_FINDING_ADD,
		self::PR_FINDING_LIST,
		self::CONTEXT_PROJECT_CREATE,
		self::TEAM_ACCESS,
		self::MEMORY_COVERAGE,
		self::TIODAY_UNSAVED,
		self::TIODAY_PERMISSION_CREATE,
		self::TIODAY_PERMISSION_GET,
		self::TOOL_SEARCH,
		self::TOOL_RUN,
		self::TOOL_READ,
	];

	/**
	 * #1317: the card pages our MCP server serves as resources (MCP Apps,
	 * see McpApps). Resource abilities only: never tools.
	 *
	 * @var array<int, string>
	 */
	public const RESOURCES = [
		self::TIODAY_CARD_PAGE,
	];

	/**
	 * Register an ability under its canonical name and, during the #184
	 * rename alias window, also under its folded `tomatio/` alias — one
	 * ability implementation under two names, so a grant on either spelling
	 * covers the other. Every module's ability registration funnels through
	 * this helper (Mcp\Abilities, Sharing\ShareAbilities,
	 * AgentRegistration\RegistrationAbilities) so no ability misses the alias.
	 * It also adds the people-facing title and the read-only/destructive
	 * hints from ToolHints (#637), so no ability misses those either.
	 *
	 * @param array<string, mixed> $args
	 */
	public static function registerOnce(string $name, array $args): void {
		$args = ToolHints::apply($name, $args);

		if (! function_exists('wp_has_ability') || ! wp_has_ability($name)) {
			wp_register_ability($name, $args);
		}

		$alias = self::aliasFor($name);
		if ($alias !== null && (! function_exists('wp_has_ability') || ! wp_has_ability($alias))) {
			wp_register_ability($alias, $args);
		}
	}

	/** Write abilities per the Wave 3 contract: wrapped in Core\WriteLimiter. */
	public const WRITE_ABILITIES = [
		self::MEMORY_WRITE,
		self::LEDGER_CHANGE_LOG,
		self::MEMORY_UPDATE,
		self::MEMORY_DELETE,
		self::HANDOFF_REQUEST_REVIEW,
		self::ARTIFACT_CREATE,
		self::ARTIFACT_REORDER,
		self::SECTION_ASSIGN,
		self::SECTION_CREATE,
		self::SECTION_CLAIM,
		self::SECTION_RELEASE,
		self::SECTION_UPDATE,
		self::SECTION_SUBMIT,
		self::ARTIFACT_COMPILE,
		self::ARTIFACT_SET_OUTLINE,
		self::SECTION_REVIEW,
		self::ARTIFACT_ASSEMBLE,
		self::AGENT_PROPOSE,
		self::ARTIFACT_SHARE_CREATE,
		self::ARTIFACT_SHARE_REVOKE,
		self::ARTIFACT_SHARE_APPROVE,
		self::ARTIFACT_PAGE_PUBLISH,
		self::ARTIFACT_PAGE_UPDATE,
		self::ARTIFACT_PAGE_UNPUBLISH,
		self::OUTSIDE_SOURCES_SET,
		self::ARTIFACT_PUBLISH,
		self::ARTIFACT_UNPUBLISH,
		self::ARTIFACT_ARCHIVE,
		self::ARTIFACT_HTML_PUT,
		self::ARTIFACT_HTML_APPROVE,
		self::ARTIFACT_VERSION_RESTORE,
		self::COMMENT_ADD,
		self::COMMENT_REPLY,
		self::COMMENT_RESOLVE,
		self::COMMENT_CONVERT,
		self::ARTIFACT_STORE_SET,
		self::ARTIFACT_STORE_DELETE,
		self::ARTIFACT_STORE_CONFIG,
		self::ARTIFACT_STORE_RESTORE,
		self::ARTIFACT_STORE_UNDO_LINK,
		self::ARTIFACT_UPLOAD_PUT,
		self::ARTIFACT_UPLOAD_DELETE,
		self::SOURCE_REGISTER,
		self::BRAIN_APP_LINK_SET,
		self::TIODAY_TASK,
		self::TIODAY_DONE,
		self::TIODAY_INFLIGHT,
		self::TIODAY_DECIDED,
		self::TIODAY_REPLY,
		self::TIODAY_RELEASE,
		self::TIODAY_PERMISSION_CREATE,
		self::REVIEW_DECIDE,
		self::HANDOFF_DISMISS,
		self::ARTIFACT_SETTINGS_SET,
		self::ARTIFACT_REVIEW_SET,
		self::ARTIFACT_INVITE_CREATE,
		self::ARTIFACT_INVITE_REVOKE,
		self::PROJECT_LOG,
		self::PROJECT_RANK,
		self::PROJECT_COMMENT,
		self::PROJECT_STATUS,
		self::PROJECT_EDIT,
		self::PROJECT_RELEASE,
		self::PROJECT_IDEA,
		self::PROJECT_NEXT,
		self::EXTENSION_ENABLE,
		self::EXTENSION_BIND_REQUEST,
		self::EXTENSION_TURN_OFF,
		self::EXTENSION_ROLLBACK,
		self::EXTENSION_PIN,
		self::AGENT_CREATE,
		self::AGENT_UPDATE,
		self::SCOPE_CREATE,
		self::AGENT_PROPOSAL_DECIDE,
		self::PROXY_AGENT_SET,
		self::PROXY_AGENT_CLEAR,
		self::AGENT_REGISTRATION_KEY_CREATE,
		self::PROXY_CHILD_MEMORY_RETIRE,
		self::PROXY_CHILD_HANDOFF_DISMISS,
		self::INBOX_CLAIM,
		self::INBOX_DONE,
		self::INBOX_WAKE,
		self::TIMER_SET,
		self::TIMER_CANCEL,
		self::VOICE_LEARN,
		self::VOICE_SET,
		self::VOICE_IMPORT,
		self::HAND_OVER,
		self::CLIP_SAVE,
		self::PR_FINDING_ADD,
		self::CONTEXT_PROJECT_CREATE,
	];
}
