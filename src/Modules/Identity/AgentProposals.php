<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Identity;

use AgentBrain\Core\AuthorizedBy;
use AgentBrain\Modules\AgentId\AgentIssuer;
use AgentBrain\Modules\AgentId\AgentMeta;
use AgentBrain\Modules\OAuth\RoleSwitching;
use AgentBrain\Modules\Portability\Principals;
use WP_Error;

/**
 * Agents proposed by an AI, created only when a person approves.
 *
 * On a role-switching connection the AI may notice the team needs a role
 * nobody has yet ("we need a sound designer") and call `agent-propose`. That
 * never creates an account by itself: it queues a proposal (name, role,
 * scopes) that someone who manages the brain approves or declines in the
 * Review Queue. Approval creates a pure agent (role ab_agent, a random
 * password nobody sees) with the proposed scopes, reachable only through
 * Connect-as or role switching.
 *
 * Boundaries:
 *  - Only a person who manages the brain (ab_manage) can propose, from
 *    their own connection; agents cannot (Mcp\Abilities enforces this),
 *    except a master agent (#921, MasterRole) through agent-create, which
 *    queues a proposal under its own name and scopes (proposeAsMaster).
 *  - A person master's agent-create skips the queue (createNow): their
 *    own ask is the approval, under the same checks.
 *  - Proposed scopes must already be within the proposing person's own, so
 *    a proposal never reaches further than that person could. Checked again
 *    at approval, against both people.
 *  - Approval needs ab_manage, create_users and ab_grant_scopes.
 *  - At most MAX_PENDING proposals wait at once, so a looping client cannot
 *    flood the queue. Every step is audited.
 *  - A proposal is the PENDING state of the agent ID RFC (section 4): it
 *    expires EXPIRES_AFTER (24 h) after it was made (#234). Expired ones
 *    can no longer be approved and are removed, with an audit entry, by
 *    an hourly job, the Review Queue and the next proposal. No account
 *    exists while a proposal waits, so there is nothing to sign in as.
 *
 * Proposals are small and few, so they live in one option rather than a
 * table or post type.
 */
final class AgentProposals {

	public const OPTION      = 'agent_brain_agent_proposals';
	public const MAX_PENDING = 10;
	public const NAME_MAX    = 60;
	public const ROLE_MAX    = 300;

	/** Seconds a proposal waits for a person before it expires (#234). */
	public const EXPIRES_AFTER = DAY_IN_SECONDS;

	/** Hourly WP-Cron hook that removes expired proposals. */
	public const EXPIRE_HOOK = 'agent_brain_expire_agent_proposals';

	/**
	 * Queue a proposal from $personId (acting as $actingId, which is the
	 * person themselves or one of their agents).
	 *
	 * @param int[]|null $readScopes  null: the person's own write scopes.
	 * @param int[]|null $writeScopes null: the person's own write scopes (none for an observer).
	 * @param string|null $class      #1227: observer, executor or contributor; null or '' is executor.
	 * @return array{id:string, name:string, role:string, read_scope_ids:int[], write_scope_ids:int[], person_id:int, acting_id:int, queued_by_person:int, class:string, created:string}|WP_Error
	 */
	public static function propose(int $personId, int $actingId, string $name, string $role, ?array $readScopes, ?array $writeScopes, ?string $class = null) {
		if ($personId <= 0 || ! user_can($personId, Capabilities::CAP_MANAGE)) {
			return new WP_Error('ab_forbidden', __('Only someone who manages this brain can propose new agents.', 'tomatio'), ['status' => 403]);
		}

		return self::queue($personId, $actingId, $name, $role, $readScopes, $writeScopes, [], $class);
	}

