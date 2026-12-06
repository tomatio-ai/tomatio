<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Mcp;

use AgentBrain\Modules\AgentId\AgentMeta;

/**
 * #1249: the observer class is enforced when a tool is called, not only
 * when the agent is created. An observer is given no write scopes at
 * creation (OAuth\NewAgent, AgentRegistration\AdminUi), but a tool such as
 * handoff-request-review needs no scope, so an observer could still use
 * it. Every TomaTío ability whose `meta.annotations` does not say
 * `readonly` (ToolHints, #637) now gets a permission check that refuses an
 * observer, the same way OAuth\ReadOnlyScope refuses a read-only
 * connection (#976): one check serves tools/list (which then leaves the
 * tool out) and tools/call, so the two cannot drift. An ability with no
 * annotation counts as a write: fail closed.
 *
 * Two exceptions, kept on purpose, both for an agent that takes tasks
 * (AgentId\TaskTakers, #953), which may be any class, observers included:
 *
 * - ASSIGNEE_GATED, tioday-task and tioday-reply: the assigned-task right
 *   of #949 (close and comment on a task given to it). DataStore\TioDay
 *   lets the TíoDay's lead, a curator, a manager and a named keeper (#1133)
 *   use them without limit, so for an observer the guard refuses them
 *   whenever the observer keeps that TíoDay, and leaves the assignee case,
 *   which TioDayAssignee restricts to close and comment, to the tool.
 *   tioday-done, -inflight, -decided and -release are not in the right and
 *   are refused to an observer like any write.
 * - EXEMPT, the inbox and timer tools of #1060: they touch only the
 *   agent's own inbox and timers, write no brain content, and
 *   AgentInbox\Abilities::allowed() lets only a task taker use them. This
 *   is a deviation from "every non-read tool" in the ticket, decided here
 *   and pinned by a test; a human may overrule it.
 */
final class ObserverGuard {

	/** Error code of the refusal a write tool gets from an observer. */
	public const CODE = 'tomatio_observer_read_only';

	/** Canonical ability names an observer keeps whatever the gate says (#1060: own inbox and timers). */
	private const EXEMPT = [
		AbilityNames::INBOX_CLAIM,
		AbilityNames::INBOX_DONE,
		AbilityNames::INBOX_WAKE,
		AbilityNames::TIMER_SET,
		AbilityNames::TIMER_CANCEL,
	];

	/** Canonical ability names an observer keeps only as an assignee, never as a keeper of the TíoDay (#949). */
	private const ASSIGNEE_GATED = [
		AbilityNames::TIODAY_TASK,
		AbilityNames::TIODAY_REPLY,
	];

	/** Whether $userId is an observer agent. */
	public static function isObserver(int $userId): bool {
		return $userId > 0
			&& function_exists('get_user_meta')
			&& (string) get_user_meta($userId, AgentMeta::CLASS_NAME, true) === AgentMeta::CLASS_OBSERVER;
	}

	/** Whether an observer may use the ability whatever its annotation. */
	public static function exempt(string $name): bool {
		return in_array(AbilityNames::canonicalFor($name), self::EXEMPT, true);
	}

	/** Whether an observer may reach the ability's own gate as an assignee (#949). */
	public static function assigneeGated(string $name): bool {
		return in_array(AbilityNames::canonicalFor($name), self::ASSIGNEE_GATED, true);
	}

	/**
	 * Whether the observer $userId keeps the TíoDay the call is about: its
	 * lead, a curator, a manager or a named keeper, who would otherwise get
	 * the tool without the assignee limits. False when the TíoDay is not
	 * found: the tool answers that itself.
	 *
	 * @param mixed $input
	 */
	private static function keepsTioDay(mixed $input): bool {
		$input  = is_array($input) ? $input : [];
		$target = \AgentBrain\Modules\DataStore\TioDay::resolve((int) ($input['artifact_id'] ?? 0), true);

		return is_array($target) && \AgentBrain\Modules\DataStore\TioDay::keeps($target['id'], $target['owner'], true);
	}

	/**
	 * `wp_register_ability_args`: wraps the permission check of every
	 * TomaTío ability that is not read only.
	 *
	 * @param mixed $args
	 * @param mixed $name
	 * @return mixed
	 */
	public static function guardArgs($args, $name) {
		if (! is_array($args) || ! is_string($name) || ! self::isOurAbility($name) || self::exempt($name) || \AgentBrain\Modules\OAuth\ReadOnlyScope::readOnlyArgs($args)) {
			return $args;
		}

		$inner = $args['permission_callback'] ?? null;
		if (! is_callable($inner)) {
			return $args;
		}

		$args['permission_callback'] = static function (mixed ...$input) use ($inner, $name): mixed {
			$actorId = function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;
			if (self::isObserver($actorId) && (! self::assigneeGated($name) || self::keepsTioDay($input[0] ?? null))) {
				return self::refusal($name);
			}

			return $inner(...$input);
		};

		return $args;
	}

	/** The clear permission error a write tool gets from an observer. */
	public static function refusal(string $name): \WP_Error {
		return new \WP_Error(
			self::CODE,
			sprintf(
				/* translators: %s: the tool name */
				__('This agent is an observer: it can search and read, but %s changes the brain, so it is refused. A curator can change the agent\'s class.', 'tomatio'),
				\AgentBrain\Modules\OAuth\ReadOnlyScope::toolName($name)
			),
			['status' => 403]
		);
	}

	private static function isOurAbility(string $name): bool {
		return str_starts_with($name, AbilityNames::CANONICAL_PREFIX)
			|| str_starts_with($name, AbilityNames::ALIAS_PREFIX);
	}
}
