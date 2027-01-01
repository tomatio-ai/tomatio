<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Admin;

use AgentBrain\Core\Db;
use AgentBrain\Modules\Backlog\Backlog;
use AgentBrain\Modules\Backlog\Project;
use AgentBrain\Modules\DataStore\StoreData;
use AgentBrain\Modules\DataStore\TioDay;
use AgentBrain\Modules\Identity\Scopes;
use AgentBrain\Modules\Memory\MemoryRepository;

/**
 * The picture of the brain at the top of the signed-in home page
 * (HomeWorkspace), for the people who manage it: memories saved per day,
 * what each scope holds, who can do the person's open TíoDay tasks, the
 * backlog with its next releases, and where the documents stand.
 *
 * Counts, and the titles of the person's own work in flight; never memory
 * content. Every number keeps the rule of the page it summarises: memories
 * by the viewer's read scopes (a manager who holds none gets brain-wide
 * totals, as OverviewData does, but no list of scopes), documents by the
 * list the home page already filtered, the viewer's own TíoDay only, and a
 * backlog only when they may read it.
 *
 * A part that fails or has nothing to show is left out: the home page must
 * open whatever state the brain is in.
 *
 * The same numbers are the `overview` feed of a home view, a page from an
 * extension that draws the brain its own way (Extensions\HomeViews); docs()
 * is that feed's contract.
 */
final class HomeOverview {

	public const DAYS = 14;

	private const SCOPES_SHOWN   = 8;
	private const FLIGHT_SHOWN   = 5;
	private const RELEASES_SHOWN = 4;

	/** Work in flight nobody updated for this many days is marked. */
	private const QUIET_DAYS = 3;

	/**
	 * @param array<int, array<string, mixed>> $items The artifacts HomeWorkspace lists for this person.
	 * @return array{memories?:array<string, mixed>, scopes?:array<int, array{name:string, documents:int, memories:int, days:array<int, int>}>, tioday?:array<string, mixed>, backlog?:array<string, mixed>, stages?:array<string, int>}
	 */
	public static function view(int $userId, array $items, ?int $now = null): array {
		$now = $now ?? time();
		$out = [];

		$parts = [
			'memories' => static fn (): array => self::memories($userId, $now),
			'tioday'   => static fn (): array => self::tioday($userId, $now),
			'backlog'  => static fn (): array => self::backlog($userId),
			'stages'   => static fn (): array => self::stages($items),
		];
		foreach ($parts as $name => $read) {
			try {
				$part = $read();
			} catch (\Throwable $e) {
				$part = [];
			}
			if ($part !== []) {
				$out[$name] = $part;
			}
		}

		$scopes = self::scopes($items, $out['memories']['by_scope'] ?? []);
		if ($scopes !== []) {
			$out['scopes'] = $scopes;
		}

		return $out;
	}

	/**
	 * Active memories saved on each of the last DAYS days (UTC), and per
	 * scope over the same days, without the copies the brain makes of page
	 * items (StoreMemory), which would count a TíoDay entry as a memory.
	 *
	 * @return array{days:array<string, int>, total:int, by_scope:array<int, array<string, int>>}
	 */
	private static function memories(int $userId, int $now): array {
		$scopeIds = array_values(array_filter(array_map('intval', (new Scopes())->readScopeIds($userId)), static fn (int $id): bool => $id > 0));
		$first    = gmdate('Y-m-d', $now - (self::DAYS - 1) * DAY_IN_SECONDS);
		$params   = [$first . ' 00:00:00', 'page store %'];
		$sql      = 'SELECT scope_id, DATE(created) AS day, COUNT(*) AS c FROM ' . MemoryRepository::memoryTable()
			. " WHERE status = 'active' AND created >= %s AND (search_keys IS NULL OR search_keys NOT LIKE %s)";
		if ($scopeIds !== []) {
			$sql   .= ' AND scope_id IN (' . implode(', ', array_fill(0, count($scopeIds), '%d')) . ')';
			$params = array_merge($params, $scopeIds);
		}

		$days = [];
		for ($i = self::DAYS - 1; $i >= 0; $i--) {
			$days[gmdate('Y-m-d', $now - $i * DAY_IN_SECONDS)] = 0;
		}

		$byScope = [];
		foreach (Db::getResults($sql . ' GROUP BY scope_id, DATE(created)', $params) as $row) {
			$day = (string) ($row['day'] ?? '');
			if (! isset($days[$day])) {
				continue;
			}
			$count      = (int) ($row['c'] ?? 0);
			$days[$day] += $count;
			$scopeId    = (int) ($row['scope_id'] ?? 0);
			if ($scopeIds !== [] && $scopeId > 0) {
				$byScope[$scopeId]     ??= array_fill_keys(array_keys($days), 0);
				$byScope[$scopeId][$day] = $count;
			}
		}

		return ['days' => $days, 'total' => array_sum($days), 'by_scope' => $byScope];
	}