	/**
	 * Queue a proposal from a master agent (#921, MasterRole): the proposer
	 * is the master agent itself, so the scopes are limited to its own, and
	 * approval checks them against it again. A person approves or declines
	 * it in the Review Queue like any other proposal.
	 *
	 * @param int[]|null $readScopes  null: the master agent's own write scopes.
	 * @param int[]|null $writeScopes null: the master agent's own write scopes (none for an observer).
	 * @param string|null $class      #1227: observer, executor or contributor; null or '' is executor.
	 *                                It waits with the proposal and a person approves it as asked.
	 * @return array{id:string, name:string, role:string, read_scope_ids:int[], write_scope_ids:int[], person_id:int, acting_id:int, queued_by_person:int, class:string, created:string}|WP_Error
	 */
	public static function proposeAsMaster(int $masterId, string $name, string $role, ?array $readScopes, ?array $writeScopes, ?string $class = null) {
		if (! MasterRole::isMasterAgent($masterId)) {
			return new WP_Error('ab_forbidden', __('Only a master agent can propose agents this way.', 'tomatio'), ['status' => 403]);
		}

		return self::queue($masterId, $masterId, $name, $role, $readScopes, $writeScopes, ['by_master' => true], $class);
	}

	/**
	 * Create the agent at once, with no stored proposal (#921): for a
	 * person master's own ask ("add a writer"), which is the approval. The
	 * same rules as propose() followed by approve() by the same person:
	 * name and role limits, a name nobody has, scopes within the person's
	 * own, and the person can add agents (canReview).
	 *
	 * @param int[]|null $readScopes  null: the person's own write scopes.
	 * @param int[]|null $writeScopes null: the person's own write scopes.
	 * @param string|null $class      observer, executor or contributor; null or '' is executor.
	 *                                An observer gets no write scopes: asking for some is refused.
	 * @return int|WP_Error The new agent's user id.
	 */
	public static function createNow(int $personId, int $actingId, string $name, string $role, ?array $readScopes, ?array $writeScopes, ?string $class = null) {
		if (! self::canReview($personId)) {
			return new WP_Error('ab_forbidden', __('You cannot add agents to this brain.', 'tomatio'), ['status' => 403]);
		}

		$class = self::normalizeClass($class);
		if ($class instanceof WP_Error) {
			return $class;
		}
		if ($class === AgentMeta::CLASS_OBSERVER) {
			if ($writeScopes !== null && $writeScopes !== []) {
				return self::invalid(__('An observer cannot have write scopes. Leave write_scope_ids out, or make it an executor or a contributor.', 'tomatio'));
			}
			// The default (the person's own write scopes) must not reach an observer.
			$writeScopes = [];
		}

		self::pruneExpired();

		$spec = self::validate($personId, $name, $role, $readScopes, $writeScopes);
		if ($spec instanceof WP_Error) {
			return $spec;
		}
		$spec['class'] = $class;

		$userId = self::createAgent($personId, $spec);
		if ($userId instanceof WP_Error) {
			return $userId;
		}

		self::audit($personId, 'agent.create', (string) $userId, ['direct' => true, 'via_agent' => $actingId > 0 ? $actingId : $personId, 'class' => $class]);

		return $userId;
	}

	/**
	 * The class a person may give a new agent: observer, executor or
	 * contributor, any case, spaces at the ends trimmed. Empty or null is
	 * executor. Lead, master and anything else is refused, never mapped to
	 * executor: asking for a class and getting another is the defect.
	 *
	 * @return string|WP_Error
	 */
	private static function normalizeClass(?string $class) {
		$class = strtolower(trim((string) $class));
		if ($class === '') {
			return AgentMeta::CLASS_EXECUTOR;
		}

		if (! in_array($class, [AgentMeta::CLASS_OBSERVER, AgentMeta::CLASS_EXECUTOR, AgentMeta::CLASS_CONTRIBUTOR], true)) {
			return new WP_Error('ab_invalid_class', __('class must be observer, executor or contributor. A lead or a master is never made this way.', 'tomatio'), ['status' => 422]);
		}

		return $class;
	}

