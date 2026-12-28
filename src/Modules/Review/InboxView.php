<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Review;

use AgentBrain\Modules\Admin\SettingsHub;

/**
 * #701: the Review inbox's markup. A list of everything waiting on the left
 * and the selected item in full on the right (stacked on narrow screens),
 * one form per item that posts to the type's existing admin-post handler.
 * Without JavaScript it is a working page: a link per item selects it
 * (?item=), its buttons post as before, Edit and the reason for Not needed
 * open as <details>, and the checkboxes post the bulk form.
 * assets/review-inbox.js adds keys, Undo and in-place updates on top.
 *
 * Every id carries the item's key, so the page has no duplicate ids
 * (A11yScreensTest).
 */
final class InboxView {

	public const ROOT_ID = 'ab-review';

	/** Days before closing from which the list flags an item. */
	private const SOON_DAYS = 3;

	/** #958: the type, scope and agent filters show only on a list longer than this. */
	public const FILTER_MIN = 10;

	/**
	 * Reasons a curator can pick for Not needed; the value is stored in
	 * words in the review note and the outcome memory.
	 *
	 * @return array<string, string>
	 */
	public static function reasons(): array {
		return [
			'duplicate'    => __('Duplicate', 'tomatio'),
			'wrong'        => __('Wrong', 'tomatio'),
			'out_of_date'  => __('Out of date', 'tomatio'),
			'too_specific' => __('Too specific', 'tomatio'),
			'private'      => __('Private', 'tomatio'),
		];
	}

	/**
	 * @param array<int, array<string, mixed>> $all      Everything waiting.
	 * @param array{type:string, scope:int, agent:int}  $filters
	 */
	public static function render(array $all, array $filters, string $selectedKey, string $intro, string $howItRuns): void {
		$items = array_values(array_filter($all, static fn (array $item): bool => self::matches($item, $filters)));

		echo '<div class="wrap ab-admin ab-admin-review ab-ri" id="' . esc_attr(self::ROOT_ID) . '" data-total="' . esc_attr((string) count($all)) . '">';
		echo '<h1>' . esc_html__('Review Queue', 'tomatio') . '</h1>';
		// #958: one line, not two paragraphs.
		echo '<p class="ab-review-intro">' . esc_html($intro);
		if ($howItRuns !== '') {
			echo ' ' . esc_html($howItRuns);
		}
		if (current_user_can(SettingsHub::CAPABILITY)) {
			echo ' <a href="' . esc_url(SettingsHub::url(SettingsHub::TAB_REVIEW)) . '">' . esc_html__('Settings', 'tomatio') . '</a>';
		}
		echo '</p>';

		if ($all === []) {
			self::renderEmpty();
			echo '</div>';

			return;
		}

		self::renderHead($all);
		// #958: filters only help on a long list.
		if (count($all) > self::FILTER_MIN || $filters !== ['type' => '', 'scope' => 0, 'agent' => 0]) {
			self::renderFilters($all, $filters);
		}

		if ($items === []) {
			echo '<div class="ab-ri-inbox ab-ri-inbox--none"><p class="ab-ri-none">' . esc_html__('Nothing here matches these filters.', 'tomatio')
				. ' <a href="' . esc_url(self::url()) . '">' . esc_html__('Show everything', 'tomatio') . '</a></p></div></div>';

			return;
		}

		$keys = array_column($items, 'key');
		if (! in_array($selectedKey, $keys, true)) {
			$selectedKey = (string) $keys[0];
		}

		echo '<div class="ab-ri-inbox">';
		self::renderList($items, $filters, $selectedKey);
		echo '<div class="ab-ri-details">';
		foreach ($items as $item) {
			self::renderDetail($item, $item['key'] === $selectedKey);
		}
		echo '</div></div>';

		echo '<div class="ab-ri-toast" role="status" aria-live="polite" hidden></div>';
		self::renderHelp();
		echo '</div>';
	}

	/**
	 * @param array<string, mixed>                     $item
	 * @param array{type:string, scope:int, agent:int} $filters
	 */
	private static function matches(array $item, array $filters): bool {
		if ($filters['type'] !== '' && $item['type'] !== $filters['type']) {
			return false;
		}
		if ($filters['scope'] > 0 && (int) $item['scope_id'] !== $filters['scope']) {
			return false;
		}
		if ($filters['agent'] > 0 && (int) ($item['by']['id'] ?? 0) !== $filters['agent']) {
			return false;
		}

		return true;
	}

	/** @param array<string, int|string> $args */
	public static function url(array $args = []): string {
		return add_query_arg(array_filter(['page' => ReviewQueuePage::SLUG] + $args, static fn ($v): bool => $v !== '' && $v !== 0), admin_url('admin.php'));
	}

	/** @param array<int, array<string, mixed>> $all */
	private static function renderHead(array $all): void {
		$total = count($all);
		$keepable = count(array_filter($all, static fn (array $item): bool => in_array($item['type'], [InboxItems::TYPE_FACT, InboxItems::TYPE_PROCEDURE, InboxItems::TYPE_MEMORY], true)));

		echo '<div class="ab-ri-head">';
		echo '<p class="ab-ri-progress" aria-live="polite"><span class="ab-ri-bar" aria-hidden="true"><i></i></span><span class="ab-ri-count">'
			. esc_html(sprintf(
				/* translators: %d: number of items waiting */
				_n('%d waiting for you', '%d waiting for you', $total, 'tomatio'),
				$total
			)) . '</span></p>';
		if ($keepable > 1) {
			echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="ab-ri-keepall">';
			wp_nonce_field(ReviewQueuePage::KEEP_ALL_ACTION, ReviewQueuePage::NONCE_FIELD);
			echo '<input type="hidden" name="action" value="' . esc_attr(ReviewQueuePage::KEEP_ALL_ACTION) . '" />';
			echo '<button type="submit" class="button">' . esc_html(sprintf(
				/* translators: %d: number of items */
				__('Keep all %d', 'tomatio'),
				$keepable
			)) . '</button></form>';
		}
		echo '<button type="button" class="button-link ab-ri-js ab-ri-help-open" hidden>' . esc_html__('Keyboard shortcuts', 'tomatio') . ' <kbd>?</kbd></button>';
		echo '</div>';
	}