	/**
	 * @param array<int, array<string, mixed>> $items
	 * @param array<int, array<string, int>> $memories New memories per day, by scope id.
	 * @return array<int, array{name:string, documents:int, memories:int, days:array<int, int>}>
	 */
	private static function scopes(array $items, array $memories): array {
		$rows = [];
		foreach ($items as $item) {
			$id          = (int) ($item['scope_id'] ?? 0);
			$rows[$id] ??= ['name' => (string) $item['scope'], 'documents' => 0, 'memories' => 0, 'days' => []];
			++$rows[$id]['documents'];
		}
		foreach ($memories as $id => $days) {
			if (! isset($rows[$id])) {
				$term = get_term($id, Scopes::TAXONOMY);
				if (! $term instanceof \WP_Term) {
					continue;
				}
				$rows[$id] = ['name' => html_entity_decode($term->name, ENT_QUOTES, 'UTF-8'), 'documents' => 0, 'memories' => 0, 'days' => []];
			}
			$rows[$id]['memories'] = array_sum($days);
			$rows[$id]['days']     = array_values($days);
		}
		usort($rows, static fn (array $a, array $b): int => [$b['memories'], $b['documents'], $a['name']] <=> [$a['memories'], $a['documents'], $b['name']]);

		return $rows;
	}

	/**
	 * The person's own TíoDay, never anyone else's.
	 *
	 * @return array{url:string, open:int, who:array<string, int>, flight:array<int, array{title:string, quiet:int}>}|array{}
	 */
	private static function tioday(int $userId, int $now): array {
		$id = TioDay::forPerson($userId);
		if ($id <= 0) {
			return [];
		}

		$who = ['human' => 0, 'go' => 0, 'ai' => 0, '' => 0];
		foreach (StoreData::list($id, 'tasks') as $doc) {
			$task = $doc['value'] ?? null;
			if (! is_array($task) || array_is_list($task) || ($task['status'] ?? 'open') === 'done') {
				continue;
			}
			$can = is_string($task['who_can'] ?? null) && isset($who[$task['who_can']]) ? $task['who_can'] : '';
			++$who[$can];
		}

		$flight = [];
		foreach (StoreData::list($id, 'inflight') as $doc) {
			$item = $doc['value'] ?? null;
			if (! is_array($item) || ! is_string($item['title'] ?? null)) {
				continue;
			}
			$at       = strtotime((string) ($doc['updated_at'] ?? '') . ' UTC');
			$flight[] = ['title' => $item['title'], 'quiet' => $at === false ? 0 : max(0, intdiv($now - $at, DAY_IN_SECONDS))];
		}
		usort($flight, static fn (array $a, array $b): int => $b['quiet'] <=> $a['quiet']);

		return ['url' => TioDay::url($id), 'open' => array_sum($who), 'who' => $who, 'flight' => $flight];
	}

	/**
	 * The one backlog the person may read (Backlog::resolve); none when there
	 * is no backlog, or several to choose between.
	 *
	 * @return array{url:string, bands:array<string, int>, next:string, plan:array<int, array{version:string, title:string, items:int}>}|array{}
	 */
	private static function backlog(int $userId): array {
		$id = Backlog::resolve(0, $userId);
		if ($id instanceof \WP_Error) {
			return [];
		}
		$project = Project::get($id, ['limit' => 1]);
		if ($project instanceof \WP_Error) {
			return [];
		}

		$plan = [];
		foreach (array_slice((array) ($project['releases']['plan'] ?? []), 0, self::RELEASES_SHOWN) as $release) {
			$plan[] = [
				'version' => (string) ($release['version'] ?? ''),
				'title'   => (string) ($release['title'] ?? ''),
				'items'   => count((array) ($release['items'] ?? [])),
			];
		}

		return [
			'url'   => (string) ($project['url'] ?? ''),
			'bands' => array_map('intval', (array) ($project['counts'] ?? [])),
			'next'  => (string) ($project['releases']['next'] ?? ''),
			'plan'  => $plan,
		];
	}