	/**
	 * Create the agent at once for a proxy agent (#1188, slice 2), after
	 * ProxyAgent::assessSpawn said the request is inside the ceiling. The
	 * same checks as createNow (name and job limits, a free name, scopes the
	 * proxy holds) and the same creation, with three differences: the
	 * proxy is the creator and grants only scopes it holds itself, the
	 * server sets the parent link (never an input) and the expiry, and the
	 * audit row is agent.proxy_spawn. The child gets exactly the scope lists
	 * given, never the default scope on top. The count check runs again, and
	 * the create runs, under the proxy's lock (ProxyAgent::lockSpawns); a
	 * busy lock or a slot taken meanwhile is an error and nothing is made.
	 *
	 * @param int[] $readScopes
	 * @param int[] $writeScopes
	 * @return int|WP_Error The new agent's user id.
	 */
	public static function createAsProxy(int $proxyId, string $name, string $role, string $class, array $readScopes, array $writeScopes) {
		$policy = ProxyAgent::isProxy($proxyId) ? ProxyAgent::policyOf($proxyId) : null;
		if ($policy === null) {
			return new WP_Error('ab_forbidden', __('Only a proxy agent can spawn agents this way.', 'tomatio'), ['status' => 403]);
		}

		// A scope id that is not a whole number is refused here too, before the
		// ids are cast anywhere below (#1189).
		foreach ([$readScopes, $writeScopes] as $asked) {
			$checked = ProxyAgent::askedScopes($asked);
			if ($checked instanceof WP_Error) {
				return $checked;
			}
		}

		self::pruneExpired();

		$spec = self::validate($proxyId, $name, $role, $readScopes, $writeScopes);
		if ($spec instanceof WP_Error) {
			return $spec;
		}

		// The live-children check and the create happen under the proxy's lock,
		// and the whole assessment runs again once the lock is held: class,
		// ceiling and count (#1189). The assessment the caller made may be
		// stale by now (two spawns at once, a policy narrowed meanwhile), and
		// this method can be called without one. The re-check counts live
		// children only; keys not yet used were counted by the caller's own
		// assessment (agent-create), as before.
		$locked = ProxyAgent::lockSpawns($proxyId);
		if ($locked instanceof WP_Error) {
			return $locked;
		}

		try {
			$again = ProxyAgent::assessSpawn($proxyId, $class, $readScopes, $writeScopes, false);
			if ($again instanceof WP_Error) {
				return $again;
			}
			if (! $again['inside']) {
				/* translators: %s: the limit that was exceeded. */
				return new WP_Error('ab_proxy_limit', sprintf(__('That is outside the proxy agent\'s limits now (%s). No agent was made.', 'tomatio'), $again['limit']), ['status' => 409, 'limit' => $again['limit']]);
			}

			// What is made is what the re-check passed: the normalised class and
			// the lists with an observer's write scopes already taken off.
			$spec['class']           = $again['class'];
			$spec['read_scope_ids']  = $again['read'];
			$spec['write_scope_ids'] = $again['write'];

			return self::spawnLocked($proxyId, $policy, $spec, $again['class']);
		} finally {
			ProxyAgent::unlockSpawns($proxyId);
		}
	}

	/**
	 * The create half of createAsProxy(), run with the proxy's lock held.
	 *
	 * @param array{max_children:int, classes:string[], scope_ceiling:array{read:int[], write:int[]}, child_lifetime_days:int, tier:string, depth:int} $policy
	 * @param array{name:string, role:string, read_scope_ids:int[], write_scope_ids:int[], class?:string} $spec
	 * @return int|WP_Error
	 */
	private static function spawnLocked(int $proxyId, array $policy, array $spec, string $class) {
		// The child ends with EXACTLY the assessed lists. The default-scope
		// listener is held off while the account is made, and the lists are
		// set again afterwards, so no hook order can leave it with more.
		$userId = DefaultScope::withoutAgentGrants(static fn () => self::createAgent($proxyId, $spec, true));
		if ($userId instanceof WP_Error) {
			return $userId;
		}
		update_user_meta($userId, Scopes::META_READ_SCOPES, array_values(array_map('intval', $spec['read_scope_ids'])));
		update_user_meta($userId, Scopes::META_WRITE_SCOPES, array_values(array_map('intval', $spec['write_scope_ids'])));

		// Server-set, protected metas: the parent link and, when the policy has
		// a child lifetime, when the child lapses.
		update_user_meta($userId, AgentMeta::PARENT, $proxyId);
		$auditMeta = [
			'parent'          => $proxyId,
			'class'           => $class,
			'read_scope_ids'  => $spec['read_scope_ids'],
			'write_scope_ids' => $spec['write_scope_ids'],
			'person'          => self::personBehind($proxyId),
		];
		if ($policy['child_lifetime_days'] > 0) {
			$expires = time() + $policy['child_lifetime_days'] * DAY_IN_SECONDS;
			update_user_meta($userId, AgentMeta::EXPIRES_AT, $expires);
			$auditMeta['expires_at'] = $expires;
		}

		self::audit($proxyId, 'agent.proxy_spawn', (string) $userId, $auditMeta);

		return $userId;
	}

