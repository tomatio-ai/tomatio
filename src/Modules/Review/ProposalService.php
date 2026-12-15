<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Review;

use AgentBrain\Core\Db;
use AgentBrain\Modules\Admin\ScopeVisibility;
use AgentBrain\Modules\Identity\Capabilities;
use AgentBrain\Modules\Memory\MemoryRepository;

/**
 * REV-1: listens to `tomatio/fact_extracted` and turns
 * importance-worthy facts into `ab_proposed` `ab_knowledge` posts.
 *
 * Dedupe rule (binding): the same fact text proposed twice for the same
 * scope must never create two open proposals — the second occurrence is
 * folded into the existing one (its source memory id is linked and merged
 * into `ab_source_memory_ids`) rather than creating a duplicate post.
 */
class ProposalService {

	public const META_SOURCE_MEMORY_IDS = 'ab_source_memory_ids';
	public const META_PROPOSING_AGENT   = 'ab_proposing_agent';
	public const META_IMPORTANCE        = 'ab_importance';
	public const META_SEARCH_KEYS       = 'ab_search_keys';
	public const OPTION_THRESHOLD       = 'ab_proposal_threshold';
	public const DEFAULT_THRESHOLD      = 70;

	/**
	 * Pure decision: is $importance high enough to propose, given $threshold?
	 * Boundary is inclusive (>=), per contract wording "importance >= threshold".
	 */
	public static function shouldPropose(int $importance, int $threshold): bool {
		return $importance >= $threshold;
	}

	/**
	 * Pure dedupe key: same scope + same (trimmed, case-insensitive) text
	 * must collapse to the same key regardless of surrounding whitespace.
	 */
	public static function dedupeKey(int $scopeId, string $text): string {
		return $scopeId . ':' . md5(strtolower(trim($text)));
	}

	/**
	 * Hook handler for `tomatio/fact_extracted( int $memoryId, array $fact )`.
	 *
	 * @param array{text?:string, importance?:int, scope_id?:int, agent_id?:int, search_keys?:string|string[]} $fact
	 */
	public static function onFactExtracted(int $memoryId, array $fact): void {
		if (! function_exists('wp_insert_post')) {
			return;
		}

		$importance = (int) ($fact['importance'] ?? 0);
		$threshold  = (int) get_option(self::OPTION_THRESHOLD, self::DEFAULT_THRESHOLD);

		if (! self::shouldPropose($importance, $threshold)) {
			return;
		}

		$text = trim((string) ($fact['text'] ?? ''));
		if ($text === '') {
			return;
		}

		$scopeId  = (int) ($fact['scope_id'] ?? 0);
		$agentId  = (int) ($fact['agent_id'] ?? 0);
		$rawSearchKeys = $fact['search_keys'] ?? '';
		$searchKeys    = is_array($rawSearchKeys) ? implode(' ', $rawSearchKeys) : (string) $rawSearchKeys;

		if ($scopeId <= 0 || $agentId <= 0) {
			return;
		}

		$existingId = self::findOpenProposal($scopeId, $text);

		if ($existingId !== null) {
			self::mergeIntoExisting($existingId, $memoryId);

			return;
		}

		self::createProposal($memoryId, $scopeId, $agentId, $importance, $text, $searchKeys);
	}

	private static function findOpenProposal(int $scopeId, string $text): ?int {
		$dedupeKey = self::dedupeKey($scopeId, $text);

		$candidates = get_posts([
			'post_type'      => ['ab_knowledge', 'ab_procedure'],
			'post_status'    => PostStatuses::PROPOSED,
			'posts_per_page' => -1,
			'tax_query'      => [
				[
					'taxonomy' => 'ab_scope',
					'field'    => 'term_id',
					'terms'    => [$scopeId],
				],
			],
			'fields'         => 'ids',
			'no_found_rows'  => true,
		]);

		foreach ($candidates as $candidateId) {
			$candidateText = (string) get_post_field('post_content', (int) $candidateId);
			if (self::dedupeKey($scopeId, $candidateText) === $dedupeKey) {
				return (int) $candidateId;
			}
		}

		return null;
	}

	private static function mergeIntoExisting(int $postId, int $memoryId): void {
		$ids = get_post_meta($postId, self::META_SOURCE_MEMORY_IDS, true);
		$ids = is_array($ids) ? array_map('intval', $ids) : [];

		if (! in_array($memoryId, $ids, true)) {
			$ids[] = $memoryId;
			update_post_meta($postId, self::META_SOURCE_MEMORY_IDS, array_values($ids));
		}

		(new MemoryRepository())->link('post', $postId, [$memoryId]);
	}

	private static function createProposal(int $memoryId, int $scopeId, int $agentId, int $importance, string $text, string $searchKeys): void {
		$postId = self::insertProposal($memoryId, $scopeId, $agentId, $importance, $text, $searchKeys, '');
		if ($postId === null) {
			return;
		}

		// #658: a curator's own AI needs no review when the setting is on.
		AutoApprove::maybeApprove($postId, $agentId);
	}