	/**
	 * @param array<int, array<string, mixed>> $all
	 * @param array{type:string, scope:int, agent:int} $filters
	 */
	private static function renderFilters(array $all, array $filters): void {
		$labels = [
			''                          => __('All', 'tomatio'),
			InboxItems::TYPE_FACT      => __('Facts', 'tomatio'),
			InboxItems::TYPE_PROCEDURE => __('Procedures', 'tomatio'),
			InboxItems::TYPE_HANDOFF   => __('Handoffs', 'tomatio'),
			InboxItems::TYPE_MEMORY    => __('Memories', 'tomatio'),
			InboxItems::TYPE_AGENT     => __('New agents', 'tomatio'),
			InboxItems::TYPE_BIND      => __('Page bindings', 'tomatio'),
		];
		$counts = array_count_values(array_column($all, 'type'));
		$counts[''] = count($all);

		echo '<div class="ab-ri-filters">';
		echo '<ul class="ab-ri-types" aria-label="' . esc_attr__('Show', 'tomatio') . '">';
		foreach ($labels as $type => $label) {
			if ($type !== '' && empty($counts[$type])) {
				continue;
			}
			$current = $filters['type'] === $type;
			echo '<li><a class="ab-ri-chip" href="' . esc_url(self::url(['ab_type' => $type, 'ab_scope' => $filters['scope'], 'ab_agent' => $filters['agent']])) . '"'
				. ($current ? ' aria-current="true"' : '') . '>' . esc_html($label) . ' <span class="ab-ri-n">' . esc_html((string) $counts[$type]) . '</span></a></li>';
		}
		echo '</ul>';

		$scopes = [];
		$agents = [];
		foreach ($all as $item) {
			if ((int) $item['scope_id'] > 0) {
				$scopes[(int) $item['scope_id']] = (string) $item['scope'];
			}
			if (is_array($item['by']) && (int) $item['by']['id'] > 0) {
				$agents[(int) $item['by']['id']] = (string) $item['by']['label'];
			}
		}
		asort($scopes);
		asort($agents);

		echo '<form method="get" action="' . esc_url(admin_url('admin.php')) . '" class="ab-ri-selects">';
		echo '<input type="hidden" name="page" value="' . esc_attr(ReviewQueuePage::SLUG) . '" />';
		if ($filters['type'] !== '') {
			echo '<input type="hidden" name="ab_type" value="' . esc_attr($filters['type']) . '" />';
		}
		if (count($scopes) > 1) {
			echo '<label class="screen-reader-text" for="ab-ri-scope">' . esc_html__('Scope', 'tomatio') . '</label><select name="ab_scope" id="ab-ri-scope"><option value="0">' . esc_html__('Every scope', 'tomatio') . '</option>';
			foreach ($scopes as $id => $name) {
				echo '<option value="' . esc_attr((string) $id) . '"' . selected($filters['scope'], $id, false) . '>' . esc_html($name) . '</option>';
			}
			echo '</select>';
		}
		if (count($agents) > 1) {
			echo '<label class="screen-reader-text" for="ab-ri-agent">' . esc_html__('Suggested by', 'tomatio') . '</label><select name="ab_agent" id="ab-ri-agent"><option value="0">' . esc_html__('Every agent', 'tomatio') . '</option>';
			foreach ($agents as $id => $label) {
				echo '<option value="' . esc_attr((string) $id) . '"' . selected($filters['agent'], $id, false) . '>' . esc_html($label) . '</option>';
			}
			echo '</select>';
		}
		if (count($scopes) > 1 || count($agents) > 1) {
			echo '<button type="submit" class="button ab-ri-nojs">' . esc_html__('Filter', 'tomatio') . '</button>';
		}
		echo '</form></div>';
	}

	/**
	 * The list, inside the bulk form: checking facts and procedures and
	 * pressing one of the two buttons decides them all (ab_review_bulk).
	 * With JavaScript every type can be checked, and the buttons decide
	 * each checked item through its own form.
	 *
	 * @param array<int, array<string, mixed>> $items
	 * @param array{type:string, scope:int, agent:int} $filters
	 */
	private static function renderList(array $items, array $filters, string $selectedKey): void {
		echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="ab-ri-listform">';
		wp_nonce_field(ReviewQueuePage::NONCE_ACTION, ReviewQueuePage::NONCE_FIELD);
		echo '<input type="hidden" name="action" value="ab_review_bulk" />';
		echo '<div class="ab-ri-bulk"><span class="ab-ri-bulk-count ab-ri-js" hidden></span>'
			. '<button type="submit" name="bulk_outcome" value="approved" class="button button-small">' . esc_html__('Make selected official', 'tomatio') . '</button> '
			. '<button type="submit" name="bulk_outcome" value="rejected" class="button button-small">' . esc_html__('Mark selected not needed', 'tomatio') . '</button></div>';

		echo '<ul class="ab-ri-list" aria-label="' . esc_attr__('Waiting for you', 'tomatio') . '">';
		foreach ($items as $item) {
			$key     = (string) $item['key'];
			$current = $key === $selectedKey;
			$isPost  = in_array($item['type'], [InboxItems::TYPE_FACT, InboxItems::TYPE_PROCEDURE], true);

			echo '<li class="ab-ri-row" data-key="' . esc_attr($key) . '">';
			echo '<input type="checkbox" class="ab-ri-check' . ($isPost ? '' : ' ab-ri-js') . '" id="ab-ri-c-' . esc_attr($key) . '"'
				. ($isPost ? ' name="post_ids[]" value="' . esc_attr((string) $item['id']) . '"' : ' hidden')
				. ' aria-label="' . esc_attr(sprintf(
					/* translators: %s: item title */
					__('Select %s', 'tomatio'),
					(string) $item['title']
				)) . '" />';
			echo '<a class="ab-ri-link" href="' . esc_url(self::url(['ab_type' => $filters['type'], 'ab_scope' => $filters['scope'], 'ab_agent' => $filters['agent'], 'item' => $key])) . '"'
				. ' aria-controls="ab-ri-d-' . esc_attr($key) . '"' . ($current ? ' aria-current="true"' : '') . '>';
			echo '<span class="ab-ri-title">' . esc_html((string) $item['title']) . '</span>';
			echo '<span class="ab-ri-meta">' . self::tag($item) . self::metaBits($item) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
			echo '</a></li>';
		}
		echo '</ul></form>';
	}

