<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Mcp;

use AgentBrain\Core\AuthorizedBy;
use AgentBrain\Modules\Admin\BrandIcon;
use AgentBrain\Modules\DataStore\TioDay;
use AgentBrain\Modules\Identity\Scopes;
use AgentBrain\Modules\Provenance\ScopeGuard;
use AgentBrain\Modules\Review\Doctrines;
use AgentBrain\Modules\Review\ReviewChat;
use WP\McpSchema\Record\InitializeResult;
use WP\McpSchema\Schema;
use WP\McpSchema\Schemas;
use AgentBrain\Modules\Voice\Access;

/**
 * Who this MCP server is, for clients that display it: the MCP 2025-11-25
 * `serverInfo` fields `title`, `websiteUrl` and `icons`, which the adapter
 * leaves empty. Without them a client such as claude.ai has only the server
 * name ("agent-brain-mcp") and no icon to show for the connector.
 *
 *  - title: the brand name (`tomatio/brand_name`, default the site title).
 *  - websiteUrl: the site's home page (the brain's public home page on a
 *    dedicated site).
 *  - description: what this brain is for (Settings > Onboarding), or a
 *    short default from the brand name (#778).
 *  - icons: the Site Icon's files that exist, with their true sizes
 *    (#1332), else the brain's monogram from ConnectorIcon (#778; never
 *    TomaTío's mark, since the connector is the team's brain);
 *    `tomatio/mcp_icons` can replace the list.
 *
 *  server/discover carries the same fields in its `_meta` serverInfo
 *  (#1332, AdapterBridge::decorateDiscover()). ChatGPT shows none of
 *  them as the app's icon (tested 2 Dec 2026): each person uploads one
 *  on the app, so the Connect page hands one over (ConnectorIcon).
 *
 *  - instructions, first: what this brain is and when to use it (#580).
 *    An AI app with many connectors picks one per question from what each
 *    says about itself; with only tool names to go on, Claude searched
 *    every other connector and never called the brain. So the instructions
 *    open with the brain's purpose (Settings > Onboarding, "What this brain
 *    is for", or a default from the brand name), the scopes this connection
 *    can read, and when to call context-briefing. Hosts and the demo can
 *    replace it with `tomatio/mcp_instructions_intro` ( string $intro,
 *    int $userId ); an empty string leaves it out.
 *
 *  - instructions, next: projects (#1328, Projects\Guide): the projects
 *    the caller is on and to pass project, or that the brain has none and
 *    how one is made.
 *
 *  - instructions, next: when the person behind the connection has a
 *    TíoDay this connection may keep, a few lines on keeping it current
 *    with the tioday tools (#654, DataStore\TioDay::instructions()).
 *    Nothing when there is none.
 *
 *  - instructions, next: when the person behind the connection is a
 *    curator and suggested facts or review requests are waiting, one
 *    paragraph on reviewing them in chat (#658, Review\ReviewChat::
 *    instructions()). Nothing otherwise.
 *
 *  - instructions, then: the tool-list lifecycle contract (#250). The effective
 *    tool list is recomputed per request from the caller's live
 *    permissions, but the stateless HTTP transport has no outbound channel,
 *    so the server cannot push `notifications/tools/list_changed` and
 *    truthfully keeps `capabilities.tools.listChanged` at false. The only
 *    way a connected client learns about a mid-session change (a role or
 *    lead grant, a settings toggle such as `ab_agent_create_enabled`, a
 *    deploy that changes the tool surface) is a reconnect — a fresh
 *    `initialize`/`tools/list` — so the initialize instructions say exactly
 *    that, and promise that a re-listed tool is always callable.
 */
final class ServerIdentity {

	/** Settings > Onboarding: one line on what this brain is for. */
	public const OPTION_PURPOSE = 'agent_brain_purpose';
	public const PURPOSE_MAX    = 300;

	/** Scope names listed in the intro, at most. */
	private const INTRO_SCOPES = 12;

	public static function register(): void {
		if (! function_exists('add_filter')) {
			return;
		}

		add_filter('mcp_adapter_initialize_response', [self::class, 'decorate'], 10, 3);
	}

