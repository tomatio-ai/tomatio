<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Mcp;

use AgentBrain\Core\AuthorizedBy;
use AgentBrain\Core\ClientApp;
use AgentBrain\Core\Conversation;
use AgentBrain\Modules\Identity\Capabilities;

/**
 * B353: save coverage, for curators. Per week and per app: how many
 * conversations called the brain, how many changed something, how many
 * saved a memory, and the conversations that changed things and saved
 * nothing (when, which app, how many calls). Counts only: never a memory's
 * text, a tool's arguments or who it was.
 *
 * It reads the `ability.invoked` audit rows, which carry the app and the
 * conversation since B353 (Audit\AbilityListener::conversationMeta());
 * rows from before carry neither and are not counted. A conversation is
 * one Core\Conversation key; a key that is not an MCP session (one per
 * person for apps that keep no session, such as the claude.ai connector)
 * is split into conversations wherever it was quiet for GAP_MINUTES.
 *
 * Apps are named by Core\ClientApp (B362), from the client label, the
 * user agent and the handshake fingerprint each call carries. The rules
 * are observed, not documented, so every app keeps the labels it sent
 * next to its name, and `seen` lists each label, user agent and
 * fingerprint with its calls and first and last use: the table that shows
 * whether apps that share a label differ elsewhere.
 *
 * Only for people who can view the audit log (curators and administrators)
 * or an AI acting for one; anyone else gets nothing.
 */
final class SaveCoverage {

	/** A key with no session starts a new conversation after this much quiet. */
	public const GAP_MINUTES = 30;

	public const WEEKS_DEFAULT = 4;
	public const WEEKS_MAX     = 12;

	/** Conversations listed under unsaved, at most. */
	public const LIST_MAX = 100;

	/** Audit rows read per query: the rows are streamed, never all held at once. */
	private const BATCH = 5000;

	/** Rows of `seen`, at most. */
	public const SEEN_MAX = 100;

	public const APPS_NOTE = 'Apps are named from what they send the brain (client label, user agent, handshake), as observed on a live brain on 22 Dec 2026, not as documented by Anthropic; an app update can change it, so each app lists the labels it sent (clients). Observed: claude-code builds ending in -ccs came from claude.ai chat in the Claude mobile app (claude.ai on the web not observed yet); claude-code with a plain version is Claude Code with its own MCP entry; Anthropic/ClaudeAI is the claude.ai connector, seen from the Claude Code desktop app (Cowork not observed yet, and it may send the same). seen lists every label, user agent and handshake fingerprint with its calls and first and last use. Calls from an app that keeps no MCP session are split into conversations wherever it was quiet for 30 minutes. Calls from before this was recorded are not counted.';