	/**
	 * The coloured label: what kind of item, and for a fact, how it relates to official knowledge.
	 *
	 * @param array<string, mixed> $item
	 */
	private static function tag(array $item): string {
		$type = (string) $item['type'];
		if ($type === InboxItems::TYPE_FACT || $type === InboxItems::TYPE_PROCEDURE) {
			$kind   = (string) ($item['match']['kind'] ?? 'new');
			$labels = [
				'update' => __('Changes official', 'tomatio'),
				'same'   => __('Already official', 'tomatio'),
				'new'    => __('New fact', 'tomatio'),
			];
			$html = '<span class="ab-ri-tag ab-ri-tag--' . esc_attr($kind) . '">' . esc_html($labels[$kind] ?? $labels['new']) . '</span>';
			if ($type === InboxItems::TYPE_PROCEDURE) {
				$html .= '<span class="ab-ri-tag ab-ri-tag--type">' . esc_html__('Procedure', 'tomatio') . '</span>';
			}

			return $html;
		}

		$labels = [
			InboxItems::TYPE_HANDOFF => __('Handoff', 'tomatio'),
			InboxItems::TYPE_MEMORY  => __('Memory', 'tomatio'),
			InboxItems::TYPE_AGENT   => __('New agent', 'tomatio'),
			InboxItems::TYPE_BIND    => __('Bind page', 'tomatio'),
		];

		return '<span class="ab-ri-tag ab-ri-tag--type">' . esc_html($labels[$type] ?? $type) . '</span>';
	}

	/** @param array<string, mixed> $item */
	private static function metaBits(array $item): string {
		$bits = [];
		if (is_array($item['by'])) {
			$bits[] = esc_html((string) $item['by']['label']);
		}
		if ((string) $item['scope'] !== '') {
			$bits[] = esc_html((string) $item['scope']);
		}
		$bits[] = esc_html(self::ago((string) $item['since']));

		$html  = '<span class="ab-ri-bits">' . implode(' · ', $bits) . '</span>';
		$left  = self::secondsLeft($item['closes'] ?? null);
		if ($left !== null && $left < self::SOON_DAYS * DAY_IN_SECONDS) {
			$html .= '<span class="ab-ri-tag ab-ri-tag--soon">' . esc_html(self::closesIn($left, true)) . '</span>';
		}

		return $html;
	}

	/** @param array<string, mixed> $item */
	private static function renderDetail(array $item, bool $current): void {
		$key  = (string) $item['key'];
		$type = (string) $item['type'];

		echo '<section class="ab-ri-detail" id="ab-ri-d-' . esc_attr($key) . '" data-key="' . esc_attr($key) . '" data-type="' . esc_attr($type) . '"'
			. ' aria-labelledby="ab-ri-t-' . esc_attr($key) . '"' . ($current ? '' : ' hidden') . '>';
		echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="ab-ri-form">';
		self::hiddenFields($item);

		echo '<div class="ab-ri-body">';
		echo '<a class="ab-ri-back ab-ri-js" href="' . esc_url(self::url()) . '" hidden>' . esc_html__('All items', 'tomatio') . '</a>';
		echo '<p class="ab-ri-kicker">' . esc_html(self::kicker($item)) . '</p>';
		echo '<h2 id="ab-ri-t-' . esc_attr($key) . '" tabindex="-1">' . esc_html((string) $item['title']) . '</h2>';
		self::renderWho($item);

		switch ($type) {
			case InboxItems::TYPE_HANDOFF:
				self::renderHandoff($item);
				break;
			case InboxItems::TYPE_MEMORY:
				self::renderMemory($item);
				break;
			case InboxItems::TYPE_AGENT:
				self::renderAgent($item);
				break;
			case InboxItems::TYPE_BIND:
				self::renderBind($item);
				break;
			default:
				self::renderProposal($item);
		}
		echo '</div>';

		self::renderActions($item);
		echo '</form></section>';
	}

	/** @param array<string, mixed> $item */
	private static function hiddenFields(array $item): void {
		$id = (string) $item['id'];
		switch ($item['type']) {
			case InboxItems::TYPE_HANDOFF:
				echo '<input type="hidden" name="action" value="ab_handoff_action" /><input type="hidden" name="handoff_id" value="' . esc_attr($id) . '" />'
					. '<input type="hidden" name="' . esc_attr(HandoffQueue::NONCE_FIELD) . '" value="' . esc_attr(wp_create_nonce(HandoffQueue::NONCE_ACTION . '_' . $id)) . '" />';
				break;
			case InboxItems::TYPE_MEMORY:
				echo '<input type="hidden" name="action" value="' . esc_attr(MemoryProposalQueue::ACTION) . '" /><input type="hidden" name="memory_id" value="' . esc_attr($id) . '" />'
					. '<input type="hidden" name="' . esc_attr(MemoryProposalQueue::NONCE_FIELD) . '" value="' . esc_attr(wp_create_nonce(MemoryProposalQueue::NONCE_ACTION . $id)) . '" />';
				break;
			case InboxItems::TYPE_AGENT:
				echo '<input type="hidden" name="action" value="' . esc_attr(AgentProposalQueue::ACTION) . '" /><input type="hidden" name="proposal" value="' . esc_attr($id) . '" />'
					. '<input type="hidden" name="' . esc_attr(AgentProposalQueue::NONCE_FIELD) . '" value="' . esc_attr(wp_create_nonce(AgentProposalQueue::NONCE_ACTION . $id)) . '" />';
				break;
			case InboxItems::TYPE_BIND:
				echo '<input type="hidden" name="action" value="' . esc_attr(BindRequestQueue::ACTION) . '" /><input type="hidden" name="request" value="' . esc_attr($id) . '" />'
					. '<input type="hidden" name="' . esc_attr(BindRequestQueue::NONCE_FIELD) . '" value="' . esc_attr(wp_create_nonce(BindRequestQueue::NONCE_ACTION . $id)) . '" />';
				break;
			default:
				echo '<input type="hidden" name="action" value="ab_review_action" /><input type="hidden" name="post_id" value="' . esc_attr($id) . '" />'
					. '<input type="hidden" name="' . esc_attr(ReviewQueuePage::NONCE_FIELD) . '" value="' . esc_attr(wp_create_nonce(ReviewQueuePage::NONCE_ACTION . '_' . $id)) . '" />';
		}
	}