	/**
	 * @param int[]|null           $readScopes
	 * @param int[]|null           $writeScopes
	 * @param array<string, mixed> $auditMeta
	 * @return array{id:string, name:string, role:string, read_scope_ids:int[], write_scope_ids:int[], person_id:int, acting_id:int, queued_by_person:int, class:string, created:string}|WP_Error
	 */
	private static function queue(int $proposerId, int $actingId, string $name, string $role, ?array $readScopes, ?array $writeScopes, array $auditMeta, ?string $class = null) {
		// #1227: the class is checked first, so a refused class or an observer
		// with write scopes queues nothing. An observer's default is no write scopes.
		$class = self::normalizeClass($class);
		if ($class instanceof WP_Error) {
			return $class;
		}
		if ($class === AgentMeta::CLASS_OBSERVER) {
			if ($writeScopes !== null && $writeScopes !== []) {
				return self::invalid(__('An observer cannot have write scopes. Leave write_scope_ids out, or make it an executor or a contributor.', 'tomatio'));
			}
			$writeScopes = [];
		}

		self::pruneExpired();

		$spec = self::validate($proposerId, $name, $role, $readScopes, $writeScopes);
		if ($spec instanceof WP_Error) {
			return $spec;
		}

		$pending = self::pending();
		if (count($pending) >= self::MAX_PENDING) {
			return new WP_Error('ab_too_many_proposals', __('Too many agent proposals are waiting. Ask a person to review them first.', 'tomatio'), ['status' => 429]);
		}

		$proposal = [
			'id'              => wp_generate_uuid4(),
			'name'            => $spec['name'],
			'role'            => $spec['role'],
			'read_scope_ids'  => $spec['read_scope_ids'],
			'write_scope_ids' => $spec['write_scope_ids'],
			'person_id'       => $proposerId,
			'acting_id'       => $actingId > 0 ? $actingId : $proposerId,
			// #1184: the person behind the connection that queued it (0: none,
			// such as a master agent's own token). Read at decide time.
			'queued_by_person' => self::personBehind($proposerId),
			'class'           => $class,
			'created'         => gmdate('Y-m-d H:i:s'),
		];

		$pending[$proposal['id']] = $proposal;
		update_option(self::OPTION, $pending, false);

		self::audit($proposerId, 'agent.propose', $proposal['id'], ['name' => $proposal['name'], 'via_agent' => $proposal['acting_id'], 'class' => $class] + $auditMeta);

		return $proposal;
	}

