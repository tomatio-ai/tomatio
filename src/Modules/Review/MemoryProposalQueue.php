<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Review;

use AgentBrain\Core\Db;
use AgentBrain\Modules\Admin\ScopeVisibility;
use AgentBrain\Modules\Memory\MemoryRepository;
use AgentBrain\Modules\Provenance\ScopeGuard;

/**
 * Proposed memories in the Review inbox (#701, InboxItems): memory rows with status
 * proposed, which an import of a PCP archive makes from episodic pages
 * (Portability\Imports). Approving one makes it active (readable by agents
 * with access to its scope); rejecting one deletes it like Forget's soft
 * delete. Curators only, nonce-protected, audited.
 */
final class MemoryProposalQueue {

	public const ACTION       = 'ab_memory_proposal';
	public const NONCE_ACTION = 'ab_memory_proposal_';
	public const NONCE_FIELD  = 'ab_memory_proposal_nonce';

	public const EVENT_APPROVED = 'review.memory_approved';
	public const EVENT_REJECTED = 'review.memory_rejected';

	private const LIMIT = 200;

	public static function register(): void {
		if (! function_exists('add_action')) {
			return;
		}

		add_action('admin_post_' . self::ACTION, [self::class, 'handleAction']);
	}

	/**
	 * Proposed rows, oldest first, within the current user's scopes (#552).
	 *
	 * held lists the source scopes a row was held for (Provenance\ScopeGuard);
	 * agent_id is the writing agent of such a row, 0 for imports. $viewerId
	 * defaults to the current user (#958: review in chat and TíoDay pass the
	 * person).
	 *
	 * suggestion is the B360 kind (Memory\Suggestions): 0 for a row an AI
	 * did not write as a suggestion.
	 *
	 * @return array<int, array{id:int, content:string, type:string, scope:string, scope_id:int, created:string, agent_id:int, held:int[], suggestion:int}>
	 */
	public static function pending(?int $viewerId = null): array {
		global $wpdb;

		$table  = MemoryRepository::memoryTable();
		$where  = 'm.status = %s';
		$params = ['proposed'];

		$visible = ScopeVisibility::visibleScopeIds($viewerId ?? get_current_user_id());
		if ($visible !== null) {
			if ($visible === []) {
				return [];
			}
			$where .= ' AND m.scope_id IN (' . implode(', ', array_fill(0, count($visible), '%d')) . ')';
			$params = array_merge($params, $visible);
		}

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point; $where holds placeholders only.
		$rows = Db::getResults(
			"SELECT m.id, m.content, m.type, m.created, m.agent_id, m.agent_written, m.scope_id, m.suggestion, t.name AS scope FROM {$table} m
				LEFT JOIN {$wpdb->terms} t ON t.term_id = m.scope_id
				WHERE {$where} ORDER BY m.id ASC LIMIT %d",
			array_merge($params, [self::LIMIT])
		);
		// phpcs:enable

		return array_map(static fn (array $row): array => [
			'id'      => (int) $row['id'],
			'content' => (string) $row['content'],
			'type'    => (string) $row['type'],
			'scope'   => (string) ($row['scope'] ?? ''),
			'scope_id' => (int) ($row['scope_id'] ?? 0),
			'created' => (string) $row['created'],
			'agent_id' => (int) ($row['agent_written'] ?? 0) === 1 ? (int) ($row['agent_id'] ?? 0) : 0,
			'held'    => ScopeGuard::holdFor((int) $row['id']),
			'suggestion' => (int) ($row['suggestion'] ?? 0),
		], $rows);
	}

	/** The writing agent of a held memory, or 0 for an absent, decided or imported row. */
	public static function proposedAuthorId(int $memoryId): int {
		$rows = Db::getResults('SELECT agent_id, agent_written FROM ' . MemoryRepository::memoryTable() . ' WHERE id = %d AND status = %s', [$memoryId, 'proposed']);
		if ($rows === [] || (int) $rows[0]['agent_written'] !== 1) {
			return 0;
		}

		return (int) $rows[0]['agent_id'];
	}

	/** The person a held memory was written through ("via"), or 0 for an absent, decided or direct row. */
	public static function proposedVia(int $memoryId): int {
		$rows = Db::getResults('SELECT via FROM ' . MemoryRepository::memoryTable() . ' WHERE id = %d AND status = %s', [$memoryId, 'proposed']);

		return (int) ($rows[0]['via'] ?? 0);
	}

