<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Sensitivity;

use AgentBrain\Core\Db;
use AgentBrain\Core\Hooks;
use AgentBrain\Modules\Memory\MemoryRepository;
use AgentBrain\Modules\Memory\Routing\Router;
use AgentBrain\Modules\Memory\Routing\RulesClassifier;

/**
 * #1551: the check of old memories. Memories written before marks existed
 * have none, so a ceiling would hide nothing of them. A person who manages
 * the brain starts this once: it reads every active memory, a batch at a
 * time in the background, and marks the ones the built-in word rules call
 * sensitive. The rules run inside the brain: no text leaves it, whatever
 * routing service is set.
 *
 * An item somebody or something already decided about is left as it is,
 * so running the check again never undoes a person's "not sensitive".
 */
final class Backfill {

	public const HOOK   = 'agent_brain_sensitive_check';
	public const OPTION = 'ab_sensitive_check';
	public const BATCH  = 300;
	public const EVENT  = 'sensitivity.check';

	/**
	 * @return array{state:string, last_id:int, checked:int, marked:int, started:string, finished:string}
	 */
	public static function status(): array {
		$stored = get_option(self::OPTION, []);
		$stored = is_array($stored) ? $stored : [];

		return [
			'state'    => in_array($stored['state'] ?? '', ['running', 'done'], true) ? (string) $stored['state'] : 'idle',
			'last_id'  => (int) ($stored['last_id'] ?? 0),
			'checked'  => (int) ($stored['checked'] ?? 0),
			'marked'   => (int) ($stored['marked'] ?? 0),
			'started'  => (string) ($stored['started'] ?? ''),
			'finished' => (string) ($stored['finished'] ?? ''),
		];
	}

	public static function start(int $actorId): void {
		if (self::status()['state'] === 'running') {
			return;
		}
		update_option(self::OPTION, ['state' => 'running', 'last_id' => 0, 'checked' => 0, 'marked' => 0, 'started' => gmdate('Y-m-d H:i:s'), 'finished' => ''], false);
		Hooks::action('audit', [
			'actor_id'    => $actorId,
			'event'       => self::EVENT,
			'status'      => 'ok',
			'object_type' => 'ab_memory',
			'object_id'   => '',
			'meta'        => ['step' => 'started'],
		]);
		self::next();
	}

	/** One batch. Schedules the next one until no memory is left. */
	public static function run(): void {
		$status = self::status();
		if ($status['state'] !== 'running') {
			return;
		}

		$rows = Db::getResults(
			'SELECT id, content, search_keys FROM ' . MemoryRepository::memoryTable() . " WHERE id > %d AND status = 'active' AND type <> 'voice' ORDER BY id ASC LIMIT %d",
			[$status['last_id'], self::BATCH]
		);

		foreach ($rows as $row) {
			$id                = (int) $row['id'];
			$status['last_id'] = $id;
			++$status['checked'];
			if (Marks::decided(Marks::KIND_MEMORY, $id)) {
				continue;
			}
			if (self::sensitive((string) $row['content'] . "\n" . (string) ($row['search_keys'] ?? '')) && Marks::set(Marks::KIND_MEMORY, $id, true, Marks::BY_CHECK)) {
				++$status['marked'];
			}
		}

		if (count($rows) < self::BATCH) {
			$status['state']    = 'done';
			$status['finished'] = gmdate('Y-m-d H:i:s');
			update_option(self::OPTION, $status, false);
			Hooks::action('audit', [
				'actor_id'    => 0,
				'event'       => self::EVENT,
				'status'      => 'ok',
				'object_type' => 'ab_memory',
				'object_id'   => '',
				'meta'        => ['step' => 'finished', 'checked' => $status['checked'], 'marked' => $status['marked']],
			]);

			return;
		}

		update_option(self::OPTION, $status, false);
		self::next();
	}

	/** Whether the built-in rules call a text sensitive, at the brain's own cut-off. */
	public static function sensitive(string $text): bool {
		$answers = (new RulesClassifier())->classify($text, Router::questions([]));

		return (float) ($answers[Router::Q_SENSITIVE]['yes'] ?? 0.0) >= Router::cut(Router::Q_SENSITIVE);
	}

	private static function next(): void {
		if (! wp_next_scheduled(self::HOOK)) {
			wp_schedule_single_event(time() + 5, self::HOOK);
		}
	}
}
