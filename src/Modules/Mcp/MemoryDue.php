<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Mcp;

/**
 * #1192: the brain asks for a memory-write when a connection has changed
 * things for a while without saving any.
 *
 * Every MCP tool answer passes through `mcp_adapter_tool_call_result`. Each
 * successful call to a tool that changes something (ToolHints kind write or
 * destructive) counts as one change for this connection; a successful
 * memory-write sets the count back to zero. Once a connection has made
 * THRESHOLD changes, or MIN_CHANGES changes over MAX_MINUTES, every answer
 * it gets carries `memory_due`: one line asking it to save the why now.
 * It stops as soon as the connection writes a memory.
 *
 * This is the product's own version of the Stop hook a person can install
 * for Claude Code: it reaches every app (claude.ai, ChatGPT, Cursor, cloud
 * agents), because the brain sees the work, not the app. Instructions alone
 * ("save as you go") were not enough: a 24-26 Nov 2026 session made 129
 * turns of changes and saved nothing.
 *
 * B355: reads count too. A connection that has only read (no change since
 * its last memory-write) gets the line as a question instead, once per
 * quiet stretch: after READ_CALLS calls, or READ_MIN_CALLS calls over
 * READ_MINUTES minutes. Then the stretch starts again, so a lookup is not
 * nagged and a long conversation is asked again only after another
 * stretch. Briefing and search at the start of a chat stay well under both.
 *
 * B355: every time the line is sent, an audit event `memory_due.asked`
 * records the rule, the counts and a hash of the connection; the first
 * memory-write after that records `memory_due.saved` with the same counts
 * and the size of the save (never its text), so the effect can be measured.
 *
 * A memory-write still resets everything, however short. A partial reset
 * for a thin save was weighed and left out (B355): length says little (one
 * line with a decision and a PR number is a good memory), and asking again
 * right after the AI did what was asked would teach it to ignore the line.
 * `memory_due.saved` carries the save's size, so this can be revisited with
 * figures.
 *
 * The limit: the line rides on a tool answer, so a chat that never calls
 * the brain, or stops calling it, cannot be reached this way. Only the
 * instructions (ServerIdentity::logging()) speak to it.
 *
 * A connection is the MCP session when the client keeps one, else the
 * OAuth connection or application password, else the client name; always
 * with the user. Counts live in a transient for a day.
 */
final class MemoryDue {

	/** Changes without a memory-write before answers ask for one. */
	public const THRESHOLD = 8;

	/** Fewer changes ask too, once this many minutes have passed since the first. */
	public const MAX_MINUTES = 40;

	/** The fewest changes the time rule asks for. */
	public const MIN_CHANGES = 3;

	/** Filter: the THRESHOLD to use; 0 turns the nudge off. */
	public const FILTER_THRESHOLD = 'tomatio/memory_due_threshold';

	/** B355: calls with no change and no memory-write before the question is asked. */
	public const READ_CALLS = 12;

	/** B355: fewer calls ask too, once this many minutes have passed since the stretch began. */
	public const READ_MINUTES = 20;

	/** B355: the fewest calls the read time rule asks for. */
	public const READ_MIN_CALLS = 3;

	/** Filter: the READ_CALLS to use; 0 turns the question off (the change rule stays). */
	public const FILTER_READ_CALLS = 'tomatio/memory_due_read_calls';

	/** Filter: the READ_MINUTES to use. */
	public const FILTER_READ_MINUTES = 'tomatio/memory_due_read_minutes';

	/** Audit events (B355). */
	public const EVENT_ASKED = 'memory_due.asked';
	public const EVENT_SAVED = 'memory_due.saved';

	/** Which rule sent the line. */
	public const RULE_CHANGES = 'changes';
	public const RULE_READS   = 'reads';

	/** The output key the line goes under. */
	public const KEY = 'memory_due';

	private const TRANSIENT_PREFIX = 'ab_memdue_';

	/**
	 * Tools that change something but are not work worth a memory: choosing
	 * who to act as, registering, and the steps that prepare a memory-write.
	 */
	private const NOT_WORK = [
		AbilityNames::ACT_AS,
		AbilityNames::AGENT_REGISTER,
		AbilityNames::SOURCE_REGISTER,
	];

	public static function register(): void {
		if (function_exists('add_filter')) {
			add_filter('mcp_adapter_tool_call_result', [self::class, 'filterResult'], 20, 4);
		}
	}

	/**
	 * `mcp_adapter_tool_call_result`.
	 *
	 * @param mixed $result
	 * @param mixed $args
	 * @param mixed $toolName
	 * @param mixed $tool
	 * @return mixed
	 */
	public static function filterResult($result, $args = null, $toolName = '', $tool = null) {
		$context = is_object($tool) && method_exists($tool, 'get_observability_context') ? $tool->get_observability_context() : [];
		$ability = is_array($context) && isset($context['ability_name']) ? (string) $context['ability_name'] : '';
		$userId  = function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;
		if ($ability === '' || ! self::isAgent($userId)) {
			return $result;
		}

		// #1307, B344: a call through tool-run or tool-read counts as the tool it ran.
		if (in_array(AbilityNames::canonicalFor($ability), [AbilityNames::TOOL_RUN, AbilityNames::TOOL_READ], true)) {
			$inner   = is_array($args) && is_string($args['tool'] ?? null) ? ToolList::abilityFor($args['tool']) : null;
			$ability = $inner ?? $ability;
			$args    = is_array($args) && is_array($args['arguments'] ?? null) ? $args['arguments'] : [];
		}

		$bytes = is_array($args) && is_string($args['content'] ?? null) ? strlen($args['content']) : 0;

		return self::apply($result, $ability, self::connection($userId), time(), $userId, $bytes);
	}

