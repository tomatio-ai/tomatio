<?php

declare(strict_types=1);

namespace AgentBrain\Modules\ReadLog;

use AgentBrain\Modules\Admin\AgentsPage;
use AgentBrain\Modules\Admin\DateFormat;
use AgentBrain\Modules\Admin\Menu;
use AgentBrain\Modules\Admin\MenuGroups;
use AgentBrain\Modules\Admin\Ui;
use AgentBrain\Modules\AgentId\AgentIssuer;
use AgentBrain\Modules\AgentId\AgentMeta;
use AgentBrain\Modules\Identity\Capabilities;
use AgentBrain\Modules\Identity\Scopes;
use AgentBrain\Modules\Sensitivity\Ceiling;
use AgentBrain\Modules\Sensitivity\Marks;
use AgentBrain\Modules\Sensitivity\Page as SensitivePage;

/**
 * TomaTío > Agents > an agent > What it read (#1532): one agent's reads,
 * newest first, filtered by date and scope, with a CSV download of the
 * same rows and the retention setting.
 *
 * Capability: ab_manage. The search text an agent typed is shown, and
 * written to the CSV, only for an administrator: it can name people and
 * matters from scopes a curator does not read. Everyone else who manages
 * the brain sees that a search was made, not its words.
 *
 * Nothing here links to, or shows, the content of an item: the log holds
 * ids only, and a person opens an item where they are allowed to read it.
 */
final class Page {

	public const SLUG        = 'tomatio-read-log';
	public const CAPABILITY  = Capabilities::CAP_MANAGE;
	public const ACTION_CSV  = 'tomatio_read_log_csv';
	public const ACTION_SAVE = 'tomatio_read_log_retention';
	public const ACTION_LIMITS = 'tomatio_agent_limits';

	private const PER_PAGE = 50;

	/** Rows one CSV download holds at most. */
	public const CSV_MAX = 5000;

	public static function register(): void {
		if (! function_exists('add_action')) {
			return;
		}

		add_action('admin_menu', [self::class, 'addPage']);
		add_action('admin_menu', [self::class, 'hideRow'], 1000);
		add_action('admin_post_' . self::ACTION_CSV, [self::class, 'downloadCsv']);
		add_action('admin_post_' . self::ACTION_SAVE, [self::class, 'saveRetention']);
		add_action('admin_post_' . self::ACTION_LIMITS, [self::class, 'saveLimits']);
	}

	public static function addPage(): void {
		$label = __('What it read', 'tomatio');
		$hook  = add_submenu_page(Menu::PARENT, $label, $label, self::CAPABILITY, self::SLUG, [self::class, 'render']);
		if (is_string($hook) && $hook !== '') {
			// Without a visible menu row WordPress cannot find the page's title.
			add_action('load-' . $hook, static function () use ($label): void {
				$GLOBALS['title'] = $label; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the title of our own hidden page.
			});
		}
	}

	/** The page is reached from an agent, never from the menu. */
	public static function hideRow(): void {
		global $submenu;

		if (! isset($submenu[Menu::PARENT]) || ! is_array($submenu[Menu::PARENT])) {
			return;
		}

		foreach ($submenu[Menu::PARENT] as $i => $item) {
			if ((string) ($item[2] ?? '') === self::SLUG) {
				$submenu[Menu::PARENT][$i][4] = trim((string) ($item[4] ?? '') . ' ' . MenuGroups::HIDDEN_CLASS); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- our own row.
			}
		}
	}

	/**
	 * @param array<string, string|int> $args
	 */
	public static function urlFor(int $agentId, array $args = []): string {
		return add_query_arg(['page' => self::SLUG, 'agent' => $agentId] + $args, admin_url('admin.php'));
	}

	/** Whether the person may see the words of a search. */
	public static function seesQueries(): bool {
		return current_user_can('manage_options');
	}

	/**
	 * @return array{from:string, to:string, scope:int}
	 */
	private static function readFilters(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filtering, no state change.
		$day = static function (string $key): string {
			$value = isset($_GET[$key]) ? sanitize_text_field(wp_unslash((string) $_GET[$key])) : '';

			return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : '';
		};

		$filters = ['from' => $day('from'), 'to' => $day('to'), 'scope' => isset($_GET['scope']) ? absint(wp_unslash($_GET['scope'])) : 0];
		// phpcs:enable

		return $filters;
	}

