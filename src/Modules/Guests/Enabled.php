<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Guests;

/**
 * #1197: "Share expertise" is an opt-in extension, off until a curator or a
 * manager turns it on (Settings > Extensions, or tomatio-extension-enable
 * with extension share-expertise). While it is off no invite opens, the
 * owner's page is gone and every guest call is refused; guests and their
 * allowances stay and work again when it is turned back on. The guest gate
 * itself (Gate) never turns off: a guest account is gated whatever this
 * switch says.
 */
final class Enabled {

	public const OPTION = 'agent_brain_guests';

	public static function on(): bool {
		return function_exists('get_option') && (string) get_option(self::OPTION, '0') === '1';
	}

	public static function set(bool $on): void {
		update_option(self::OPTION, $on ? '1' : '0', true);
	}
}
