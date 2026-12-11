<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Pcp;

use AgentBrain\Modules\OAuth\Bearer;
use AgentBrain\Modules\OAuth\PcpScopes;

/**
 * The PCP scopes in effect for this request (SPEC §7.1): the upper bound
 * the token sets. The access list (the brain's scopes) decides within it
 * (SPEC §7.3).
 *
 *  - An OAuth token: what its scope string stands for
 *    (OAuth\PcpScopes::forToken()). A token that asked for PCP scopes
 *    holds those; one that did not holds the default grant of a team
 *    context, `memory:read memory:propose`; the read-only connection
 *    (#976) holds `memory:read`.
 *  - An application password has no scope string. It is the account's
 *    own key and counts as every scope: the access list and the
 *    account's capabilities are its only bounds, as on the brain's own
 *    address.
 */
final class Grant {

	public const READ            = 'memory:read';
	public const PROPOSE         = 'memory:propose';
	public const WRITE           = 'memory:write';
	public const REVIEW          = 'memory:review';
	public const SENSITIVE_READ  = 'memory.sensitive:read';
	public const SENSITIVE_WRITE = 'memory.sensitive:write';
	public const AUDIT           = 'audit:read';

	/**
	 * @return array<int, string>
	 */
	public static function words(): array {
		return self::wordsOf(Bearer::currentScope());
	}

	/**
	 * Pure: the PCP scopes a stored scope string stands for; null is an
	 * application password.
	 *
	 * @return array<int, string>
	 */
	public static function wordsOf(?string $scope): array {
		return $scope === null ? PcpScopes::words() : PcpScopes::forToken($scope);
	}

	public static function has(string $word): bool {
		return in_array($word, self::words(), true);
	}

	/**
	 * Refuses the call when the token lacks a scope the tool always needs
	 * (SPEC §3.5 item 1: `forbidden` with `required_scopes`).
	 */
	public static function need(string $word): void {
		if (! self::has($word)) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a scope word from this class's constants, in a tool result, not HTML.
			throw Failure::forbidden('this connection lacks the scope ' . $word, [$word]);
		}
	}
}
