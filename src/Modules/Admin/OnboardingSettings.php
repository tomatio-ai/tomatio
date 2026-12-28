<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Admin;

use AgentBrain\Modules\Identity\Capabilities;
use AgentBrain\Modules\Identity\ProxyAgent;
use AgentBrain\Modules\Mcp\ServerIdentity;
use AgentBrain\Modules\Mcp\ToolList;
use AgentBrain\Modules\OAuth\DelegatedAuthority;
use AgentBrain\Modules\OAuth\RoleSwitching;
use AgentBrain\Modules\Recall\Briefing;
use AgentBrain\Modules\Recall\Orientation;

/**
 * Settings > Briefing (slug onboarding; called Onboarding before #751): what this brain is for (told to every AI app that
 * connects, #580), the team's house rules (included in every agent
 * briefing) and a preview of exactly what a chosen agent sees on its first
 * briefings. The orientation itself is generated live (Recall\Orientation).
 */
final class OnboardingSettings {

	public const ACTION = 'agent_brain_save_house_rules';

	public static function register(): void {
		add_action('admin_post_' . self::ACTION, [self::class, 'handleSave']);
	}

	/**
	 * Tab body (SettingsHub already checked the capability).
	 */
	public static function renderBody(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only result flag set by our own redirect.
		if (isset($_GET['ab_onboarding_saved'])) {
			echo Notices::html('success', __('Briefing settings saved.', 'tomatio')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Notices::html() escapes.
		}

		// The template is only ever a placeholder, never the stored value.
		$rules   = Orientation::houseRules();
		$purpose = ServerIdentity::purpose();
		$default = sprintf(
			/* translators: %s: the brain's name. */
			__('%s is this team\'s TomaTío brain: its shared memory, decisions, knowledge and documents.', 'tomatio'),
			ServerIdentity::brandName()
		);
		$tokens     = Briefing::defaultTokenBudget();
		$switching  = RoleSwitching::enabled();
		$delegation = DelegatedAuthority::allowed();
		$proxies    = ProxyAgent::enabled();
		$toolList   = ToolList::brainDefault();

		echo '<section class="ab-ui-card"><h3 class="ab-ui-kicker">' . esc_html__('What every agent is told', 'tomatio') . '</h3>';
		echo '<p class="description">' . esc_html__('Every agent gets an orientation with its first briefings: who it is on this brain, what it may read and write, who the people are, and how review works. It is generated from the brain itself, so it stays accurate. Add your house rules below; they are included in every briefing.', 'tomatio') . '</p>';

		echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
		wp_nonce_field(self::ACTION);
		echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '" />';

		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui escapes what it emits.
		echo Ui::setting(
			__('What this brain is for', 'tomatio'),
			$purpose !== ''
				? esc_html__('Your own line, told to every AI app when it connects.', 'tomatio')
				/* translators: %s: the default sentence. */
				: esc_html(sprintf(__('Not written yet, so apps hear: "%s"', 'tomatio'), $default)),
			'<input type="text" name="ab_brain_purpose" id="ab-brain-purpose" class="large-text" maxlength="' . esc_attr((string) ServerIdentity::PURPOSE_MAX) . '" value="' . esc_attr($purpose) . '" />',
			'ab-brain-purpose',
			'<p>' . esc_html(sprintf(
				/* translators: %s: maximum length. */
				__('One line, up to %s characters, so an app with many connectors knows when to ask this brain. For example: "Acme\'s product brain: our roadmap, customer decisions and release notes."', 'tomatio'),
				ServerIdentity::PURPOSE_MAX
			)) . '</p>',
			true
		);
		echo Ui::setting(
			__('House rules', 'tomatio'),
			$rules !== ''
				? esc_html__('Written. They are included in every briefing.', 'tomatio')
				: esc_html__('None yet.', 'tomatio'),
			'<textarea name="ab_house_rules" id="ab-house-rules" rows="8" class="large-text" placeholder="' . esc_attr(Orientation::template()) . '">' . esc_textarea($rules) . '</textarea>',
			'ab-house-rules',
			'<p>' . esc_html__('Plain text, up to 4,000 characters. What you are building, who decides what, how you like to work. Leave empty for none.', 'tomatio') . '</p>',
			true
		);
		echo Ui::setting(
			__('Default briefing size (tokens)', 'tomatio'),
			esc_html(sprintf(
				/* translators: 1: token budget, 2: about how many characters that is. */
				__('%1$s tokens, about %2$s characters.', 'tomatio'),
				number_format_i18n($tokens),
				number_format_i18n($tokens * 4)
			)),
			'<input type="number" name="ab_briefing_default_tokens" id="ab-briefing-tokens" class="small-text" min="' . esc_attr((string) Briefing::MIN_BUDGET) . '" max="' . esc_attr((string) Briefing::MAX_BUDGET) . '" step="100" value="' . esc_attr((string) $tokens) . '" />',
			'ab-briefing-tokens',
			'<p>' . esc_html(sprintf(
				/* translators: 1: default budget, 2: minimum, 3: maximum. */
				__('How much a context briefing may carry when the agent does not ask for a size (default %1$s, allowed %2$s to %3$s; roughly four characters per token). Working memory, recent episodes, approved knowledge and procedures share it; about a third is kept for knowledge and procedures. Items longer than their share are cut with a pointer to read the rest. To carry a project\'s essentials in full, pin them: use "Pin to briefings" on the Knowledge or Procedures list. Pinned items are briefed whole, before recent items, and the budget should be large enough to hold them.', 'tomatio'),
				Briefing::DEFAULT_TOKEN_BUDGET,
				Briefing::MIN_BUDGET,
				Briefing::MAX_BUDGET
			)) . '</p>'
		);
		// #1307: the short tool list.
		$toolListSelect = '<select name="ab_tool_list" id="ab-tool-list">'
			. '<option value="' . esc_attr(ToolList::SHORT) . '"' . selected($toolList, ToolList::SHORT, false) . '>' . esc_html__('Short: the most-used tools, plus tool-search and tool-run', 'tomatio') . '</option>'
			. '<option value="' . esc_attr(ToolList::FULL) . '"' . selected($toolList, ToolList::FULL, false) . '>' . esc_html__('Full: every tool the connection may use', 'tomatio') . '</option>'
			. '</select>';
		echo Ui::setting(
			__('Tool list', 'tomatio'),
			$toolList === ToolList::SHORT
				? esc_html__('Short: AI apps see the most-used tools and find the others with tool-search.', 'tomatio')
				: esc_html__('Full: AI apps see every tool they may use.', 'tomatio'),
			$toolListSelect,
			'ab-tool-list',
			'<p>' . esc_html(sprintf(
				/* translators: %d: the most tools on the short list. */
				__('What a connected AI app is shown when it asks for this brain\'s tools. The short list holds at most %d tools: the briefing, memory and knowledge, TíoDay, the backlog, creating and writing documents, help, and tool-search and tool-run, which find and use every other tool the connection may use, with the same permissions and record as a direct call. Tools that delete, revoke or take something away are not run through tool-run. Nothing is removed: every tool can still be called by name. Full shows every tool the connection may use (70 to 95), which costs an AI app far more of its context and makes the right tool harder for it to find. Each person can choose otherwise for their own connections on their profile. Connected apps see the change when they reconnect.', 'tomatio'),
				ToolList::MAX_TOOLS
			)) . '</p>'
		);
		echo Ui::setting(
			__('Allow role-switching connections', 'tomatio'),
			$switching
				? esc_html__('On: people can connect an AI once, as themselves, and it picks the agent that fits each task.', 'tomatio')
				: esc_html__('Off: every connection is one fixed agent.', 'tomatio'),
			Ui::toggle('ab_role_switching', 'ab-role-switching', $switching),
			'ab-role-switching',
			'<p>' . esc_html__('Adds a second connector address (shown on Connect an AI and the home page). Connecting with it, people connect an AI once, as themselves, and the AI picks the agent that fits each task (the act-as tool), attributed "via" the person. The normal address keeps connecting as one fixed agent. It can only become agents whose scopes the person already has, and every switch is in the audit log. Leave off when agents\' scopes are deliberately separate, so one conversation cannot reach all of them.', 'tomatio') . '</p>'
		);
		echo Ui::setting(
			__('Let people give an AI connection their rights', 'tomatio'),
			$delegation
				? esc_html__('On: an AI acts with the rights of the person behind it unless that person limits the connection, so it may create, edit and publish without review when they ask.', 'tomatio')
				: esc_html__('Forbidden on this brain: no connection acts with the rights of a person.', 'tomatio'),
			Ui::toggle('ab_delegated_authority', 'ab-delegated-authority', $delegation),
			'ab-delegated-authority',
			'<p>' . esc_html__('On for every connection with a person behind it unless the person limits it (the Limit box on the consent screen, or Limit on their profile). Proxies, their agents and agents with a parent are always limited, and Remove limit does nothing for them. A new agent starts limited, and its person can remove the limit on their profile. Read-only connections never act with rights. A connection with it may, when its person asks, create artifacts, publish document sections in one step and approve page versions, never more than that person may do, and every such change is in the audit log. Artifacts locked as "Review required" still go through review. Turn this off to forbid it on this brain: no connection acts with rights any more, existing ones at once.', 'tomatio') . '</p>'
		);
		echo Ui::setting(
			__('Allow proxy agents', 'tomatio'),
			$proxies
				? esc_html__('On: a person who can add agents can make a master agent a proxy agent and set the limits for the agents it creates.', 'tomatio')
				: esc_html__('Off: no agent is a proxy agent, and nothing else about agents changes.', 'tomatio'),
			Ui::toggle('ab_proxy_agents', 'ab-proxy-agents', $proxies),
			'ab-proxy-agents',
			'<p>' . esc_html__('A proxy agent is a master agent that acts for a person. A person gives it a policy: how many agents it may have, which classes they may be, and a ceiling of scopes. Off by default. Turning it off stops every proxy policy from counting, and keeps them if you turn it on again.', 'tomatio') . '</p>'
		);
		echo Ui::saveBar('ab_onboarding_submit');
		// phpcs:enable
		echo '</form></section>';

		self::renderPreview();
	}

	private static function renderPreview(): void {
		$agents = get_users(['role' => Capabilities::ROLE_AGENT, 'orderby' => 'display_name', 'order' => 'ASC']);

		echo '<section class="ab-ui-card"><h3 class="ab-ui-kicker">' . esc_html__('What an agent sees', 'tomatio') . '</h3>';
		if ($agents === []) {
			echo '<p>' . esc_html__('No agents yet. Add a user with the Agent role to preview its orientation.', 'tomatio') . '</p></section>';
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only preview selector.
		$requested = isset($_GET['preview_agent']) ? absint(wp_unslash($_GET['preview_agent'])) : 0;
		$selected  = $agents[0];
		foreach ($agents as $agent) {
			if ((int) $agent->ID === $requested) {
				$selected = $agent;
			}
		}

		echo '<form method="get" action="' . esc_url(admin_url('admin.php')) . '">';
		echo '<input type="hidden" name="page" value="' . esc_attr(SettingsHub::PAGE_SLUG) . '" />';
		echo '<input type="hidden" name="tab" value="' . esc_attr(SettingsHub::TAB_ONBOARDING) . '" />';
		echo '<label>' . esc_html__('Agent', 'tomatio') . ' <select name="preview_agent">';
		foreach ($agents as $agent) {
			echo '<option value="' . esc_attr((string) $agent->ID) . '"' . selected((int) $agent->ID, (int) $selected->ID, false) . '>' . esc_html($agent->display_name) . '</option>';
		}
		echo '</select></label> <button type="submit" class="button">' . esc_html__('Preview', 'tomatio') . '</button></form>';

		echo '<pre class="ab-orientation-preview" style="white-space:pre-wrap;max-width:760px;background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:16px">'
			. esc_html(Orientation::text((int) $selected->ID, true))
			. '</pre></section>';
	}

	public static function handleSave(): void {
		if (! current_user_can(SettingsHub::CAPABILITY)) {
			wp_die(esc_html__('You do not have permission to manage TomaTío settings.', 'tomatio'), 403);
		}

		check_admin_referer(self::ACTION);

		$rules = isset($_POST['ab_house_rules']) ? (string) wp_unslash($_POST['ab_house_rules']) : '';
		Orientation::saveHouseRules($rules);
		if (isset($_POST['ab_brain_purpose'])) {
			ServerIdentity::savePurpose((string) wp_unslash($_POST['ab_brain_purpose']));
		}
		if (isset($_POST['ab_briefing_default_tokens'])) {
			$tokens = absint(wp_unslash($_POST['ab_briefing_default_tokens']));
			update_option(Briefing::OPTION_BUDGET, max(Briefing::MIN_BUDGET, min(Briefing::MAX_BUDGET, $tokens)), false);
		}
		// '1' / '0', never false: update_option() skips storing false for an
		// option that does not exist yet, so turning it off on a fresh brain
		// would silently leave the default (on).
		update_option(RoleSwitching::OPTION, isset($_POST['ab_role_switching']) && $_POST['ab_role_switching'] === '1' ? '1' : '0', false);
		update_option(DelegatedAuthority::OPTION, isset($_POST['ab_delegated_authority']) && $_POST['ab_delegated_authority'] === '1' ? '1' : '0', false);
		update_option(ProxyAgent::OPTION, isset($_POST['ab_proxy_agents']) && $_POST['ab_proxy_agents'] === '1' ? '1' : '0', false);
		if (isset($_POST['ab_tool_list'])) {
			update_option(ToolList::OPTION, sanitize_key(wp_unslash((string) $_POST['ab_tool_list'])) === ToolList::FULL ? ToolList::FULL : ToolList::SHORT, false);
		}

		wp_safe_redirect(SettingsHub::url(SettingsHub::TAB_ONBOARDING, ['ab_onboarding_saved' => '1']));
		exit;
	}
}
