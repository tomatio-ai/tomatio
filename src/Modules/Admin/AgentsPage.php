<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Admin;

use AgentBrain\Core\Db;
use AgentBrain\Modules\AgentId\AgentIssuer;
use AgentBrain\Modules\AgentId\AgentMeta;
use AgentBrain\Modules\AgentId\ScopeArtifactReaders;
use AgentBrain\Modules\AgentRegistration\AgentActions;
use AgentBrain\Modules\AgentRegistration\AgentNames;
use AgentBrain\Modules\AgentView\Page as AgentViewPage;
use AgentBrain\Modules\ReadLog\Page as ReadLogPage;
use AgentBrain\Modules\Audit\Repository;
use AgentBrain\Modules\Identity\AppPasswords;
use AgentBrain\Modules\Identity\ApprovalGrants;
use AgentBrain\Modules\Identity\AgentHumans;
use AgentBrain\Modules\Identity\Capabilities;
use AgentBrain\Modules\Identity\Scopes;
use AgentBrain\Modules\OAuth\ProfileUi;
use AgentBrain\Modules\OAuth\TokenStore;
use AgentBrain\Modules\Review\InboxItems;
use AgentBrain\Modules\ScopesAdmin\Page as ScopesPage;

/**
 * The Agents page, redesigned in #751 as the Review inbox's list and
 * detail: every ab_agent user on the left (who it works for, its scopes,
 * when it was last seen), the picked agent on the right with what it reads
 * and writes, its ID and its actions. Suspend sits in the detail; the
 * actions that are hard to take back sit under More. "Connected apps" is
 * ProfileUi's OAuth clients list, one chip away. "Add an agent" opens the
 * registration form (AgentRegistration\AdminUi) through the
 * tomatio/agents_page_registrations hook.
 */
final class AgentsPage {

	public const CAPABILITY = Capabilities::CAP_MANAGE;
	public const SLUG       = 'agent-brain-agents';

	public const TAB_AGENTS = 'agents';
	public const TAB_OAUTH  = 'oauth';

	/** The list's views; the default hides suspended and revoked agents. */
	private const VIEWS = ['', AgentMeta::STATUS_SUSPENDED, AgentMeta::STATUS_REVOKED];

	/** Cap on ab_memory rows scanned to resolve each agent's last-seen client. */
	private const CLIENT_SCAN_LIMIT = 500;

	public static function register(): void {
		if (! function_exists('add_action')) {
			return;
		}

		add_action('admin_menu', [self::class, 'addMenu']);
	}

	public static function addMenu(): void {
		if (! function_exists('add_submenu_page')) {
			return;
		}

		add_submenu_page(
			Menu::PARENT,
			__('Agents', 'tomatio'),
			__('Agents', 'tomatio'),
			self::CAPABILITY,
			self::SLUG,
			[self::class, 'render']
		);
	}

	/**
	 * @param array<string, string> $args
	 */
	public static function url(array $args = []): string {
		return add_query_arg(array_merge(['page' => self::SLUG], $args), admin_url('admin.php'));
	}