	/**
	 * Counts this call for the connection and adds the line when due.
	 * Public for tests; $now is a Unix time, $userId the audit actor and
	 * $bytes the size of a memory-write's content (for the saved event).
	 *
	 * @param mixed $result
	 * @return mixed
	 */
	public static function apply($result, string $ability, string $connection, int $now, int $userId = 0, int $bytes = 0) {
		$threshold = self::threshold();
		if ($threshold <= 0) {
			return $result;
		}

		$ok        = ! (function_exists('is_wp_error') && is_wp_error($result));
		$canonical = AbilityNames::canonicalFor($ability);
		$state     = self::load($connection);

		if ($canonical === AbilityNames::MEMORY_WRITE) {
			if ($ok) {
				if ($state['asked'] > 0) {
					self::audit(self::EVENT_SAVED, $userId, $connection, $state, $now, ['bytes' => $bytes]);
				}
				self::save($connection, self::fresh());
			}

			return $result;
		}

		if (! $ok) {
			return $result;
		}

		if (! in_array($canonical, self::NOT_WORK, true)) {
			$state['calls']++;
			if ($state['start'] === 0) {
				$state['start'] = $now;
			}
			if (self::isWork($canonical)) {
				$state['changes']++;
				if ($state['first'] === 0) {
					$state['first'] = $now;
				}
			}
		}

		$rule = self::rule($state, $threshold, $now);
		if ($rule === '' || ! is_array($result) || ! self::canCarry($result)) {
			self::save($connection, $state);

			return $result;
		}

		if ($rule === self::RULE_READS) {
			$result[self::KEY] = self::question($state['calls'], self::minutes($state['start'], $now));
		} else {
			$result[self::KEY] = self::message($state['changes'], self::minutes($state['first'], $now));
		}

		++$state['asked'];
		if ($state['asked_at'] === 0) {
			$state['asked_at'] = $now;
		}
		self::audit(self::EVENT_ASKED, $userId, $connection, $state, $now, ['rule' => $rule]);

		// The question is asked once per stretch: the next one starts now.
		if ($rule === self::RULE_READS) {
			$state['calls'] = 0;
			$state['start'] = $now;
		}
		self::save($connection, $state);

		return $result;
	}

	/**
	 * Which rule asks now: RULE_CHANGES, RULE_READS or '' for none.
	 *
	 * @param array{changes: int, first: int, calls: int, start: int, asked: int, asked_at: int} $state
	 */
	public static function rule(array $state, int $threshold, int $now): string {
		if (self::due($state, $threshold, $now)) {
			return self::RULE_CHANGES;
		}

		return self::readDue($state, $now) ? self::RULE_READS : '';
	}

	/**
	 * B355: whether a connection that only read is asked now.
	 *
	 * @param array{changes: int, first: int, calls: int, start: int, asked: int, asked_at: int} $state
	 */
	public static function readDue(array $state, int $now): bool {
		$calls = self::readCalls();
		if ($calls <= 0 || $state['changes'] > 0) {
			return false;
		}
		if ($state['calls'] >= $calls) {
			return true;
		}

		return $state['calls'] >= self::READ_MIN_CALLS
			&& $state['start'] > 0
			&& ($now - $state['start']) >= self::readMinutes() * 60;
	}

	/**
	 * Whether this state asks for a memory-write (the change rule, #1192).
	 *
	 * @param array{changes: int, first: int, calls?: int, start?: int, asked?: int, asked_at?: int} $state
	 */
	public static function due(array $state, int $threshold, int $now): bool {
		if ($state['changes'] >= $threshold) {
			return true;
		}

		return $state['changes'] >= self::MIN_CHANGES
			&& $state['first'] > 0
			&& ($now - $state['first']) >= self::MAX_MINUTES * 60;
	}

	public static function message(int $changes, int $minutes): string {
		return sprintf(
			/* translators: 1: number of changes, 2: minutes */
			__('Memory due: this connection made %1$d changes over %2$d minutes and saved no memory. Before you go on, write what was decided and why, findings, open questions and who asked, with tomatio-memory-write, in the scope it belongs to (a TíoDay or board item keeps only a title). Then carry on; this line goes away once you have.', 'tomatio'),
			$changes,
			$minutes
		);
	}

	/**
	 * Whether a successful call to $canonical counts as a change (work worth
	 * a memory): a tool that adds, changes or deletes something, other than
	 * memory-write itself and the setup steps in NOT_WORK. Also used by
	 * SaveCoverage (B353).
	 */
	public static function isWork(string $canonical): bool {
		return $canonical !== AbilityNames::MEMORY_WRITE
			&& ToolHints::changes($canonical)
			&& ! in_array($canonical, self::NOT_WORK, true);
	}