	/**
	 * The checks every new agent passes, wherever it comes from: name and
	 * role limits, a name no agent, person or waiting proposal has, and
	 * scopes within $holderId's own (default: $holderId's write scopes).
	 *
	 * @param int[]|null $readScopes
	 * @param int[]|null $writeScopes
	 * @return array{name:string, role:string, read_scope_ids:int[], write_scope_ids:int[]}|WP_Error
	 */
	private static function validate(int $holderId, string $name, string $role, ?array $readScopes, ?array $writeScopes) {
		$name = trim(sanitize_text_field($name));
		$role = trim(sanitize_textarea_field($role));
		if ($name === '' || self::length($name) > self::NAME_MAX) {
			/* translators: %d: maximum length. */
			return self::invalid(sprintf(__('name is required, at most %d characters.', 'tomatio'), self::NAME_MAX));
		}
		if ($role === '' || self::length($role) > self::ROLE_MAX) {
			/* translators: %d: maximum length. */
			return self::invalid(sprintf(__('role is required: one sentence on what the agent does, at most %d characters.', 'tomatio'), self::ROLE_MAX));
		}

		if (self::nameTaken($name)) {
			return self::invalid(__('An agent or pending proposal already has that name. Pick another, or switch to the existing agent with act-as.', 'tomatio'));
		}

		$scopes = new Scopes();
		$own    = $scopes->writeScopeIds($holderId);
		$read   = self::ids($readScopes ?? $own);
		$write  = self::ids($writeScopes ?? $own);

		$outside = array_merge(array_diff($read, $scopes->readScopeIds($holderId)), array_diff($write, $own));
		if ($outside !== []) {
			/* translators: %s: comma-separated scope ids. */
			return new WP_Error('ab_forbidden', sprintf(__('A new agent can only get scopes you already hold. Not yours: %s.', 'tomatio'), implode(', ', array_unique($outside))), ['status' => 403]);
		}

		return ['name' => $name, 'role' => $role, 'read_scope_ids' => $read, 'write_scope_ids' => $write];
	}

	/**
	 * Pending proposals, oldest first, keyed by id.
	 *
	 * @return array<string, array{id:string, name:string, role:string, read_scope_ids:int[], write_scope_ids:int[], person_id:int, acting_id:int, queued_by_person:int, class:string, created:string}>
	 */
	public static function pending(): array {
		$raw = get_option(self::OPTION, []);
		if (! is_array($raw)) {
			return [];
		}

		$out = [];
		foreach ($raw as $id => $row) {
			if (is_array($row) && is_string($id) && isset($row['name'], $row['role'])) {
				$out[$id] = [
					'id'              => $id,
					'name'            => (string) $row['name'],
					'role'            => (string) $row['role'],
					'read_scope_ids'  => self::ids((array) ($row['read_scope_ids'] ?? [])),
					'write_scope_ids' => self::ids((array) ($row['write_scope_ids'] ?? [])),
					'person_id'       => (int) ($row['person_id'] ?? 0),
					'acting_id'       => (int) ($row['acting_id'] ?? 0),
					'queued_by_person' => (int) ($row['queued_by_person'] ?? 0),
					'class'           => self::storedClass($row['class'] ?? null),
					'created'         => (string) ($row['created'] ?? ''),
				];
			}
		}

		return $out;
	}

	/**
	 * The class of a stored proposal row: observer, executor or contributor.
	 * A row from before classes were carried has none, and anything else is
	 * unreadable: both read as executor, never as an error.
	 *
	 * @param mixed $stored
	 */
	private static function storedClass($stored): string {
		$class = is_string($stored) ? strtolower(trim($stored)) : '';

		return in_array($class, [AgentMeta::CLASS_OBSERVER, AgentMeta::CLASS_EXECUTOR, AgentMeta::CLASS_CONTRIBUTOR], true) ? $class : AgentMeta::CLASS_EXECUTOR;
	}

	public static function canReview(int $userId): bool {
		return $userId > 0
			&& user_can($userId, Capabilities::CAP_MANAGE)
			&& user_can($userId, 'create_users')
			&& user_can($userId, Capabilities::CAP_GRANT_SCOPES);
	}

