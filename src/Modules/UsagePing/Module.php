<?php

declare(strict_types=1);

namespace AgentBrain\Modules\UsagePing;

use AgentBrain\Core\ModuleInterface;

/**
 * The anonymous usage count (see Ping): one install event per site, then
 * one active event a month, to https://tomatio.ai/ping. Owns no tables.
 */
final class Module implements ModuleInterface {

	public function id(): string {
		return 'usage-ping';
	}

	public function register(): void {
		if (! function_exists('add_action')) {
			return;
		}

		add_action(Ping::CRON_HOOK, [Ping::class, 'onCron']);
		// Picks up a switch turned back on (a constant or filter removed)
		// and turns the daily check off when one was added.
		add_action('admin_init', [Ping::class, 'sync']);
		SettingsField::register();
	}

	/**
	 * @return array<int, callable|string>
	 */
	public function migrations(): array {
		return [
			// The first run after an update: a site without an install id
			// was running TomaTío already, so it gets one and its first ping
			// is "active", not "install". A new install got its id (and its
			// install event) from activate(), which runs before migrations.
			1 => static function (): void {
				Ping::sync(true);
			},
		];
	}

	public function activate(): void {
		Ping::sync();
	}

	public function deactivate(): void {
		// Nothing is sent on deactivation; the daily check stops.
		wp_clear_scheduled_hook(Ping::CRON_HOOK);
	}
}
