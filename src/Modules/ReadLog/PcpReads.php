<?php

declare(strict_types=1);

namespace AgentBrain\Modules\ReadLog;

/**
 * What a read on the PCP address returned (#1532). A PCP page id is
 * "ab-<kind>-<id>" (Portability\PageIndex), so the brain's own item comes
 * straight from it. Pure, like Extractor.
 */
final class PcpReads {

	/** tool => [whole item?, argument with the search text, list key in the answer ('' = the answer is the page)] */
	public const READS = [
		'context_brief' => [false, 'focus', 'memory'],
		'memory_search' => [false, 'query', 'results'],
		'memory_list'   => [false, '', 'pages'],
		'memory_read'   => [true, '', ''],
	];

	/**
	 * @param array<string, mixed> $args
	 * @param mixed                $out
	 * @return array{full:bool, query:?string, items:string[], scopes:int[], returned:int}|null
	 */
	public static function extract(string $tool, array $args, $out): ?array {
		$spec = self::READS[$tool] ?? null;
		if ($spec === null || ! is_array($out)) {
			return null;
		}

		[$full, $queryKey, $listKey] = $spec;
		$query = $queryKey !== '' && isset($args[$queryKey]) && is_string($args[$queryKey]) && trim($args[$queryKey]) !== '' ? trim($args[$queryKey]) : null;

		$ids = [];
		if ($listKey === '') {
			$ids[] = is_array($out['frontmatter'] ?? null) ? ($out['frontmatter']['id'] ?? null) : null;
		} else {
			foreach (is_array($out[$listKey] ?? null) ? $out[$listKey] : [] as $row) {
				$ids[] = is_array($row) ? ($row['id'] ?? null) : null;
			}
		}

		$items = [];
		foreach ($ids as $id) {
			if (is_string($id) && preg_match('/^ab-([a-z][a-z0-9_]{0,31})-(\d+)$/', $id, $m) === 1) {
				$items[] = $m[1] . ':' . (int) $m[2];
			}
		}

		return ['full' => $full, 'query' => $query, 'items' => array_values(array_unique($items)), 'scopes' => [], 'returned' => count($ids)];
	}
}
