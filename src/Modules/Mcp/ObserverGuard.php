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
 * #1227: an observer cannot write through any ability. The one list of
 * what an observer may still call is ALLOWED, each with its reason, and
 * ObserverWriteAuditTest walks every registered ability against it, so a
 * new tool cannot pass silently. All of them are for an agent that takes
 * tasks (AgentId\TaskTakers, #953), which may be any class, observers
 * included:
 *
 * - tioday-task and tioday-reply, assignee-gated: the assigned-task right
 *   of #949 (close and comment on a task given to it). DataStore\TioDay
 *   lets the TíoDay's lead, a curator, a manager and a named keeper (#1133)
 *   use them without limit, so for an observer the guard refuses them
 *   whenever the observer keeps that TíoDay, and leaves the assignee case,
 *   which TioDayAssignee restricts to close and comment, to the tool.
 *   tioday-done, -inflight, -decided and -release are not in the right and
 *   are refused to an observer like any write. This is a deviation from
 *   "cannot persist", kept so an observer given a task can answer it.
 * - inbox-claim, inbox-done and timer-cancel (#1060): they only take a
 *   lease on, or end, events and timers that already exist for the agent,
 *   and author no text and no address.
 * - inbox-wake and timer-set are refused (#1227): the wake address is a URL
 *   the brain posts to, and a timer stores text that later arrives as an
 *   inbox event, so for an observer that reads untrusted text they would be
 *   a way to send data out and to persist. A person sets them.
 *
 * A tool annotated readonly with an input flag that writes (mark_seen on
 * waiting-list and project-get) ignores the flag for an observer and for a
 * read-only connection: see seenMarkRefused().
 */
final class ObserverGuard {

	/** Error code of the refusal a write tool gets from an observer. */
	public const CODE = 'tomatio_observer_read_only';

	/**
	 * Every ability an observer may still call although it is not annotated
	 * readonly: canonical name => why. This is the one list. A new entry is a
	 * reviewed change: ObserverWriteAuditTest pins the names, and each needs a
	 * reason. The first three need no further gate; the last two (see
	 * ASSIGNEE_GATED) reach the tool's own gate only as an assignee.
	 */
	public const ALLOWED = [
		AbilityNames::INBOX_CLAIM  => 'It only takes a lease on events that are already in the agent\'s own inbox; it writes no text and no address.',
		AbilityNames::INBOX_DONE   => 'It only closes events the agent itself claimed, with a status; it writes no brain content.',
		AbilityNames::TIMER_CANCEL => 'It only ends a timer the agent already has; it writes no text and no address.',
		AbilityNames::TIODAY_TASK  => 'An observer given a task by a person must be able to close it; TioDayAssignee limits an assignee to that, and a keeper observer is refused.',
		AbilityNames::TIODAY_REPLY => 'An observer given a task by a person must be able to answer it; TioDayAssignee limits an assignee to a comment on its own task, and a keeper observer is refused.',
	];

	/** Canonical ability names in ALLOWED that an observer keeps only as an assignee, never as a keeper of the TíoDay (#949). */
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

	/**
	 * #1227: whether the caller must not move a "seen" mark: an observer, or
	 * a read-only OAuth connection (#976). Their reads still work; only the
	 * mark, a stored row, is left where it was.
	 */
	public static function seenMarkRefused(): bool {
		return self::isObserver(function_exists('get_current_user_id') ? (int) get_current_user_id() : 0)
			|| \AgentBrain\Modules\OAuth\ReadOnlyScope::active();
	}

	/** Whether an observer may use the ability whatever its annotation. */
	public static function exempt(string $name): bool {
		$canonical = AbilityNames::canonicalFor($name);

		return isset(self::ALLOWED[$canonical]) && ! in_array($canonical, self::ASSIGNEE_GATED, true);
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
