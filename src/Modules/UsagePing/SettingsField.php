<?php

declare(strict_types=1);

namespace AgentBrain\Modules\UsagePing;

use AgentBrain\Modules\Admin\SettingsHub;
use AgentBrain\Modules\Admin\Ui;

/**
 * The one checkbox for the usage count, at the very bottom of TomaTío's
 * Settings page, under every section. Disclosed, not promoted: no notice,
 * banner or onboarding step points to it.
 *
 * When a wp-config.php constant, the filter or the environment decides,
 * the box shows the effective state, disabled.
 */
final class SettingsField {

	public const ACTION = 'ab_save_usage_ping';
	public const FIELD  = 'ab_usage_ping';

	/** Its own nonce name, so its id never repeats the section form's _wpnonce. */
	public const NONCE = '_ab_usage_ping_nonce';

	public static function register(): void {
		add_action('admin_post_' . self::ACTION, [self::class, 'handleSave']);
	}

	public static function label(): string {
		return __('Send an anonymous monthly count (a random install ID and the TomaTío, PHP and WordPress versions) so the team knows how many people use TomaTío.', 'tomatio');
	}

	public static function renderBody(string $tab): void {
		$optionOn = Ping::optionOn();
		$enabled  = Ping::enabled();
		$forced   = $optionOn !== $enabled;

		echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="ab-usage-ping">';
		wp_nonce_field(self::ACTION, self::NONCE);
		echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '" />';
		echo '<input type="hidden" name="tab" value="' . esc_attr($tab) . '" />';
		echo '<p class="description"><label for="' . esc_attr(self::FIELD) . '">'
			. '<input type="checkbox" id="' . esc_attr(self::FIELD) . '" name="' . esc_attr(self::FIELD) . '" value="1"'
			. ($enabled ? ' checked="checked"' : '') . ($forced ? ' disabled="disabled"' : '') . ' /> '
			. esc_html(self::label()) . '</label>';
		if ($forced) {
			echo ' <em>' . esc_html__('This site\'s configuration decides this, so it cannot be changed here.', 'tomatio') . '</em>';
		}
		echo '</p>';
		if (! $forced) {
			echo Ui::saveBar('ab_usage_ping_submit'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui escapes what it emits.
		}
		echo '</form>';
	}

	public static function handleSave(): void {
		if (! current_user_can(SettingsHub::CAPABILITY)) {
			wp_die(esc_html__('You do not have permission to manage TomaTío settings.', 'tomatio'), 403);
		}

		check_admin_referer(self::ACTION, self::NONCE);

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above.
		self::save(isset($_POST[self::FIELD]) && wp_unslash($_POST[self::FIELD]) === '1');
		$tab = isset($_POST['tab']) ? sanitize_key(wp_unslash((string) $_POST['tab'])) : '';
		// phpcs:enable

		wp_safe_redirect(SettingsHub::url($tab));
		exit;
	}

	/** Store the checkbox and start or stop the daily check to match. */
	public static function save(bool $on): void {
		update_option(Ping::OPTION, $on ? '1' : '0');
		Ping::sync();
	}
}