	/**
	 * Written documents by stage. HTML pages have no stages (they stay at the
	 * first one for good), so they are not counted here.
	 *
	 * @param array<int, array<string, mixed>> $items
	 * @return array<string, int>
	 */
	private static function stages(array $items): array {
		$counts = array_fill_keys(\AgentBrain\Modules\Artifacts\Cpts::stages(), 0);
		foreach ($items as $item) {
			$stage = (string) ($item['stage'] ?? '');
			if (isset($counts[$stage])) {
				++$counts[$stage];
			}
		}

		return array_sum($counts) > 0 ? $counts : [];
	}

	/**
	 * The `overview` feed: self::view() as the documents a home view reads
	 * with tomatio.store.list('overview'). One document per part, and only
	 * the parts there are:
	 *
	 *  - brain:     {name, today (YYYY-MM-DD, UTC), days (how many days the counts cover)}
	 *  - memories:  {total, days: [{date, count}] oldest first}
	 *  - scopes:    {list: [{name, memories, documents, days: [count per day, oldest first, or empty]}]}
	 *  - tasks:     {open, human, go, ai, unsaid, url, flight: [{title, quiet (whole days)}]}, the viewer's own
	 *  - backlog:   {inbox, now, next, later, next_release, url, plan: [{version, title, items}]}
	 *  - documents: {outline, drafting, revising, ready, assembled}
	 *
	 * Fields are only ever added; a page ignores what it does not know.
	 *
	 * @param array<string, mixed> $view self::view()
	 * @return list<array{key:string, value:array<string, mixed>}>
	 */
	public static function docs(array $view, string $brain, ?int $now = null): array {
		$docs = [['key' => 'brain', 'value' => ['name' => $brain, 'today' => gmdate('Y-m-d', $now ?? time()), 'days' => self::DAYS]]];
		if (isset($view['memories'])) {
			$days = [];
			foreach ($view['memories']['days'] as $date => $count) {
				$days[] = ['date' => (string) $date, 'count' => (int) $count];
			}
			$docs[] = ['key' => 'memories', 'value' => ['total' => (int) $view['memories']['total'], 'days' => $days]];
		}
		if (isset($view['scopes'])) {
			$docs[] = ['key' => 'scopes', 'value' => ['list' => array_values($view['scopes'])]];
		}
		if (isset($view['tioday'])) {
			$who    = $view['tioday']['who'];
			$docs[] = ['key' => 'tasks', 'value' => ['open' => (int) $view['tioday']['open'], 'human' => $who['human'], 'go' => $who['go'], 'ai' => $who['ai'], 'unsaid' => $who[''], 'url' => (string) $view['tioday']['url'], 'flight' => $view['tioday']['flight']]];
		}
		if (isset($view['backlog'])) {
			$docs[] = ['key' => 'backlog', 'value' => $view['backlog']['bands'] + ['next_release' => (string) $view['backlog']['next'], 'url' => (string) $view['backlog']['url'], 'plan' => $view['backlog']['plan']]];
		}
		if (isset($view['stages'])) {
			$docs[] = ['key' => 'documents', 'value' => $view['stages']];
		}

		return $docs;
	}

	/**
	 * @param array<string, mixed> $view self::view()
	 */
	public static function render(array $view): string {
		$cards = '';

		if (isset($view['memories'])) {
			$cards .= self::memoriesCard($view['memories']);
		}
		if (isset($view['scopes'])) {
			$cards .= self::scopesCard($view['scopes'], isset($view['memories']));
		}
		if (isset($view['tioday'])) {
			$cards .= self::tiodayCard($view['tioday']);
		}
		if (isset($view['backlog'])) {
			$cards .= self::backlogCard($view['backlog']);
		}
		if (isset($view['stages'])) {
			$names = [
				'outline'   => __('Outline', 'tomatio'),
				'drafting'  => __('Drafting', 'tomatio'),
				'revising'  => __('Revising', 'tomatio'),
				'ready'     => __('Ready', 'tomatio'),
				'assembled' => __('Assembled', 'tomatio'),
			];
			$rows = [];
			foreach ($view['stages'] as $stage => $count) {
				$rows[] = [$names[$stage] ?? (string) $stage, (int) $count];
			}
			// Half a row when it pairs with a lone card, the whole row otherwise.
			$cards .= self::card(__('Documents by stage', 'tomatio'), self::bars($rows), '', isset($view['tioday']) === isset($view['backlog']));
		}

		return $cards === '' ? '' : '<div class="ov">' . $cards . '</div>';
	}

