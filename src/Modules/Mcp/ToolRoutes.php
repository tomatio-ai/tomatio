<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Mcp;

/**
 * #1448: say how to reach a tool wherever a text names one that is not on
 * the caller's tool list.
 *
 * With the short list (#1307) an answer such as project-log's "next: accept
 * it with tomatio-project-rank" names a tool the AI cannot see. Calling it
 * directly fails in the AI app (the call never reaches the brain), and an
 * AI that no longer has the connection's instructions in mind concludes the
 * brain cannot do it. So the brain adds the route next to the name, where
 * the AI reads it: "tomatio-project-rank (via tomatio-tool-run)", or,
 * for a tool tool-run does not run, that it needs the full tool list.
 *
 * Only guidance is touched: tool descriptions in `tools/list`, and the
 * hint-like fields of tool answers and refusal messages (next, hint, note,
 * message and any *_hint), never content such as a memory's text, and not
 * the `say` line meant for the person.
 */
final class ToolRoutes {

	/**
	 * Answer fields that carry guidance for the AI, at any depth. Not `say`:
	 * that line is for the person, who never calls a tool.
	 */
	private const GUIDANCE_KEYS = ['next', 'hint', 'note', 'message', 'next_step'];

	/** How deep a tool answer is walked for guidance fields. */
	private const MAX_DEPTH = 4;

	/**
	 * $text with the route after the first mention of each tool in
	 * $unlisted (tool name => true when tool-run runs it, false when it needs
	 * the full list). A mention already followed by its route is left as it
	 * is, so annotating twice changes nothing.
	 *
	 * @param array<string, bool> $unlisted
	 */
	public static function annotate(string $text, array $unlisted): string {
		if ($unlisted === [] || ! str_contains($text, 'tomatio-')) {
			return $text;
		}

		$done = [];

		return (string) preg_replace_callback(
			'/(?<![a-z0-9-])tomatio-[a-z0-9-]*[a-z0-9](?![a-z0-9-]| \(via | \(full tool list)/',
			static function (array $match) use ($unlisted, &$done): string {
				$name = $match[0];
				if (! isset($unlisted[$name]) || isset($done[$name])) {
					return $name;
				}
				$done[$name] = true;

				return $name . ($unlisted[$name]
					? ' (via tomatio-tool-run)'
					: ' (full tool list only)');
			},
			$text
		);
	}

	/**
	 * A tool answer with its guidance fields annotated. Everything else is
	 * returned as it is.
	 *
	 * @param mixed               $result
	 * @param array<string, bool> $unlisted
	 * @return mixed
	 */
	public static function annotateResult($result, array $unlisted, int $depth = 0) {
		if ($unlisted === [] || $depth > self::MAX_DEPTH || ! is_array($result)) {
			return $result;
		}

		foreach ($result as $key => $value) {
			if (is_string($value) && is_string($key) && self::isGuidanceKey($key)) {
				$result[$key] = self::annotate($value, $unlisted);
			} elseif (is_array($value)) {
				$result[$key] = self::annotateResult($value, $unlisted, $depth + 1);
			}
		}

		return $result;
	}

	/**
	 * Whether a guidance field of $value names a tool, so the caller's list
	 * is worth computing.
	 *
	 * @param mixed $value
	 */
	public static function mentionsTools($value, int $depth = 0): bool {
		if (! is_array($value) || $depth > self::MAX_DEPTH) {
			return false;
		}
		foreach ($value as $key => $item) {
			if (is_string($item) && is_string($key) && self::isGuidanceKey($key) && str_contains($item, 'tomatio-')) {
				return true;
			}
			if (is_array($item) && self::mentionsTools($item, $depth + 1)) {
				return true;
			}
		}

		return false;
	}

	private static function isGuidanceKey(string $key): bool {
		return in_array($key, self::GUIDANCE_KEYS, true) || str_ends_with($key, '_hint');
	}
}