	/**
	 * Create the agent. Returns its user id.
	 *
	 * @return int|WP_Error
	 */
	public static function approve(int $reviewerId, string $id) {
		if (! self::canReview($reviewerId)) {
			return new WP_Error('ab_forbidden', __('You cannot add agents to this brain.', 'tomatio'), ['status' => 403]);
		}

		$pending  = self::pending();
		$proposal = $pending[$id] ?? null;
		if ($proposal === null) {
			return new WP_Error('ab_not_found', __('That proposal is no longer waiting.', 'tomatio'), ['status' => 404]);
		}

		if (self::isExpired($proposal)) {
			self::pruneExpired();

			return new WP_Error('ab_proposal_expired', __('That proposal expired: a person has 24 hours to add a proposed agent. Ask the AI to propose it again.', 'tomatio'), ['status' => 410]);
		}

		// A proposal from an agent account came from a master agent
		// (proposeAsMaster, #921): it stands only while that agent is still
		// a master. Proposals from people are unaffected.
		if (MasterRole::isAgentAccount($proposal['person_id']) && ! MasterRole::isMasterAgent($proposal['person_id'])) {
			return new WP_Error('ab_proposer_not_master', __('The agent that proposed this is no longer a master agent, so the proposal cannot be approved. Decline it; a person can add the agent instead.', 'tomatio'), ['status' => 409]);
		}

		// #1227: the stored row is read again, not trusted. An observer is
		// made with no write scopes, whatever the row says.
		if ($proposal['class'] === AgentMeta::CLASS_OBSERVER && $proposal['write_scope_ids'] !== []) {
			return self::invalid(__('An observer cannot have write scopes. Decline this proposal and propose it again without them.', 'tomatio'));
		}

		// Scopes may have changed since the proposal: both the proposer and
		// the reviewer must still hold every scope the agent would get.
		$scopes = new Scopes();
		foreach ([$proposal['person_id'], $reviewerId] as $holder) {
			if (array_diff($proposal['read_scope_ids'], $scopes->readScopeIds($holder)) !== []
				|| array_diff($proposal['write_scope_ids'], $scopes->writeScopeIds($holder)) !== []) {
				return new WP_Error('ab_forbidden', __('The proposed scopes are no longer all held by the proposer and by you. Decline it and propose again.', 'tomatio'), ['status' => 403]);
			}
		}

		$userId = self::createAgent($reviewerId, $proposal);
		if ($userId instanceof WP_Error) {
			return $userId;
		}

		unset($pending[$id]);
		update_option(self::OPTION, $pending, false);

		// #1188: a master agent's proposal makes that master the child's parent.
		$auditMeta = ['proposal' => $id, 'proposed_by' => $proposal['person_id'], 'class' => $proposal['class']];
		if (MasterRole::isAgentAccount($proposal['person_id'])) {
			update_user_meta((int) $userId, AgentMeta::PARENT, $proposal['person_id']);
			$auditMeta['parent'] = $proposal['person_id'];
		}

		self::audit($reviewerId, 'agent.create', (string) $userId, $auditMeta + self::sameActorMeta($proposal, $reviewerId));

		return (int) $userId;
	}