	/** B355: the line for a connection that only read, worded as a question. */
	public static function question(int $calls, int $minutes): string {
		return sprintf(
			/* translators: 1: number of calls, 2: minutes */
			__('Anything from this conversation worth keeping? This connection has called the brain %1$d times over %2$d minutes and saved no memory. If decisions, reasons, open questions or who asked for what came up, save them with tomatio-memory-write in the scope they belong to; if not, carry on. This is asked once, not on every answer.', 'tomatio'),
			$calls,
			$minutes
		);
	}

	/**
	 * B355: a hash of the connection key for the audit log, so asked and
	 * saved events of one conversation can be matched without storing the
	 * session id or connection key itself. The same hash as the `conv` of
	 * the conversation's tool calls (B353, Core\Conversation).
	 */
	public static function connectionHash(string $connection): string {
		return \AgentBrain\Core\Conversation::hash($connection);
	}

	/**
	 * B355: one audit row with the counts, never content.
	 *
	 * @param array{changes: int, first: int, calls: int, start: int, asked: int, asked_at: int} $state
	 * @param array<string, int|string>                                                            $extra
	 */
	private static function audit(string $event, int $userId, string $connection, array $state, int $now, array $extra): void {
		if (! function_exists('do_action')) {
			return;
		}

		\AgentBrain\Core\Hooks::action('audit', [
			'actor_id'    => max(0, $userId),
			'event'       => $event,
			'status'      => 'ok',
			'object_type' => 'connection',
			'object_id'   => self::connectionHash($connection),
			'meta'        => $extra + [
				'changes'     => $state['changes'],
				'calls'       => $state['calls'],
				'asked'       => $state['asked'],
				'minutes'     => self::minutes($state['first'] > 0 ? $state['first'] : $state['start'], $now),
				'since_asked' => self::minutes($state['asked_at'], $now),
			],
		]);
	}

	private static function minutes(int $since, int $now): int {
		return $since > 0 ? max(0, (int) floor(($now - $since) / 60)) : 0;
	}

	/**
	 * Only an object-shaped answer can carry one more key.
	 *
	 * @param array<mixed> $result
	 */
	private static function canCarry(array $result): bool {
		if ($result === [] || array_is_list($result)) {
			return false;
		}

		// A resource or image answer is a content block, not tool data.
		return ! isset($result['type']) || ! in_array($result['type'], ['resource', 'image'], true);
	}

	/** Only agents write memories, so only agent connections are asked to. */
	private static function isAgent(int $userId): bool {
		$user = $userId > 0 && function_exists('get_userdata') ? get_userdata($userId) : false;

		return $user instanceof \WP_User && in_array(\AgentBrain\Modules\Identity\Capabilities::ROLE_AGENT, (array) $user->roles, true);
	}

	private static function threshold(): int {
		return self::filtered(self::FILTER_THRESHOLD, self::THRESHOLD);
	}

	private static function readCalls(): int {
		return self::filtered(self::FILTER_READ_CALLS, self::READ_CALLS);
	}

	private static function readMinutes(): int {
		return self::filtered(self::FILTER_READ_MINUTES, self::READ_MINUTES);
	}

	private static function filtered(string $filter, int $default): int {
		$value = function_exists('apply_filters') ? apply_filters($filter, $default) : $default;

		return is_numeric($value) ? max(0, (int) $value) : $default;
	}

	/** The connection key: user plus session, connection or client. Never client-chosen alone (Core\Conversation). */
	public static function connection(int $userId): string {
		$raw = \AgentBrain\Core\Conversation::raw($userId);

		return $raw !== null ? $raw['key'] : $userId . '|a|';
	}

	/** @return array{changes: int, first: int, calls: int, start: int, asked: int, asked_at: int} */
	public static function load(string $connection): array {
		$value = function_exists('get_transient') ? get_transient(self::TRANSIENT_PREFIX . md5($connection)) : false;
		if (! is_array($value)) {
			return self::fresh();
		}

		$int = static fn (string $key): int => isset($value[ $key ]) && is_numeric($value[ $key ]) ? max(0, (int) $value[ $key ]) : 0;

		return [
			'changes'  => $int('changes'),
			'first'    => $int('first'),
			'calls'    => $int('calls'),
			'start'    => $int('start'),
			'asked'    => $int('asked'),
			'asked_at' => $int('asked_at'),
		];
	}

	/** @return array{changes: int, first: int, calls: int, start: int, asked: int, asked_at: int} */
	private static function fresh(): array {
		return ['changes' => 0, 'first' => 0, 'calls' => 0, 'start' => 0, 'asked' => 0, 'asked_at' => 0];
	}

	/** @param array{changes: int, first: int, calls: int, start: int, asked: int, asked_at: int} $state */
	private static function save(string $connection, array $state): void {
		if (function_exists('set_transient')) {
			set_transient(self::TRANSIENT_PREFIX . md5($connection), $state, DAY_IN_SECONDS);
		}
	}
}