	/**
	 * The people the memories behind an item (a proposal's or a handoff's
	 * source memories) were written through ("via"); [] when none was.
	 *
	 * @param mixed $memoryIds Post meta value: a list of memory ids.
	 * @return int[]
	 */
	public static function viasOf($memoryIds): array {
		$ids = is_array($memoryIds) ? array_values(array_filter(array_map('intval', $memoryIds), static fn (int $id): bool => $id > 0)) : [];
		if ($ids === []) {
			return [];
		}

		$rows = Db::getResults('SELECT DISTINCT via FROM ' . MemoryRepository::memoryTable() . ' WHERE via IS NOT NULL AND id IN (' . implode(', ', array_fill(0, count($ids), '%d')) . ')', $ids);

		return array_values(array_filter(array_map(static fn (array $row): int => (int) $row['via'], $rows), static fn (int $via): bool => $via > 0));
	}

	/**
	 * The agents that wrote the memories behind an item (a proposal's or a
	 * handoff's source memories); [] when none was written by an agent (#1189).
	 *
	 * @param mixed $memoryIds Post meta value: a list of memory ids.
	 * @return int[]
	 */
	public static function agentAuthorsOf($memoryIds): array {
		$ids = is_array($memoryIds) ? array_values(array_filter(array_map('intval', $memoryIds), static fn (int $id): bool => $id > 0)) : [];
		if ($ids === []) {
			return [];
		}

		$rows = Db::getResults('SELECT DISTINCT agent_id FROM ' . MemoryRepository::memoryTable() . ' WHERE agent_written = 1 AND agent_id IS NOT NULL AND id IN (' . implode(', ', array_fill(0, count($ids), '%d')) . ')', $ids);

		return array_values(array_filter(array_map(static fn (array $row): int => (int) $row['agent_id'], $rows), static fn (int $id): bool => $id > 0));
	}

	/**
	 * Approves (active) or rejects (deleted) a proposed row. False when the
	 * row is not a proposal.
	 */
	public static function decide(int $memoryId, string $decision, int $curatorId): bool {
		global $wpdb;

		if (! in_array($decision, ['approve', 'reject'], true)) {
			return false;
		}

		// #552: a proposal outside the curator's scopes is not theirs to decide.
		$scope = Db::getResults('SELECT scope_id FROM ' . MemoryRepository::memoryTable() . ' WHERE id = %d', [$memoryId]);
		if ($scope !== [] && ! ScopeVisibility::canSeeScope($curatorId, (int) $scope[0]['scope_id'])) {
			return false;
		}

		$updated = $wpdb->update(
			MemoryRepository::memoryTable(),
			['status' => $decision === 'approve' ? 'active' : 'deleted'],
			['id' => $memoryId, 'status' => 'proposed'],
			['%s'],
			['%d', '%s']
		);
		if ((int) $updated !== 1) {
			return false;
		}

		ScopeGuard::forgetHold($memoryId);

		\AgentBrain\Core\Hooks::action('audit', [
			'actor_id'    => $curatorId,
			'event'       => $decision === 'approve' ? self::EVENT_APPROVED : self::EVENT_REJECTED,
			'status'      => 'ok',
			'object_type' => 'ab_memory',
			'object_id'   => (string) $memoryId,
		]);

		return true;
	}

	public static function handleAction(): void {
		if (! current_user_can(ReviewQueuePage::CAPABILITY)) {
			wp_die(esc_html__('You do not have permission to review proposals.', 'tomatio'), 403);
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified explicitly below (per-row nonce).
		$memoryId = isset($_POST['memory_id']) ? absint(wp_unslash($_POST['memory_id'])) : 0;
		check_admin_referer(self::NONCE_ACTION . $memoryId, self::NONCE_FIELD);
		$decision = isset($_POST['decision']) ? sanitize_key(wp_unslash($_POST['decision'])) : '';

		$result = self::decide($memoryId, $decision, get_current_user_id())
			? true
			: new \WP_Error('ab_not_proposed', __('That memory is no longer waiting for review.', 'tomatio'));

		ReviewQueuePage::respond($result, $decision === 'approve'
			? __('Kept. The memory is now readable by agents with access to its scope.', 'tomatio')
			: __('Deleted. The memory is gone.', 'tomatio'), admin_url('admin.php?page=' . ReviewQueuePage::SLUG));
	}
}
