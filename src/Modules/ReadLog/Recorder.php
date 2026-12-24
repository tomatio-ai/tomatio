<?php

declare(strict_types=1);

namespace AgentBrain\Modules\ReadLog;

use AgentBrain\Core\AuthorizedBy;
use AgentBrain\Core\ClientContext;
use AgentBrain\Modules\Identity\Capabilities;
use AgentBrain\Modules\Mcp\AbilityNames;
use AgentBrain\Modules\Mcp\AdapterBridge;
use AgentBrain\Modules\OAuth\Bearer;

/**
 * Records what an agent read (#1532). For every tool call it notes who is
 * calling when the call starts (`wp_ability_invoked`: after a connection
 * that switches roles has entered the agent's role, and before it leaves
 * it again), and when the tool answers it takes the search text and the
 * ids from the arguments and the answer (Extractor). Rows are kept in
 * memory and written in one statement when the request ends, so a read
 * costs no write of its own.
 *
 * Only agents are logged: a person reading in wp-admin or with their own
 * connection is not an agent's read. A call that failed or was refused
 * read nothing and is not logged here (it is in the Audit Log).
 */
final class Recorder {

	/** Rows held before they are written without waiting for the request to end. */
	private const FLUSH_AT = 50;

	/** @var array<int, array{tool:string, actor:int, via:int}> Calls that started and did not answer yet. */
	private static array $open = [];

	/** @var array<int, array{ts:string, actor_id:int, via_id:int, client:?string, conn:?string, tool:string, depth:string, query:?string, scopes:int[], items:string[], returned:int}> */
	private static array $rows = [];

	/** @var array<string, array{items:string[], scopes:int[], returned:int}> What the last answered call of each tool read. */
	private static array $last = [];

	public static function register(): void {
		// 5: after RoleSwitching::enterRole (1), so the actor is the agent.
		add_action('wp_ability_invoked', [self::class, 'onInvoked'], 5, 1);
		// 5: before Audit\AbilityListener (10), which asks lastFor() for the same call.
		add_filter('wp_ability_execute_result', [self::class, 'onResult'], 5, 3);
		add_action('tomatio/pcp_tool_result', [self::class, 'onPcpTool'], 10, 3);
		add_action('shutdown', [self::class, 'flush'], 5);
	}

	public static function onInvoked(string $abilityName): void {
		$tool = AbilityNames::canonicalFor($abilityName);
		if (! isset(Extractor::READS[$tool])) {
			return;
		}

		self::$open[] = ['tool' => $tool, 'actor' => get_current_user_id(), 'via' => AuthorizedBy::id()];
	}

	/**
	 * @param mixed $result
	 * @param mixed $input
	 * @return mixed
	 */
	public static function onResult($result, string $abilityName, $input) {
		$tool = AbilityNames::canonicalFor($abilityName);
		unset(self::$last[$tool]);
		if (! isset(Extractor::READS[$tool])) {
			return $result;
		}

		$call = null;
		for ($i = count(self::$open) - 1; $i >= 0; $i--) {
			if (self::$open[$i]['tool'] === $tool) {
				$call = self::$open[$i];
				array_splice(self::$open, $i, 1);
				break;
			}
		}

		try {
			if ($call !== null && ! is_wp_error($result) && self::isAgent($call['actor'])) {
				$read = Extractor::extract($tool, $input, $result);
				if ($read !== null) {
					self::keep($tool, $call['actor'], $call['via'], $read);
				}
			}
		} catch (\Throwable $e) {
			// The log must never break the read it describes.
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- nowhere else to say so.
			error_log('[tomatio] read log: ' . $e->getMessage());
		}

		return $result;
	}

	/**
	 * A call on the PCP address (Pcp\Tools), which is not an ability.
	 *
	 * @param array<string, mixed> $args
	 * @param mixed                $out
	 */
	public static function onPcpTool(string $tool, array $args, $out): void {
		unset(self::$last['pcp/' . $tool]);
		try {
			$actor = get_current_user_id();
			$read  = PcpReads::extract($tool, $args, $out);
			if ($read !== null && self::isAgent($actor)) {
				self::keep('pcp/' . $tool, $actor, AuthorizedBy::id(), $read);
			}
		} catch (\Throwable $e) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- nowhere else to say so.
			error_log('[tomatio] read log: ' . $e->getMessage());
		}
	}

	/**
	 * @param array{full:bool, query:?string, items:string[], scopes:int[], returned:int} $read
	 */
	private static function keep(string $tool, int $actor, int $via, array $read): void {
		$scopes = array_values(array_unique(array_merge($read['scopes'], ItemScopes::of($read['items']))));
		sort($scopes);

		self::$last[$tool] = ['items' => $read['items'], 'scopes' => $scopes, 'returned' => $read['returned']];
		self::$rows[]      = [
			'ts'       => gmdate('Y-m-d H:i:s') . substr(sprintf('%.3F', fmod(microtime(true), 1.0)), 1),
			'actor_id' => $actor,
			'via_id'   => $via !== $actor ? $via : 0,
			'client'   => ClientContext::current(),
			'conn'     => self::connection(),
			'tool'     => $tool,
			// #1539: an answer cut to excerpts is not a whole read, whatever the tool.
			'depth'    => $read['full'] && ! LimitGuard::wasCut($tool) ? Repository::DEPTH_FULL : Repository::DEPTH_EXCERPT,
			'query'    => $read['query'],
			'scopes'   => $scopes,
			'items'    => $read['items'],
			'returned' => $read['returned'],
		];

		if (count(self::$rows) >= self::FLUSH_AT) {
			self::flush();
		}
	}

	/** Whole-item reads of $actor that are held and not written yet (Limits). */
	public static function pendingWhole(int $actor): int {
		return count(array_filter(self::$rows, static fn (array $row): bool => $row['actor_id'] === $actor && $row['depth'] === Repository::DEPTH_FULL));
	}

	/**
	 * What the call of $tool that just answered read, for the Audit Log
	 * entry of the same call (AuditFacts). Null when it read nothing that
	 * is logged.
	 *
	 * @return array{items:string[], scopes:int[], returned:int}|null
	 */
	public static function lastFor(string $tool): ?array {
		return self::$last[AbilityNames::canonicalFor($tool)] ?? null;
	}

	/** Writes the rows held, in one statement. */
	public static function flush(): void {
		$rows       = self::$rows;
		self::$rows = [];
		if ($rows !== []) {
			Repository::insertMany($rows);
		}
	}

	private static function isAgent(int $userId): bool {
		$user = $userId > 0 ? get_userdata($userId) : false;

		return $user instanceof \WP_User && in_array(Capabilities::ROLE_AGENT, (array) $user->roles, true);
	}

	/**
	 * The connection in words a person can match to the Agents page: the
	 * OAuth client or "app password", and the first characters of the
	 * connection's key, which stay the same for every call it makes.
	 */
	private static function connection(): ?string {
		$key = AdapterBridge::connectionKey();
		if ($key === null) {
			return null;
		}

		$client = Bearer::currentClientId();
		$label  = $client !== null && $client !== '' ? 'oauth ' . mb_substr($client, 0, 120) : 'app password';

		return $label . ' #' . substr($key, 0, 8);
	}
}