	/**
	 * #1208: a curator makes a memory into a knowledge proposal by hand, so
	 * a brain without an AI provider (no fact extraction) still has a way to
	 * say "this memory is knowledge". It is the same proposal fact
	 * extraction makes: an ab_proposed ab_knowledge post in the memory's
	 * scope, with its source memory in ab_source_memory_ids and in the
	 * provenance links, and the same dedupe (the same text already waiting
	 * in the scope gets the memory linked instead of a second proposal).
	 * The curator is its author and proposer (like a review note converted
	 * from a comment), and it is never approved automatically: it waits in
	 * the Review Queue, where approving it works as for any proposal.
	 *
	 * Checks the curator (ab_approve_knowledge, not an agent) and the memory
	 * (exists, in a scope the curator can see, not deleted, not held for
	 * review). $title and $text replace the memory's own text when given.
	 *
	 * @return array{proposal_id:int, merged:bool}|\WP_Error
	 */
	public static function proposeFromMemory(int $curatorId, int $memoryId, string $title = '', string $text = '') {
		if ($curatorId <= 0 || ! user_can($curatorId, Capabilities::CAP_APPROVE_KNOWLEDGE) || Capabilities::isPureAgent($curatorId)) {
			return new \WP_Error('ab_forbidden', __('Only a curator can make a memory into knowledge.', 'tomatio'), ['status' => 403]);
		}

		$rows = Db::getResults(
			'SELECT id, scope_id, content, status, importance, search_keys FROM ' . MemoryRepository::memoryTable() . ' WHERE id = %d',
			[$memoryId]
		);
		$row  = $rows[0] ?? null;
		if ($row === null || (string) $row['status'] === 'deleted' || ! ScopeVisibility::canSeeScope($curatorId, (int) $row['scope_id'])) {
			return new \WP_Error('ab_not_found', __('That memory does not exist or is not in a scope you can see.', 'tomatio'), ['status' => 404]);
		}
		if ((string) $row['status'] === 'proposed') {
			return new \WP_Error('ab_held', __('That memory is waiting for review. Keep it first, then make it knowledge.', 'tomatio'), ['status' => 409]);
		}

		$scopeId  = (int) $row['scope_id'];
		$original = trim((string) $row['content']);
		$text     = trim($text) !== '' ? trim($text) : $original;
		if ($scopeId <= 0 || $text === '') {
			return new \WP_Error('ab_invalid_input', __('A knowledge proposal needs a scope and some text.', 'tomatio'), ['status' => 400]);
		}

		$existingId = self::findOpenProposal($scopeId, $text);
		if ($existingId !== null) {
			self::mergeIntoExisting($existingId, $memoryId);
			$result = ['proposal_id' => $existingId, 'merged' => true];
		} else {
			$postId = self::insertProposal($memoryId, $scopeId, $curatorId, (int) $row['importance'], $text, (string) ($row['search_keys'] ?? ''), trim($title));
			if ($postId === null) {
				return new \WP_Error('ab_insert_failed', __('The proposal could not be saved.', 'tomatio'), ['status' => 500]);
			}
			// #1168: made on a person's chat connection, it cannot be approved
			// on that same connection (author-is-not-reviewer).
			CreatorStamp::stamp($postId);
			$result = ['proposal_id' => $postId, 'merged' => false];
		}

		\AgentBrain\Core\Hooks::action('audit', [
			'actor_id'    => $curatorId,
			'event'       => 'review.memory_to_knowledge',
			'status'      => 'ok',
			'object_type' => 'ab_memory',
			'object_id'   => (string) $memoryId,
			'meta'        => [
				'proposal_id' => $result['proposal_id'],
				'merged'      => $result['merged'],
				'scope_id'    => $scopeId,
				'edited'      => $text !== $original || trim($title) !== '',
			],
		]);

		return $result;
	}

	/**
	 * The proposal post, shared by extraction and the curator's hand action:
	 * post, scope, source memory (meta and provenance link), importance and
	 * search keys, and who proposed it. Null when the post could not be
	 * saved.
	 */
	private static function insertProposal(int $memoryId, int $scopeId, int $authorId, int $importance, string $text, string $searchKeys, string $title): ?int {
		$postId = wp_insert_post([
			'post_type'    => 'ab_knowledge',
			'post_status'  => PostStatuses::PROPOSED,
			'post_title'   => $title !== '' ? $title : self::excerptTitle($text),
			'post_content' => $text,
			'post_author'  => $authorId,
		], true);

		if (is_wp_error($postId)) {
			return null;
		}

		$postId = (int) $postId;

		wp_set_object_terms($postId, [$scopeId], 'ab_scope', false);

		update_post_meta($postId, self::META_SOURCE_MEMORY_IDS, [$memoryId]);
		update_post_meta($postId, self::META_PROPOSING_AGENT, $authorId);
		update_post_meta($postId, self::META_IMPORTANCE, $importance);
		if ($searchKeys !== '') {
			update_post_meta($postId, self::META_SEARCH_KEYS, $searchKeys);
		}

		(new MemoryRepository())->link('post', $postId, [$memoryId]);

		return $postId;
	}

	private static function excerptTitle(string $text): string {
		$title = trim(preg_replace('/\s+/', ' ', $text) ?? $text);

		if (strlen($title) > 80) {
			$title = substr($title, 0, 77) . '...';
		}

		return $title;
	}
}
