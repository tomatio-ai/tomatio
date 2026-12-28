<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Guests;

use AgentBrain\Core\ModuleInterface;

/**
 * #1197: Share expertise. A brain's owner invites a guest's AI to ask one
 * scope (or, #1284, one project) questions; the owner's model answers
 * through Ask the brain (ART-26) with citations; access is counted in
 * answers. Free: no payment code here
 * (charging, if ever, can sell allowances from outside the plugin).
 *
 * In core but shaped like an extension (contract 1 extensions cannot run
 * server code, and the gate is server code): off by default, turned on in
 * Settings > Extensions (Enabled, Extensions\Switches). Its parts:
 *
 *  - Gate: the guest gate, always on (a guest account is gated whatever
 *    the switch says).
 *  - Invites: single-use invite links that make the guest account.
 *  - Shared: what a guest row shares (a scope or a project) and what its
 *    Ask reads right now.
 *  - GuestConsent: the OAuth consent a guest sees (AuthorizeController).
 *  - GuestAsk + Repository: the guest's ask, debited in the same request.
 *  - OwnerPage: guests, usage, model cost, "more answers" requests, revoke.
 *  - Questions: cost from the audit log, and Forget for guests' questions.
 */
final class Module implements ModuleInterface {

	public function id(): string {
		return 'guests';
	}

	public function register(): void {
		Gate::registerHooks();
		Invites::registerHooks();
		OwnerPage::register();
		add_action('tomatio/forget_delete', [Questions::class, 'forgetDelete'], 10, 2);
		add_action('init', [self::class, 'ensureRole'], 5);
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
				dbDelta(Repository::createTableSql());
				self::ensureRole();
			},
			// #1284: an invite can share a project (project_id).
			2 => static function (): void {
				if (! function_exists('dbDelta')) {
					require_once ABSPATH . 'wp-admin/includes/upgrade.php';
				}
				dbDelta(Repository::createTableSql());
			},
		];
	}

	public function activate(): void {
		self::ensureRole();
	}

	public function deactivate(): void {
		// Guests and their allowances stay; the gate keeps them gated.
	}

	/** The guest role: no capabilities at all (Gate::noCaps() makes sure). */
	public static function ensureRole(): void {
		if (function_exists('get_role') && get_role(Gate::ROLE) === null) {
			add_role(Gate::ROLE, __('TomaTío guest', 'tomatio'), []);
		}
	}
}
