<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Identity;

use AgentBrain\Core\Db;
use AgentBrain\Core\SqliteRuntime;
use AgentBrain\Modules\AgentId\AgentIssuer;
use AgentBrain\Modules\AgentId\AgentMeta;
use AgentBrain\Modules\AgentRegistration\RegistrationStore;
use AgentBrain\Modules\OAuth\DelegatedAuthority;
use AgentBrain\Modules\OAuth\TokenStore;
use WP_Error;

/**
 * Proxy agent mode (#1188): a master agent that acts for a person and, in
 * later slices, spawns limited sub-agents inside a ceiling a person set.
 *
 * This slice holds the switch and the policy only:
 *  - A brain-wide setting (Settings > Onboarding), off by default. Off means
 *    everything behaves as it did before; nothing here is read.
 *  - A policy on a master agent, set by a person master and by nobody else:
 *    the most live children, the classes they may have (observer, executor,
 *    contributor; never lead, never master), a scope ceiling that is a subset
 *    of the proxy's own scopes (never the delegate scope), an optional child
 *    lifetime, the memory tier (observe or curate) and a spawn depth fixed
 *    at 1.
 *
 * A master agent is a proxy only while the setting is on, the account is
 * still a master agent and a policy exists. Clearing the master flag clears
 * the policy (MasterRole::set).
 */
final class ProxyAgent {

	/** Option: '1' turns proxy agents on for this brain; absent or '0' is off. */
	public const OPTION = 'agent_brain_proxy_agents';

	/** User meta on a master agent: its policy, a JSON-safe array. */
	public const META = 'ab_proxy_policy';

	public const TIER_OBSERVE = 'observe';
	public const TIER_CURATE  = 'curate';

	public const MAX_CHILDREN_MIN = 1;
	public const MAX_CHILDREN_MAX = 50;

	/** Spawn depth: a proxy's children never spawn. */
	public const DEPTH = 1;

	/** Seconds to wait for another request's proxy lock (filter tomatio/proxy_lock_wait). */
	public const LOCK_WAIT = 5;

	/** Longest child lifetime in days (ten years). */
	public const LIFETIME_MAX_DAYS = 3650;

	/** @var array<int, string> The classes a proxy may give a child. */
	public const CLASSES = [
		AgentMeta::CLASS_OBSERVER,
		AgentMeta::CLASS_EXECUTOR,
		AgentMeta::CLASS_CONTRIBUTOR,
	];

	/** @var array<int, string> */
	public const TIERS = [self::TIER_OBSERVE, self::TIER_CURATE];

	/**
	 * The named lock that serialises the live-children check and the create
	 * for one proxy (at most 64 characters, per site and per proxy).
	 */
	public static function spawnLockName(int $proxyId): string {
		global $wpdb;

		return 'tomatio_proxy_' . md5(DB_NAME . '|' . $wpdb->prefix) . '_' . $proxyId;
	}

	/**
	 * Take the proxy's lock (MySQL GET_LOCK, as the artifact outline and the
	 * name locks do) and wait a few seconds for another request that holds
	 * it. Pair with unlockSpawns() in a finally block. Where the database has
	 * no named locks (the SQLite drop-in serialises requests) it takes
	 * nothing and succeeds.
	 *
	 * @return true|WP_Error 'ab_proxy_busy' (409) when the lock stayed taken.
	 */
	public static function lockSpawns(int $proxyId) {
		global $wpdb;

		if (SqliteRuntime::isActive()) {
			return true;
		}

		$wait = max(0, (int) \AgentBrain\Core\Hooks::filter('proxy_lock_wait', self::LOCK_WAIT));
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Db::prepare() handles the values.
		$got = (string) $wpdb->get_var(Db::prepare('SELECT GET_LOCK(%s, %d)', [self::spawnLockName($proxyId), $wait]));
		if ($got !== '1') {
			return new WP_Error('ab_proxy_busy', __('Another request is changing this proxy agent\'s agents right now. Try again in a moment.', 'tomatio'), ['status' => 409]);
		}

		return true;
	}