	/**
	 * Makes the pure agent: its agent ID first (so the login is its first
	 * label, #232), the account, then the scopes, granted by $creatorId.
	 * Returns its user id.
	 *
	 * $asMaster: the creator is a proxy agent, so scopes are granted through
	 * the master-agent path (only scopes it holds). spec['class'] is the
	 * agent class (default executor).
	 *
	 * @param array{name:string, role:string, read_scope_ids:int[], write_scope_ids:int[], class?:string} $spec
	 * @return int|WP_Error
	 */
	private static function createAgent(int $creatorId, array $spec, bool $asMaster = false) {
		if (self::userNameTaken($spec['name'])) {
			return self::invalid(__('An agent with that name exists now. Decline this proposal.', 'tomatio'));
		}

		// The ID is chosen first, so the login is its first label (#232, RFC
		// section 3), like a key registration's.
		$agentName  = AgentIssuer::nameFor($spec['name']);
		$registerId = AgentIssuer::freeRegisterId($agentName);
		if ($registerId === null) {
			return new WP_Error('ab_fqdn_taken', __('Could not find a free agent ID for that name. Try again.', 'tomatio'), ['status' => 409]);
		}
		$login = $agentName . '-' . $registerId;

		AgentIssuer::deferAutoIssue(true);
		try {
			$userId = wp_insert_user([
				'user_login'    => $login,
				'user_nicename' => $login,
				'user_pass'     => wp_generate_password(48, true, true),
				'display_name'  => $spec['name'],
				'nickname'      => $spec['name'],
				'description'   => $spec['role'],
				'role'          => Capabilities::ROLE_AGENT,
			]);
		} finally {
			AgentIssuer::deferAutoIssue(false);
		}
		if (is_wp_error($userId)) {
			return $userId;
		}

		// No agent without an ID: if it cannot be issued, the account goes
		// (and a proposal keeps waiting).
		$fqdn = (new AgentIssuer())->issue((int) $userId, $agentName, $spec['class'] ?? AgentMeta::CLASS_EXECUTOR, $creatorId, $registerId);
		if ($fqdn instanceof WP_Error) {
			if (! function_exists('wp_delete_user')) {
				require_once ABSPATH . 'wp-admin/includes/user.php';
			}
			wp_delete_user((int) $userId);
			Principals::discardUnused((int) $userId);

			return $fqdn;
		}
		// The principal id follows the FQDN just issued.
		Principals::ensure((int) $userId);

		$scopes = new Scopes();
		foreach ($spec['read_scope_ids'] as $scopeId) {
			$asMaster ? $scopes->grantAsMaster($creatorId, (int) $userId, 'read', $scopeId) : $scopes->grant($creatorId, (int) $userId, 'read', $scopeId);
		}
		foreach ($spec['write_scope_ids'] as $scopeId) {
			$asMaster ? $scopes->grantAsMaster($creatorId, (int) $userId, 'write', $scopeId) : $scopes->grant($creatorId, (int) $userId, 'write', $scopeId);
		}

		return (int) $userId;
	}

	/** @return true|WP_Error */
	public static function decline(int $reviewerId, string $id) {
		if (! self::canReview($reviewerId)) {
			return new WP_Error('ab_forbidden', __('You cannot review agent proposals.', 'tomatio'), ['status' => 403]);
		}

		$pending = self::pending();
		if (! isset($pending[$id])) {
			return new WP_Error('ab_not_found', __('That proposal is no longer waiting.', 'tomatio'), ['status' => 404]);
		}

		$proposal = $pending[$id];
		unset($pending[$id]);
		update_option(self::OPTION, $pending, false);

		self::audit($reviewerId, 'agent.decline', $id, ['name' => $proposal['name']] + self::sameActorMeta($proposal, $reviewerId));

		return true;
	}

	/**
	 * Pure: has this proposal waited longer than EXPIRES_AFTER? A proposal
	 * whose time cannot be read counts as expired.
	 *
	 * @param array{created:string} $proposal
	 */
	public static function isExpired(array $proposal, ?int $now = null): bool {
		$created = strtotime($proposal['created'] . ' UTC');

		return $created === false || ($now ?? time()) - $created >= self::EXPIRES_AFTER;
	}

	/**
	 * Removes expired proposals, auditing each. Returns how many.
	 */
	public static function pruneExpired(): int {
		$pending = self::pending();
		$expired = array_filter($pending, static fn (array $proposal): bool => self::isExpired($proposal));
		if ($expired === []) {
			return 0;
		}

		update_option(self::OPTION, array_diff_key($pending, $expired), false);
		foreach ($expired as $id => $proposal) {
			self::audit(0, 'agent.proposal_expired', (string) $id, ['name' => $proposal['name'], 'proposed_by' => $proposal['person_id'], 'created' => $proposal['created']]);
		}

		return count($expired);
	}

	public static function scheduleExpiry(): void {
		if (! wp_next_scheduled(self::EXPIRE_HOOK)) {
			wp_schedule_event(time() + HOUR_IN_SECONDS, 'hourly', self::EXPIRE_HOOK);
		}
	}

