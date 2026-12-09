<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Sso;

use AgentBrain\Core\ModuleInterface;

/**
 * Single sign-on with OpenID Connect (#1296), built into TomaTío so a
 * hosted brain (no plugin installs, DISALLOW_FILE_MODS) has it too:
 *
 *  - Login: sign in on the brain's own sign-in page through the team's
 *    identity provider (JumpCloud, Entra ID, Google Workspace, Okta).
 *  - Mapping: provider groups give a role and read/write scopes, at every
 *    sign-in.
 *  - Offboard + DailyCheck: someone the provider no longer lets in loses
 *    their scopes, AI connections, application passwords and sessions.
 *  - PasswordGate: password sign-in can be turned off, with break-glass
 *    administrators.
 *  - SettingsTab: Settings > Sign-in.
 */
final class Module implements ModuleInterface {

	public function id(): string {
		return 'sso';
	}

	public function register(): void {
		if ( ! function_exists( 'add_action' ) ) {
			return;
		}
		Login::register();
		PasswordGate::register();
		DailyCheck::register();
		SettingsTab::register();
	}

	/** @return array<int, callable|string> */
	public function migrations(): array {
		return [
			1 => static function (): void {
				DailyCheck::schedule();
			},
		];
	}

	public function activate(): void {
		DailyCheck::schedule();
	}

	public function deactivate(): void {
		DailyCheck::unschedule();
	}
}
