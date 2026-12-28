<?php

declare(strict_types=1);

namespace AgentBrain\Modules\ReadLog;

use AgentBrain\Core\Hooks;
use AgentBrain\Modules\Identity\Capabilities;

/**
 * #1539: what a person lets one agent take, for an assistant from another
 * vendor that reads part of a brain.
 *
 * - Excerpts only: searches, lists and the briefing give it ids, titles
 *   and an excerpt of each item (Excerpts). The whole text of an item
 *   takes a read that names that item.
 * - Whole items a day: at most this many reads that give whole items,
 *   counted from the read log, per UTC day. 0 means no limit.
 *
 * Both are user meta of the agent, set only by a person who manages agents
 * (LimitsForm) and protected from profile and REST meta writes.
 */
final class Limits {

	public const META_EXCERPTS = 'ab_agent_excerpts_only';
	public const META_DAILY    = 'ab_agent_daily_whole_reads';

	public const DAILY_MAX = 100000;

	/** Error code of a read refused because the day's limit is used up. */
	public const CODE = 'tomatio_read_limit';

	public static function excerptsOnly(int $agentId): bool {
		return $agentId > 0 && (string) get_user_meta($agentId, self::META_EXCERPTS, true) === '1';
	}

	public static function daily(int $agentId): int {
		$value = $agentId > 0 ? get_user_meta($agentId, self::META_DAILY, true) : 0;

		return is_numeric($value) ? max(0, min(self::DAILY_MAX, (int) $value)) : 0;
	}

	/** Whether any limit is set, so the guard has something to do. */
	public static function any(int $agentId): bool {
		return self::excerptsOnly($agentId) || self::daily($agentId) > 0;
	}

	/** Whole-item reads this agent made today (UTC), written or still waiting to be written. */
	public static function usedToday(int $agentId): int {
		return Repository::countWholeSince($agentId, gmdate('Y-m-d') . ' 00:00:00') + Recorder::pendingWhole($agentId);
	}

	/** Whether the agent's next whole-item read is over the day's limit. */
	public static function spent(int $agentId): bool {
		$daily = self::daily($agentId);

		return $daily > 0 && self::usedToday($agentId) >= $daily;
	}

	public static function refusalText(int $agentId): string {
		return sprintf(
			'This agent may read %d whole items a day and has read that many today. Searches and lists still work; whole items work again after midnight UTC. The people who manage this brain set the limit.',
			self::daily($agentId)
		);
	}

	/**
	 * @return true|\WP_Error
	 */
	public static function set(int $actingId, int $agentId, bool $excerpts, int $daily) {
		if ($actingId <= 0 || ! user_can($actingId, Capabilities::CAP_MANAGE)) {
			return new \WP_Error('ab_forbidden', 'You may not manage agents.', ['status' => 403]);
		}
		$user = get_userdata($agentId);
		if (! $user instanceof \WP_User || ! in_array(Capabilities::ROLE_AGENT, (array) $user->roles, true)) {
			return new \WP_Error('ab_not_an_agent', 'Not an agent.', ['status' => 422]);
		}

		$daily = max(0, min(self::DAILY_MAX, $daily));
		$was   = ['excerpts_only' => self::excerptsOnly($agentId), 'daily_whole_reads' => self::daily($agentId)];
		$now   = ['excerpts_only' => $excerpts, 'daily_whole_reads' => $daily];
		if ($was === $now) {
			return true;
		}

		if ($excerpts) {
			update_user_meta($agentId, self::META_EXCERPTS, '1');
		} else {
			delete_user_meta($agentId, self::META_EXCERPTS);
		}
		if ($daily > 0) {
			update_user_meta($agentId, self::META_DAILY, $daily);
		} else {
			delete_user_meta($agentId, self::META_DAILY);
		}

		Hooks::action('audit', [
			'actor_id'    => $actingId,
			'event'       => 'agent.limits',
			'status'      => 'ok',
			'object_type' => 'user',
			'object_id'   => (string) $agentId,
			'meta'        => ['login' => (string) $user->user_login, 'from' => $was, 'to' => $now],
		]);

		return true;
	}

	/**
	 * `is_protected_meta`: only the server sets an agent's limits.
	 *
	 * @param bool|mixed $protected
	 * @param string     $key
	 */
	public static function protect($protected, $key): bool {
		return $key === self::META_EXCERPTS || $key === self::META_DAILY ? true : (bool) $protected;
	}
}