	private static function agent(int $agentId): ?\WP_User {
		$user = $agentId > 0 ? get_userdata($agentId) : false;

		return $user instanceof \WP_User && in_array(Capabilities::ROLE_AGENT, (array) $user->roles, true) ? $user : null;
	}

	public static function render(): void {
		if (! current_user_can(self::CAPABILITY)) {
			wp_die(esc_html__('You do not have permission to see what an agent read.', 'tomatio'), 403);
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only selection and paging, no state change.
		$agentId = isset($_GET['agent']) ? absint(wp_unslash($_GET['agent'])) : 0;
		$paged   = isset($_GET['paged']) ? max(1, absint(wp_unslash($_GET['paged']))) : 1;
		$show    = isset($_GET['show']) ? sanitize_key(wp_unslash((string) $_GET['show'])) : '';
		$saved   = isset($_GET['saved']);
		// phpcs:enable
		$agent   = self::agent($agentId);
		$agents  = admin_url('admin.php?page=' . AgentsPage::SLUG);

		if ($agent === null) {
			echo '<div class="wrap ab-admin ab-admin-read-log">' . Ui::head(__('What it read', 'tomatio')) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui escapes what it emits.
				. '<p class="ab-empty">' . esc_html__('Pick an agent on the Agents page, then choose What it read.', 'tomatio') . '</p>'
				. '<p><a class="button" href="' . esc_url($agents) . '">' . esc_html__('Agents', 'tomatio') . '</a></p></div>';

			return;
		}

		$filters = self::readFilters();
		$total   = Repository::countForAgent($agentId, $filters);
		$pages   = max(1, (int) ceil($total / self::PER_PAGE));
		$paged   = min($paged, $pages);
		$days    = Cron::days();

		/* translators: %s: agent name */
		$status = sprintf(esc_html__('What %s read', 'tomatio'), '<b>' . esc_html($agent->display_name) . '</b>');
		$about  = '<p>' . esc_html__('Every read this agent made: the tool, what it searched for, the scopes it touched and the ids of the items it was given. The log holds ids and search text only, never the content of an item.', 'tomatio') . '</p>'
			/* translators: %s: number of days */
			. '<p>' . esc_html(sprintf(_n('Reads are kept for %s day.', 'Reads are kept for %s days.', $days, 'tomatio'), number_format_i18n($days))) . ' '
			. esc_html__('An agent that was given an item may have kept a copy: revoking it stops new reads, not what it already holds.', 'tomatio') . '</p>';

		echo '<div class="wrap ab-admin ab-admin-read-log">' . Ui::head(__('What it read', 'tomatio'), $status, '', $about); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui escapes what it emits.
		if ($saved) {
			echo Ui::callout('ok', __('Saved.', 'tomatio')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui escapes what it emits.
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a message, no state change.
		if (isset($_GET['refused'])) {
			echo Ui::callout('bad', __('Not saved.', 'tomatio'), esc_html__('Pick an end date after today, and check that the agent is not revoked.', 'tomatio')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui escapes what it emits.
		}

		echo self::afterAccessEnds($agentId); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.

		$chips = [
			['label' => __('Reads', 'tomatio'), 'url' => self::urlFor($agentId), 'count' => Repository::countForAgent($agentId, []), 'current' => $show !== 'items' && $show !== 'limits'],
			['label' => __('Items it was given', 'tomatio'), 'url' => self::urlFor($agentId, ['show' => 'items']), 'current' => $show === 'items'],
			['label' => __('Limits', 'tomatio'), 'url' => self::urlFor($agentId, ['show' => 'limits']), 'current' => $show === 'limits'],
		];
		echo Ui::chips($chips, __('Views', 'tomatio')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui escapes what it emits.

		if ($show === 'limits') {
			echo self::limitsForm($agentId); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
		} elseif ($show === 'items') {
			echo self::itemsHtml($agentId); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
		} else {
			echo self::filterForm($agentId, $filters); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
			if ($total === 0) {
				echo '<p class="ab-empty">' . esc_html__('No reads match. An agent that has not connected since this log began has none.', 'tomatio') . '</p>';
			} else {
				echo self::tableHtml(Repository::forAgent($agentId, $filters, self::PER_PAGE, ($paged - 1) * self::PER_PAGE)); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
				echo self::pagination($agentId, $filters, $paged, $pages); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
			}
		}

		if ($show !== 'limits' && current_user_can('manage_options')) {
			echo self::retentionForm($agentId, $days); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
		}
		echo '<p><a href="' . esc_url(AgentsPage::url(['item' => (string) $agentId])) . '">&larr; ' . esc_html__('Back to the agent', 'tomatio') . '</a></p></div>';
	}

	/**
	 * @param array{from:string, to:string, scope:int} $filters
	 */
	private static function filterForm(int $agentId, array $filters): string {
		$out  = '<form method="get" class="ab-ui-filters">'
			. '<input type="hidden" name="page" value="' . esc_attr(self::SLUG) . '" />'
			. '<input type="hidden" name="agent" value="' . esc_attr((string) $agentId) . '" />';
		$out .= '<label for="ab-read-from">' . esc_html__('From', 'tomatio') . '</label> <input type="date" id="ab-read-from" name="from" value="' . esc_attr($filters['from']) . '" /> ';
		$out .= '<label for="ab-read-to">' . esc_html__('To', 'tomatio') . '</label> <input type="date" id="ab-read-to" name="to" value="' . esc_attr($filters['to']) . '" /> ';
		$out .= '<label class="screen-reader-text" for="ab-read-scope">' . esc_html__('Scope', 'tomatio') . '</label>'
			. '<select id="ab-read-scope" name="scope"><option value="0">' . esc_html__('Every scope', 'tomatio') . '</option>';
		foreach (self::scopeNames() as $id => $name) {
			$out .= '<option value="' . esc_attr((string) $id) . '"' . selected($filters['scope'], $id, false) . '>' . esc_html($name) . '</option>';
		}
		$out .= '</select> <button type="submit" class="button">' . esc_html__('Filter', 'tomatio') . '</button> ';

		$csv = wp_nonce_url(
			add_query_arg(array_filter(['action' => self::ACTION_CSV, 'agent' => $agentId, 'from' => $filters['from'], 'to' => $filters['to'], 'scope' => $filters['scope'] > 0 ? $filters['scope'] : '']), admin_url('admin-post.php')),
			self::ACTION_CSV . '_' . $agentId
		);

		return $out . '<a class="button" href="' . esc_url($csv) . '">' . esc_html__('Download CSV', 'tomatio') . '</a></form>';
	}

	/**
	 * Every scope of the brain by id. A read may have touched a scope the
	 * agent no longer reads, so the filter lists all of them.
	 *
	 * @return array<int, string>
	 */
	private static function scopeNames(): array {
		static $names = null;
		if (is_array($names)) {
			return $names;
		}

		$names = [];
		$terms = get_terms(['taxonomy' => Scopes::TAXONOMY, 'hide_empty' => false]);
		foreach (is_array($terms) ? $terms : [] as $term) {
			if ($term instanceof \WP_Term) {
				$names[(int) $term->term_id] = $term->name;
			}
		}
		asort($names, SORT_NATURAL | SORT_FLAG_CASE);

		return $names;
	}

	/**
	 * @param int[] $scopeIds
	 */
	private static function scopeWords(array $scopeIds): string {
		$names = self::scopeNames();
		$out   = [];
		foreach ($scopeIds as $id) {
			/* translators: %d: id of a scope that no longer exists */
			$out[] = $names[$id] ?? sprintf(__('Scope %d (removed)', 'tomatio'), $id);
		}

		return implode(', ', $out);
	}

	/** The tool as people read it: "memory-search", without the namespace. */
	public static function toolWord(string $tool): string {
		$slash = strrpos($tool, '/');

		return $slash === false ? $tool : substr($tool, $slash + 1);
	}

	/**
	 * @param array<int, array<string, mixed>> $rows
	 */
	private static function tableHtml(array $rows): string {
		$sees = self::seesQueries();
		$out  = '<table class="widefat striped ab-read-log"><thead><tr>'
			. '<th scope="col">' . esc_html__('When', 'tomatio') . '</th>'
			. '<th scope="col">' . esc_html__('Tool', 'tomatio') . '</th>'
			. '<th scope="col">' . esc_html__('Searched for', 'tomatio') . '</th>'
			. '<th scope="col">' . esc_html__('Scopes', 'tomatio') . '</th>'
			. '<th scope="col">' . esc_html__('Items', 'tomatio') . '</th>'
			. '<th scope="col">' . esc_html__('Through', 'tomatio') . '</th>'
			. '</tr></thead><tbody>';

		foreach ($rows as $row) {
			$items = Repository::unpackItems((string) ($row['items'] ?? ''));
			$query = (string) ($row['query'] ?? '');
			if ($query === '') {
				$queryHtml = '<span class="ab-muted">—</span>';
			} elseif ($sees) {
				$queryHtml = esc_html($query);
			} else {
				$queryHtml = '<span class="ab-muted">' . esc_html__('Hidden: an administrator can see it', 'tomatio') . '</span>';
			}

			$shown     = array_slice($items, 0, 12);
			$itemsHtml = $items === []
				? '<span class="ab-muted">' . esc_html__('Nothing returned', 'tomatio') . '</span>'
				: '<code>' . implode('</code> <code>', array_map('esc_html', $shown)) . '</code>'
					/* translators: %s: number of further items */
					. (count($items) > count($shown) ? ' ' . esc_html(sprintf(__('and %s more (in the CSV)', 'tomatio'), number_format_i18n(count($items) - count($shown)))) : '');
			$depth = (string) $row['depth'] === Repository::DEPTH_FULL ? Ui::tag(__('whole item', 'tomatio'), 'warn') : Ui::tag(__('excerpts', 'tomatio'));

			$through = trim((string) ($row['client'] ?? ''));
			$conn    = trim((string) ($row['conn'] ?? ''));
			$through = $through !== '' && $conn !== '' ? $through . ' · ' . $conn : $through . $conn;

			$out .= '<tr><td>' . DateFormat::html((string) $row['ts'], '—') . '</td>'
				. '<td><code>' . esc_html(self::toolWord((string) $row['tool'])) . '</code> ' . $depth . '</td>'
				. '<td>' . $queryHtml . '</td>'
				. '<td>' . esc_html(self::scopeWords(Repository::unpackScopes((string) $row['scopes']))) . '</td>'
				. '<td>' . $itemsHtml . '</td>'
				. '<td>' . esc_html($through !== '' ? $through : '—') . '</td></tr>';
		}

		return $out . '</tbody></table>';
	}

	/**
	 * Every item the agent was given: what to ask its vendor to delete.
	 */
	private static function itemsHtml(int $agentId): string {
		$items = Repository::itemsForAgent($agentId);
		if ($items === []) {
			return '<p class="ab-empty">' . esc_html__('This agent was given nothing yet.', 'tomatio') . '</p>';
		}

		$out = '<p>' . esc_html__('Each item this agent was given, most read first. When you revoke the agent, this is the list to send its vendor with a request to delete their copies.', 'tomatio') . '</p>'
			. '<table class="widefat striped ab-read-log"><thead><tr>'
			. '<th scope="col">' . esc_html__('Item', 'tomatio') . '</th>'
			. '<th scope="col">' . esc_html__('Times read', 'tomatio') . '</th>'
			. '<th scope="col">' . esc_html__('Last read', 'tomatio') . '</th>'
			. '<th scope="col">' . esc_html__('It got', 'tomatio') . '</th>'
			. '</tr></thead><tbody>';
		foreach (array_slice($items, 0, 2000, true) as $item => $facts) {
			$out .= '<tr><td><code>' . esc_html((string) $item) . '</code></td>'
				. '<td>' . esc_html(number_format_i18n($facts['reads'])) . '</td>'
				. '<td>' . DateFormat::html($facts['last'], '—') . '</td>'
				. '<td>' . ($facts['full'] ? Ui::tag(__('whole item', 'tomatio'), 'warn') : Ui::tag(__('excerpts', 'tomatio'))) . '</td></tr>';
		}

		return $out . '</tbody></table>';
	}

	/**
	 * @param array{from:string, to:string, scope:int} $filters
	 */
	private static function pagination(int $agentId, array $filters, int $paged, int $pages): string {
		if ($pages < 2) {
			return '';
		}

		$args = array_filter(['from' => $filters['from'], 'to' => $filters['to'], 'scope' => $filters['scope'] > 0 ? $filters['scope'] : '']);
		$out  = '<p class="ab-ui-pages">';
		if ($paged > 1) {
			$out .= '<a class="button" href="' . esc_url(self::urlFor($agentId, $args + ['paged' => $paged - 1])) . '">' . esc_html__('Newer', 'tomatio') . '</a> ';
		}
		/* translators: 1: current page, 2: number of pages */
		$out .= esc_html(sprintf(__('Page %1$s of %2$s', 'tomatio'), number_format_i18n($paged), number_format_i18n($pages)));
		if ($paged < $pages) {
			$out .= ' <a class="button" href="' . esc_url(self::urlFor($agentId, $args + ['paged' => $paged + 1])) . '">' . esc_html__('Older', 'tomatio') . '</a>';
		}

		return $out . '</p>';
	}

	/**
	 * #1539: what to do once an agent's access has ended (suspended,
	 * revoked or past its end date): the brain stops new reads, the copies
	 * the agent already took are with its vendor.
	 */
	private static function afterAccessEnds(int $agentId): string {
		$status = AgentIssuer::statusOf($agentId) ?? AgentMeta::STATUS_ACTIVE;
		$lapsed = AgentMeta::isExpired($agentId);
		if ($status === AgentMeta::STATUS_ACTIVE && ! $lapsed) {
			return '';
		}

		$counts = self::givenCounts(Repository::itemsForAgent($agentId));
		$left   = class_exists('\WP_Application_Passwords') ? count((array) \WP_Application_Passwords::get_user_application_passwords($agentId)) : 0;
		$steps  = [];
		/* translators: 1: number of items read whole, 2: number of items seen as excerpts */
		$steps[] = esc_html(sprintf(__('It was given %1$s items whole and excerpts of %2$s more while this log was kept.', 'tomatio'), number_format_i18n($counts['whole']), number_format_i18n($counts['excerpts'])))
			. ' <a href="' . esc_url(self::urlFor($agentId, ['show' => 'items'])) . '">' . esc_html__('See the items', 'tomatio') . '</a>';
		$steps[] = esc_html__('Download the CSV and ask the assistant\'s vendor to delete its copies of these items. The brain cannot delete what an assistant kept.', 'tomatio')
			. ' <a href="' . esc_url(self::csvUrl($agentId)) . '">' . esc_html__('Download CSV', 'tomatio') . '</a>';
		$steps[] = $status === AgentMeta::STATUS_REVOKED
			? esc_html__('It is revoked: its sign-ins are refused for good.', 'tomatio')
			: esc_html__('It is refused for now and can be let back in. Revoke it on the Agents page if it should never return.', 'tomatio');
		$steps[] = $left > 0
			/* translators: %s: number of application passwords */
			? esc_html(sprintf(_n('It still has %s application password. Revoke app passwords on the Agents page.', 'It still has %s application passwords. Revoke app passwords on the Agents page.', $left, 'tomatio'), number_format_i18n($left)))
			: esc_html__('It has no application passwords left.', 'tomatio');
		$steps[] = esc_html__('Remove the connection in the assistant\'s own settings too, so it stops trying.', 'tomatio');

		return '<div class="ab-ui-callout ab-ui-callout--warn" role="status" id="ab-read-log-after"><span class="ab-ui-dot" aria-hidden="true"></span><div><strong>'
			. esc_html__('This agent\'s access has ended. What to do next:', 'tomatio') . '</strong><ol><li>' . implode('</li><li>', $steps) . '</li></ol></div></div>';
	}

	/**
	 * @param array<string, array{reads:int, last:string, full:bool}> $items
	 * @return array{whole:int, excerpts:int}
	 */
	public static function givenCounts(array $items): array {
		$whole = count(array_filter($items, static fn (array $item): bool => $item['full']));

		return ['whole' => $whole, 'excerpts' => count($items) - $whole];
	}

	private static function csvUrl(int $agentId): string {
		return wp_nonce_url(admin_url('admin-post.php?action=' . self::ACTION_CSV . '&agent=' . $agentId), self::ACTION_CSV . '_' . $agentId);
	}

	/** #1539: the day access ends, excerpts only and whole items a day, for one agent. */
	private static function limitsForm(int $agentId): string {
		$expires  = AgentMeta::expiresAt($agentId);
		$excerpts = Limits::excerptsOnly($agentId);
		$daily    = Limits::daily($agentId);
		$ceiling  = Ceiling::on($agentId);
		$revoked  = AgentIssuer::statusOf($agentId) === AgentMeta::STATUS_REVOKED;

		$ends = '<input type="date" id="ab-limits-ends" name="ends" min="' . esc_attr(gmdate('Y-m-d', time() + DAY_IN_SECONDS)) . '" value="' . esc_attr($expires > 0 ? gmdate('Y-m-d', $expires) : '') . '"' . disabled($revoked, true, false) . ' />';
		$only = '<label for="ab-limits-excerpts"><input type="checkbox" id="ab-limits-excerpts" name="excerpts" value="1"' . checked($excerpts, true, false) . ' /> ' . esc_html__('Excerpts only', 'tomatio') . '</label>';
		$cap  = '<input type="number" id="ab-limits-daily" name="daily" min="0" max="' . esc_attr((string) Limits::DAILY_MAX) . '" step="1" class="small-text" value="' . esc_attr((string) $daily) . '" />';

		$none = '<label for="ab-limits-sensitive"><input type="checkbox" id="ab-limits-sensitive" name="no_sensitive" value="1"' . checked($ceiling, true, false) . ' /> ' . esc_html__('No sensitive items', 'tomatio') . '</label>';
		/* translators: %s: number of items marked sensitive */
		$marked = sprintf(_n('%s item is marked sensitive', '%s items are marked sensitive', Marks::count(), 'tomatio'), number_format_i18n(Marks::count()));

		/* translators: %s: number of whole-item reads today */
		$used = sprintf(_n('%s whole-item read today', '%s whole-item reads today', Limits::usedToday($agentId), 'tomatio'), number_format_i18n(Limits::usedToday($agentId)));

		return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" id="ab-read-log-limits">'
			. '<input type="hidden" name="action" value="' . esc_attr(self::ACTION_LIMITS) . '" />'
			. '<input type="hidden" name="agent" value="' . esc_attr((string) $agentId) . '" />'
			. wp_nonce_field(self::ACTION_LIMITS . '_' . $agentId, '_wpnonce', true, false)
			. '<p>' . esc_html__('For an assistant from another vendor: give it less, for a set time. These limits are for this agent only.', 'tomatio') . '</p>'
			. Ui::setting(
				__('Access ends on', 'tomatio'),
				$expires > 0 ? esc_html(wp_date(get_option('date_format'), $expires)) : esc_html__('No end date', 'tomatio'),
				$ends,
				'ab-limits-ends',
				'<p>' . esc_html__('After the end of that day (UTC) the agent is refused, as if suspended, until someone extends or removes the date. Leave empty for no end date.', 'tomatio') . '</p>'
			)
			. Ui::setting(
				__('What a search gives it', 'tomatio'),
				$excerpts ? esc_html__('Excerpts only', 'tomatio') : esc_html__('Whole items', 'tomatio'),
				$only,
				'ab-limits-excerpts',
				/* translators: %s: number of characters */
				'<p>' . esc_html(sprintf(__('With excerpts only, searches, lists and the briefing give it ids, titles and the first %s characters of each item. To get a whole item it must read that one item, and each such read is in the list as a whole item.', 'tomatio'), number_format_i18n(Excerpts::LENGTH))) . '</p>'
			)
			. Ui::setting(
				__('Whole items a day', 'tomatio'),
				($daily > 0 ? esc_html(number_format_i18n($daily)) : esc_html__('No limit', 'tomatio')) . ' · ' . esc_html($used),
				$cap,
				'ab-limits-daily',
				'<p>' . esc_html__('The most reads a day that give it whole items. The next one is refused until midnight UTC. 0 means no limit.', 'tomatio') . '</p>'
			)
			. Ui::setting(
				__('Sensitive items', 'tomatio'),
				($ceiling ? esc_html__('It never gets them', 'tomatio') : esc_html__('It gets them like any other item', 'tomatio')) . ' · ' . esc_html($marked),
				$none,
				'ab-limits-sensitive',
				'<p>' . esc_html__('With this on, the agent never gets an item marked sensitive, whatever scopes it holds: searches, lists and the briefing leave it out, and a read that names it is refused. A mark hides what is marked, not everything you would call sensitive.', 'tomatio')
				. (current_user_can(SensitivePage::CAPABILITY) ? ' <a href="' . esc_url(SensitivePage::url()) . '">' . esc_html__('See and change what is marked', 'tomatio') . '</a>' : '') . '</p>'
			)
			. '<p><button type="submit" class="button button-primary">' . esc_html__('Save limits', 'tomatio') . '</button></p>'
			. '</form>';
	}

	public static function saveLimits(): void {
		$agentId = isset($_POST['agent']) ? absint(wp_unslash($_POST['agent'])) : 0;
		if (! current_user_can(self::CAPABILITY)) {
			wp_die(esc_html__('You do not have permission to limit an agent.', 'tomatio'), 403);
		}
		check_admin_referer(self::ACTION_LIMITS . '_' . $agentId);

		$actor  = get_current_user_id();
		$result = Limits::set($actor, $agentId, ! empty($_POST['excerpts']), isset($_POST['daily']) ? absint(wp_unslash($_POST['daily'])) : 0);
		if (! is_wp_error($result)) {
			$result = Ceiling::set($actor, $agentId, ! empty($_POST['no_sensitive']));
		}

		$ends   = isset($_POST['ends']) ? sanitize_text_field(wp_unslash((string) $_POST['ends'])) : null;
		$issuer = new AgentIssuer();
		if (! is_wp_error($result) && $ends !== null) {
			$until = preg_match('/^\d{4}-\d{2}-\d{2}$/', $ends) === 1 ? (int) strtotime($ends . ' 23:59:59 UTC') : 0;
			if ($until > 0) {
				$result = $issuer->setExpiry($agentId, $until, $actor);
			} elseif ($ends === '' && AgentMeta::expiresAt($agentId) > 0) {
				$result = $issuer->clearExpiry($agentId, $actor);
			}
		}

		wp_safe_redirect(self::urlFor($agentId, ['show' => 'limits'] + (is_wp_error($result) ? ['refused' => $result->get_error_code()] : ['saved' => 1])));
		exit;
	}

	private static function retentionForm(int $agentId, int $days): string {
		$control = '<input type="number" min="1" max="' . esc_attr((string) Cron::MAX_RETENTION_DAYS) . '" step="1" id="ab-read-log-days" name="days" value="' . esc_attr((string) $days) . '" class="small-text" /> '
			. '<button type="submit" class="button" name="ab_read_log_save" value="1">' . esc_html__('Save', 'tomatio') . '</button>';

		return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
			. '<input type="hidden" name="action" value="' . esc_attr(self::ACTION_SAVE) . '" />'
			. '<input type="hidden" name="agent" value="' . esc_attr((string) $agentId) . '" />'
			. wp_nonce_field(self::ACTION_SAVE, '_wpnonce', true, false)
			. Ui::setting(
				__('Keep reads for (days)', 'tomatio'),
				/* translators: %s: number of days */
				esc_html(sprintf(_n('%s day, for every agent', '%s days, for every agent', $days, 'tomatio'), number_format_i18n($days))),
				$control,
				'ab-read-log-days',
				'<p>' . esc_html__('Older reads are removed once a day. This setting is for the whole brain, not only this agent.', 'tomatio') . '</p>'
			)
			. '</form>';
	}

	public static function saveRetention(): void {
		if (! current_user_can('manage_options')) {
			wp_die(esc_html__('Only an administrator can change how long reads are kept.', 'tomatio'), 403);
		}
		check_admin_referer(self::ACTION_SAVE);

		$days = isset($_POST['days']) ? absint(wp_unslash($_POST['days'])) : 0;
		if ($days >= 1 && $days <= Cron::MAX_RETENTION_DAYS) {
			$before = Cron::days();
			update_option(Cron::OPTION_RETENTION_DAYS, $days, false);
			if ($before !== $days) {
				\AgentBrain\Core\Hooks::action('audit', [
					'actor_id'    => get_current_user_id(),
					'event'       => 'read_log.retention',
					'status'      => 'ok',
					'object_type' => 'setting',
					'object_id'   => Cron::OPTION_RETENTION_DAYS,
					'meta'        => ['from' => $before, 'to' => $days],
				]);
			}
		}

		$agentId = isset($_POST['agent']) ? absint(wp_unslash($_POST['agent'])) : 0;
		wp_safe_redirect(self::urlFor($agentId, ['saved' => 1]));
		exit;
	}

	/**
	 * A cell a spreadsheet will not run as a formula: one that starts with
	 * =, +, - or @ (or a tab or return) gets a leading apostrophe.
	 */
	public static function csvCell(string $value): string {
		return $value !== '' && strpbrk($value[0], "=+-@\t\r") !== false ? "'" . $value : $value;
	}

	/**
	 * The CSV of one agent's reads under the given filters.
	 *
	 * @param array{from?:string, to?:string, scope?:int} $filters
	 */
	public static function csv(int $agentId, array $filters, bool $withQueries): string {
		$stream = fopen('php://temp', 'r+');
		if ($stream === false) {
			return '';
		}

		$head = ['time_utc', 'tool', 'got', 'scope_ids', 'scopes', 'returned', 'items', 'client', 'connection', 'acting_for'];
		if ($withQueries) {
			array_splice($head, 3, 0, ['searched_for']);
		}
		fputcsv($stream, $head, ',', '"', '');

		foreach (Repository::forAgent($agentId, $filters, self::CSV_MAX) as $row) {
			$scopeIds = Repository::unpackScopes((string) $row['scopes']);
			$via      = (int) $row['via_id'] > 0 ? get_userdata((int) $row['via_id']) : false;
			$line     = [
				(string) $row['ts'],
				(string) $row['tool'],
				(string) $row['depth'] === Repository::DEPTH_FULL ? 'whole item' : 'excerpts',
				implode(' ', $scopeIds),
				self::scopeWords($scopeIds),
				(string) (int) $row['returned'],
				implode(' ', Repository::unpackItems((string) ($row['items'] ?? ''))),
				(string) ($row['client'] ?? ''),
				(string) ($row['conn'] ?? ''),
				$via instanceof \WP_User ? $via->user_login : '',
			];
			if ($withQueries) {
				array_splice($line, 3, 0, [(string) ($row['query'] ?? '')]);
			}
			fputcsv($stream, array_map([self::class, 'csvCell'], $line), ',', '"', '');
		}

		rewind($stream);
		$csv = (string) stream_get_contents($stream);
		fclose($stream); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- an in-memory stream, not a file.

		return $csv;
	}

	public static function downloadCsv(): void {
		if (! current_user_can(self::CAPABILITY)) {
			wp_die(esc_html__('You do not have permission to see what an agent read.', 'tomatio'), 403);
		}

		$agentId = isset($_GET['agent']) ? absint(wp_unslash($_GET['agent'])) : 0;
		check_admin_referer(self::ACTION_CSV . '_' . $agentId);

		$agent = self::agent($agentId);
		if ($agent === null) {
			wp_die(esc_html__('That user is not an agent.', 'tomatio'), 404);
		}

		$filters = self::readFilters();
		$csv     = self::csv($agentId, $filters, self::seesQueries());

		\AgentBrain\Core\Hooks::action('audit', [
			'actor_id'    => get_current_user_id(),
			'event'       => 'read_log.export',
			'status'      => 'ok',
			'object_type' => 'user',
			'object_id'   => (string) $agentId,
			'meta'        => ['count' => max(0, substr_count($csv, "\n") - 1)],
		]);

		nocache_headers();
		header('Content-Type: text/csv; charset=utf-8');
		header('Content-Disposition: attachment; filename="what-' . sanitize_file_name($agent->user_login) . '-read-' . gmdate('Y-m-d') . '.csv"');
		header('X-Content-Type-Options: nosniff');
		echo $csv; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a CSV download, not HTML.
		exit;
	}
}