	/**
	 * `mcp_adapter_initialize_response`: adapter 0.7 passes an exact schema
	 * record and the schema it was built with; the decorated result is
	 * rebuilt through that schema (2025-11-25 when the caller passes none).
	 *
	 * @param mixed $result
	 * @param mixed $server
	 * @param mixed $schema
	 * @return mixed
	 */
	public static function decorate($result, $server, $schema = null) {
		if (! $result instanceof InitializeResult || ! is_object($server) || ! method_exists($server, 'get_server_id') || $server->get_server_id() !== AdapterBridge::SERVER_ID) {
			return $result;
		}

		$data = json_decode((string) wp_json_encode($result), true);
		if (! is_array($data)) {
			return $result;
		}

		$info = is_array($data['serverInfo'] ?? null) ? $data['serverInfo'] : [];

		$data['serverInfo']   = self::serverInfo() + $info;
		$data['instructions'] = self::instructions(is_string($data['instructions'] ?? null) ? $data['instructions'] : '', get_current_user_id());

		$schema = $schema instanceof Schema ? $schema : Schemas::create()->forVersion(Schemas::V2025_11_25);

		return $schema->fromArray(InitializeResult::class, $data);
	}

	/**
	 * The server instructions for $userId's connection: the intro, the
	 * logging rule, TíoDay and review notes, then $base (the adapter's
	 * server description) and the tool-list note. Initialize carries them
	 * for legacy clients and server/discover for MCP 2026-07-28 clients
	 * (#948, AdapterBridge::decorateDiscover()).
	 */
	public static function instructions(string $base, int $userId): string {
		// #1197: a guest's AI gets guest instructions only.
		if ($userId > 0 && \AgentBrain\Modules\Guests\Gate::isGuest($userId)) {
			return \AgentBrain\Modules\Guests\GuestAsk::instructions($userId);
		}
		if (trim($base) !== '') {
			$base .= ' ';
		}
		$intro   = self::intro($userId);
		$logging = self::logging($userId);
		$intro   = $intro !== '' && $logging !== '' ? $intro . "\n\n" . $logging : $intro . $logging;
		// #1328: projects, right after the intro and the save rule. A host
		// that drops the intro (an empty filter) drops this with it.
		$projects = $intro !== '' ? self::projects() : '';
		$intro    = $projects !== '' ? $intro . "\n\n" . $projects : $intro;
		$tioday  = TioDay::instructions();
		// #1136: every connection that can read a board keeps it current.
		$board   = \AgentBrain\Modules\Backlog\Waiting::briefing();
		$tioday  = $board !== '' ? ($tioday !== '' ? $tioday . "\n\n" . $board : $board) : $tioday;
		$review  = ReviewChat::instructions();

		return ($intro !== '' ? $intro . "\n\n" : '') . ($tioday !== '' ? $tioday . "\n\n" : '') . ($review !== '' ? $review . "\n\n" : '') . $base . self::TOOL_LIST_INSTRUCTIONS;
	}

	/**
	 * What initialize's serverInfo and server/discover's
	 * `_meta["io.modelcontextprotocol/serverInfo"]` say about this brain
	 * beside its name and version (#1332, AdapterBridge::decorateDiscover()).
	 *
	 * @return array{title:string, description:string, websiteUrl:string, icons:array<int, array<string, mixed>>}
	 */
	public static function serverInfo(): array {
		return [
			'title'       => self::brandName(),
			'description' => self::description(),
			'websiteUrl'  => home_url('/'),
			'icons'       => self::icons(),
		];
	}

	/**
	 * #1328: what the AI is told about projects (Projects\Guide): which ones
	 * it is on and to pass project, or that projects exist and how to make
	 * one. '' without the Projects module.
	 */
	public static function projects(): string {
		if (! class_exists(\AgentBrain\Modules\Projects\Guide::class)) {
			return '';
		}
		$caller = \AgentBrain\Modules\Projects\Abilities::caller();

		return \AgentBrain\Modules\Projects\Guide::instructions($caller, TioDay::person(), \AgentBrain\Modules\Projects\Abilities::mayCreate());
	}

