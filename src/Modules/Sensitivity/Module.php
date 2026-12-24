<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Sensitivity;

use AgentBrain\Core\ModuleInterface;
use AgentBrain\Modules\Memory\MemoryEdit;

/**
 * Sensitivity (#1551): a mark on an item (Marks), and a ceiling per agent
 * that keeps marked items from it (Ceiling). For an assistant from another
 * vendor that reads part of a brain: it holds a scope, and still never
 * gets what is marked sensitive in it.
 *
 * Marks are made when a memory is written (the router's answer), by a
 * curator on the Sensitive items page, by an agent that may change a
 * memory (memory-update), and once for old memories (Backfill).
 */
class Module implements ModuleInterface {

	public function id(): string {
		return 'sensitivity';
	}

	public function register(): void {
		add_filter('tomatio/recall_candidates', [Ceiling::class, 'filterRows'], 10, 2);
		add_filter('tomatio/brain_read_items', [Ceiling::class, 'filterRows'], 10, 2);
		add_filter('tomatio/briefing_sections', [Ceiling::class, 'filterSections'], 10, 2);
		add_filter('is_protected_meta', [Ceiling::class, 'protect'], 10, 2);

		add_action(Backfill::HOOK, [Backfill::class, 'run']);
		add_action('tomatio/audit', [self::class, 'onAudit']);
		add_action('deleted_post', [self::class, 'onDeletedPost']);
		Page::register();
	}

	/**
	 * A deleted memory takes its mark with it.
	 *
	 * @param mixed $event
	 */
	public static function onAudit($event): void {
		if (! is_array($event) || ($event['event'] ?? '') !== MemoryEdit::EVENT_DELETE || ($event['status'] ?? 'ok') !== 'ok') {
			return;
		}
		Marks::forget(Marks::KIND_MEMORY, (int) ($event['object_id'] ?? 0));
	}

	/**
	 * @param mixed $postId
	 */
	public static function onDeletedPost($postId): void {
		Marks::forget(Marks::KIND_POST, (int) $postId);
	}

	/**
	 * @return array<int, callable|string>
	 */
	public function migrations(): array {
		return [
			1 => static function (): void {
				if (! function_exists('dbDelta')) {
					require_once ABSPATH . 'wp-admin/includes/upgrade.php';
				}

				dbDelta(Marks::schema());
			},
		];
	}

	public function activate(): void {
	}

	public function deactivate(): void {
		$timestamp = wp_next_scheduled(Backfill::HOOK);
		if ($timestamp !== false) {
			wp_unschedule_event($timestamp, Backfill::HOOK);
		}
	}
}
