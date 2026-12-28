<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Ledger;

/**
 * #1262: every ten minutes, seal the open entries and get the new batches
 * timestamped (and, #1264, complete OpenTimestamps proofs whose Bitcoin
 * block has come). A brain that sleeps seals when it wakes; the timestamps
 * still show no later than when.
 */
final class Cron {

	public const HOOK = 'tomatio_ledger_seal';

	public const SCHEDULE = 'tomatio_ten_minutes';

	public static function register(): void {
		add_filter('cron_schedules', [self::class, 'schedules']); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- ten minutes keeps the unsealed window short.
		add_action(self::HOOK, static function (): void {
			self::run();
		});
		add_action('init', [self::class, 'schedule']);
	}

	/**
	 * @param mixed $schedules
	 * @return array<string, array{interval: int, display: string}>
	 */
	public static function schedules($schedules): array {
		$schedules = is_array($schedules) ? $schedules : [];
		if (! isset($schedules[self::SCHEDULE])) {
			$schedules[self::SCHEDULE] = ['interval' => 10 * MINUTE_IN_SECONDS, 'display' => 'Every ten minutes (TomaTío ledger)'];
		}

		return $schedules;
	}

	public static function schedule(): void {
		if (! has_filter('cron_schedules', [self::class, 'schedules'])) {
			add_filter('cron_schedules', [self::class, 'schedules']); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval
		}
		if (! wp_next_scheduled(self::HOOK)) {
			wp_schedule_event(time() + MINUTE_IN_SECONDS, self::SCHEDULE, self::HOOK);
		}
	}

	public static function unschedule(): void {
		wp_clear_scheduled_hook(self::HOOK);
	}

	/**
	 * @return array{sealed:array<int, int>, anchored:int, failed:int, upgraded:int}
	 */
	public static function run(): array {
		$sealed  = Sealer::run();
		$anchor  = Anchorer::run();
		$upgrade = OtsUpgrader::run();

		return ['sealed' => $sealed, 'anchored' => $anchor['anchored'], 'failed' => $anchor['failed'], 'upgraded' => $upgrade['upgraded']];
	}
}
