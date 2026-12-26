<?php

declare(strict_types=1);

namespace AgentBrain\Modules\ReadLog;

use AgentBrain\Modules\Mcp\AbilityNames;
use AgentBrain\Modules\Sensitivity\Ceiling;
use AgentBrain\Modules\Sensitivity\Marks;
use AgentBrain\Modules\Sensitivity\Screen;

/**
 * #1539: applies an agent's limits (Limits) to every read tool, in one
 * place: the tool's own function is wrapped when it is registered, so a
 * call through tool-read, which runs the tool it names, is limited too.
 *
 * For an agent with a limit:
 *
 * 1. A read that gives whole items is refused once the day's limit is
 *    used up (Limits::spent).
 * 2. With excerpts only, the answer of every read that does not name one
 *    item is cut to excerpts (Excerpts). Which reads name one item is
 *    decided from Extractor::READS, the same table the read log uses: a
 *    tool that lists rows never does, so a new list tool is cut without
 *    anyone remembering to add it here.
 *
 * The read log then marks the call "excerpts" or "whole item" from what
 * was really given (wasCut).
 *
 * #1551: for an agent under the sensitivity ceiling (Sensitivity\Ceiling),
 * a read that names an item marked sensitive is refused, and marked rows
 * are left out of every list in an answer, again from Extractor::READS.
 * Searches, the briefing and ask already leave them out where they gather
 * their items; this is the net under every other read tool.
 *
 * The PCP address has no abilities; Pcp\Tools asks pcpRefusal() before a
 * call and passes its answer through pcpCut().
 */
final class LimitGuard {

	/**
	 * Top-level keys of an answer that are left whole under excerpts only:
	 * what the brain says to the agent about itself, not an item.
	 */
	private const KEEP = [
		AbilityNames::CONTEXT_BRIEFING => ['orientation', 'projects', 'project'],
	];

	/** @var array<string, bool> Tools whose last answer was cut. */
	private static array $cut = [];

	/**
	 * `wp_register_ability_args`.
	 *
	 * @param mixed $args
	 * @param mixed $name
	 * @return mixed
	 */
	public static function guardArgs($args, $name) {
		if (! is_array($args) || ! is_string($name)) {
			return $args;
		}
		$tool  = AbilityNames::canonicalFor($name);
		$inner = $args['execute_callback'] ?? null;
		if (! isset(Extractor::READS[$tool]) || ! is_callable($inner)) {
			return $args;
		}

		$args['execute_callback'] = static function (mixed ...$input) use ($inner, $tool): mixed {
			unset(self::$cut[$tool]);
			$agentId = function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;
			$ceiling = Ceiling::on($agentId);
			if (! $ceiling && ! Limits::any($agentId)) {
				return $inner(...$input);
			}

			$spec   = Extractor::READS[$tool];
			$marked = [Marks::class, 'among'];
			$named  = $ceiling ? Screen::named($spec, $input[0] ?? null, $marked) : null;
			if ($named !== null) {
				return self::sensitiveRefusal($agentId, $tool, $named);
			}

			$excerpts = Limits::excerptsOnly($agentId);
			$whole    = self::whole($tool, $input[0] ?? null, $excerpts);
			if ($whole && Limits::spent($agentId)) {
				return new \WP_Error(Limits::CODE, Limits::refusalText($agentId), ['status' => 429]);
			}

			$result = $inner(...$input);
			if ($ceiling && is_array($result)) {
				$named = Screen::answered($spec, $result, $marked);
				if ($named !== null) {
					return self::sensitiveRefusal($agentId, $tool, $named);
				}
				$result = Screen::rows($spec, $result, $marked);
			}
			if ($excerpts && ! $whole && is_array($result)) {
				$result           = Excerpts::cut($result, self::KEEP[$tool] ?? []);
				self::$cut[$tool] = true;
			}

			return $result;
		};

		return $args;
	}

	/** #1551: the answer to a read that names an item marked sensitive, and its Audit Log entry. */
	private static function sensitiveRefusal(int $agentId, string $tool, string $item): \WP_Error {
		Ceiling::refused($agentId, $tool, $item);

		return new \WP_Error(Ceiling::CODE, Ceiling::refusalText(), ['status' => 403]);
	}

	/**
	 * Whether a call gives whole items. Without excerpts only: what the
	 * read log calls a whole read. With it: only a read that names one
	 * item, because everything else is cut.
	 *
	 * @param mixed $input
	 */
	public static function whole(string $tool, $input, bool $excerpts): bool {
		$spec = Extractor::READS[$tool] ?? null;
		if ($spec === null) {
			return false;
		}
		$input = is_array($input) ? $input : [];
		$full  = $spec['full'];
		$full  = is_string($full) ? isset($input[$full]) && $input[$full] !== '' : $full;

		return $full && (! $excerpts || ! isset($spec['rows']));
	}

	/** Whether the answer of the call of $tool that just ran was cut to excerpts. */
	public static function wasCut(string $tool): bool {
		return ! empty(self::$cut[$tool]);
	}

	/**
	 * Why a call on the PCP address is refused, or null.
	 *
	 * @param mixed $refusal
	 * @return mixed
	 */
	public static function pcpRefusal($refusal, string $tool) {
		$agentId = (int) get_current_user_id();
		unset(self::$cut['pcp/' . $tool]);
		if ($refusal !== null || ! (PcpReads::READS[$tool][0] ?? false)) {
			return $refusal;
		}

		return Limits::spent($agentId) ? Limits::refusalText($agentId) : null;
	}

	/**
	 * The answer of a call on the PCP address, cut for an agent on excerpts
	 * only unless the call read one page (memory_read).
	 *
	 * @param mixed $out
	 * @return mixed
	 */
	public static function pcpCut($out, string $tool) {
		if (! isset(PcpReads::READS[$tool]) || PcpReads::READS[$tool][0] || ! Limits::excerptsOnly((int) get_current_user_id())) {
			return $out;
		}
		self::$cut['pcp/' . $tool] = true;

		return Excerpts::cut($out);
	}
}