	public static function render(): void {
		if (! current_user_can(self::CAPABILITY)) {
			wp_die(esc_html__('You do not have permission to view Agents.', 'tomatio'), 403);
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only tab, view and selection, no state change.
		$tab    = isset($_GET['tab']) ? sanitize_key((string) wp_unslash($_GET['tab'])) : self::TAB_AGENTS;
		$tab    = in_array($tab, [self::TAB_AGENTS, self::TAB_OAUTH], true) ? $tab : self::TAB_AGENTS;
		$view   = isset($_GET['view']) ? sanitize_key((string) wp_unslash($_GET['view'])) : '';
		$view   = in_array($view, self::VIEWS, true) ? $view : '';
		$picked = isset($_GET['item']) ? absint(wp_unslash($_GET['item'])) : 0;
		// phpcs:enable

		$rows    = self::agentRows();
		$counts  = array_fill_keys(self::VIEWS, 0);
		$seenDay = 0;
		foreach ($rows as $row) {
			++$counts[self::viewOf($row)];
			$ts       = DateFormat::timestamp((string) $row['last_activity']);
			$seenDay += $ts !== null && $ts > time() - DAY_IN_SECONDS ? 1 : 0;
		}
		$clients = TokenStore::activeClients();

		$working = $counts[''];
		if ($working === 0) {
			$seen = '';
		} elseif ($seenDay >= $working) {
			$seen = __('all seen today', 'tomatio');
		} else {
			/* translators: %s: number of agents */
			$seen = sprintf(__('%s seen today', 'tomatio'), number_format_i18n($seenDay));
		}
		/* translators: %s: number of agents */
		$status = '<b>' . esc_html(sprintf(_n('%s agent', '%s agents', $working, 'tomatio'), number_format_i18n($working))) . '</b>' . ($seen !== '' ? ' · ' . esc_html($seen) : '');

		$about = '<p>' . esc_html__('An agent is a WordPress account with the Agent role that an AI signs in as. It reads and writes only the scopes it was given, and everything it does is in Activity.', 'tomatio') . '</p>'
			. '<p>' . esc_html__('Add an agent creates a registration key: paste the instructions into the AI and it registers itself, with the scopes you picked as its limit. Connected apps are the AI clients a person signed in with OAuth.', 'tomatio') . '</p>';
		$actions = current_user_can(Capabilities::CAP_MANAGE)
			? '<a class="button button-primary" href="#ab-agent-new">' . esc_html__('Add an agent', 'tomatio') . '</a>'
			: '';

		echo '<div class="wrap ab-admin ab-admin-agents">' . Ui::head(__('Agents', 'tomatio'), $status, $actions, $about); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui escapes what it emits.
		echo ScopeArtifactReaders::noticeHtml(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- noticeHtml escapes.

		$chips = [
			['label' => __('Agents', 'tomatio'), 'url' => self::url(), 'count' => $working, 'current' => $tab === self::TAB_AGENTS && $view === ''],
			['label' => __('Connected apps', 'tomatio'), 'url' => self::url(['tab' => self::TAB_OAUTH]), 'count' => count($clients), 'current' => $tab === self::TAB_OAUTH],
			['label' => __('Suspended', 'tomatio'), 'url' => self::url(['view' => AgentMeta::STATUS_SUSPENDED]), 'count' => $counts[AgentMeta::STATUS_SUSPENDED], 'current' => $tab === self::TAB_AGENTS && $view === AgentMeta::STATUS_SUSPENDED],
		];
		if ($counts[AgentMeta::STATUS_REVOKED] > 0) {
			$chips[] = ['label' => __('Revoked', 'tomatio'), 'url' => self::url(['view' => AgentMeta::STATUS_REVOKED]), 'count' => $counts[AgentMeta::STATUS_REVOKED], 'current' => $tab === self::TAB_AGENTS && $view === AgentMeta::STATUS_REVOKED];
		}
		echo '<div class="ab-ui-filters">' . Ui::chips($chips, __('Show', 'tomatio')) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui escapes what it emits.

		\AgentBrain\Core\Hooks::action('agents_page_registrations');

		if ($tab === self::TAB_OAUTH) {
			(new ProfileUi())->renderClientsPage(true);
			echo '</div>';

			return;
		}

		$shown = array_values(array_filter($rows, static fn (array $row): bool => self::viewOf($row) === $view));
		if ($shown === []) {
			if ($view !== '') {
				$empty = EmptyState::html(
					$view === AgentMeta::STATUS_SUSPENDED ? __('No suspended agents', 'tomatio') : __('No revoked agents', 'tomatio'),
					__('Every agent here can sign in and work in its scopes.', 'tomatio'),
					['label' => __('Show the agents', 'tomatio'), 'url' => self::url()]
				);
			} else {
				$empty = EmptyState::html(
					__('No agents yet', 'tomatio'),
					__('An agent is a WordPress account with the Agent role that an AI signs in as. None has been created, so nothing can read or write memory yet.', 'tomatio'),
					['label' => __('Add an agent', 'tomatio'), 'url' => '#ab-agent-new']
				);
			}
			echo $empty . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- EmptyState escapes.

			return;
		}

		$args     = array_filter(['view' => $view]);
		$ids      = array_map(static fn (array $row): int => (int) $row['user_id'], $shown);
		$selected = in_array($picked, $ids, true) ? $picked : $ids[0];
		$list     = '';
		$detail   = '';
		$byId     = [];
		foreach ($rows as $row) {
			$byId[(int) $row['user_id']] = $row;
		}
		foreach ($shown as $row) {
			$list .= Ui::row(self::url($args + ['item' => (string) $row['user_id']]), (string) $row['name'], self::rowMeta($row, $byId), (int) $row['user_id'] === $selected);
			if ((int) $row['user_id'] === $selected) {
				$detail = self::detailHtml($row, self::url($args), $byId);
			}
		}

		echo Ui::split(__('Agents', 'tomatio'), $list, $detail, $picked > 0) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui escapes what it emits.
	}

	/**
	 * Which view lists this agent: suspended and revoked agents have their
	 * own; every other agent (active, pending, without an ID) is in the
	 * default one.
	 *
	 * @param array<string, mixed> $row
	 */
	private static function viewOf(array $row): string {
		$status = (string) $row['agent_status'];

		return in_array($status, [AgentMeta::STATUS_SUSPENDED, AgentMeta::STATUS_REVOKED], true) ? $status : '';
	}

	/**
	 * "Roger's Tío · Marketing, reads Engineering · 12 minutes ago".
	 *
	 * @param array<string, mixed>              $row
	 * @param array<int, array<string, mixed>> $byId Every agent row by user id.
	 */
	private static function rowMeta(array $row, array $byId = []): string {
		$parts = [];
		if ((string) $row['human'] !== '') {
			$first = explode(' ', trim((string) $row['human']))[0];
			/* translators: %s: first name of the person the agent works for. Tío is TomaTío's word for a person's AI agent. */
			$parts[] = esc_html(sprintf(__('%s\'s Tío', 'tomatio'), $first));
		}
		$scopes = self::scopeWords($row);
		if ($scopes !== '') {
			$parts[] = esc_html($scopes);
		}
		// #1188: where the agent sits in a proxy's family.
		$parent = (int) $row['parent_id'];
		if ($parent > 0 && isset($byId[$parent])) {
			/* translators: %s: name of the proxy agent that created this agent. */
			$parts[] = esc_html(sprintf(__('child of %s', 'tomatio'), (string) $byId[$parent]['name']));
		}
		$kids = count((array) $row['child_ids']);
		if ($kids > 0) {
			/* translators: %s: number of agents a proxy agent has. */
			$parts[] = esc_html(sprintf(_n('%s agent', '%s agents', $kids, 'tomatio'), number_format_i18n($kids)));
		}
		$parts[] = (string) $row['last_activity'] !== ''
			? DateFormat::ago((string) $row['last_activity'])
			: esc_html__('never seen', 'tomatio');

		$tag = self::statusTag($row);

		return ($tag !== '' ? $tag . ' ' : '') . implode(' · ', $parts);
	}

	/**
	 * The scopes in a few words: where it writes, then what it only reads.
	 *
	 * @param array<string, mixed> $row
	 */
	private static function scopeWords(array $row): string {
		$write    = (array) $row['write_scopes'];
		$readOnly = array_values(array_diff((array) $row['read_scopes'], $write));
		$words    = implode(', ', $write);
		if ($readOnly !== []) {
			/* translators: %s: comma-separated scope names */
			$reads = sprintf(__('reads %s', 'tomatio'), implode(', ', $readOnly));
			$words = $words !== '' ? $words . ', ' . $reads : $reads;
		}

		return $words;
	}

	/**
	 * A tag for anything other than a working agent with an ID.
	 *
	 * @param array<string, mixed> $row
	 */
	private static function statusTag(array $row): string {
		$status = (string) $row['agent_status'];
		if ($status === AgentMeta::STATUS_REVOKED) {
			return Ui::tag(__('Revoked', 'tomatio'), 'bad');
		}
		if ($status === AgentMeta::STATUS_SUSPENDED) {
			return Ui::tag(__('Suspended', 'tomatio'), 'warn');
		}
		if ((string) $row['fqdn'] === '') {
			return Ui::tag(__('No ID yet', 'tomatio'), 'warn');
		}
		// #1188: computed from the stored expiry, never a stored status.
		if (self::lapsed($row)) {
			return Ui::tag(__('Expired', 'tomatio'), 'bad');
		}

		return $status === AgentMeta::STATUS_PENDING ? Ui::tag(__('Pending', 'tomatio'), 'info') : '';
	}

	/**
	 * Whether a working agent's lifetime has passed. A suspended or revoked
	 * agent shows that status instead.
	 *
	 * @param array<string, mixed> $row
	 */
	private static function lapsed(array $row): bool {
		return in_array((string) $row['agent_status'], [AgentMeta::STATUS_ACTIVE, AgentMeta::STATUS_PENDING], true)
			&& AgentMeta::lapsed((int) $row['expires_at'], time());
	}

	/**
	 * The picked agent: what it is for, what it reads and writes, when it
	 * was last seen, its ID, and its actions.
	 *
	 * @param array<string, mixed>              $row
	 * @param array<int, array<string, mixed>> $byId Every agent row by user id.
	 */
	private static function detailHtml(array $row, string $back, array $byId = []): string {
		$userId = (int) $row['user_id'];
		$status = (string) $row['agent_status'];
		$issued = (string) $row['fqdn'] !== '';
		$dash   = '—';

		$words = [
			AgentMeta::STATUS_ACTIVE    => __('active', 'tomatio'),
			AgentMeta::STATUS_PENDING   => __('pending', 'tomatio'),
			AgentMeta::STATUS_SUSPENDED => __('suspended', 'tomatio'),
			AgentMeta::STATUS_REVOKED   => __('revoked', 'tomatio'),
		];
		/* translators: %s: the agent's state, such as "active" */
		$kicker = sprintf(__('Agent · %s', 'tomatio'), $issued || $status === AgentMeta::STATUS_REVOKED ? ($words[$status] ?? $status) : __('no ID yet', 'tomatio'));
		if ($issued && self::lapsed($row)) {
			$kicker = sprintf(__('Agent · %s', 'tomatio'), __('expired', 'tomatio'));
		}

		// #950: a curator names and describes the agent here; its profile is not needed for that.
		$canRename = current_user_can(Capabilities::CAP_MANAGE) && $status !== AgentMeta::STATUS_REVOKED;
		$body      = '<h2>' . esc_html((string) $row['name']) . '</h2>';
		if ((string) $row['description'] !== '') {
			$body .= '<p>' . esc_html((string) $row['description']) . '</p>';
		} elseif ($canRename) {
			$body .= '<p class="ab-muted"><a href="#ab-agent-rename">' . esc_html__('Add a description', 'tomatio') . '</a>'
				. esc_html__(': people see it when they connect an AI as this agent.', 'tomatio') . '</p>';
		}
		if ($canRename) {
			$body .= AgentNames::form($userId, (string) $row['name'], (string) $row['description']);
			if (\AgentBrain\Modules\AgentId\TaskTakers::takes($userId)) {
				// #954: the address its runtime polls for its open tasks.
				$body .= \AgentBrain\Modules\DataStore\TioDayAssigned::form($userId);
				// B57: where the brain sends a notice when something new waits for it.
				$body .= \AgentBrain\Modules\AgentInbox\WakeForm::form($userId);
			}
		}
		if (! $issued && $status !== AgentMeta::STATUS_REVOKED) {
			$body .= Ui::callout('warn', __('It cannot sign in yet.', 'tomatio'), esc_html__('It needs an agent ID first: Issue ID gives it one.', 'tomatio'));
		}

		$seen = (string) $row['last_activity'] !== '' ? DateFormat::ago((string) $row['last_activity']) : esc_html__('Never', 'tomatio');
		if ((string) $row['connected_client'] !== '') {
			/* translators: %s: name of the AI client, such as "claude-ai" */
			$seen .= esc_html(sprintf(__(', from %s', 'tomatio'), (string) $row['connected_client']));
		}
		$change = current_user_can(Capabilities::CAP_GRANT_SCOPES) || current_user_can(Capabilities::CAP_MANAGE)
			? ' · <a href="' . esc_url(add_query_arg(['page' => ScopesPage::SLUG], admin_url('admin.php'))) . '">' . esc_html__('Change scopes', 'tomatio') . '</a>'
			: '';
		$memories = (int) $row['memories_week'];

		$facts = [
			__('Works for', 'tomatio')  => (string) $row['human'] !== '' ? esc_html((string) $row['human']) : esc_html__('Nobody yet', 'tomatio'),
			__('Reads', 'tomatio')      => esc_html($row['read_scopes'] === [] ? $dash : implode(', ', (array) $row['read_scopes'])),
			__('Writes', 'tomatio')     => esc_html($row['write_scopes'] === [] ? $dash : implode(', ', (array) $row['write_scopes'])) . $change,
			__('Last seen', 'tomatio')  => $seen,
			/* translators: %s: number of memories */
			__('This week', 'tomatio')  => esc_html(sprintf(_n('%s memory written', '%s memories written', $memories, 'tomatio'), number_format_i18n($memories))),
		];
		if ((bool) $row['can_approve']) {
			$facts[__('Approval', 'tomatio')] = esc_html__('May review document sections and assemble documents', 'tomatio');
		}
		$facts[__('Artifacts', 'tomatio')] = ScopeArtifactReaders::enabled($userId)
			? esc_html__('Reads every artifact in its read scopes. Read only: it cannot write, review or approve them.', 'tomatio')
			: esc_html__('Only the artifacts it leads, owns or reviews.', 'tomatio');
		if (\AgentBrain\Modules\Identity\MasterRole::isMasterAgent($userId)) {
			$facts[__('Master', 'tomatio')] = esc_html__('A master agent: may propose agents, add scopes, and give or take away its own scopes over MCP', 'tomatio');
		}
		// #1188: the proxy that made this agent. Read as stored, whatever the setting says.
		$parentId = (int) $row['parent_id'];
		if ($parentId > 0) {
			$facts[__('Proxy agent', 'tomatio')] = isset($byId[$parentId])
				? '<a href="' . esc_url(self::linkTo($byId[$parentId])) . '">' . esc_html((string) $byId[$parentId]['name']) . '</a>'
				/* translators: %d: user id of an agent account that no longer exists or is no longer an agent. */
				: esc_html(sprintf(__('Agent #%d (removed)', 'tomatio'), $parentId));
		}
		$facts[__('App passwords', 'tomatio')] = esc_html(number_format_i18n((int) $row['app_password_count']));
		$facts[__('ID', 'tomatio')]            = $issued ? '<code>' . esc_html((string) $row['fqdn']) . '</code>' : esc_html__('None yet', 'tomatio');
		if ($issued) {
			/* translators: 1: who issued the ID, 2: when */
			$facts[__('Issued', 'tomatio')] = sprintf(esc_html__('by %1$s, %2$s', 'tomatio'), esc_html((string) $row['issued_by'] !== '' ? (string) $row['issued_by'] : $dash), DateFormat::html((string) $row['issued_at'], $dash));
		}
		if ((int) $row['expires_at'] > 0) {
			$expiry = gmdate('Y-m-d H:i:s', (int) $row['expires_at']);
			$facts[__('Expires', 'tomatio')] = self::lapsed($row)
				/* translators: %s: date the agent expired */
				? sprintf(esc_html__('Expired on %s', 'tomatio'), DateFormat::html($expiry, $dash))
				: DateFormat::html($expiry, $dash);
		}
		$facts[__('Login', 'tomatio')] = esc_html((string) $row['login']) . ' · <a href="' . esc_url((string) $row['edit_link']) . '">' . esc_html__('Edit profile', 'tomatio') . '</a>';
		$body .= Ui::facts($facts);
		$body .= self::childrenHtml($row, $byId, $status);
		if (current_user_can(Capabilities::CAP_MANAGE) && $status !== AgentMeta::STATUS_REVOKED) {
			$body .= '<p>' . esc_html__('Reads every artifact in its read scopes', 'tomatio') . ' ' . ScopeArtifactReaders::toggleForm($userId, 'agent') . '</p>';
		}

		$actions = '';
		if ($status !== AgentMeta::STATUS_REVOKED && class_exists(AgentViewPage::class)) {
			$actions .= '<a class="button button-primary" href="' . esc_url(AgentViewPage::urlFor($userId)) . '">' . esc_html__('See what it sees', 'tomatio') . '</a>';
		}
		// #1532: its reads stay listed after it is revoked, for the request to delete copies.
		if (current_user_can(Capabilities::CAP_MANAGE) && class_exists(ReadLogPage::class)) {
			$actions .= '<a class="button" href="' . esc_url(ReadLogPage::urlFor($userId)) . '">' . esc_html__('What it read', 'tomatio') . '</a>';
			$actions .= '<a class="button" href="' . esc_url(ReadLogPage::urlFor($userId, ['show' => 'limits'])) . '">' . esc_html__('Limits', 'tomatio') . '</a>';
		}
		if (current_user_can(Capabilities::CAP_MANAGE) && $status !== AgentMeta::STATUS_REVOKED) {
			if (! $issued) {
				$actions .= AgentActions::buttonForm($userId, AgentActions::OP_ISSUE, 'button button-primary');
			}
			$ops   = AgentActions::availableOps($status);
			$more  = AgentActions::buttonForm($userId, AgentActions::approvalOp($userId), 'button');
			if (\AgentBrain\Modules\Identity\MasterRole::isPersonMaster(get_current_user_id())) {
				$more .= AgentActions::buttonForm($userId, AgentActions::masterOp($userId), 'button');
			}
			$more .= in_array(AgentActions::OP_PASSWORDS, $ops, true) ? AgentActions::buttonForm($userId, AgentActions::OP_PASSWORDS, 'button') : '';
			// #850: when the agent leaves, move what it owns and revoke its access in one step.
			if (\AgentBrain\Modules\Identity\HandOver::canHandOver(get_current_user_id())) {
				$more .= '<a class="button" href="' . esc_url(HandOverPage::url($userId)) . '">' . esc_html__('Hand over…', 'tomatio') . '</a>';
			}
			foreach (AgentActions::lifetimeOps($status, (int) $row['expires_at']) as $lifetimeOp) {
				$more .= AgentActions::buttonForm($userId, $lifetimeOp, 'button');
			}
			$more .= in_array(AgentActions::OP_REVOKE, $ops, true) ? AgentActions::buttonForm($userId, AgentActions::OP_REVOKE, 'button button-link-delete') : '';
			$actions .= '<span class="ab-ui-spacer"></span>'
				. '<details class="ab-ui-menu"><summary class="button">' . esc_html__('More', 'tomatio') . '</summary><div class="ab-ui-menu-list">' . $more . '</div></details>';
			foreach ([AgentActions::OP_SUSPEND, AgentActions::OP_REACTIVATE] as $op) {
				$actions .= in_array($op, $ops, true) ? AgentActions::buttonForm($userId, $op, 'button') : '';
			}
			if (AgentActions::cascadeOffered($userId, $status)) {
				$actions .= AgentActions::buttonForm($userId, AgentActions::OP_SUSPEND_CASCADE, 'button');
			}
		}

		return Ui::detail($kicker, $body, $actions, $back);
	}

	/**
	 * The link to an agent's own detail, in the view that lists it: a
	 * suspended or revoked agent is only in its own view.
	 *
	 * @param array<string, mixed> $row
	 */
	private static function linkTo(array $row): string {
		return self::url(array_filter(['view' => self::viewOf($row)]) + ['item' => (string) (int) $row['user_id']]);
	}

	/**
	 * A proxy's agents, one line each: name, class, status and expiry. One
	 * level only: an agent that has a parent lists none (depth is 1).
	 *
	 * @param array<string, mixed>              $row
	 * @param array<int, array<string, mixed>> $byId
	 */
	private static function childrenHtml(array $row, array $byId, string $status): string {
		$items = '';
		foreach ((array) $row['child_ids'] as $childId) {
			$child = $byId[(int) $childId] ?? null;
			if ($child === null) {
				continue;
			}
			$childStatus = (string) $child['agent_status'];
			if (self::lapsed($child)) {
				$word = __('expired', 'tomatio');
			} else {
				$word = [
					AgentMeta::STATUS_ACTIVE    => __('active', 'tomatio'),
					AgentMeta::STATUS_PENDING   => __('pending', 'tomatio'),
					AgentMeta::STATUS_SUSPENDED => __('suspended', 'tomatio'),
					AgentMeta::STATUS_REVOKED   => __('revoked', 'tomatio'),
				][$childStatus] ?? $childStatus;
			}
			$expiry = (int) $child['expires_at'] > 0 ? DateFormat::html(gmdate('Y-m-d H:i:s', (int) $child['expires_at']), '—') : '—';
			$items .= '<li><a href="' . esc_url(self::linkTo($child)) . '">' . esc_html((string) $child['name']) . '</a>'
				. ' · ' . esc_html((string) $child['class'] !== '' ? (string) $child['class'] : '—')
				. ' · ' . esc_html($word)
				. ' · ' . $expiry . '</li>';
		}
		if ($items === '') {
			return '';
		}

		$hint = current_user_can(Capabilities::CAP_MANAGE) && AgentActions::cascadeOffered((int) $row['user_id'], $status)
			? '<p class="ab-muted">' . esc_html__('Suspend with its agents also suspends the live ones listed here.', 'tomatio') . '</p>'
			: '';

		return '<div class="ab-agent-children"><h3>' . esc_html__('Its agents', 'tomatio') . '</h3><ul>' . $items . '</ul>' . $hint . '</div>';
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	private static function agentRows(): array {
		if (! function_exists('get_users')) {
			return [];
		}

		$users = get_users(['role' => Capabilities::ROLE_AGENT, 'orderby' => 'display_name', 'order' => 'ASC']);
		if ($users === []) {
			return [];
		}

		$scopes       = new Scopes();
		$appPasswords = new AppPasswords();
		$grants       = new ApprovalGrants();
		$userIds      = array_map(static fn (\WP_User $user): int => (int) $user->ID, $users);
		$lastActivity = self::lastActivityByActor($userIds);
		$lastClients  = self::lastClientByAgent($userIds);
		$week         = self::memoriesSince($userIds, gmdate('Y-m-d H:i:s', time() - WEEK_IN_SECONDS));

		// #1188: read every agent's meta in one query, so the parent link and class below cost none.
		update_meta_cache('user', $userIds);
		$parents = [];
		foreach ($userIds as $userId) {
			$parent           = AgentMeta::parentOf($userId);
			$parents[$userId] = $parent === $userId ? 0 : $parent;
		}
		// Two levels at most (depth is 1): an agent that has a parent lists no children.
		$children = [];
		foreach ($parents as $userId => $parent) {
			if ($parent > 0 && isset($parents[$parent]) && $parents[$parent] === 0) {
				$children[$parent][] = $userId;
			}
		}

		$rows = [];
		foreach ($users as $user) {
			$rows[] = [
				'user_id'            => (int) $user->ID,
				'name'               => InboxItems::who((int) $user->ID)['name'],
				'description'        => trim((string) $user->description),
				'login'              => $user->user_login,
				'edit_link'          => get_edit_user_link($user->ID),
				'fqdn'               => (string) AgentIssuer::fqdnFor((int) $user->ID),
				'agent_status'       => AgentIssuer::statusOf((int) $user->ID) ?? AgentMeta::STATUS_ACTIVE,
				'expires_at'         => AgentMeta::expiresAt((int) $user->ID),
				'issued_by'          => AgentIssuer::issuedInfo((int) $user->ID)['by'],
				'issued_at'          => AgentIssuer::issuedInfo((int) $user->ID)['at'],
				'human'              => AgentHumans::nameFor((int) $user->ID) ?? '',
				'read_scopes'        => self::scopeTermNames($scopes->readScopeIds((int) $user->ID)),
				'write_scopes'       => self::scopeTermNames($scopes->writeScopeIds((int) $user->ID)),
				'app_password_count' => count($appPasswords->listForUser((int) $user->ID)),
				'can_approve'        => $grants->hasGrant((int) $user->ID),
				'last_activity'      => $lastActivity[(int) $user->ID] ?? '',
				'connected_client'   => $lastClients[(int) $user->ID] ?? '',
				'memories_week'      => $week[(int) $user->ID] ?? 0,
				'parent_id'          => $parents[(int) $user->ID],
				'child_ids'          => $children[(int) $user->ID] ?? [],
				'class'              => (string) get_user_meta((int) $user->ID, AgentMeta::CLASS_NAME, true),
			];
		}

		return $rows;
	}

	/**
	 * @param int[] $scopeIds
	 * @return array<int, string>
	 */
	private static function scopeTermNames(array $scopeIds): array {
		if ($scopeIds === [] || ! function_exists('get_term')) {
			return [];
		}

		$names = [];
		foreach ($scopeIds as $scopeId) {
			$term = get_term($scopeId, Scopes::TAXONOMY);
			if ($term instanceof \WP_Term) {
				$names[] = $term->name;
			}
		}

		return $names;
	}

	/**
	 * Most recent audit ts per actor id, bounded to the given user id list
	 * via the indexed actor_event key and a hard row cap.
	 *
	 * @param int[] $userIds
	 * @return array<int, string>
	 */
	private static function lastActivityByActor(array $userIds): array {
		if ($userIds === []) {
			return [];
		}

		$placeholders = implode(',', array_fill(0, count($userIds), '%d'));
		$sql          = 'SELECT actor_id, MAX(ts) AS last_ts FROM ' . Repository::tableName()
			. " WHERE actor_id IN ({$placeholders}) GROUP BY actor_id";

		$rows = Db::getResults($sql, $userIds);

		$map = [];
		foreach ($rows as $row) {
			$map[(int) $row['actor_id']] = (string) $row['last_ts'];
		}

		return $map;
	}

	/**
	 * Last non-null `client` value written to ab_memory per agent id,
	 * bounded by an explicit row cap on the underlying scan.
	 *
	 * @param int[] $userIds
	 * @return array<int, string>
	 */
	private static function lastClientByAgent(array $userIds): array {
		if ($userIds === []) {
			return [];
		}

		$table        = Db::table('memory');
		$placeholders = implode(',', array_fill(0, count($userIds), '%d'));
		$sql          = "SELECT agent_id, client, created FROM {$table} "
			. "WHERE agent_id IN ({$placeholders}) AND client IS NOT NULL "
			. 'ORDER BY created DESC LIMIT %d';

		$params   = $userIds;
		$params[] = self::CLIENT_SCAN_LIMIT;

		$rows = Db::getResults($sql, $params);

		$map = [];
		foreach ($rows as $row) {
			$agentId = (int) ($row['agent_id'] ?? 0);
			if ($agentId > 0 && ! isset($map[$agentId])) {
				$map[$agentId] = (string) ($row['client'] ?? '');
			}
		}

		return $map;
	}

	/**
	 * Memories each agent wrote since a UTC time.
	 *
	 * @param int[] $userIds
	 * @return array<int, int>
	 */
	private static function memoriesSince(array $userIds, string $since): array {
		if ($userIds === []) {
			return [];
		}

		$table        = Db::table('memory');
		$placeholders = implode(',', array_fill(0, count($userIds), '%d'));
		$sql          = "SELECT agent_id, COUNT(*) AS n FROM {$table} WHERE agent_id IN ({$placeholders}) AND created >= %s GROUP BY agent_id";

		$params   = $userIds;
		$params[] = $since;

		$map = [];
		foreach (Db::getResults($sql, $params) as $row) {
			$map[(int) $row['agent_id']] = (int) $row['n'];
		}

		return $map;
	}
}