	/**
	 * @param array<string, mixed> $memories
	 */
	private static function memoriesCard(array $memories): string {
		$peak = max(1, ...array_values($memories['days']));
		$cols = '';
		foreach ($memories['days'] as $day => $count) {
			$at    = (int) strtotime($day . ' 00:00:00 UTC');
			$label = (string) wp_date('j M', $at, new \DateTimeZone('UTC'));
			$cols .= '<li title="' . esc_attr($label . ': ' . number_format_i18n($count)) . '"><span class="n">' . esc_html(number_format_i18n($count)) . '</span>'
				. '<i style="height:' . (int) round($count / $peak * 100) . 'px"></i>'
				. '<span class="d">' . esc_html((string) wp_date('j', $at, new \DateTimeZone('UTC'))) . '<span class="sr"> ' . esc_html((string) wp_date('F', $at, new \DateTimeZone('UTC'))) . '</span></span></li>';
		}

		return self::card(
			/* translators: %d: number of days. */
			sprintf(__('Memories saved, last %d days', 'tomatio'), count($memories['days'])),
			'<ol class="cols">' . $cols . '</ol>',
			number_format_i18n((int) $memories['total']),
			true
		);
	}

	/**
	 * @param array<int, array{name:string, documents:int, memories:int, days:array<int, int>}> $scopes
	 */
	private static function scopesCard(array $scopes, bool $withMemories): string {
		$maxDocs = max(1, ...array_column($scopes, 'documents'));
		$maxMems = max(1, ...array_column($scopes, 'memories'));
		$html    = '';
		foreach (array_slice($scopes, 0, self::SCOPES_SHOWN) as $scope) {
			$html .= '<div class="sc"><b>' . esc_html($scope['name']) . '</b>'
				. ($withMemories ? self::bar(__('New memories', 'tomatio'), $scope['memories'], $maxMems) : '')
				. self::bar(__('Documents', 'tomatio'), $scope['documents'], $maxDocs) . '</div>';
		}
		$more = count($scopes) - self::SCOPES_SHOWN;
		if ($more > 0) {
			/* translators: %d: number of scopes not listed. */
			$html .= '<p class="note">' . esc_html(sprintf(_n('and %d more scope', 'and %d more scopes', $more, 'tomatio'), $more)) . '</p>';
		}

		return self::card(__('By scope', 'tomatio'), '<div class="scs">' . $html . '</div>', '', true);
	}

	/**
	 * @param array<string, mixed> $tioday
	 */
	private static function tiodayCard(array $tioday): string {
		$html = self::bars([
			[__('Only a person', 'tomatio'), $tioday['who']['human']],
			[__('AI, after your go', 'tomatio'), $tioday['who']['go']],
			[__('AI, now', 'tomatio'), $tioday['who']['ai']],
			[__('Not said', 'tomatio'), $tioday['who']['']],
		]);
		if ($tioday['flight'] !== []) {
			$html .= '<p class="sub">' . esc_html__('In flight', 'tomatio') . '</p><ul class="lines">';
			foreach (array_slice($tioday['flight'], 0, self::FLIGHT_SHOWN) as $item) {
				/* translators: %d: number of days. */
				$quiet = $item['quiet'] >= self::QUIET_DAYS ? ' <span class="quiet">' . esc_html(sprintf(_n('quiet for %d day', 'quiet for %d days', $item['quiet'], 'tomatio'), $item['quiet'])) . '</span>' : '';
				$html .= '<li>' . esc_html($item['title']) . $quiet . '</li>';
			}
			$html .= '</ul>';
			$more  = count($tioday['flight']) - self::FLIGHT_SHOWN;
			if ($more > 0) {
				/* translators: %d: number of items not listed. */
				$html .= '<p class="note">' . esc_html(sprintf(__('and %d more', 'tomatio'), $more)) . '</p>';
			}
		}

		return self::card(__('Your open tasks', 'tomatio'), $html, number_format_i18n((int) $tioday['open']), false, (string) $tioday['url'], __('Open TíoDay', 'tomatio'));
	}

