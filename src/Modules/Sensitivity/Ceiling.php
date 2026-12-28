<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Sensitivity;

use AgentBrain\Core\Hooks;
use AgentBrain\Modules\Identity\Capabilities;
use AgentBrain\Modules\Memory\MemoryEdit;
use AgentBrain\Modules\Memory\Routing\Router;

/**
 * #1551: the sensitivity ceiling of one agent. With it, the agent never
 * gets an item marked sensitive (Marks), whatever scopes it holds:
 *
 * - searches, lists, the briefing and ask leave marked items out, where
 *   the items are gathered (the three filters below), so their text is
 *   never in an answer;
 * - a read that names a marked item is refused (ReadLog\LimitGuard, with
 *   Screen);
 * - on the personal-memory address a marked page is not built (Pcp\Pages).
 *
 * User meta of the agent, set only by a person who manages agents and
 * protected from profile and REST meta writes. An agent under the ceiling
 * can never change a mark.
 */
final class Ceiling {

	public const META = 'ab_agent_no_sensitive';

	/** Error code of a read refused because it names a marked item. */
	public const CODE = 'tomatio_sensitive';

	public const EVENT         = 'agent.ceiling';
	public const EVENT_REFUSED = 'agent.sensitive_refused';

	public static function on(int $agentId): bool {
		return $agentId > 0 && function_exists('get_user_meta') && (string) get_user_meta($agentId, self::META, true) === '1';
	}

	public static function refusalText(): string {
		return 'This item is marked sensitive, and this agent may not read sensitive items. The people who manage this brain set that. Everything not marked sensitive in the scopes it holds still works.';
	}

	/**
	 * @return true|\WP_Error
	 */
	public static function set(int $actingId, int $agentId, bool $on) {
		if ($actingId <= 0 || ! user_can($actingId, Capabilities::CAP_MANAGE)) {
			return new \WP_Error('ab_forbidden', 'You may not manage agents.', ['status' => 403]);
		}
		$user = get_userdata($agentId);
		if (! $user instanceof \WP_User || ! in_array(Capabilities::ROLE_AGENT, (array) $user->roles, true)) {
			return new \WP_Error('ab_not_an_agent', 'Not an agent.', ['status' => 422]);
		}
		if (self::on($agentId) === $on) {
			return true;
		}

		if ($on) {
			update_user_meta($agentId, self::META, '1');
		} else {
			delete_user_meta($agentId, self::META);
		}

		Hooks::action('audit', [
			'actor_id'    => $actingId,
			'event'       => self::EVENT,
			'status'      => 'ok',
			'object_type' => 'user',
			'object_id'   => (string) $agentId,
			'meta'        => ['login' => (string) $user->user_login, 'no_sensitive' => $on],
		]);

		return true;
	}

	/**
	 * `is_protected_meta`: only the server sets the ceiling.
	 *
	 * @param bool|mixed $protected
	 * @param string     $key
	 */
	public static function protect($protected, $key): bool {
		return $key === self::META ? true : (bool) $protected;
	}

	/** A refused read, for the Audit Log: who asked for which item, never its content. */
	public static function refused(int $agentId, string $tool, string $item): void {
		Hooks::action('audit', [
			'actor_id'    => $agentId,
			'event'       => self::EVENT_REFUSED,
			'status'      => 'denied',
			'object_type' => 'item',
			'object_id'   => $item,
			'meta'        => ['tool' => $tool],
		]);
	}

	// -----------------------------------------------------------------
	// Where items are gathered
	// -----------------------------------------------------------------

	/**
	 * `tomatio/recall_candidates` and `tomatio/brain_read_items`: rows with
	 * kind and id.
	 *
	 * @param mixed $rows
	 * @param mixed $userId
	 * @return mixed
	 */
	public static function filterRows($rows, $userId = 0) {
		$userId = (int) $userId > 0 ? (int) $userId : (int) get_current_user_id();
		if (! is_array($rows) || $rows === [] || ! self::on($userId)) {
			return $rows;
		}

		return self::without($rows);
	}

	/**
	 * `tomatio/briefing_sections`: section => rows with kind and id.
	 *
	 * @param mixed $sections
	 * @param mixed $userId
	 * @return mixed
	 */
	public static function filterSections($sections, $userId = 0) {
		if (! is_array($sections) || ! self::on((int) $userId)) {
			return $sections;
		}
		foreach ($sections as $key => $rows) {
			if (is_array($rows) && $rows !== []) {
				$sections[$key] = self::without($rows);
			}
		}

		return $sections;
	}

	/**
	 * @param array<int|string, mixed> $rows
	 * @return array<int, mixed>
	 */
	private static function without(array $rows): array {
		$pairs = [];
		foreach ($rows as $row) {
			if (is_array($row) && isset($row['kind'], $row['id'])) {
				$pairs[] = [(string) $row['kind'], (int) $row['id']];
			}
		}
		$marked = Marks::among($pairs);
		if ($marked === []) {
			return array_values($rows);
		}

		return array_values(array_filter(
			$rows,
			static fn ($row): bool => ! is_array($row) || ! isset($row['kind'], $row['id']) || ! isset($marked[(string) $row['kind'] . ':' . (int) $row['id']])
		));
	}

	// -----------------------------------------------------------------
	// Marking
	// -----------------------------------------------------------------

	/**
	 * Marks a new memory row when the router's answer says its text is
	 * sensitive. Called where the row is written, with the answer the write
	 * already has, so the text is never classified twice.
	 *
	 * @param array{answers: array<string, array<string, float>>, backend: string, fallback_from: string}|null $routed
	 */
	public static function markFromRouting(?array $routed, int ...$memoryIds): void {
		if ($routed === null || Router::sensitive($routed) < Router::cut(Router::Q_SENSITIVE)) {
			return;
		}
		foreach ($memoryIds as $id) {
			if ($id > 0 && ! Marks::decided(Marks::KIND_MEMORY, $id)) {
				Marks::set(Marks::KIND_MEMORY, $id, true, Marks::BY_ROUTER);
			}
		}
	}

	/** Classifies a text and marks the row it became (mail-in, which has no routing answer of its own). */
	public static function markFromText(string $text, int $actorId, int $memoryId): void {
		try {
			self::markFromRouting(Router::run($text, [], $actorId), $memoryId);
		} catch (\Throwable $e) {
			// A mark must never break the write it describes.
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- nowhere else to say so.
			error_log('[tomatio] sensitivity: ' . $e->getMessage());
		}
	}

	/**
	 * memory-update with `sensitive`: an agent that may change the row marks
	 * or unmarks it. Never an agent under the ceiling.
	 *
	 * @return true|\WP_Error
	 */
	public static function markByAgent(int $actorId, int $memoryId, bool $sensitive) {
		if (self::on($actorId)) {
			return new \WP_Error('ab_forbidden', 'This agent may not read sensitive items, so it may not change what is marked sensitive.', ['status' => 403]);
		}
		$row = MemoryEdit::editable($actorId, $memoryId);
		if ($row instanceof \WP_Error) {
			return $row;
		}

		return Marks::set(Marks::KIND_MEMORY, $memoryId, $sensitive, Marks::BY_AGENT, $actorId)
			? true
			: new \WP_Error('ab_write_failed', 'The mark was not stored.', ['status' => 500]);
	}
}
