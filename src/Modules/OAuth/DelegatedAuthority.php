<?php

declare(strict_types=1);

namespace AgentBrain\Modules\OAuth;

use AgentBrain\Core\AuthorizedBy;
use AgentBrain\Modules\AgentId\AgentMeta;
use AgentBrain\Modules\Identity\Capabilities;
use AgentBrain\Modules\Identity\ProxyAgent;
use AgentBrain\Modules\Identity\Scopes;

/**
 * Delegated authority (#629): an AI connection acts with the rights of the
 * person behind it when that person asks (create an artifact, publish a
 * section in one step, approve an HTML version, publish a page or a named
 * link), instead of drafting for review.
 *
 *  - #1441: on by default. An AI acting for a person is that person: what
 *    they may do themselves, it does when they ask, with no second approval.
 *    Limiting a connection is the explicit act: a box on the consent screen
 *    ("Limit ...", unticked) or Limit on the profile's connections list.
 *    The limit is the `limited` OAuth scope on that connection's token
 *    family, so it is carried through every refresh and belongs to that one
 *    connection only. A connection made before #1441 without the old
 *    `delegate` scope is not limited: nobody chose to limit it.
 *  - The person can limit it later from their profile (revokeFor()) or
 *    lift the limit (liftFor()); the next request follows. No reconnect.
 *  - Administrators can forbid it brain-wide (allowed(), Settings >
 *    Briefing). The consent screen then does not offer it, and existing
 *    grants stop working: it is checked at use time, never only at consent.
 *  - It only ever applies to a call made via the person (AuthorizedBy: a
 *    delegated agent token, an agent chosen with act-as, or a person's
 *    write routed to their agent), and only to what that person may do
 *    themselves. A pure agent, with no person behind it, never has it.
 *  - B372: it never reaches past the agent's own scopes. What the person may
 *    do in a scope the agent does not read, the agent may not list, open or
 *    edit (reachesScope(), Artifacts\ObjectAccess::lentRightsReach()).
 *  - The review-required lock on an artifact (Artifacts\ReviewLock) wins:
 *    the callers check it and fall back to normal review.
 *  - Every write made with it is audited (record()): actor the agent, `via`
 *    the person, `delegated_authority` true.
 *  - Never for a proxy agent or an agent a proxy made (#1188, #1189):
 *    forbiddenFor(). `limited` is added at consent, at the
 *    token store (a code, a new pair, a refresh) and at use, so a grant made
 *    before an agent was adopted as a child stops with its next request.
 */
final class DelegatedAuthority {

	/** OAuth scope that marked a connection with delegated authority before #1441 (no longer issued; only revokeFor() and withoutScope() remove it from an old grant). */
	public const SCOPE = 'delegate';

	/** #1441: OAuth scope that limits a connection: its AI drafts for review even when the person asks. */
	public const LIMIT_SCOPE = 'limited';

	/** #1441: consent form field (the "Limit" box). */
	public const LIMIT_FIELD = 'ab_delegate_limit';

	/** Option: '1' (default) allows it, '0' forbids it brain-wide. */
	public const OPTION = 'agent_brain_delegated_authority';

	/** Consent form field of the old opt-in box (before #1441). */
	public const FIELD = 'ab_delegated_authority';

	/** Audit event for a write made with delegated authority. */
	public const EVENT = 'delegated_authority.used';

	/** Whether the connection authenticating this request carries the grant. */
	private static bool $granted = false;

	/** That connection's OAuth client_id (for the audit record). */
	private static string $clientId = '';

	/**
	 * Whether this brain lets people give a connection delegated authority.
	 * Allowed unless an administrator forbids it (Settings > Briefing).
	 * While it is allowed, every connection acts with rights unless limited.
	 */
	public static function allowed(): bool {
		// Stored as '1' / '0' (see OnboardingSettings::handleSave()); absent means allowed.
		$stored = get_option(self::OPTION, '1');

		return (bool) \AgentBrain\Core\Hooks::filter('delegated_authority', ! in_array($stored, ['0', 0, false, ''], true));
	}

	/**
	 * Whether $agentId may never hold delegated authority: it has a proxy
	 * policy (as stored, whether or not proxy agents are on), or it has a
	 * parent (it is a proxy's child). Delegated authority lets a call use a
	 * person's rights; a proxy and its agents are limited by a ceiling a
	 * person set, so this can never widen it.
	 */
	public static function forbiddenFor(int $agentId): bool {
		return $agentId > 0 && (ProxyAgent::policyOf($agentId) !== null || AgentMeta::parentOf($agentId) > 0);
	}

	/**
	 * $scope as it may be issued to $agentId: without the grant, and
	 * limited, when forbiddenFor() says so; unchanged otherwise.
	 */
	public static function scopeFor(int $agentId, string $scope): string {
		if (! self::forbiddenFor($agentId)) {
			return $scope;
		}

		// #1441: and limited, so the profile says so too.
		return \AgentBrain\Modules\OAuth\ReadOnlyScope::scopeLimits($scope) ? self::withoutScope($scope) : self::withLimit($scope);
	}