	public static function brandName(): string {
		return BrandIcon::name();
	}

	/**
	 * One line on what this brain is, for serverInfo and the Connect page:
	 * what the team wrote it is for, or a default from the brand name.
	 */
	public static function description(): string {
		$purpose = self::purpose();

		/* translators: %s: the brain's name. */
		return $purpose !== '' ? $purpose : sprintf(__('%s: shared memory, decisions, knowledge and documents. A TomaTío brain.', 'tomatio'), self::brandName());
	}

	/** What this brain is for, as the team wrote it (one line), or ''. */
	public static function purpose(): string {
		$purpose = get_option(self::OPTION_PURPOSE, '');

		return is_string($purpose) ? trim($purpose) : '';
	}

	public static function savePurpose(string $purpose): void {
		$purpose = trim((string) preg_replace('/\s+/u', ' ', sanitize_text_field($purpose)));
		if (function_exists('mb_substr')) {
			$purpose = mb_substr($purpose, 0, self::PURPOSE_MAX);
		}

		update_option(self::OPTION_PURPOSE, $purpose, false);
	}

	/**
	 * The opening of the initialize instructions for $userId's connection:
	 * what this brain is, the scopes it can read, and when to use it (#580).
	 */
	public static function intro(int $userId): string {
		$name    = self::brandName();
		$purpose = self::purpose();
		/* translators: %s: the brain's name. */
		$text = $purpose !== '' ? $purpose : sprintf(__('%s is this team\'s TomaTío brain: its shared memory, decisions, knowledge and documents.', 'tomatio'), $name);
		/* translators: %s: the brain's name. */
		$text .= ' ' . sprintf(__('Use this connector whenever the user asks about %s, this team, its projects, people or past decisions, or about anything that may have been saved here: call context-briefing first, then memory-search.', 'tomatio'), $name);
		// B346: an app with its own chat search answered "what did we do this
		// morning?" from past chats and never asked the brain; most work runs
		// in other apps and sessions, so it is recorded only here.
		// Only a connection that may read the person's TíoDay hears of it.
		$hasDay = TioDay::check([], false) === true;
		$text  .= ' ' . __('When the user asks what was done, decided or is under way (today, this morning, yesterday, this week, or on a project), or for the status of some work, look here before your own past chats: much of the work happens in other apps and sessions and is recorded only here.', 'tomatio');
		$text  .= ' ' . ($hasDay
			? __('Read the person\'s TíoDay with tioday-get (date picks another day) and the team\'s backlog with project-get, then search past chats if you still need to.', 'tomatio')
			: __('Read the team\'s backlog with project-get and search with memory-search, then search past chats if you still need to.', 'tomatio'));

		$scopes = self::scopeNames($userId);
		if ($scopes !== []) {
			/* translators: %s: comma-separated scope names. */
			$text .= ' ' . sprintf(__('Scopes you can read: %s.', 'tomatio'), implode(', ', $scopes));
		}

		// #1307: say so when this connection's tool list is the short one.
		if ($userId > 0 && $userId === (int) get_current_user_id() && AdapterBridge::currentListIsShort()) {
			$text .= ' ' . ToolList::note();
		}

		$filtered = \AgentBrain\Core\Hooks::filter('mcp_instructions_intro', $text, $userId);

		return is_string($filtered) ? trim($filtered) : $text;
	}