	/** @param array<string, mixed> $item */
	private static function kicker(array $item): string {
		$scope = (string) $item['scope'];
		switch ($item['type']) {
			case InboxItems::TYPE_HANDOFF:
				return __('Handoff', 'tomatio');
			case InboxItems::TYPE_MEMORY:
				/* translators: %s: scope name */
				return $scope !== '' ? sprintf(__('Memory for %s', 'tomatio'), $scope) : __('Memory', 'tomatio');
			case InboxItems::TYPE_AGENT:
				return __('Proposed agent', 'tomatio');
			case InboxItems::TYPE_BIND:
				return __('Bind page to extension', 'tomatio');
			case InboxItems::TYPE_PROCEDURE:
				/* translators: %s: scope name */
				return $scope !== '' ? sprintf(__('Procedure for %s', 'tomatio'), $scope) : __('Procedure', 'tomatio');
			default:
				/* translators: %s: scope name */
				return $scope !== '' ? sprintf(__('Fact for %s', 'tomatio'), $scope) : __('Fact', 'tomatio');
		}
	}

	/** @param array<string, mixed> $item */
	private static function renderWho(array $item): void {
		$ago = self::ago((string) $item['since']);
		echo '<div class="ab-ri-who">';
		if (! is_array($item['by'])) {
			echo '<span>' . esc_html(sprintf(
				/* translators: %s: how long ago, e.g. "2 days" */
				__('From an import, waiting %s', 'tomatio'),
				$ago
			)) . '</span></div>';

			return;
		}

		$by = $item['by'];
		echo '<span class="ab-ri-avatar" aria-hidden="true">' . esc_html(self::initials((string) ($by['person'] !== '' ? $by['person'] : $by['name']))) . '</span><span>';
		$name = '<strong>' . esc_html((string) $by['name']) . '</strong>';
		if ((string) $by['person'] !== '') {
			echo wp_kses(sprintf(
				/* translators: 1: agent name, 2: person the agent works for, 3: how long ago, e.g. "2 days". Tío is TomaTío's word for a person's AI agent. */
				__('Suggested by %1$s, %2$s\'s Tío, %3$s ago', 'tomatio'),
				$name,
				esc_html((string) $by['person']),
				esc_html($ago)
			), ['strong' => []]);
		} else {
			echo wp_kses(sprintf(
				/* translators: 1: who suggested it, 2: how long ago, e.g. "2 days" */
				__('Suggested by %1$s, %2$s ago', 'tomatio'),
				$name,
				esc_html($ago)
			), ['strong' => []]);
		}
		if ((string) $by['account'] !== '') {
			echo '<br /><span class="ab-ri-account">' . esc_html((string) $by['account']) . '</span>';
		}
		echo '</span></div>';
	}