	/** Release the lock lockSpawns() took. Safe to call when none is held. */
	public static function unlockSpawns(int $proxyId): void {
		global $wpdb;

		if (SqliteRuntime::isActive()) {
			return;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Db::prepare() handles the values.
		$wpdb->query(Db::prepare('SELECT RELEASE_LOCK(%s)', [self::spawnLockName($proxyId)]));
	}

	/** Whether an administrator has turned proxy agents on (Settings > Onboarding). */
	public static function enabled(): bool {
		return get_option(self::OPTION, '0') === '1';
	}

	/**
	 * Keeps the policy out of reach of profile and REST user-meta writes;
	 * only a person master sets it, through set().
	 *
	 * @param bool|mixed $protected
	 * @param string     $key
	 */
	public static function protectPolicy($protected, $key): bool {
		return $key === self::META ? true : (bool) $protected;
	}

	/**
	 * True only while the setting is on, the account is a master agent and it
	 * has a policy, and it is nobody's child: spawn depth 1 is held here, so
	 * an agent that has a parent is never a proxy, whatever is stored on it.
	 */
	public static function isProxy(int $agentId): bool {
		return self::enabled() && MasterRole::isMasterAgent($agentId) && self::policyOf($agentId) !== null && AgentMeta::parentOf($agentId) === 0;
	}

	/**
	 * The stored policy of $agentId, or null when it has none. Read as
	 * stored, whatever the setting says.
	 *
	 * @return array{max_children:int, classes:string[], scope_ceiling:array{read:int[], write:int[]}, child_lifetime_days:int, tier:string, depth:int}|null
	 */
	public static function policyOf(int $agentId): ?array {
		if ($agentId <= 0) {
			return null;
		}

		$stored = get_user_meta($agentId, self::META, true);
		if (! is_array($stored) || ! isset($stored['max_children'], $stored['classes'], $stored['scope_ceiling'], $stored['tier'])) {
			return null;
		}

		return [
			'max_children'        => (int) $stored['max_children'],
			'classes'             => array_values(array_map('strval', (array) $stored['classes'])),
			'scope_ceiling'       => [
				'read'  => array_values(array_map('intval', (array) ($stored['scope_ceiling']['read'] ?? []))),
				'write' => array_values(array_map('intval', (array) ($stored['scope_ceiling']['write'] ?? []))),
			],
			'child_lifetime_days' => (int) ($stored['child_lifetime_days'] ?? 0),
			'tier'                => (string) $stored['tier'],
			'depth'               => self::DEPTH,
		];
	}

	/**
	 * The proxy's children that are not revoked (suspended ones still count).
	 * A revoked child frees its slot.
	 */
	public static function liveChildren(int $proxyId): int {
		$live = 0;
		foreach (AgentMeta::childrenOf($proxyId) as $childId) {
			if (AgentIssuer::statusOf($childId) !== AgentMeta::STATUS_REVOKED) {
				++$live;
			}
		}

		return $live;
	}

	/**
	 * The children a kill switch on $agentId reaches (#1188, slice 3): its
	 * direct children that are not revoked, and only while $agentId is a
	 * master agent with a stored policy. Read as stored, whatever the
	 * setting says, so turning the setting off never disarms the kill
	 * switch. Spawn depth is 1, so nothing below a child is reached.
	 *
	 * @return int[]
	 */
	public static function cascadeTargets(int $agentId): array {
		if (! MasterRole::isMasterAgent($agentId) || self::policyOf($agentId) === null) {
			return [];
		}

		return array_values(array_filter(
			AgentMeta::childrenOf($agentId),
			static fn (int $childId): bool => AgentIssuer::statusOf($childId) !== AgentMeta::STATUS_REVOKED
		));
	}

	/**
	 * Kill switch (#1188, slice 3): put $agentId into $status (suspended or
	 * revoked) and, when it is a proxy with live children, do the same to
	 * each of them and revoke every OAuth token family, refresh grant and
	 * application password of the proxy and of each child.
	 *
	 * The proxy goes first, so it never stays active while a child was cut.
	 * Every child is still tried after one fails; the failed ids come back in
	 * the WP_Error ('ab_cascade_incomplete', data 'failed'). A child that is
	 * already in $status keeps it; its tokens are revoked all the same.
	 * Registration keys the proxy minted and nobody used are revoked too, so
	 * reactivating the proxy never brings them back (children or not).
	 * With no children (an ordinary agent, a proxy with none) the rest is the
	 * plain status change and nothing else: no token is revoked, no cascade
	 * row is written.
	 *
	 * A person decides this. The callers check the person's right to manage
	 * agents; an agent account is refused here as well.
	 *
	 * @return array{children:int[], tokens_revoked:int, failed:int[], keys_revoked:int}|WP_Error
	 */
	public static function cascade(int $actorId, int $agentId, string $status) {
		if ($actorId > 0 && MasterRole::isAgentAccount($actorId)) {
			return new WP_Error('ab_forbidden', __('Only a person can suspend or revoke a proxy agent with its agents.', 'tomatio'), ['status' => 403]);
		}
		if (! in_array($status, [AgentMeta::STATUS_SUSPENDED, AgentMeta::STATUS_REVOKED], true)) {
			return new WP_Error('ab_invalid_status', __('A cascade suspends or revokes.', 'tomatio'), ['status' => 422]);
		}

		$children = self::cascadeTargets($agentId);
		$issuer   = new AgentIssuer();

		$own = self::moveTo($issuer, $agentId, $status, $actorId);
		if ($own instanceof WP_Error) {
			return $own;
		}

		// Keys the proxy minted and nobody used would work again the moment it
		// is reactivated: they go with the kill switch, children or not.
		$keys = RegistrationStore::revokePendingFor($agentId);
		if ($keys > 0) {
			self::audit($actorId, 'agent.proxy_keys_revoked', $agentId, ['status' => $status, 'keys' => $keys]);
		}

		if ($children === []) {
			return ['children' => [], 'tokens_revoked' => 0, 'failed' => [], 'keys_revoked' => $keys];
		}

		$tokens = self::cutCredentials($agentId);
		$failed = [];
		if (! self::credentialsGone($agentId)) {
			$failed[] = $agentId;
		}
		foreach ($children as $childId) {
			$moved   = self::moveTo($issuer, $childId, $status, $actorId);
			$tokens += self::cutCredentials($childId);
			if ($moved instanceof WP_Error || ! self::credentialsGone($childId)) {
				$failed[] = $childId;
			}
		}

		self::audit($actorId, 'agent.proxy_cascade', $agentId, [
			'status'         => $status,
			'children'       => $children,
			'tokens_revoked' => $tokens,
			'failed'         => $failed,
		]);

		if ($failed !== []) {
			return new WP_Error(
				'ab_cascade_incomplete',
				/* translators: %s: comma-separated user ids. */
				sprintf(__('The proxy was cut off, but these agents could not be fully cut off: %s. Check each one on the Agents page.', 'tomatio'), implode(', ', $failed)),
				['status' => 500, 'failed' => $failed]
			);
		}

		return ['children' => $children, 'tokens_revoked' => $tokens, 'failed' => [], 'keys_revoked' => $keys];
	}

	/**
	 * @return true|WP_Error
	 */
	private static function moveTo(AgentIssuer $issuer, int $userId, string $status, int $actorId) {
		$from = AgentIssuer::statusOf($userId) ?? AgentMeta::STATUS_ACTIVE;
		if ($from === $status || ! AgentMeta::canTransition($from, $status)) {
			// Already there, or a status that cannot move (pending): not a failure
			// by itself; the credentials are cut either way.
			return $from === $status || $from === AgentMeta::STATUS_PENDING ? true : new WP_Error('ab_invalid_transition', 'Cannot change status.', ['status' => 409]);
		}

		return $issuer->setStatus($userId, $status, $actorId, 'proxy cascade');
	}

	/** Revokes every token row of $userId and deletes its application passwords. Returns the token rows revoked. */
	private static function cutCredentials(int $userId): int {
		$revoked = TokenStore::revokeAllForUser($userId);
		if (class_exists('\WP_Application_Passwords')) {
			\WP_Application_Passwords::delete_all_application_passwords($userId);
		}

		return $revoked;
	}

	/** Observe the effect: no live grant and no application password left. */
	private static function credentialsGone(int $userId): bool {
		if (TokenStore::grantsForUser($userId) !== []) {
			return false;
		}

		return ! class_exists('\WP_Application_Passwords') || \WP_Application_Passwords::get_user_application_passwords($userId) === [];
	}

	/**
	 * Decide one agent-create request from proxy $proxyId (#1188, slice 2).
	 *
	 * Refused (WP_Error): the delegate scope, or a lead or master class, or
	 * a class nobody knows. Otherwise the request is INSIDE the ceiling
	 * (spawn at once) or outside it (queue as a proposal, with $limit naming
	 * the first limit it exceeds: class, scope, then count). Inside means:
	 * the class is in the policy, every scope is in the ceiling on its own
	 * list and held by the proxy, and the proxy has fewer than max_children
	 * live children.
	 *
	 * $countReserved (slice 4): registration keys made for this proxy and not
	 * used yet hold a slot each. A redemption passes false, since the key being
	 * redeemed is that reservation.
	 *
	 * A scope list left out (null) defaults to the proxy's own write scopes,
	 * cut to the ceiling of that list, so a default never exceeds it.
	 *
	 * @param array<int|string, mixed>|null $read
	 * @param array<int|string, mixed>|null $write
	 * @return array{inside:bool, limit:string, class:string, read:int[], write:int[]}|WP_Error
	 */
	public static function assessSpawn(int $proxyId, string $class, ?array $read, ?array $write, bool $countReserved = true) {
		$policy = self::isProxy($proxyId) ? self::policyOf($proxyId) : null;
		if ($policy === null) {
			return new WP_Error('ab_forbidden', __('Only a proxy agent can spawn agents this way.', 'tomatio'), ['status' => 403]);
		}

		$class = strtolower(trim($class)) === '' ? AgentMeta::CLASS_EXECUTOR : strtolower(trim($class));
		if ($class === AgentMeta::CLASS_LEAD || $class === 'master') {
			/* translators: %s: the class asked for. */
			return new WP_Error('ab_proxy_class_refused', sprintf(__('A proxy agent can never create a %s. Ask a person to add one.', 'tomatio'), $class), ['status' => 403]);
		}
		if (! in_array($class, AgentMeta::CLASSES, true)) {
			/* translators: %s: the class asked for. */
			return new WP_Error('ab_invalid_input', sprintf(__('Unknown class "%s". The classes are observer, executor and contributor.', 'tomatio'), $class), ['status' => 422]);
		}

		$scopes   = new Scopes();
		$ownWrite = $scopes->writeScopeIds($proxyId);
		$readIds = self::askedScopes($read);
		if ($readIds instanceof WP_Error) {
			return $readIds;
		}
		$writeIds = self::askedScopes($write);
		if ($writeIds instanceof WP_Error) {
			return $writeIds;
		}
		if ($read === null) {
			$readIds = array_values(array_intersect($ownWrite, $policy['scope_ceiling']['read']));
		}
		if ($write === null) {
			$writeIds = array_values(array_intersect($ownWrite, $policy['scope_ceiling']['write']));
		}

		$result = ['inside' => false, 'limit' => '', 'class' => $class, 'read' => $readIds, 'write' => $writeIds];

		if (! in_array($class, $policy['classes'], true)) {
			/* translators: 1: the class asked for, 2: the classes allowed. */
			$result['limit'] = sprintf(__('class %1$s is not allowed for this proxy (allowed: %2$s)', 'tomatio'), $class, implode(', ', $policy['classes']));

			return $result;
		}

		$outside = array_unique(array_merge(
			array_diff($readIds, $policy['scope_ceiling']['read']),
			array_diff($writeIds, $policy['scope_ceiling']['write'])
		));
		$notHeld = array_unique(array_merge(
			array_diff($readIds, $scopes->readScopeIds($proxyId)),
			array_diff($writeIds, $ownWrite)
		));
		$outside = array_values(array_unique(array_merge($outside, $notHeld)));
		if ($outside !== []) {
			/* translators: %s: comma-separated scope ids. */
			$result['limit'] = sprintf(__('scope %s is outside this proxy\'s ceiling', 'tomatio'), implode(', ', $outside));

			return $result;
		}

		// Keys made for this proxy and not used yet hold a slot each (slice 4).
		$reserved = $countReserved ? RegistrationStore::reservedFor($proxyId) : 0;
		$live     = self::liveChildren($proxyId) + $reserved;
		if ($live >= $policy['max_children']) {
			/* translators: 1: live children, 2: the most allowed. */
			$result['limit'] = sprintf(__('%1$d of %2$d live children', 'tomatio'), $live, $policy['max_children']);
			if ($reserved > 0) {
				/* translators: %d: registration keys not used yet. */
				$result['limit'] .= ' ' . sprintf(__('(%d of them are keys not yet used)', 'tomatio'), $reserved);
			}

			return $result;
		}

		$result['inside'] = true;
		// An observer only reads (#1189). What it asked for, or what the ceiling
		// would give by default, was checked above; what it is GIVEN has no write
		// scope. A key strips before this check (ProxyKeys::assess), a spawn
		// after it, so a spawn that asks an observer for a write scope outside
		// the ceiling is still queued or refused, as before.
		if ($class === AgentMeta::CLASS_OBSERVER) {
			$result['write'] = [];
		}

		return $result;
	}

	/**
	 * Scope ids asked for: whole numbers above 0, deduplicated. A digit string
	 * ("12") is the same id as 12. Anything else (a word, "12abc", a float,
	 * zero or a negative number, a bool, a list) is refused with a 422 that
	 * names it, never cast and never dropped (#1189). The delegate scope, by
	 * id or by name, refuses the whole request.
	 *
	 * @param array<int|string, mixed>|null $asked
	 * @return int[]|WP_Error
	 */
	public static function askedScopes(?array $asked) {
		$ids = [];
		foreach ($asked ?? [] as $item) {
			if (is_string($item) && strtolower(trim($item)) === DelegatedAuthority::SCOPE) {
				return self::delegateRefused();
			}
			if (is_int($item)) {
				$id = $item;
			} elseif (is_string($item) && preg_match('/^[0-9]{1,18}$/', trim($item)) === 1) {
				$id = (int) trim($item);
			} else {
				return self::badScopeId($item);
			}
			if ($id < 1) {
				return self::badScopeId($item);
			}
			if (self::isDelegateScope($id)) {
				return self::delegateRefused();
			}
			$ids[] = $id;
		}

		return array_values(array_unique($ids));
	}

	/** @param mixed $value */
	private static function badScopeId($value): WP_Error {
		if (is_array($value)) {
			$shown = 'an array';
		} elseif (is_bool($value)) {
			$shown = $value ? 'true' : 'false';
		} elseif (is_scalar($value)) {
			$shown = mb_substr((string) $value, 0, 40);
		} else {
			$shown = gettype($value);
		}

		/* translators: %s: the value that was given as a scope id. */
		return new WP_Error('ab_invalid_input', sprintf(__('A scope id is a whole number above 0. "%s" is not one. Nothing was done.', 'tomatio'), $shown), ['status' => 422, 'value' => $shown]);
	}

	private static function delegateRefused(): WP_Error {
		return new WP_Error('ab_proxy_delegate_refused', __('A proxy agent can never give the delegate scope to an agent.', 'tomatio'), ['status' => 403]);
	}

	/**
	 * Give master agent $agentId a policy. Only a person master can, only
	 * while the setting is on, and only with every field inside its limit.
	 *
	 * @param array<string, mixed> $policy
	 * @return true|WP_Error
	 */
	public static function set(int $personId, int $agentId, array $policy) {
		$gate = self::gate($personId);
		if ($gate instanceof WP_Error) {
			return $gate;
		}

		if (! MasterRole::isMasterAgent($agentId)) {
			return new WP_Error('ab_not_a_master_agent', __('Only a master agent can be a proxy agent. Make it a master agent first.', 'tomatio'), ['status' => 422]);
		}

		if (AgentMeta::parentOf($agentId) > 0) {
			return new WP_Error('ab_proxy_child_refused', __('This agent was created by a proxy agent, and a proxy\'s agents never create agents of their own. It cannot be a proxy.', 'tomatio'), ['status' => 422]);
		}

		$clean = self::validate($agentId, $policy);
		if ($clean instanceof WP_Error) {
			return $clean;
		}

		update_user_meta($agentId, self::META, $clean);
		self::audit($personId, 'agent.proxy_set', $agentId, ['policy' => $clean]);

		return true;
	}

	/**
	 * Take the policy away, so the agent is no longer a proxy. Same gate as set().
	 *
	 * @return true|WP_Error
	 */
	public static function clear(int $personId, int $agentId) {
		$gate = self::gate($personId);
		if ($gate instanceof WP_Error) {
			return $gate;
		}

		self::wipe($personId, $agentId);

		return true;
	}

	/**
	 * Remove the policy without the setting check, and audit it if there was
	 * one. Used when the master flag is cleared (MasterRole::set), so a
	 * stale policy never outlives the role it belongs to.
	 */
	public static function wipe(int $actorId, int $agentId): void {
		if (get_user_meta($agentId, self::META, true) === '') {
			return;
		}

		delete_user_meta($agentId, self::META);
		self::audit($actorId, 'agent.proxy_cleared', $agentId, []);
	}

	/**
	 * @return true|WP_Error
	 */
	private static function gate(int $personId) {
		if (! MasterRole::isPersonMaster($personId)) {
			return new WP_Error('ab_forbidden', __('Only a person who can add agents to this brain can set or clear a proxy agent policy.', 'tomatio'), ['status' => 403]);
		}

		if (! self::enabled()) {
			return new WP_Error('ab_proxy_off', __('Proxy agents are off on this brain. An administrator turns them on in Settings > Onboarding.', 'tomatio'), ['status' => 409]);
		}

		return true;
	}

	/**
	 * Check every field and return the policy as it will be stored.
	 *
	 * @param array<string, mixed> $policy
	 * @return array{max_children:int, classes:string[], scope_ceiling:array{read:int[], write:int[]}, child_lifetime_days:int, tier:string, depth:int}|WP_Error
	 */
	private static function validate(int $agentId, array $policy) {
		$max = $policy['max_children'] ?? null;
		if (! is_int($max) || $max < self::MAX_CHILDREN_MIN || $max > self::MAX_CHILDREN_MAX) {
			/* translators: 1: smallest, 2: largest number of children. */
			return self::invalid('max_children', sprintf(__('max_children must be a whole number from %1$d to %2$d.', 'tomatio'), self::MAX_CHILDREN_MIN, self::MAX_CHILDREN_MAX));
		}

		$classes = $policy['classes'] ?? null;
		if (! is_array($classes) || $classes === [] || array_diff($classes, self::CLASSES) !== [] || array_filter($classes, 'is_string') !== $classes) {
			/* translators: %s: allowed classes. */
			return self::invalid('classes', sprintf(__('classes must be a non-empty list of: %s. A proxy can never create a lead or a master.', 'tomatio'), implode(', ', self::CLASSES)));
		}
		$classes = array_values(array_unique($classes));

		$ceiling = $policy['scope_ceiling'] ?? ['read' => [], 'write' => []];
		if (! is_array($ceiling)) {
			return self::invalid('scope_ceiling', __('scope_ceiling must have a read list and a write list of scope ids.', 'tomatio'));
		}
		$scopes = new Scopes();
		$read   = self::ceilingList('read', $ceiling['read'] ?? [], $scopes->readScopeIds($agentId));
		if ($read instanceof WP_Error) {
			return $read;
		}
		$write = self::ceilingList('write', $ceiling['write'] ?? [], $scopes->writeScopeIds($agentId));
		if ($write instanceof WP_Error) {
			return $write;
		}

		$days = $policy['child_lifetime_days'] ?? 0;
		if (! is_int($days) || $days < 0 || $days > self::LIFETIME_MAX_DAYS) {
			/* translators: %d: most days. */
			return self::invalid('child_lifetime_days', sprintf(__('child_lifetime_days must be a whole number from 0 (no limit) to %d.', 'tomatio'), self::LIFETIME_MAX_DAYS));
		}

		$tier = $policy['tier'] ?? null;
		if (! is_string($tier) || ! in_array($tier, self::TIERS, true)) {
			return self::invalid('tier', __('tier must be "observe" or "curate".', 'tomatio'));
		}

		if (array_key_exists('depth', $policy) && $policy['depth'] !== self::DEPTH) {
			return self::invalid('depth', __('depth is fixed at 1: a proxy\'s children never create agents.', 'tomatio'));
		}

		return [
			'max_children'        => $max,
			'classes'             => $classes,
			'scope_ceiling'       => ['read' => $read, 'write' => $write],
			'child_lifetime_days' => $days,
			'tier'                => $tier,
			'depth'               => self::DEPTH,
		];
	}

	/**
	 * One ceiling list: scope ids, each one the proxy holds on that list and
	 * none of them the delegate scope.
	 *
	 * @param mixed $value
	 * @param int[] $held What the proxy holds on this list.
	 * @return int[]|WP_Error
	 */
	private static function ceilingList(string $list, $value, array $held) {
		$field = 'scope_ceiling.' . $list;
		if (! is_array($value)) {
			/* translators: %s: field name. */
			return self::invalid($field, sprintf(__('%s must be a list of scope ids.', 'tomatio'), $field));
		}

		$ids = [];
		foreach ($value as $item) {
			if (is_string($item) && strtolower(trim($item)) === DelegatedAuthority::SCOPE) {
				/* translators: %s: field name. */
				return self::invalid($field, sprintf(__('%s: the delegate scope is never part of a proxy ceiling.', 'tomatio'), $field));
			}
			if (! is_int($item) || $item < 1) {
				/* translators: %s: field name. */
				return self::invalid($field, sprintf(__('%s must be a list of scope ids (whole numbers).', 'tomatio'), $field));
			}
			if (self::isDelegateScope($item)) {
				/* translators: %s: field name. */
				return self::invalid($field, sprintf(__('%s: the delegate scope is never part of a proxy ceiling.', 'tomatio'), $field));
			}
			if (! in_array($item, $held, true)) {
				/* translators: 1: field name, 2: scope id. */
				return self::invalid($field, sprintf(__('%1$s: scope %2$d is not one the proxy holds on that list, so it cannot be in the ceiling.', 'tomatio'), $field, $item));
			}
			$ids[] = $item;
		}

		return array_values(array_unique($ids));
	}

	/** Whether scope term $id is called "delegate" (by name or slug). */
	private static function isDelegateScope(int $id): bool {
		$term = get_term($id, Scopes::TAXONOMY);

		return $term instanceof \WP_Term
			&& (strtolower(trim($term->name)) === DelegatedAuthority::SCOPE || strtolower($term->slug) === DelegatedAuthority::SCOPE);
	}

	private static function invalid(string $field, string $message): WP_Error {
		return new WP_Error('ab_proxy_invalid', $message, ['status' => 422, 'field' => $field]);
	}

	/** @param array<string, mixed> $meta */
	private static function audit(int $actorId, string $event, int $agentId, array $meta): void {
		\AgentBrain\Core\Hooks::action('audit', [
			'actor_id'    => $actorId,
			'event'       => $event,
			'status'      => 'ok',
			'object_type' => 'user',
			'object_id'   => (string) $agentId,
			'meta'        => $meta + ['fqdn' => AgentIssuer::fqdnFor($agentId)],
		]);
	}
}