	/** #1441: true when an OAuth scope string limits the connection. */
	public static function scopeLimits(string $scope): bool {
		return in_array(self::LIMIT_SCOPE, preg_split('/\s+/', trim($scope)) ?: [], true);
	}

	/**
	 * #1441: whether a connection with this scope acts with the person's
	 * rights (unless the brain forbids it or the agent is a proxy): every
	 * connection that is not limited and not read-only.
	 */
	public static function scopeActs(string $scope): bool {
		return ! self::scopeLimits($scope) && ! \AgentBrain\Modules\OAuth\ReadOnlyScope::scopeLimits($scope);
	}

	/** $scope limited: the limit added (once), the old grant removed. */
	public static function withLimit(string $scope): string {
		$scope = self::withoutScope($scope);

		return self::scopeLimits($scope) ? $scope : trim($scope . ' ' . self::LIMIT_SCOPE);
	}

	/** True when an OAuth scope string carries the old explicit grant. */
	public static function scopeGrants(string $scope): bool {
		return in_array(self::SCOPE, preg_split('/\s+/', trim($scope)) ?: [], true);
	}

	/** $scope with the grant removed. */
	public static function withoutScope(string $scope): string {
		$parts = array_filter(preg_split('/\s+/', trim($scope)) ?: [], static fn (string $part): bool => $part !== '' && $part !== self::SCOPE);

		return implode(' ', $parts);
	}

	/**
	 * Called by Bearer for each request whose access token validated: the
	 * token row is read fresh per request, so a grant turned off on the
	 * profile is gone from the next request.
	 */
	public static function remember(string $scope, string $clientId, int $userId = 0): void {
		// #1441: every connection acts for its person unless it is limited.
		self::$granted  = self::scopeActs($scope) && ! self::forbiddenFor($userId);
		self::$clientId = $clientId;
	}

	/** Whether this request's connection has the grant and the brain allows it. */
	public static function connectionGranted(): bool {
		return self::$granted && self::allowed();
	}

	/**
	 * The person whose rights $actorId may use for this call, or 0: the
	 * connection has the grant, the brain allows it, and a person is behind
	 * the call (AuthorizedBy). The person is never the actor itself and
	 * never an agent, so a pure agent never gets it. Nor does a proxy or a
	 * proxy's child (forbiddenFor()).
	 */
	public static function personFor(int $actorId): int {
		// The actor decides, not only the token: a person's delegated connection
		// acting as a proxy's child (act-as) gives the child nothing.
		if ($actorId <= 0 || ! self::connectionGranted() || self::forbiddenFor($actorId)) {
			return 0;
		}

		$person = AuthorizedBy::id();
		if ($person <= 0 || $person === $actorId) {
			return 0;
		}

		$user = get_userdata($person);
		if (! $user instanceof \WP_User || in_array(Capabilities::ROLE_AGENT, (array) $user->roles, true)) {
			return 0;
		}

		return $person;
	}

	/** Re-entry guard for lendPersonCaps(); also set by withoutLending(). */
	private static bool $lending = false;

	/**
	 * #1441: run $check on the agent's own capabilities, without the
	 * person's rights lent to it: for checks about what an account IS (a
	 * pure agent, a manager), not what this call may do.
	 *
	 * @template T
	 * @param callable(): T $check
	 * @return T
	 */
	public static function withoutLending(callable $check) {
		$was           = self::$lending;
		self::$lending = true;
		try {
			return $check();
		} finally {
			self::$lending = $was;
		}
	}

	/**
	 * #1441: the one place an AI acting for a person gets that person's
	 * rights. A 'user_has_cap' filter (after Capabilities' agent guards):
	 * when the user being checked is this request's agent and personFor()
	 * names the person, the check passes whenever the same check passes for
	 * the person. So every gate written as user_can(agent, ...) treats the
	 * agent as the person, with no per-gate code. Nothing changes for a
	 * pure agent, a limited connection, a proxy or a proxy's child, or a
	 * brain that forbids delegated authority, and nothing is stored: the
	 * agent's role keeps none of these capabilities.
	 *
	 * @param array<string, bool> $allcaps
	 * @param string[]            $caps
	 * @param array<int, mixed>   $args
	 * @param mixed               $user
	 * @return array<string, bool>
	 */
	public static function lendPersonCaps(array $allcaps, array $caps, array $args, $user = null): array {
		$person = self::lendingPersonFor($user);
		if ($person <= 0 || ! isset($args[0]) || ! is_string($args[0])) {
			return $allcaps;
		}

		$may = self::withoutLending(static fn (): bool => user_can($person, $args[0], ...array_slice($args, 2)));
		if ($may) {
			foreach ($caps as $cap) {
				$allcaps[$cap] = true;
			}
		}

		return $allcaps;
	}