	/** @param array<string, mixed> $item */
	private static function renderProposal(array $item): void {
		$key   = (string) $item['key'];
		$match = (array) $item['match'];
		$kind  = (string) ($match['kind'] ?? 'new');
		$scope = (string) $item['scope'];

		self::heldChip((string) ($item['held'] ?? ''));

		if ($kind === 'update') {
			self::callout('update', __('Changes official knowledge.', 'tomatio'), sprintf(
				/* translators: %s: title of the official item */
				__('Official "%s" says something different. Making this official adds it next to that one, so agents would read both.', 'tomatio'),
				(string) $match['title']
			));
		} elseif ($kind === 'same') {
			self::callout('same', __('Already official, almost word for word.', 'tomatio'), sprintf(
				/* translators: %s: title of the official item */
				__('"%s" says the same. Usually: Not needed, reason Duplicate.', 'tomatio'),
				(string) $match['title']
			));
		} else {
			self::callout('new', $scope !== ''
				? sprintf(
					/* translators: %s: scope name */
					__('New to %s.', 'tomatio'),
					$scope
				)
				: __('New.', 'tomatio'), (string) $match['title'] !== ''
				? sprintf(
					/* translators: %s: title of the nearest official item */
					__('Nothing official says this yet. The closest is "%s", and it is not close.', 'tomatio'),
					(string) $match['title']
				)
				: __('Nothing official says this yet.', 'tomatio'));
		}

		$hasDiff = $kind !== 'new' && (string) $match['html'] !== '';
		echo '<div class="ab-ri-panes">';
		if ($hasDiff) {
			echo '<div class="ab-ri-seg ab-ri-js" role="group" aria-label="' . esc_attr__('Show', 'tomatio') . '" hidden>'
				. '<button type="button" data-pane="changes" aria-pressed="true">' . esc_html__('Changes', 'tomatio') . '</button>'
				. '<button type="button" data-pane="proposed" aria-pressed="false">' . esc_html__('Suggested text', 'tomatio') . '</button>'
				. '<button type="button" data-pane="official" aria-pressed="false">' . esc_html__('Official now', 'tomatio') . '</button></div>';
			// Diff::renderWords() escapes every word itself.
			echo '<div class="ab-ri-text ab-ri-diff" data-pane="changes">' . wp_kses((string) $match['html'], ['ins' => [], 'del' => []]) . '</div>';
			echo '<p class="ab-ri-hint ab-ri-diff-key">' . wp_kses(__('<del>Struck</del> is in the official text now, <ins>green</ins> is what the agent suggests.', 'tomatio'), ['ins' => [], 'del' => []]) . '</p>';
			// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- paragraphsHtml() escapes each paragraph.
			echo '<div class="ab-ri-text" data-pane="proposed" hidden>' . self::paragraphsHtml((array) $item['paragraphs']) . '</div>';
			echo '<div class="ab-ri-text" data-pane="official" hidden>' . self::paragraphsHtml(InboxItems::paragraphs((string) $match['official'])) . '</div>';
		} else {
			echo '<div class="ab-ri-text" data-pane="proposed">' . self::paragraphsHtml((array) $item['paragraphs']) . '</div>';
			// phpcs:enable
		}
		echo '</div>';

		// Not needed, with an optional reason the agent reads. It comes
		// before Edit so that Enter in its field submits Not needed: implicit
		// submission uses the form's first submit button.
		echo '<details class="ab-ri-reason"><summary>' . esc_html__('Not needed, with a reason', 'tomatio') . '</summary>';
		echo '<fieldset><legend>' . wp_kses(__('Why is it not needed? <span>Optional. The agent that suggested it learns from your answer.</span>', 'tomatio'), ['span' => []]) . '</legend><span class="ab-ri-reasons">';
		foreach (self::reasons() as $value => $label) {
			echo '<label class="ab-ri-chip"><input type="radio" name="review_reason" value="' . esc_attr($value) . '" /> ' . esc_html($label) . '</label>';
		}
		echo '</span>';
		echo '<label class="screen-reader-text" for="ab-ri-n-' . esc_attr($key) . '">' . esc_html__('Reason in your words', 'tomatio') . '</label>';
		echo '<input type="text" name="review_note" id="ab-ri-n-' . esc_attr($key) . '" maxlength="300" class="ab-ri-note" placeholder="' . esc_attr__('Or say it in a few words (optional)', 'tomatio') . '" />';
		echo '<p class="ab-ri-edit-actions"><button type="submit" name="outcome" value="rejected" class="button" data-act="confirm-reject" data-done="' . esc_attr__('marked not needed', 'tomatio') . '">' . esc_html__('Not needed', 'tomatio') . '</button>'
			. ' <button type="button" class="button-link ab-ri-js" data-act="cancel" hidden>' . esc_html__('Cancel', 'tomatio') . ' <kbd>Esc</kbd></button></p>';
		echo '</fieldset></details>';

		// Edit in place: with JavaScript the text above turns into this
		// field; without, it opens as a <details>.
		echo '<details class="ab-ri-edit"><summary>' . esc_html__('Edit the text first', 'tomatio') . '</summary>';
		echo '<label class="screen-reader-text" for="ab-ri-e-' . esc_attr($key) . '">' . esc_html__('Edited text', 'tomatio') . '</label>';
		echo '<textarea name="edited_content" id="ab-ri-e-' . esc_attr($key) . '" rows="6" class="ab-ri-text ab-ri-textarea">' . esc_textarea(implode("\n\n", (array) $item['paragraphs'])) . '</textarea>';
		echo '<p class="ab-ri-hint ab-ri-live" aria-live="polite"></p>';
		echo '<p class="ab-ri-edit-actions"><button type="submit" name="outcome" value="edited" class="button button-primary" data-act="save" data-done="' . esc_attr__('made official, with your edits', 'tomatio') . '">' . esc_html__('Make official as edited', 'tomatio') . '</button>'
			. ' <button type="button" class="button-link ab-ri-js" data-act="cancel" hidden>' . esc_html__('Cancel', 'tomatio') . ' <kbd>Esc</kbd></button></p>';
		echo '</details>';

		echo '<dl class="ab-ri-facts">';
		if ($item['source'] !== null) {
			echo '<dt>' . esc_html__('From', 'tomatio') . '</dt><dd>' . esc_html(sprintf(
				/* translators: %s: date the memory was written */
				__('A memory written %s', 'tomatio'),
				self::date((string) $item['source']['created'])
			)) . '<blockquote class="ab-ri-quote">' . esc_html((string) $item['source']['content']) . '</blockquote></dd>';
		}
		if ((int) $item['sources'] > 1) {
			echo '<dt>' . esc_html__('Why', 'tomatio') . '</dt><dd>' . esc_html(sprintf(
				/* translators: %d: number of memories */
				_n('Suggested from %d memory', 'Suggested from %d memories', (int) $item['sources'], 'tomatio'),
				(int) $item['sources']
			)) . '</dd>';
		}
		if ($scope !== '') {
			echo '<dt>' . esc_html__('Who will rely on it', 'tomatio') . '</dt><dd>' . esc_html(sprintf(
				/* translators: %s: scope name */
				__('Every agent with access to %s', 'tomatio'),
				$scope
			)) . '</dd>';
		}
		echo '<dt>' . esc_html__('Length', 'tomatio') . '</dt><dd>' . wp_kses(sprintf(
			/* translators: %s: number of words */
			__('%s words', 'tomatio'),
			'<span class="ab-ri-words">' . (int) $item['words'] . '</span>'
		), ['span' => ['class' => []]]);
		if ((string) $item['edit_link'] !== '') {
			echo ' · <a href="' . esc_url((string) $item['edit_link']) . '">' . esc_html__('Open in the editor', 'tomatio') . '</a>';
		}
		echo '</dd>';
		self::closesRow($item);
		echo '</dl>';
	}