	public static function register(): void {
		if (! function_exists('wp_register_ability')) {
			return;
		}

		AbilityNames::registerOnce(AbilityNames::MEMORY_COVERAGE, [
			'label'               => __('See how many conversations saved a memory', 'tomatio'),
			'description'         => __('Save coverage, for curators: per week and per app, the conversations that called this brain, those that changed something (a TíoDay or backlog item, a page, a document) and those that saved a memory, plus the conversations that changed things and saved nothing (when, which app, how many calls). Counts only, never what was said or saved. weeks: how far back, 1 to 12 (default 4). Only for people who can view the audit log, or their AI.', 'tomatio'),
			'category'            => Module::CATEGORY,
			'input_schema'        => [
				'type'                 => 'object',
				'properties'           => [
					'weeks' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => self::WEEKS_MAX, 'description' => 'How many weeks back, this one included (default 4).' ],
				],
				'additionalProperties' => false,
			],
			'output_schema'       => [
				'type'       => 'object',
				'properties' => [
					'weeks'     => [ 'type' => 'array', 'description' => 'Each {week (ISO, such as 2026-W51), from (its Monday), apps [{app (its name), app_key, clients (the labels it sent, without build hash), conversations, changed, saved, changed_not_saved}], totals {conversations, changed, saved, changed_not_saved}}, newest first.' ],
					'unsaved'   => [ 'type' => 'array', 'description' => 'Conversations that changed something and saved no memory, newest first: {started (UTC), minutes, app, client (the label it sent), calls, changes, ref (the first 8 characters of the conversation hash)}.' ],
					'seen'      => [ 'type' => 'array', 'description' => 'What the apps sent, one row per app, client label (without build hash), user agent and handshake fingerprint: {app, client, user_agent, fingerprint, calls, first_seen, last_seen (UTC)}, by app then calls.' ],
					'apps_note' => [ 'type' => 'string' ],
					'message'   => [ 'type' => 'string' ],
				],
				'required'   => [ 'weeks', 'unsaved', 'seen', 'apps_note', 'message' ],
			],
			'permission_callback' => static fn (): bool => self::may(),
			'execute_callback'    => static function ($input) {
				if (! self::may()) {
					return new \WP_Error('ab_forbidden', 'Save coverage is for people who can view the audit log.', [ 'status' => 403 ]);
				}
				$input = is_array($input) ? $input : [];
				$weeks = isset($input['weeks']) && is_numeric($input['weeks']) ? (int) $input['weeks'] : self::WEEKS_DEFAULT;

				return self::report(max(1, min(self::WEEKS_MAX, $weeks)), time());
			},
		]);
	}

	/** The caller, or the person behind the caller's connection, may view the audit log. */
	public static function may(): bool {
		$userId = function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;
		if ($userId <= 0 || ! user_can($userId, Capabilities::CAP_USE_MCP)) {
			return false;
		}

		foreach (array_unique([ $userId, AuthorizedBy::id() ]) as $id) {
			if ($id > 0 && user_can($id, Capabilities::CAP_VIEW_AUDIT)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The report for the $weeks ISO weeks up to the one holding $now.
	 *
	 * @return array{weeks: array<int, array<string, mixed>>, unsaved: array<int, array<string, mixed>>, seen: array<int, array<string, mixed>>, apps_note: string, message: string}
	 */
	public static function report(int $weeks, int $now): array {
		// Monday 00:00 UTC of $now's ISO week.
		$monday = $now - ((int) gmdate('N', $now) - 1) * DAY_IN_SECONDS - ($now % DAY_IN_SECONDS);
		$since  = $monday - ($weeks - 1) * WEEK_IN_SECONDS;

		return self::fromRows(self::rows($since));
	}

	/**
	 * B357: the conversations of $actorIds since $since that changed
	 * something and saved no memory, newest first, as `unsaved` in
	 * fromRows(). The person's TíoDay lists them (DataStore\NotSaved).
	 *
	 * @param array<int, int> $actorIds
	 * @return array<int, array<string, mixed>>
	 */
	public static function unsavedFor(array $actorIds, int $since): array {
		$actorIds = array_values(array_unique(array_filter(array_map('intval', $actorIds), static fn (int $id): bool => $id > 0)));
		if ($actorIds === []) {
			return [];
		}

		return self::fromRows(self::rows($since, $actorIds))['unsaved'];
	}

	/**
	 * Builds the report from audit rows, oldest first. Pure: public for tests.
	 * Holds one small entry per conversation, never the rows.
	 *
	 * @param iterable<array{ts: int, ability: string, status: string, meta: array<string, mixed>}> $rows
	 * @return array{weeks: array<int, array<string, mixed>>, unsaved: array<int, array<string, mixed>>, seen: array<int, array<string, mixed>>, apps_note: string, message: string}
	 */
	public static function fromRows(iterable $rows): array {
		$conversations = [];
		$open          = [];
		$seen          = [];

		foreach ($rows as $row) {
			$meta = $row['meta'];
			$conv = is_string($meta['conv'] ?? null) ? $meta['conv'] : '';
			if (! Conversation::isHash($conv)) {
				continue;
			}
			$ability = AbilityNames::canonicalFor($row['ability']);
			// A call through tool-run or tool-read is logged again as the tool it ran.
			if (in_array($ability, [ AbilityNames::TOOL_RUN, AbilityNames::TOOL_READ ], true)) {
				continue;
			}

			$ts = $row['ts'];
			$i  = $open[ $conv ] ?? null;
			if ($i === null || (($meta['conv_by'] ?? '') !== Conversation::BY_SESSION && $ts - $conversations[ $i ]['end'] > self::GAP_MINUTES * 60)) {
				$conversations[] = [ 'conv' => $conv, 'start' => $ts, 'end' => $ts, 'app' => null, 'calls' => 0, 'changes' => 0, 'saved' => 0 ];
				$i               = array_key_last($conversations);
				$open[ $conv ]   = $i;
			}

			$client = is_string($meta['client'] ?? null) ? $meta['client'] : '';
			$agent  = is_string($meta['ua'] ?? null) ? $meta['ua'] : '';
			$print  = is_string($meta['fp'] ?? null) ? $meta['fp'] : '';
			$app    = ClientApp::of($client, $agent, $print);
			if ($conversations[ $i ]['app'] === null) {
				$conversations[ $i ]['app'] = $app;
			}
			$conversations[ $i ]['end'] = $ts;
			++$conversations[ $i ]['calls'];

			$ok = $row['status'] === 'ok';
			if ($ok && $ability === AbilityNames::MEMORY_WRITE) {
				++$conversations[ $i ]['saved'];
			} elseif ($ok && MemoryDue::isWork($ability)) {
				++$conversations[ $i ]['changes'];
			}

			$key = $app['name'] . "\n" . $app['client'] . "\n" . $agent . "\n" . $print;
			if (! isset($seen[ $key ])) {
				$seen[ $key ] = [ 'app' => $app['name'], 'client' => $app['client'] !== '' ? $app['client'] : 'none', 'user_agent' => $agent !== '' ? $agent : 'none', 'fingerprint' => $print !== '' ? $print : 'none', 'calls' => 0, 'first' => $ts, 'last' => $ts ];
			}
			++$seen[ $key ]['calls'];
			$seen[ $key ]['first'] = min($seen[ $key ]['first'], $ts);
			$seen[ $key ]['last']  = max($seen[ $key ]['last'], $ts);
		}

		$weeks   = [];
		$unsaved = [];
		foreach ($conversations as $c) {
			$week   = gmdate('o-\WW', $c['start']);
			$app    = $c['app'] ?? [ 'key' => ClientApp::UNKNOWN, 'name' => ClientApp::UNKNOWN, 'client' => '' ];
			$appKey = $app['key'];
			if (! isset($weeks[ $week ])) {
				$weeks[ $week ] = [ 'week' => $week, 'from' => gmdate('Y-m-d', (int) strtotime($week . '-1 UTC')), 'apps' => [], 'totals' => self::zero() ];
			}
			$counts = $weeks[ $week ]['apps'][ $appKey ] ?? [ 'app' => $app['name'], 'app_key' => $appKey, 'clients' => [] ] + self::zero();
			if ($app['client'] !== '' && ! in_array($app['client'], $counts['clients'], true) && count($counts['clients']) < 5) {
				$counts['clients'][] = $app['client'];
			}
			$total  = $weeks[ $week ]['totals'];
			foreach ([ 'conversations' => true, 'changed' => $c['changes'] > 0, 'saved' => $c['saved'] > 0, 'changed_not_saved' => $c['changes'] > 0 && $c['saved'] === 0 ] as $field => $yes) {
				if ($yes) {
					++$counts[ $field ];
					++$total[ $field ];
				}
			}
			$weeks[ $week ]['apps'][ $appKey ] = $counts;
			$weeks[ $week ]['totals']       = $total;

			if ($c['changes'] > 0 && $c['saved'] === 0) {
				$unsaved[] = [
					'started' => gmdate('Y-m-d\TH:i:s\Z', $c['start']),
					'minutes' => (int) floor(($c['end'] - $c['start']) / 60),
					'app'     => $app['name'],
					'client'  => $app['client'],
					'calls'   => $c['calls'],
					'changes' => $c['changes'],
					'ref'     => substr($c['conv'], 0, 8),
				];
			}
		}

		krsort($weeks);
		$weeks = array_values(array_map(static function (array $week): array {
			$apps = array_values(array_map(static function (array $app): array {
				sort($app['clients']);

				return $app;
			}, $week['apps']));
			usort($apps, static fn (array $a, array $b): int => $b['conversations'] <=> $a['conversations'] ?: strcmp($a['app'], $b['app']));
			$week['apps'] = $apps;

			return $week;
		}, $weeks));

		$unsaved = array_slice(array_reverse($unsaved), 0, self::LIST_MAX);

		$table = array_values(array_map(static fn (array $s): array => [
			'app'         => $s['app'],
			'client'      => $s['client'],
			'user_agent'  => $s['user_agent'],
			'fingerprint' => $s['fingerprint'],
			'calls'       => $s['calls'],
			'first_seen'  => gmdate('Y-m-d\TH:i:s\Z', $s['first']),
			'last_seen'   => gmdate('Y-m-d\TH:i:s\Z', $s['last']),
		], $seen));
		usort($table, static fn (array $a, array $b): int => strcmp($a['app'], $b['app']) ?: $b['calls'] <=> $a['calls'] ?: strcmp($a['client'], $b['client']));

		$count   = count($conversations);
		$missed  = array_sum(array_map(static fn (array $w): int => $w['totals']['changed_not_saved'], $weeks));
		$message = $count === 0
			? 'No conversation is recorded in these weeks yet: the app and conversation are recorded on tool calls from this version on.'
			: sprintf('%d conversation(s) in %d week(s); %d changed something and saved no memory.', $count, count($weeks), $missed);

		return [
			'weeks'     => $weeks,
			'unsaved'   => $unsaved,
			'seen'      => array_slice($table, 0, self::SEEN_MAX),
			'apps_note' => self::APPS_NOTE,
			'message'   => $message,
		];
	}

	/** The app's plain name (Core\ClientApp), from its client label alone. */
	public static function appName(string $client): string {
		return ClientApp::of($client)['name'];
	}

	/** @return array{conversations: int, changed: int, saved: int, changed_not_saved: int} */
	private static function zero(): array {
		return [ 'conversations' => 0, 'changed' => 0, 'saved' => 0, 'changed_not_saved' => 0 ];
	}

	/**
	 * The `ability.invoked` rows since $since that carry a conversation,
	 * oldest first, read BATCH at a time; only those of $actorIds when given.
	 *
	 * @param array<int, int> $actorIds
	 * @return \Generator<int, array{ts: int, ability: string, status: string, meta: array<string, mixed>}>
	 */
	private static function rows(int $since, array $actorIds = []): \Generator {
		global $wpdb;

		$table  = $wpdb->prefix . 'ab_audit';
		$actors = $actorIds === [] ? '' : ' AND actor_id IN (' . implode(', ', array_fill(0, count($actorIds), '%d')) . ')';
		$after  = 0;
		do {
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- Db::prepare() is the enforcement point; the table name is fixed; $actors holds placeholders only.
			$found = $wpdb->get_results(\AgentBrain\Core\Db::prepare(
				"SELECT id, ts, object_id, status, meta FROM {$table}
					WHERE id > %d AND event = %s AND ts >= %s AND meta LIKE %s{$actors}
					ORDER BY id ASC LIMIT %d",
				array_merge([ $after, 'ability.invoked', gmdate('Y-m-d H:i:s', $since), '%"conv":%' ], $actorIds, [ self::BATCH ])
			), ARRAY_A);
			// phpcs:enable
			$found = is_array($found) ? $found : [];

			foreach ($found as $row) {
				$after = max($after, (int) $row['id']);
				$meta  = json_decode((string) ($row['meta'] ?? ''), true);
				$ts    = strtotime((string) $row['ts'] . ' UTC');
				if (! is_array($meta) || $ts === false) {
					continue;
				}
				yield [ 'ts' => $ts, 'ability' => (string) $row['object_id'], 'status' => (string) $row['status'], 'meta' => $meta ];
			}
		} while (count($found) === self::BATCH);
	}
}
