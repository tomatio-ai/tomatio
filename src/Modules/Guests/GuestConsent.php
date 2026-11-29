<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Guests;

use AgentBrain\Modules\Identity\Scopes;
use AgentBrain\Modules\OAuth\Audit;
use AgentBrain\Modules\OAuth\ConsentPage;
use AgentBrain\Modules\OAuth\TokenStore;

/**
 * #1197: the OAuth consent for a guest. AuthorizeController hands a signed-in
 * guest's request here: no agent picker, no delegated authority, no new
 * agent, no role switching; the screen says what the AI gets (ask only, from
 * one scope, an allowance), that questions are stored and that answers are
 * not advice. Approving issues a code for the guest account with the scope
 * "mcp guest". The client's requested scope is never read: whatever it asked
 * for, a guest's connection is the guest's (Gate keys on the account).
 */
final class GuestConsent {

	/** The scope a guest's token carries. */
	public const SCOPE = 'mcp ' . Gate::SCOPE_WORD;

	/**
	 * @param array{client_name:string, verified_host:string, action_url:string, nonce_field:string, hidden:array<string, string>} $view
	 */
	public static function html(int $userId, array $view): string {
		$guest  = Repository::findByUser($userId);
		$client = $view['client_name'] !== '' ? $view['client_name'] : $view['verified_host'];
		$title  = sprintf(
			/* translators: %s: client name */
			__('Connect %s', 'tomatio'),
			$client
		);
		if (! Enabled::on() || $guest === null || $guest['status'] !== Repository::STATUS_ACTIVE) {
			return ConsentPage::page($title, '<h1>' . esc_html__('This guest access is not open', 'tomatio') . '</h1><p class="ab-error">' . esc_html__('The owner has withdrawn it, or sharing is turned off on this brain.', 'tomatio') . '</p>');
		}

		$term  = get_term((int) $guest['scope_id'], Scopes::TAXONOMY);
		$scope = $term instanceof \WP_Term ? $term->name : '';
		$brain = trim(wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES));

		$html  = '<h1>' . sprintf(
			/* translators: 1: client name, 2: what is shared */
			esc_html__('Let %1$s ask %2$s', 'tomatio'),
			'<span class="ab-em">' . esc_html($client) . '</span>',
			'<span class="ab-em">' . esc_html($scope !== '' ? $brain . ': ' . $scope : $brain) . '</span>'
		) . '</h1>';
		$html .= '<p class="ab-verified"><span class="ab-dot" aria-hidden="true"></span>' . sprintf(
			/* translators: %s: verified domain */
			esc_html__('Request verified from %s', 'tomatio'),
			'<strong>' . esc_html($view['verified_host']) . '</strong>'
		) . '</p>';
		$html .= '<p class="ab-user">' . sprintf(
			/* translators: %s: the guest's name */
			esc_html__('Signed in as the guest %s', 'tomatio'),
			'<strong>' . esc_html($guest['label']) . '</strong>'
		) . '</p>';
		$html .= Invites::meaning($guest);
		$html .= '<form method="post" action="' . esc_url($view['action_url']) . '">' . $view['nonce_field'];
		foreach ($view['hidden'] as $key => $value) {
			$html .= '<input type="hidden" name="' . esc_attr($key) . '" value="' . esc_attr($value) . '" />';
		}
		$html .= '<div class="ab-actions">'
			. '<button class="ab-btn ab-btn-primary" type="submit" name="ab_oauth_decision" value="approve">' . esc_html__('Allow it to ask', 'tomatio') . '</button>'
			. '<button class="ab-btn ab-btn-ghost" type="submit" name="ab_oauth_decision" value="deny">' . esc_html__('Cancel', 'tomatio') . '</button>'
			. '</div></form>';

		return ConsentPage::page($title, $html);
	}

	/**
	 * Approve: a code for the guest, scope "mcp guest".
	 *
	 * @param array{client_id:string, redirect_uri:string, code_challenge:string, resource?:string} $params
	 * @return string|\WP_Error the code
	 */
	public static function issueCode(array $params, int $userId) {
		$guest = Repository::findByUser($userId);
		if (! Enabled::on() || $guest === null || $guest['status'] !== Repository::STATUS_ACTIVE) {
			Audit::emit($userId, 'oauth.authorize', 'denied', ['client_id' => $params['client_id'], 'reason' => 'guest_not_active']);

			return new \WP_Error(Gate::CODE_REVOKED, __('This guest access is not open: the owner has withdrawn it, or sharing is turned off.', 'tomatio'), ['status' => 403]);
		}

		$code = TokenStore::issueCode($userId, $params['client_id'], $params['redirect_uri'], $params['code_challenge'], self::SCOPE, 0, $params['resource'] ?? '');
		if (is_wp_error($code)) {
			Audit::emit($userId, 'oauth.authorize', 'error', ['client_id' => $params['client_id'], 'reason' => $code->get_error_code()]);

			return $code;
		}

		Repository::noteClient((int) $guest['id'], $params['client_id']);
		Audit::emit($userId, 'oauth.grant', 'ok', ['client_id' => $params['client_id'], 'guest' => (int) $guest['id']]);

		return $code;
	}
}