	/** @param array<string, mixed> $item */
	private static function renderHandoff(array $item): void {
		$to = is_array($item['to'] ?? null) ? (string) $item['to']['label'] : __('Any curator', 'tomatio');
		self::callout('handoff', sprintf(
			/* translators: 1: who sent it, 2: who it is for */
			__('From %1$s to %2$s.', 'tomatio'),
			is_array($item['by']) ? (string) $item['by']['label'] : '',
			$to
		), sprintf(
			/* translators: %d: number of memories */
			_n('Approving lets the recipient read everything in the scope its %d memory is in, not only that memory. Nothing becomes official.', 'Approving lets the recipient read everything in the scopes its %d memories are in, not only those memories. Nothing becomes official.', (int) $item['memories'], 'tomatio'),
			(int) $item['memories']
		));
		if ((array) $item['paragraphs'] !== []) {
			echo '<div class="ab-ri-text">' . self::paragraphsHtml((array) $item['paragraphs']) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
		}
		echo '<dl class="ab-ri-facts"><dt>' . esc_html__('Read access to', 'tomatio') . '</dt><dd>' . esc_html((string) $item['grants']) . '</dd>';
		self::closesRow($item);
		echo '</dl>';
	}

	/** @param array<string, mixed> $item */
	private static function renderMemory(array $item): void {
		// #958: a chip and the text, folded when the title already is its
		// first line; no callout paragraph, no Kind row.
		self::heldChip((string) ($item['held'] ?? ''));
		if (! empty($item['suggested'])) {
			// B360: an AI wrote it as a suggestion; nothing reads it until it is kept.
			echo '<p class="ab-ri-held"><span class="ab-ri-tag">' . esc_html__('Suggested by an AI', 'tomatio') . '</span></p>';
		}
		$paragraphs = (array) $item['paragraphs'];
		$long       = mb_strlen((string) $item['text'], 'UTF-8') > mb_strlen((string) $item['title'], 'UTF-8');
		if ($long) {
			echo '<details class="ab-ri-more"><summary>' . esc_html__('Full text', 'tomatio') . '</summary>';
		}
		echo '<div class="ab-ri-text">' . self::paragraphsHtml($paragraphs) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
		if ($long) {
			echo '</details>';
		}
	}

	/** #958: where restricted content came from, as one short chip. */
	private static function heldChip(string $held): void {
		if ($held === '') {
			return;
		}

		echo '<p class="ab-ri-held"><span class="ab-ri-tag ab-ri-tag--soon">' . esc_html(sprintf(
			/* translators: %s: names of the restricted scopes the item was built from */
			__('From %s', 'tomatio'),
			$held
		)) . '</span></p>';
	}

	/** @param array<string, mixed> $item */
	private static function renderAgent(array $item): void {
		self::callout('handoff', __('An agent asks for a new agent for this work.', 'tomatio'), __('Adding it creates an agent account with this role and these scopes, with no password: it is reachable only through Connect-as and role switching.', 'tomatio'));
		echo '<dl class="ab-ri-facts">'
			. '<dt>' . esc_html__('Role', 'tomatio') . '</dt><dd>' . esc_html((string) $item['role']) . '</dd>'
			. '<dt>' . esc_html__('Reads', 'tomatio') . '</dt><dd>' . esc_html((string) $item['reads']) . '</dd>'
			. '<dt>' . esc_html__('Class', 'tomatio') . '</dt><dd>' . esc_html(ucfirst((string) ($item['class'] ?? 'executor'))) . '</dd>'
			. '<dt>' . esc_html__('Writes', 'tomatio') . '</dt><dd>' . esc_html(($item['class'] ?? '') === 'observer' ? __('Observer: reads only', 'tomatio') : (string) $item['writes']) . '</dd>';
		self::closesRow($item);
		echo '</dl>';
	}

