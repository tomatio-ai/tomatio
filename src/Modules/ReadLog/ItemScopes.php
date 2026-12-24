<?php

declare(strict_types=1);

namespace AgentBrain\Modules\ReadLog;

use AgentBrain\Core\Db;
use AgentBrain\Modules\Artifacts\Cpts;
use AgentBrain\Modules\Identity\Scopes;

/**
 * The scopes a list of items is in (#1532), for answers that name items
 * without their scope: a memory's own scope, a knowledge entry's or
 * procedure's scope terms, an artifact's scope, and for a section or a
 * comment the scope of its artifact. Kinds without a scope of their own
 * (a voice profile, a ledger entry) add none.
 */
final class ItemScopes {

	/**
	 * @param string[] $items "kind:id" strings.
	 * @return int[]
	 */
	public static function of(array $items): array {
		$byKind = [];
		foreach ($items as $item) {
			[$kind, $id] = array_pad(explode(':', $item, 2), 2, '');
			if (ctype_digit($id) && (int) $id > 0) {
				$byKind[$kind][] = (int) $id;
			}
		}

		$scopes = [];
		foreach ($byKind as $kind => $ids) {
			$ids = array_slice(array_values(array_unique($ids)), 0, 200);
			switch ($kind) {
				case 'memory':
					$in   = implode(', ', array_fill(0, count($ids), '%d'));
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point; the placeholders only.
					$rows = Db::getResults('SELECT DISTINCT scope_id FROM ' . Db::table('memory') . " WHERE id IN ({$in})", $ids);
					foreach ($rows as $row) {
						$scopes[] = (int) $row['scope_id'];
					}
					break;
				case 'knowledge':
				case 'procedure':
					foreach ($ids as $id) {
						$terms = wp_get_post_terms($id, Scopes::TAXONOMY, ['fields' => 'ids']);
						foreach (is_array($terms) ? $terms : [] as $termId) {
							$scopes[] = (int) $termId;
						}
					}
					break;
				case 'artifact':
					foreach ($ids as $id) {
						$scopes[] = (int) get_post_meta($id, Cpts::META_SCOPE_ID, true);
					}
					break;
				case 'section':
					foreach ($ids as $id) {
						$scopes[] = (int) get_post_meta((int) wp_get_post_parent_id($id), Cpts::META_SCOPE_ID, true);
					}
					break;
			}
		}

		$scopes = array_values(array_unique(array_filter($scopes, static fn (int $id): bool => $id > 0)));
		sort($scopes);

		return $scopes;
	}
}