	/**
	 * #1441: the person whose rights the agent $user holds in this request,
	 * or 0. Only the request's own agent (the current user), never another
	 * account checked along the way. Nothing is lent while it is worked
	 * out, or inside withoutLending(): a capability check made on the way
	 * (proxy policy, parent agent, the person's account) is answered on the
	 * agent's own rights instead of coming back here without end.
	 *
	 * The request's user is read from the global, never with
	 * get_current_user_id(): a capability check made while WordPress is
	 * still working out who the user is (Bearer authenticating, role
	 * switching listing agents) would start that again and recurse without
	 * end. Until the user is known there is nobody to lend to.
	 *
	 * @param mixed $user
	 */
	public static function lendingPersonFor($user): int {
		$current = $GLOBALS['current_user'] ?? null;
		if (self::$lending || ! $user instanceof \WP_User || ! $current instanceof \WP_User || (int) $current->ID <= 0 || (int) $user->ID !== (int) $current->ID
			|| ! in_array(Capabilities::ROLE_AGENT, (array) $user->roles, true)) {
			return 0;
		}

		return self::withoutLending(static fn (): int => self::personFor((int) $user->ID));
	}

	/**
	 * B372: the agent that uses $userId's rights as borrowed rights in this
	 * request, or 0 when $userId uses its own. That is $userId itself when
	 * it is an agent acting for a person, and the request's agent when
	 * $userId is the person it acts for (a tool that asks "or may the
	 * person?"). A person signed in as themselves borrows nothing.
	 */
	public static function borrowerFor(int $userId): int {
		if ($userId <= 0) {
			return 0;
		}

		return self::withoutLending(static function () use ($userId): int {
			if (self::personFor($userId) > 0) {
				return self::isAgentUser(get_userdata($userId)) ? $userId : 0;
			}

			$current = $GLOBALS['current_user'] ?? null;
			if (! self::isAgentUser($current) || (int) $current->ID === $userId) {
				return 0;
			}

			return in_array($userId, [AuthorizedBy::id(), RoleSwitching::person(), RoleSwitching::writer()], true) ? (int) $current->ID : 0;
		});
	}

	/**
	 * B372: borrowed rights stop at the scopes the agent reads itself. True
	 * when $userId borrows nothing, or the agent that borrows reads $scopeId.
	 */
	public static function reachesScope(int $userId, int $scopeId): bool {
		$agent = self::borrowerFor($userId);

		return $agent === 0 || ($scopeId > 0 && (new Scopes())->canRead($agent, $scopeId));
	}

	/**
	 * @param mixed $user
	 * @phpstan-assert-if-true \WP_User $user
	 */
	private static function isAgentUser($user): bool {
		return $user instanceof \WP_User && $user->ID > 0 && in_array(Capabilities::ROLE_AGENT, (array) $user->roles, true);
	}

	/**
	 * Audit a write made with delegated authority: by the agent, for the
	 * person, with the marker.
	 *
	 * @param array<string, mixed> $meta
	 */
	public static function record(int $agentId, int $personId, string $action, string $objectType, string $objectId, array $meta = []): void {
		\AgentBrain\Core\Hooks::action('audit', [
			'actor_id'    => $agentId,
			'event'       => self::EVENT,
			'status'      => 'ok',
			'object_type' => $objectType,
			'object_id'   => $objectId,
			'meta'        => [
				'action'              => $action,
				'via'                 => $personId,
				'delegated_authority' => true,
			] + (self::$clientId !== '' ? ['client_id' => self::$clientId] : []) + $meta,
		]);
	}

	/**
	 * Limit one connection (a token family) of $personId: their own
	 * connection, or an agent connection they authorized. Its AI drafts for
	 * review from the next request on; the connection stays signed in.
	 */
	public static function revokeFor(int $personId, string $familyId): bool {
		if ($personId <= 0 || $familyId === '') {
			return false;
		}

		$dropped = TokenStore::dropScopeForFamily($personId, $familyId, self::SCOPE);
		$added   = TokenStore::addScopeForFamily($personId, $familyId, self::LIMIT_SCOPE);
		$changed = $dropped || $added;
		Audit::emit(get_current_user_id(), 'oauth.delegated_authority_off', $changed ? 'ok' : 'denied', ['target_user_id' => $personId]);

		return $changed;
	}

	/**
	 * #1441: lift the limit on one connection of $personId: its AI acts with
	 * their rights again from the next request on.
	 */
	public static function liftFor(int $personId, string $familyId): bool {
		if ($personId <= 0 || $familyId === '') {
			return false;
		}

		$changed = TokenStore::dropScopeForFamily($personId, $familyId, self::LIMIT_SCOPE);
		Audit::emit(get_current_user_id(), 'oauth.delegated_authority_on', $changed ? 'ok' : 'denied', ['target_user_id' => $personId]);

		return $changed;
	}

	public static function reset(): void {
		self::$granted  = false;
		self::$clientId = '';
	}
}