	/**
	 * Erasure (Forget): drops pending proposals without a review. The
	 * caller audits the erasure; nothing is written here.
	 *
	 * @param array<int, string> $ids
	 * @return int Proposals removed.
	 */
	public static function remove(array $ids): int {
		$pending = self::pending();
		$removed = 0;

		foreach ($ids as $id) {
			if (isset($pending[$id])) {
				unset($pending[$id]);
				++$removed;
			}
		}

		if ($removed > 0) {
			update_option(self::OPTION, $pending, false);
		}

		return $removed;
	}

	/**
	 * Whether an agent, a person or a waiting proposal already has this name
	 * (case and accents folded). Also used by the consent screen's "Connect
	 * as a new agent" (OAuth\\NewAgent, #807).
	 */
	public static function nameTaken(string $name): bool {
		if (self::userNameTaken($name)) {
			return true;
		}

		foreach (self::pending() as $proposal) {
			if (self::fold($proposal['name']) === self::fold($name)) {
				return true;
			}
		}

		return false;
	}

	private static function userNameTaken(string $name): bool {
		$key = self::fold($name);
		// An approved agent's login is "<agent_name>-<register id>" and its
		// display name its FQDN (#232), so the agent name is matched too.
		$asLogin = '/^' . preg_quote(AgentIssuer::nameFor($name), '/') . '-[0-9a-f]{8}$/';
		foreach (get_users(['fields' => ['display_name', 'user_login']]) as $user) {
			$login = self::fold((string) $user->user_login);
			if (self::fold((string) $user->display_name) === $key || $login === $key || preg_match($asLogin, $login) === 1) {
				return true;
			}
		}

		return false;
	}

	private static function fold(string $s): string {
		return strtolower(remove_accents(trim($s)));
	}

	private static function length(string $s): int {
		return function_exists('mb_strlen') ? mb_strlen($s) : strlen($s);
	}

	/**
	 * @param array<int|string, mixed> $ids
	 * @return int[]
	 */
	private static function ids(array $ids): array {
		return array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
	}

	/**
	 * #1184: the person behind the current request, when someone queues a
	 * proposal: a person proposing as themselves, the person a role-switching
	 * connection belongs to, the person whose writes are routed, or the person
	 * an agent token is authorized by. 0 when nobody stands behind it.
	 */
	private static function personBehind(int $proposerId): int {
		if (RoleSwitching::person() > 0) {
			return RoleSwitching::person();
		}
		if (RoleSwitching::writer() > 0) {
			return RoleSwitching::writer();
		}
		if (AuthorizedBy::id() > 0) {
			return AuthorizedBy::id();
		}

		return MasterRole::isAgentAccount($proposerId) ? 0 : $proposerId;
	}

	/**
	 * #1184 (accepted limit): the person who decides a proposal may be the
	 * one who queued it, directly or through their master agent. That is
	 * allowed, since that person could create the agent at once anyway, but
	 * the audit entry says so, so the trail does not look like a review by
	 * two people.
	 *
	 * @param array{person_id:int, queued_by_person:int} $proposal
	 * @return array<string, mixed>
	 */
	public static function sameActorMeta(array $proposal, int $reviewerId): array {
		if ($reviewerId <= 0 || ($reviewerId !== $proposal['queued_by_person'] && $reviewerId !== $proposal['person_id'])) {
			return [];
		}

		return [
			'same_actor' => true,
			'note'       => 'The person who decided this proposal also queued it, directly or through their agent: one actor, not a review by two people.',
		];
	}

	private static function invalid(string $message): WP_Error {
		return new WP_Error('ab_invalid_input', $message, ['status' => 422]);
	}

	/**
	 * @param array<string, mixed> $meta
	 */
	private static function audit(int $actorId, string $event, string $objectId, array $meta): void {
		\AgentBrain\Core\Hooks::action('audit', [
			'actor_id'    => $actorId,
			'event'       => $event,
			'status'      => 'ok',
			'object_type' => 'user',
			'object_id'   => $objectId,
			'meta'        => $meta,
		]);
	}
}