	/**
	 * #994: what binding the page changes (RFC artifact-extensions 5.2):
	 * the files against the release, the store against the manifest, and
	 * what the page gains.
	 *
	 * @param array<string, mixed> $item
	 */
	private static function renderBind(array $item): void {
		$check = is_array($item['check'] ?? null) ? $item['check'] : null;
		if ($check === null) {
			self::callout('update', __('This extension is no longer bundled or installed.', 'tomatio'), __('Refuse the request; the page stays as it is.', 'tomatio'));

			return;
		}

		self::callout('handoff', sprintf(
			/* translators: %s: extension name and version */
			__('Asks for this page to run %s.', 'tomatio'),
			(string) $item['extension']
		), __('Its files then come from the extension only. Its store, share links, comments, lead and earlier versions stay as they are.', 'tomatio'));
		if ((array) $check['unknown'] !== []) {
			self::callout('update', __('Can\'t be bound yet.', 'tomatio'), sprintf(
				/* translators: %s: comma-separated collection names */
				__('The page has store collections the extension does not list: %s. Bind it once the extension\'s manifest lists them.', 'tomatio'),
				implode(', ', (array) $check['unknown'])
			));
		}
		if ((array) ($check['looser'] ?? []) !== []) {
			self::callout('update', __('Can\'t be bound yet.', 'tomatio'), sprintf(
				/* translators: %s: comma-separated collection names */
				__('The extension\'s manifest gives these store collections looser rules than the page has: %s. Bind it once the manifest gives them the same rules or tighter.', 'tomatio'),
				implode(', ', (array) $check['looser'])
			));
		}
		if ((array) $item['paragraphs'] !== []) {
			echo '<div class="ab-ri-text">' . self::paragraphsHtml((array) $item['paragraphs']) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
		}

		echo '<dl class="ab-ri-facts">';
		echo '<dt>' . esc_html__('Page', 'tomatio') . '</dt><dd>';
		if ((string) $item['edit_link'] !== '') {
			echo '<a href="' . esc_url((string) $item['edit_link']) . '">' . esc_html('#' . (int) $item['artifact']) . '</a>';
		} else {
			echo esc_html('#' . (int) $item['artifact']);
		}
		echo '</dd><dt>' . esc_html__('Extension', 'tomatio') . '</dt><dd>' . esc_html((string) $item['extension']) . '</dd>';

		echo '<dt>' . esc_html__('Files', 'tomatio') . '</dt><dd>';
		if ($check['same']) {
			echo esc_html(sprintf(
				/* translators: %d: version number */
				__('Identical to the approved version (v%d). No new version is made.', 'tomatio'),
				(int) $check['served']
			));
		} else {
			echo esc_html((int) $check['served'] > 0
				? sprintf(
					/* translators: %d: version number */
					__('Differ from the approved version (v%d). Binding serves the extension\'s files as a new version. Differing files:', 'tomatio'),
					(int) $check['served']
				)
				: __('The page has no approved version. Binding serves the extension\'s files as a new version. Files:', 'tomatio'));
			echo '<ul>' . implode('', array_map(static fn ($path): string => '<li><code>' . esc_html((string) $path) . '</code></li>', (array) $check['differ'])) . '</ul>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
		}
		echo '</dd>';

		echo '<dt>' . esc_html__('Store', 'tomatio') . '</dt><dd>';
		if ((array) $check['store'] === []) {
			echo esc_html__('The page has no store collections.', 'tomatio');
		} else {
			echo '<ul>';
			foreach ((array) $check['store'] as $row) {
				$row   = (array) $row;
				$wider = in_array((string) $row['collection'], (array) ($check['looser'] ?? []), true);
				$line  = $wider
					? sprintf(
						/* translators: 1: collection name, 2: the page's preset, 3: the manifest's preset */
						__('%1$s: the extension\'s rules are looser (page %2$s, extension %3$s)', 'tomatio'),
						(string) $row['collection'],
						(string) $row['page'] !== '' ? (string) $row['page'] : '-',
						(string) $row['manifest'] !== '' ? (string) $row['manifest'] : '-'
					)
					: ((bool) $row['ok']
					? sprintf(
						/* translators: 1: collection name, 2: the page's preset, 3: the manifest's preset, 4: number of documents */
						__('%1$s: listed (page %2$s, extension %3$s), %4$d documents', 'tomatio'),
						(string) $row['collection'],
						(string) $row['page'] !== '' ? (string) $row['page'] : '-',
						(string) $row['manifest'] !== '' ? (string) $row['manifest'] : '-',
						(int) $row['docs']
					)
					: sprintf(
						/* translators: 1: collection name, 2: number of documents */
						__('%1$s: not in the extension\'s manifest, %2$d documents', 'tomatio'),
						(string) $row['collection'],
						(int) $row['docs']
					));
				echo '<li>' . esc_html($line) . '</li>';
			}
			echo '</ul>';
		}
		echo esc_html__('No document is moved, renamed or rewritten.', 'tomatio') . '</dd>';

		echo '<dt>' . esc_html__('What changes', 'tomatio') . '</dt><dd><ul>'
			. '<li>' . esc_html((string) $check['gains']) . '</li>'
			. '<li>' . esc_html__('Agents can no longer edit this page\'s files.', 'tomatio') . '</li></ul></dd>';
		echo '</dl>';
	}

	/**
	 * One action bar per item. data-act names what a key does: a is the
	 * first button, x the reject one, e the edit one.
	 *
	 * @param array<string, mixed> $item
	 */
	private static function renderActions(array $item): void {
		$type = (string) $item['type'];
		echo '<div class="ab-ri-actions">';

		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- button() escapes its label, key and values.
		if ($type === InboxItems::TYPE_HANDOFF) {
			echo self::button('handoff_outcome', 'approve', __('Approve and share access', 'tomatio'), 'a', 'approve', __('approved: access shared', 'tomatio'), true)
				. self::button('handoff_outcome', 'dismiss', __('Dismiss', 'tomatio'), 'x', 'reject', __('dismissed', 'tomatio'));
		} elseif ($type === InboxItems::TYPE_MEMORY) {
			echo self::button('decision', 'approve', __('Keep', 'tomatio'), 'a', 'approve', __('kept', 'tomatio'), true)
				. self::button('decision', 'reject', __('Delete', 'tomatio'), 'x', 'reject', __('deleted', 'tomatio'));
		} elseif ($type === InboxItems::TYPE_BIND) {
			$check = is_array($item['check'] ?? null) ? $item['check'] : null;
			if ($check !== null && $check['store_ok']) {
				echo self::button('decision', 'approve', __('Bind page', 'tomatio'), 'a', 'approve', __('bound', 'tomatio'), true);
			}
			echo self::button('decision', 'refuse', __('Refuse', 'tomatio'), 'x', 'reject', __('refused', 'tomatio'));
		} elseif ($type === InboxItems::TYPE_AGENT) {
			echo self::button('decision', 'approve', __('Add agent', 'tomatio'), 'a', 'approve', __('added', 'tomatio'), true)
				. self::button('decision', 'decline', __('Decline', 'tomatio'), 'x', 'reject', __('declined', 'tomatio'));
		} else {
			echo self::button('outcome', 'approved', __('Make official', 'tomatio'), 'a', 'approve', __('made official', 'tomatio'), true)
				. '<button type="button" class="button ab-ri-js" data-act="edit" hidden><span>' . esc_html__('Edit', 'tomatio') . '</span> <kbd>e</kbd></button>'
				. self::button('outcome', 'rejected', __('Not needed', 'tomatio'), 'x', 'reject', __('marked not needed', 'tomatio'));
		}
		// phpcs:enable

		echo '<span class="ab-ri-spacer"></span><button type="button" class="button-link ab-ri-js" data-act="next" hidden><span>' . esc_html__('Skip', 'tomatio') . '</span> <kbd>j</kbd></button>';
		echo '</div>';
	}

