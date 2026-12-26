<?php

declare(strict_types=1);

namespace AgentBrain\Modules\MailIn;

use AgentBrain\Core\ModuleInterface;
use AgentBrain\Modules\Memory\MemoryEdit;

/**
 * Mail-in (#1547): a copy of forwarded email into one scope, without
 * giving anyone access to a mailbox.
 *
 * TomaTío is a project, not a mail service: the brain receives nothing by
 * itself. The brain owner's own mail provider or mail server takes the
 * mail and hands each message to Route with the brain's mail key. A scope
 * may have one inbound address (an unguessable token that can be changed
 * or switched off); a message for it is kept only when it comes from a
 * sender the scope's manager approved and the owner's mail server could
 * verify that sender (Verdict). Everything else is dropped and logged,
 * without its body (Store). A kept message is a memory marked as external
 * email (Intake), one per Message-ID, with its attachments as files.
 */
class Module implements ModuleInterface {

	public const CRON_HOOK = 'agent_brain_mail_in_prune';

	public function id(): string {
		return 'mail-in';
	}

	public function register(): void {
		add_action('rest_api_init', [Route::class, 'register']);
		Page::register();

		add_action(self::CRON_HOOK, static function (): void {
			Store::prune();
		});
		add_action('tomatio/audit', [self::class, 'onAudit']);
	}

	/**
	 * A deleted memory takes its attachments with it.
	 *
	 * @param mixed $event
	 */
	public static function onAudit($event): void {
		if (! is_array($event) || ($event['event'] ?? '') !== MemoryEdit::EVENT_DELETE || ($event['status'] ?? 'ok') !== 'ok') {
			return;
		}
		$memoryId = (int) ($event['object_id'] ?? 0);
		if ($memoryId > 0) {
			Store::deleteFilesOf($memoryId);
		}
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

				foreach (Store::schema() as $sql) {
					dbDelta($sql);
				}
			},
		];
	}

	public function activate(): void {
		if (! wp_next_scheduled(self::CRON_HOOK)) {
			wp_schedule_event(time(), 'daily', self::CRON_HOOK);
		}
	}

	public function deactivate(): void {
		$timestamp = wp_next_scheduled(self::CRON_HOOK);
		if ($timestamp !== false) {
			wp_unschedule_event($timestamp, self::CRON_HOOK);
		}
	}
}
