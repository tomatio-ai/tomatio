<?php

declare(strict_types=1);

namespace AgentBrain\Modules\ReadLog;

/**
 * Daily retention prune of the read log, per `ab_read_log_retention_days`
 * (default 180). 0 keeps nothing past the day's prune; the setting on the
 * Agents page allows 1 to 3650.
 */
final class Cron {

	public const HOOK                   = 'agent_brain_read_log_prune';
	public const OPTION_RETENTION_DAYS  = 'ab_read_log_retention_days';
	public const DEFAULT_RETENTION_DAYS = 180;
	public const MAX_RETENTION_DAYS     = 3650;

	public static function register(): void {
		add_action(self::HOOK, static function (): void {
			self::run();
		});
	}

	public static function activate(): void {
		if (! wp_next_scheduled(self::HOOK)) {
			wp_schedule_event(time(), 'daily', self::HOOK);
		}
	}

	public static function deactivate(): void {
		$timestamp = wp_next_scheduled(self::HOOK);
		if ($timestamp !== false) {
			wp_unschedule_event($timestamp, self::HOOK);
		}
	}

	public static function days(): int {
		$days = (int) get_option(self::OPTION_RETENTION_DAYS, self::DEFAULT_RETENTION_DAYS);

		return max(1, min(self::MAX_RETENTION_DAYS, $days > 0 ? $days : self::DEFAULT_RETENTION_DAYS));
	}

	public static function run(): int {
		return Repository::pruneOlderThan(self::days());
	}
}