	/**
	 * For a connection that can write: project context is saved without
	 * being asked (T199 covered only finished work; #977 widens it to
	 * open questions, ideas, plans and agreements), worded so a later
	 * search finds it, with sensitive matters sent to the connection's
	 * private scope by name, and (#886) documents for review come with
	 * their review page. Empty for read-only connections.
	 */
	public static function logging(int $userId): string {
		$writable = $userId > 0 ? (new Scopes())->writeScopeIds($userId) : [];
		if ($writable === []) {
			return '';
		}

		$text = __('Save as you go: whenever the conversation touches this brain\'s work (its projects, people, plans, money, customers or tools), save what someone would want to find later with memory-write before you finish your reply, even if nobody asked. Not only finished work and decisions (a merge, release or fix, with the issue or pull request number and who decided), but also open questions, ideas, options weighed, plans, agreements and concerns, saying it is still open when nothing was decided. One memory per topic, saved again only when it changes, with search_keys holding the words people will search for later (the plain name of the thing, and how it could be described, such as redesign, cleanup or rename). Skip small talk and anything unrelated to this brain.', 'tomatio');

		$private = self::privateScope($userId, $writable);
		if ($private > 0) {
			$term = get_term($private, Scopes::TAXONOMY);
			$name = $term instanceof \WP_Term ? html_entity_decode($term->name, ENT_QUOTES, 'UTF-8') : '';
			/* translators: 1: scope name, 2: scope id. */
			$text .= ' ' . sprintf(__('Personal or sensitive matters (pay, money between people, contracts, legal, health) go to %1$s (scope_id %2$d), which only the person you work for and their own agents can read; never to a shared scope.', 'tomatio'), $name !== '' ? $name : __('the private scope', 'tomatio'), $private);
		} else {
			$text .= ' ' . __('Personal or sensitive matters (pay, money between people, contracts, legal, health) never go to a shared scope: every scope you can write to is shared, so ask the person where to keep them first.', 'tomatio');
		}

		// #1364: a personal-memory server in the same chat takes the person's own life.
		$text .= ' ' . Doctrines::personalMemoryElsewhere();

		// B343: a change of state is never left unsaved, and an unconfirmed one says so.
		$text .= ' ' . __('A change of state is always saved, with its date, in the turn it happens: something shipped, was released, deployed, merged, fixed, cancelled or decided, even when the work itself was saved earlier. When it is done but nobody has confirmed it (a fix not checked, a release not verified), pass pending to memory-write with what still has to be confirmed; close it with memory-update (pending: "") once it is confirmed or turned out wrong.', 'tomatio');

		// B345: a lesson learnt the hard way reaches the team, not one computer.
		$text .= ' ' . __('Save the traps you hit as well: when something took more than one attempt (a failing build or test, a wrong assumption, a quirk of a tool or environment), save the trap and the way out once it works, in a scope the team reads (the project\'s shared scope when you work in a project) rather than your private one, with the repository or tool name in search_keys, so the next person\'s AI avoids it. Keep it in the brain, not only in your app\'s own memory files.', 'tomatio');

		// #1192, B355: what a memory_due line in a tool answer means. It
		// rides on tool answers, so a chat that never calls the brain only
		// hears the save rule above.
		$text .= ' ' . __('The brain counts what you change and read: when a tool answer carries memory_due, nothing has been saved for a while. After changes, write the memory before you go on; after a conversation that only read and talked, it asks once whether anything is worth keeping, so save it if something is.', 'tomatio');

		// B356: nobody is there at the end of an unattended run to ask for the save.
		$text .= ' ' . __('A run that nobody watches (a scheduled task, a session started by another session) saves what it did and found with memory-write before it ends.', 'tomatio');

		return $text . ' ' . self::reviewPages();
	}

	/**
	 * The first of $writable that only the person behind the connection
	 * (AuthorizedBy, else the caller), the caller and that person's own
	 * agents can read, by the same test ScopeGuard uses to let a person
	 * clear their own holds (#958). 0 when every writable scope is shared.
	 *
	 * @param int[] $writable
	 */
	public static function privateScope(int $userId, array $writable): int {
		$person  = AuthorizedBy::id() > 0 ? AuthorizedBy::id() : $userId;
		$readers = ScopeGuard::readerMap();
		$own     = ScopeGuard::ownAgents($person);

		foreach ($writable as $scopeId) {
			$scopeId = (int) $scopeId;
			if (($readers[$scopeId] ?? []) !== [] && (ScopeGuard::selfReview([$scopeId], $readers, $person, $userId, $own) || Access::isPrivateTo($scopeId, $person))) {
				return $scopeId;
			}
		}

		return 0;
	}

