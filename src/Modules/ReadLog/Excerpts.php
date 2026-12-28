<?php

declare(strict_types=1);

namespace AgentBrain\Modules\ReadLog;

/**
 * #1539: cuts an answer down to excerpts. Pure.
 *
 * Every text in the answer longer than the excerpt length is cut, at any
 * depth. Text the brain framed as data (`<memory_data ...>...</memory_data>`,
 * Core\Untrusted) keeps its frame: each framed body is cut on its own, so
 * a cut never removes the closing tag. What stands between frames in the
 * same text (the brain's own preamble and headings) is left as it is, so
 * a cut never removes the closing tag that tells a model where the data
 * ends. Ids, numbers, dates and short titles pass as they are.
 */
final class Excerpts {

	/** Characters of an item an excerpt keeps. */
	public const LENGTH = 280;

	/** What a cut text ends with. */
	public const MARK = ' […]';

	/**
	 * @param mixed    $value
	 * @param string[] $keep Top-level keys left whole (what the brain says to the agent, not an item).
	 * @return mixed
	 */
	public static function cut($value, array $keep = []) {
		if (is_string($value)) {
			return self::text($value);
		}
		if (! is_array($value)) {
			return $value;
		}

		foreach ($value as $key => $inner) {
			if (is_string($key) && in_array($key, $keep, true)) {
				continue;
			}
			$value[$key] = self::cut($inner);
		}

		return $value;
	}

	public static function text(string $text): string {
		if (preg_match('~<memory_data\s[^>]*>~', $text) === 1) {
			$cut = preg_replace_callback(
				// A frame has attributes; the bare word "<memory_data>" in the preamble that explains frames is not one.
				'~(<memory_data\s[^>]*>)(.*?)(</memory_data>)~s',
				static fn (array $m): string => $m[1] . self::plain($m[2]) . $m[3],
				$text
			);

			return is_string($cut) ? $cut : self::plain(strip_tags($text));
		}

		return self::plain($text);
	}

	private static function plain(string $text): string {
		if (mb_strlen($text) <= self::LENGTH) {
			return $text;
		}

		return rtrim(mb_substr($text, 0, self::LENGTH)) . self::MARK;
	}
}