	/** $done is what the Undo message says happened ("made official"). */
	private static function button(string $name, string $value, string $label, string $key, string $act, string $done, bool $primary = false): string {
		return '<button type="submit" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '" class="button' . ($primary ? ' button-primary' : '') . '" data-act="' . esc_attr($act) . '" data-done="' . esc_attr($done) . '">'
			. '<span>' . esc_html($label) . '</span> <kbd>' . esc_html($key) . '</kbd></button> ';
	}

	private static function callout(string $kind, string $strong, string $rest): void {
		echo '<p class="ab-ri-callout ab-ri-callout--' . esc_attr($kind) . '"><strong>' . esc_html($strong) . '</strong> ' . esc_html($rest) . '</p>';
	}

	/** @param array<string, mixed> $item */
	private static function closesRow(array $item): void {
		$left = self::secondsLeft($item['closes'] ?? null);
		if ($left === null) {
			return;
		}

		echo '<dt>' . esc_html__('If nobody decides', 'tomatio') . '</dt><dd>' . esc_html(self::closesIn($left, false)) . '</dd>';
	}

	/** @param string[] $paragraphs */
	private static function paragraphsHtml(array $paragraphs): string {
		return implode('', array_map(static fn (string $p): string => '<p>' . esc_html($p) . '</p>', $paragraphs));
	}

	private static function secondsLeft(?string $closesGmt): ?int {
		if ($closesGmt === null || $closesGmt === '') {
			return null;
		}
		$time = strtotime($closesGmt . ' UTC');

		return $time === false ? null : max(0, $time - time());
	}

	private static function closesIn(int $seconds, bool $short): string {
		if ($seconds < DAY_IN_SECONDS) {
			$hours = max(1, (int) ceil($seconds / HOUR_IN_SECONDS));

			return $short
				/* translators: %d: hours */
				? sprintf(_n('closes in %d hour', 'closes in %d hours', $hours, 'tomatio'), $hours)
				/* translators: %d: hours */
				: sprintf(_n('Closes as not needed in %d hour', 'Closes as not needed in %d hours', $hours, 'tomatio'), $hours);
		}

		$days = (int) ceil($seconds / DAY_IN_SECONDS);

		return $short
			/* translators: %d: days */
			? sprintf(_n('closes in %d day', 'closes in %d days', $days, 'tomatio'), $days)
			/* translators: %d: days */
			: sprintf(_n('Closes as not needed in %d day', 'Closes as not needed in %d days', $days, 'tomatio'), $days);
	}

	private static function ago(string $gmt): string {
		$time = strtotime($gmt . ' UTC');

		return $time === false ? '' : human_time_diff($time, time());
	}

	private static function date(string $gmt): string {
		$time = strtotime($gmt . ' UTC');

		return $time === false ? '' : wp_date((string) get_option('date_format'), $time);
	}

	private static function initials(string $name): string {
		$words = preg_split('/[\s\-_.]+/', trim($name)) ?: [];
		$out   = '';
		foreach (array_slice(array_filter($words), 0, 2) as $word) {
			$out .= mb_strtoupper(mb_substr($word, 0, 1));
		}

		return $out !== '' ? $out : '?';
	}

	/**
	 * "All caught up": nothing waits, what happens next, and the decisions
	 * so far instead of the old approval rate.
	 */
	private static function renderEmpty(): void {
		$counts = Stats::counts();
		echo '<div class="ab-ri-empty">';
		echo '<p class="ab-ri-empty-mark" aria-hidden="true">✓</p>';
		echo '<h2>' . esc_html__('All caught up', 'tomatio') . '</h2>';
		echo '<p>' . esc_html__('Nothing is waiting for you. When something needs you, your AI asks in chat and it shows up in your TíoDay.', 'tomatio') . '</p>';
		if (array_sum($counts) > 0) {
			echo '<ul class="ab-ri-tally" aria-label="' . esc_attr__('Decided so far', 'tomatio') . '">'
				. '<li><b>' . esc_html(number_format_i18n($counts['approved'])) . '</b> ' . esc_html__('made official', 'tomatio') . '</li>'
				. '<li><b>' . esc_html(number_format_i18n($counts['edited'])) . '</b> ' . esc_html__('edited first', 'tomatio') . '</li>'
				. '<li><b>' . esc_html(number_format_i18n($counts['rejected'])) . '</b> ' . esc_html__('not needed', 'tomatio') . '</li></ul>';
		}
		echo '<p><a class="button" href="' . esc_url(admin_url('edit.php?post_type=ab_knowledge')) . '">' . esc_html__('See what is official', 'tomatio') . '</a> '
			. '<a class="button-link" href="' . esc_url(admin_url('admin.php?page=agent-brain-connect')) . '">' . esc_html__('Connect an AI', 'tomatio') . '</a></p>';
		echo '</div>';
	}

	private static function renderHelp(): void {
		$keys = [
			'j / k'   => __('Next / previous item', 'tomatio'),
			'a'       => __('Make official (or the first button)', 'tomatio'),
			'e'       => __('Edit the text', 'tomatio'),
			'⌘ / Ctrl + Enter' => __('Make official as edited', 'tomatio'),
			'x'       => __('Not needed (or the second button)', 'tomatio'),
			'u'       => __('Undo the last decision', 'tomatio'),
			'space'   => __('Select, to decide several at once', 'tomatio'),
			'Esc'     => __('Cancel editing, or close this', 'tomatio'),
		];
		echo '<div class="ab-ri-help" role="dialog" aria-modal="true" aria-labelledby="ab-ri-help-title" hidden><div class="ab-ri-help-card">';
		echo '<h2 id="ab-ri-help-title">' . esc_html__('Keyboard shortcuts', 'tomatio') . '</h2><dl>';
		foreach ($keys as $key => $what) {
			echo '<dt><kbd>' . esc_html($key) . '</kbd></dt><dd>' . esc_html($what) . '</dd>';
		}
		echo '</dl><p><button type="button" class="button ab-ri-help-close">' . esc_html__('Close', 'tomatio') . '</button></p></div></div>';
	}
}
