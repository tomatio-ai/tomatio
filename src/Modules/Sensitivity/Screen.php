<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Sensitivity;

/**
 * #1551: takes marked items out of a read tool's call. Pure: it is given
 * the tool's entry of ReadLog\Extractor::READS (which lists of the answer
 * hold items, and which arguments and answer keys name one) and a function
 * that says which of a list of items are marked.
 *
 * - An item named by an argument or at the top of the answer is the whole
 *   point of the call: the call is refused (named(), answered()).
 * - A row of a list is left out (rows()).
 */
final class Screen {

	/**
	 * The marked item an argument names, or null.
	 *
	 * @param array<string, mixed>                                              $spec
	 * @param mixed                                                             $input
	 * @param callable(array<int, array{0:string, 1:int}>): array<string, true> $marked
	 */
	public static function named(array $spec, $input, callable $marked): ?string {
		return self::first($spec['in'] ?? [], is_array($input) ? $input : [], $marked);
	}

	/**
	 * The marked item the top of an answer names, or null.
	 *
	 * @param array<string, mixed>                                              $spec
	 * @param mixed                                                             $result
	 * @param callable(array<int, array{0:string, 1:int}>): array<string, true> $marked
	 */
	public static function answered(array $spec, $result, callable $marked): ?string {
		return self::first($spec['out'] ?? [], is_array($result) ? $result : [], $marked);
	}

	/**
	 * The answer without the marked rows of its lists.
	 *
	 * @param array<string, mixed>                                              $spec
	 * @param array<string|int, mixed>                                          $result
	 * @param callable(array<int, array{0:string, 1:int}>): array<string, true> $marked
	 * @param int                                                               $dropped Set to how many rows were left out.
	 * @return array<string|int, mixed>
	 */
	public static function rows(array $spec, array $result, callable $marked, int &$dropped = 0): array {
		$dropped = 0;
		foreach ($spec['rows'] ?? [] as $rowSpec) {
			$list = $result[$rowSpec[0]] ?? null;
			if (! is_array($list) || $list === []) {
				continue;
			}

			$pairs = [];
			foreach ($list as $i => $row) {
				$pair = is_array($row) ? self::pair($rowSpec, $row) : null;
				if ($pair !== null) {
					$pairs[$i] = $pair;
				}
			}
			$hit = $pairs === [] ? [] : $marked(array_values($pairs));
			if ($hit === []) {
				continue;
			}

			$kept = [];
			foreach ($list as $i => $row) {
				if (isset($pairs[$i]) && isset($hit[$pairs[$i][0] . ':' . $pairs[$i][1]])) {
					++$dropped;
					continue;
				}
				$kept[] = $row;
			}
			$result[$rowSpec[0]] = $kept;
		}

		return $result;
	}

	/**
	 * @param array<int, string>   $rowSpec [list key, kind, id key, scope key?]
	 * @param array<string, mixed> $row
	 * @return array{0:string, 1:int}|null
	 */
	private static function pair(array $rowSpec, array $row): ?array {
		$kind = str_starts_with($rowSpec[1], '@') ? ($row[substr($rowSpec[1], 1)] ?? null) : $rowSpec[1];
		$id   = $row[$rowSpec[2]] ?? null;
		if (! is_string($kind) || $kind === '' || ! is_numeric($id) || (int) $id <= 0) {
			return null;
		}

		return [$kind, (int) $id];
	}

	/**
	 * @param array<int, array{0:string, 1:string}>                             $names [kind, key]
	 * @param array<string|int, mixed>                                          $from
	 * @param callable(array<int, array{0:string, 1:int}>): array<string, true> $marked
	 */
	private static function first(array $names, array $from, callable $marked): ?string {
		$pairs = [];
		foreach ($names as [$kind, $key]) {
			$id = $from[$key] ?? null;
			if (is_numeric($id) && (int) $id > 0) {
				$pairs[] = [$kind, (int) $id];
			}
		}
		if ($pairs === []) {
			return null;
		}
		$hit = $marked($pairs);

		return $hit === [] ? null : (string) array_key_first($hit);
	}
}