	/**
	 * #886: a document written for review (a design note, plan or
	 * proposal) gets a review page; the agent writing it fills in what the
	 * page leads with. Part of the write connections' instructions.
	 */
	public static function reviewPages(): string {
		return __('Documents for review: when you write a section artifact for someone to review (a design note, a plan, a proposal), also write its review page with artifact-review-set before you ask: a one-paragraph summary in plain words, each open decision with your recommendation, the alternative and the section it belongs to, and a visual (an HTML artifact with a diagram) when one helps. Link the review_url that section-submit and artifact-review-set return, never a wp-admin address. After the person reviews, read their answers with artifact-review-get and act on them.', 'tomatio');
	}

	/** @return array<int, string> */
	private static function scopeNames(int $userId): array {
		if ($userId <= 0) {
			return [];
		}

		$names = [];
		foreach (array_slice((new Scopes())->readScopeIds($userId), 0, self::INTRO_SCOPES) as $scopeId) {
			$term = get_term($scopeId, Scopes::TAXONOMY);
			if ($term instanceof \WP_Term) {
				$names[] = html_entity_decode($term->name, ENT_QUOTES, 'UTF-8');
			}
		}

		return $names;
	}

	/**
	 * Appended to the initialize `instructions` (#250): the effective tool
	 * list tracks the connection's permissions, cannot be pushed over the
	 * stateless HTTP transport, and a reconnect is the refresh mechanism.
	 * Kept as one constant so tests pin the exact wording clients see.
	 */
	private const TOOL_LIST_INSTRUCTIONS = 'The advertised tool list reflects your current permissions and is recomputed on every request. It changes when a curator grants or revokes a role or lead, when a setting such as agent artifact creation is toggled, or when the brain is updated. This server has no channel to push list changes, so reconnect (or issue a fresh tools/list after reconnecting) to refresh it: every tool tools/list advertises is callable for your current permissions, and a tool you cannot use answers with an explanation instead of disappearing.';

	/** The first (largest) icon's address, to download for an app's own icon field. */
	public static function iconUrl(): string {
		$icons = self::icons();

		return isset($icons[0]) ? $icons[0]['src'] : '';
	}

	/**
	 * The Site Icon when one is set, else the brain's monogram; largest
	 * first. `tomatio/mcp_icons` can replace the list.
	 *
	 * @return array<int, array{src:string, mimeType?:string, sizes?:string[]}>
	 */
	public static function icons(): array {
		$icons = has_site_icon() ? self::siteIcons() : [];
		if ($icons === []) {
			$icons = ConnectorIcon::icons();
		}

		$filtered = \AgentBrain\Core\Hooks::filter('mcp_icons', $icons);

		return is_array($filtered) ? array_values($filtered) : $icons;
	}

	/**
	 * #1332: the Site Icon's files that really exist, each with its true
	 * `sizes`: the uploaded image and WordPress's 512 and 192 px crops when
	 * it made them. get_site_icon_url(192) hands back the next larger crop
	 * (300 px) when there is no 192 one, so asking for a size is not proof.
	 *
	 * @return array<int, array{src:string, mimeType?:string, sizes?:string[]}>
	 */
	public static function siteIcons(): array {
		$id = (int) get_option('site_icon');
		if ($id <= 0) {
			return [];
		}

		$found = [];
		foreach (['full', 'site_icon-512', 'site_icon-192'] as $size) {
			$src = wp_get_attachment_image_src($id, $size);
			if (! is_array($src) || $src[0] === '') {
				continue;
			}
			$width  = (int) $src[1];
			$height = (int) $src[2];
			// A crop WordPress did not make falls back to another file.
			if ($size !== 'full' && $src[3] !== true) {
				continue;
			}
			if (isset($found[$src[0]])) {
				continue;
			}

			$type = wp_check_filetype((string) wp_parse_url($src[0], PHP_URL_PATH));

			$found[$src[0]] = [
				'width' => $width,
				'icon'  => array_filter([
					'src'      => $src[0],
					'mimeType' => is_string($type['type']) ? $type['type'] : null,
					'sizes'    => $width > 0 && $height > 0 ? [$width . 'x' . $height] : null,
				]),
			];
		}

		uasort($found, static fn (array $a, array $b): int => $b['width'] <=> $a['width']);

		return array_values(array_map(static fn (array $row): array => $row['icon'], $found));
	}
}
