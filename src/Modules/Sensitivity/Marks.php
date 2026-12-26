<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Sensitivity;

use AgentBrain\Core\Db;
use AgentBrain\Core\Hooks;

/**
 * #1551: which items are marked sensitive.
 *
 * One row per item that somebody or something decided about: sensitive
 * (1) or, when a person said a marked item is not, normal (0), so the
 * check of old memories never marks it again. An item without a row is
 * normal. Two words only, the same two the personal-memory pages use.
 *
 * Two kinds of id: a memory row, and a post (knowledge, a procedure, a
 * page and a section of one are all posts, so they share one id space).
 * A section also counts as sensitive when its page is.
 *
 * A mark says what the brain or a person marked. It is not a promise that
 * everything a person would call sensitive is marked.
 */
final class Marks {

	public const KIND_MEMORY = 'memory';
	public const KIND_POST   = 'post';

	public const BY_ROUTER = 'router';
	public const BY_PERSON = 'person';
	public const BY_AGENT  = 'agent';
	public const BY_CHECK  = 'check';

	public const EVENT = 'sensitivity.marked';

	/** Item kinds as tools name them => the kind of id they are. */
	private const KINDS = [
		'memory'       => self::KIND_MEMORY,
		'post'         => self::KIND_POST,
		'knowledge'    => self::KIND_POST,
		'procedure'    => self::KIND_POST,
		'artifact'     => self::KIND_POST,
		'section'      => self::KIND_POST,
		'ab_knowledge' => self::KIND_POST,
		'ab_procedure' => self::KIND_POST,
	];

	/** @var array<string, bool> "kind:id" => sensitive, for this request. */
	private static array $known = [];

	public static function table(): string {
		return Db::table('sensitive_marks');
	}

	public static function schema(): string {
		global $wpdb;

		return 'CREATE TABLE ' . self::table() . " (
			kind VARCHAR(16) NOT NULL,
			item_id BIGINT(20) UNSIGNED NOT NULL,
			is_sensitive TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
			source VARCHAR(16) NOT NULL,
			marked_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			created DATETIME NOT NULL,
			PRIMARY KEY  (kind, item_id),
			KEY is_sensitive (is_sensitive, created)
		) " . $wpdb->get_charset_collate() . ';';
	}

	/** The kind of id a tool's item kind is, or null when it has no mark. */
	public static function kindOf(string $kind): ?string {
		return self::KINDS[$kind] ?? null;
	}

	/**
	 * Marks an item, or says it is not sensitive. A person's or an agent's
	 * decision goes to the Audit Log; the router's and the check's are
	 * counted where they happen.
	 */
	public static function set(string $kind, int $id, bool $sensitive, string $source, int $by = 0): bool {
		global $wpdb;

		$kind = self::kindOf($kind);
		if ($kind === null || $id <= 0) {
			return false;
		}

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Db::prepare() is the enforcement point.
		$done = $wpdb->query(Db::prepare(
			'REPLACE INTO ' . self::table() . ' (kind, item_id, is_sensitive, source, marked_by, created) VALUES (%s, %d, %d, %s, %d, %s)',
			[$kind, $id, $sensitive ? 1 : 0, $source, max(0, $by), gmdate('Y-m-d H:i:s')]
		));
		// phpcs:enable
		if ($done === false) {
			return false;
		}
		self::$known = [];

		if ($source === self::BY_PERSON || $source === self::BY_AGENT) {
			Hooks::action('audit', [
				'actor_id'    => $by,
				'event'       => self::EVENT,
				'status'      => 'ok',
				'object_type' => $kind === self::KIND_MEMORY ? 'ab_memory' : 'post',
				'object_id'   => (string) $id,
				'meta'        => ['sensitive' => $sensitive],
			]);
		}

		return true;
	}

	/** Forgets what was decided about an item that is gone. */
	public static function forget(string $kind, int $id): void {
		global $wpdb;

		$kind = self::kindOf($kind);
		if ($kind === null || $id <= 0) {
			return;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Db::prepare() is the enforcement point.
		$wpdb->query(Db::prepare('DELETE FROM ' . self::table() . ' WHERE kind = %s AND item_id = %d', [$kind, $id]));
		self::$known = [];
	}

	/** Whether anybody or anything decided about this item already. */
	public static function decided(string $kind, int $id): bool {
		$kind = self::kindOf($kind);
		if ($kind === null || $id <= 0) {
			return false;
		}

		return Db::getResults('SELECT item_id FROM ' . self::table() . ' WHERE kind = %s AND item_id = %d LIMIT 1', [$kind, $id]) !== [];
	}

	public static function is(string $kind, int $id): bool {
		return self::among([[$kind, $id]]) !== [];
	}

	/**
	 * The sensitive ones of a list of items.
	 *
	 * @param array<int, array{0:string, 1:int}> $items [kind as a tool names it, id].
	 * @return array<string, true> "kind:id", in the caller's own kind words.
	 */
	public static function among(array $items): array {
		$ask   = [self::KIND_MEMORY => [], self::KIND_POST => []];
		$wants = [];
		foreach ($items as [$kind, $id]) {
			$id    = (int) $id;
			$store = self::kindOf((string) $kind);
			if ($store === null || $id <= 0) {
				continue;
			}
			$ids = [$id];
			if ($kind === 'section' && function_exists('wp_get_post_parent_id')) {
				$parent = (int) wp_get_post_parent_id($id);
				if ($parent > 0) {
					$ids[] = $parent;
				}
			}
			$wants[$kind . ':' . $id] = [$store, $ids];
			foreach ($ids as $one) {
				if (! isset(self::$known[$store . ':' . $one])) {
					$ask[$store][$one] = true;
				}
			}
		}

		foreach ($ask as $store => $ids) {
			$ids = array_keys($ids);
			foreach (array_chunk($ids, 500) as $chunk) {
				foreach ($chunk as $one) {
					self::$known[$store . ':' . $one] = false;
				}
				$in = implode(', ', array_fill(0, count($chunk), '%d'));
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point; the placeholders only.
				$rows = Db::getResults('SELECT item_id FROM ' . self::table() . " WHERE kind = %s AND is_sensitive = 1 AND item_id IN ({$in})", array_merge([$store], $chunk));
				foreach ($rows as $row) {
					self::$known[$store . ':' . (int) $row['item_id']] = true;
				}
			}
		}

		$out = [];
		foreach ($wants as $key => [$store, $ids]) {
			foreach ($ids as $one) {
				if (! empty(self::$known[$store . ':' . $one])) {
					$out[$key] = true;
				}
			}
		}

		return $out;
	}

	/**
	 * Items marked sensitive, newest mark first.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function listed(int $limit, int $offset = 0): array {
		return Db::getResults(
			'SELECT kind, item_id, source, marked_by, created FROM ' . self::table() . ' WHERE is_sensitive = 1 ORDER BY created DESC, item_id DESC LIMIT %d OFFSET %d',
			[max(1, min(500, $limit)), max(0, $offset)]
		);
	}

	public static function count(): int {
		$rows = Db::getResults('SELECT COUNT(*) AS c FROM ' . self::table() . ' WHERE is_sensitive = %d', [1]);

		return (int) ($rows[0]['c'] ?? 0);
	}

	/** For tests: what this request remembered. */
	public static function reset(): void {
		self::$known = [];
	}
}