	/**
	 * @param array<string, mixed> $backlog
	 */
	private static function backlogCard(array $backlog): string {
		$html = self::bars([
			[__('Inbox', 'tomatio'), $backlog['bands']['inbox'] ?? 0],
			[__('Now', 'tomatio'), $backlog['bands']['now'] ?? 0],
			[__('Next', 'tomatio'), $backlog['bands']['next'] ?? 0],
			[__('Later', 'tomatio'), $backlog['bands']['later'] ?? 0],
		]);
		if ($backlog['plan'] !== []) {
			$html .= '<p class="sub">' . esc_html__('Coming releases', 'tomatio') . '</p><ul class="lines">';
			foreach ($backlog['plan'] as $release) {
				/* translators: %d: number of backlog items. */
				$items = sprintf(_n('%d item', '%d items', $release['items'], 'tomatio'), $release['items']);
				$html .= '<li><b>' . esc_html($release['version']) . '</b> ' . esc_html($items . ($release['title'] !== '' ? ' · ' . $release['title'] : '')) . '</li>';
			}
			$html .= '</ul>';
		}

		return self::card(__('Backlog', 'tomatio'), $html, number_format_i18n((int) array_sum($backlog['bands'])), false, (string) $backlog['url'], __('Open the backlog', 'tomatio'));
	}

	private static function card(string $title, string $body, string $figure = '', bool $wide = false, string $url = '', string $link = ''): string {
		return '<section class="card' . ($wide ? ' wide' : '') . '"><h3>' . esc_html($title) . ($figure !== '' ? '<span class="fig">' . esc_html($figure) . '</span>' : '') . '</h3>' . $body
			. ($url !== '' ? '<p class="go"><a href="' . esc_url($url, ['https', 'http']) . '">' . esc_html($link) . '</a></p>' : '') . '</section>';
	}

	/**
	 * @param array<int, array{0:string, 1:int}> $rows
	 */
	private static function bars(array $rows): string {
		$max = max(1, ...array_column($rows, 1));

		return implode('', array_map(static fn (array $row): string => self::bar($row[0], (int) $row[1], $max), $rows));
	}

	private static function bar(string $label, int $count, int $max): string {
		$width = $count > 0 ? max(1, (int) round($count / $max * 100)) : 0;

		return '<div class="bar"><span class="lb">' . esc_html($label) . '</span><span class="tr" aria-hidden="true"><i style="width:' . $width . '%"></i></span><span class="vl">' . esc_html(number_format_i18n($count)) . '</span></div>';
	}

	/** Uses the variables HomeWorkspace::css() sets, so a brain's accent and design system carry over. */
	public static function css(): string {
		return '.ov{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;margin:12px 0 8px}'
			. '.card{background:var(--surface);border:1px solid var(--line);border-radius:10px;padding:16px;min-width:0}.card.wide{grid-column:1/-1}'
			. '.card h3{display:flex;align-items:baseline;justify-content:space-between;gap:12px;margin:0 0 12px;font-size:15px;font-weight:600}'
			. '.card .fig{font-size:22px;font-variant-numeric:tabular-nums}'
			. '.cols{display:flex;align-items:flex-end;gap:6px;height:146px;margin:0;padding:0;list-style:none}'
			. '.cols li{flex:1;min-width:0;display:flex;flex-direction:column;align-items:center;gap:4px;font-size:12px;font-variant-numeric:tabular-nums}'
			. '.cols i{display:block;width:100%;max-width:36px;background:var(--accent);border-radius:4px 4px 0 0}.cols .d{color:var(--muted);border-top:1px solid var(--line);width:100%;text-align:center}'
			. '.bar{display:flex;align-items:center;gap:10px;margin:7px 0;font-size:14px}.bar .lb{flex:0 0 8.5em;min-width:0}'
			. '.bar .tr{flex:1;min-width:0;height:10px;border-radius:4px;background:var(--line);overflow:hidden}.bar .tr i{display:block;height:100%;background:var(--accent);border-radius:0 4px 4px 0}'
			. '.bar .vl{flex:0 0 3em;text-align:right;font-variant-numeric:tabular-nums}'
			. '.scs{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px 28px}.sc b{font-weight:600;font-size:14px;overflow-wrap:anywhere}'
			. '.sub{margin:14px 0 4px;font-size:13px;color:var(--muted)}.lines{margin:0;padding-left:18px;font-size:14px}.lines li{margin:3px 0;overflow-wrap:anywhere}'
			. '.quiet{color:var(--event);font-size:13px;white-space:nowrap}.note{margin:8px 0 0;font-size:13px;color:var(--muted)}'
			. '.go{margin:12px 0 0;font-size:14px}.go a{color:var(--accent-ink)}'
			. '@media (max-width:640px){.ov,.scs{grid-template-columns:minmax(0,1fr)}.cols{gap:3px}.cols li{font-size:11px}}';
	}
}
