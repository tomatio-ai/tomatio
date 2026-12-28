<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Mcp;

use AgentBrain\Modules\Identity\Capabilities;

/**
 * #1307: "Tool list" on a person's profile (Users > Profile > TomaTío):
 * the brain's choice, short or full, for the AI connections made as this
 * person and the agent connections they authorized (ToolList::mode()).
 *
 * Shown to anyone who may connect an AI (Capabilities::CAP_USE_MCP).
 * Saved as ToolList::USER_META; the brain's choice clears it.
 */
final class ToolListProfile {

	public const FIELD        = 'ab_tool_list';
	public const NONCE_ACTION = 'ab_tool_list_save';
	public const NONCE_FIELD  = 'ab_tool_list_nonce';

	/** The value that means "as the brain chooses". */
	public const BRAIN = 'brain';

	public static function register(): void {
		if (! function_exists('add_action')) {
			return;
		}

		add_action('show_user_profile', [self::class, 'render']);
		add_action('edit_user_profile', [self::class, 'render']);
		add_action('personal_options_update', [self::class, 'save']);
		add_action('edit_user_profile_update', [self::class, 'save']);
	}

	public static function render(\WP_User $user): void {
		$userId = (int) $user->ID;
		if (! current_user_can('edit_user', $userId) || ! user_can($userId, Capabilities::CAP_USE_MCP)) {
			return;
		}

		$own    = ToolList::choiceOf($userId);
		$chosen = $own === '' ? self::BRAIN : $own;
		$brain  = ToolList::brainDefault() === ToolList::FULL
			? __('full', 'tomatio')
			: __('short', 'tomatio');

		echo '<h2>' . esc_html__('TomaTío tool list', 'tomatio') . '</h2>';
		echo '<table class="form-table" role="presentation"><tr><th><label for="' . esc_attr(self::FIELD) . '">'
			. esc_html__('Tool list', 'tomatio') . '</label></th><td>';
		wp_nonce_field(self::NONCE_ACTION, self::NONCE_FIELD);

		$options = [
			/* translators: %s: the brain's choice, "short" or "full". */
			self::BRAIN     => sprintf(__('As the brain chooses (now %s)', 'tomatio'), $brain),
			ToolList::SHORT => __('Short: the most-used tools, plus tool-search and tool-run', 'tomatio'),
			ToolList::FULL  => __('Full: every tool the connection may use', 'tomatio'),
		];

		echo '<select name="' . esc_attr(self::FIELD) . '" id="' . esc_attr(self::FIELD) . '">';
		foreach ($options as $value => $label) {
			echo '<option value="' . esc_attr($value) . '"' . selected($chosen, $value, false) . '>' . esc_html($label) . '</option>';
		}
		echo '</select>';
		echo '<p class="description">' . esc_html__(
			'What your AI apps are shown when they ask this brain for its tools. With the short list they find every other tool with tool-search and use it with tool-run, except tools that delete, revoke or take something away, which need the full list. The full list costs an AI app far more of its context. Reconnect your AI apps after changing it.',
			'tomatio'
		) . '</p>';
		echo '</td></tr></table>';
	}

	public static function save(int $userId): void {
		// The field is only on the form for someone who may connect an AI; no nonce, nothing to save.
		if (! isset($_POST[self::NONCE_FIELD]) || ! wp_verify_nonce(sanitize_key(wp_unslash((string) $_POST[self::NONCE_FIELD])), self::NONCE_ACTION)) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above.
		if (! current_user_can('edit_user', $userId) || ! isset($_POST[self::FIELD])) {
			return;
		}

		self::apply($userId, sanitize_key(wp_unslash((string) $_POST[self::FIELD])));
		// phpcs:enable
	}

	/** Stores $choice ('short', 'full', or anything else for the brain's choice) for $userId. */
	public static function apply(int $userId, string $choice): void {
		if ($choice === ToolList::SHORT || $choice === ToolList::FULL) {
			update_user_meta($userId, ToolList::USER_META, $choice);

			return;
		}

		delete_user_meta($userId, ToolList::USER_META);
	}
}
