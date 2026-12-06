<?php

declare(strict_types=1);

namespace AgentBrain\Core;

/**
 * Tells an administrator that a database update did not finish (see
 * Migrations::runAll). The failure is kept in an option, so the notice shows
 * on later requests too. It names the module, the step and the cause, never
 * more than the exception message, and only to users who can manage options.
 */
final class MigrationNotice {

	public static function register(): void {
		add_action('admin_notices', [self::class, 'render']);
		add_action('network_admin_notices', [self::class, 'render']);
	}

	public static function render(): void {
		if (! current_user_can('manage_options')) {
			return;
		}

		$failure = get_option(Migrations::OPTION_FAILURE);
		if (! is_array($failure)) {
			return;
		}

		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html(sprintf(
				/* translators: 1: module id, 2: step number, 3: the error message. */
				__('TomaTio could not finish updating its database (%1$s step %2$d): %3$s. The site keeps working; features that need this change, such as proxy agents and proxy keys, may be unavailable. It tries again every few minutes.', 'tomatio'),
				(string) ($failure['module'] ?? ''),
				(int) ($failure['version'] ?? 0),
				(string) ($failure['message'] ?? '')
			))
		);
	}
}
