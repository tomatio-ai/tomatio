<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Pcp;

use AgentBrain\Core\Db;
use AgentBrain\Modules\Identity\Scopes;
use AgentBrain\Modules\Memory\MemoryRepository;
use AgentBrain\Modules\Portability\AlsoIn;
use AgentBrain\Modules\Portability\PageExtra;
use AgentBrain\Modules\Portability\PageIndex;
use AgentBrain\Modules\Portability\PageWriter;
use AgentBrain\Modules\Portability\Partitions;
use AgentBrain\Modules\Portability\PrincipalMap;
use AgentBrain\Modules\Recall\KnowledgeSearch;
use AgentBrain\Modules\Review\Lifecycle;
use AgentBrain\Modules\Review\Pins;
use AgentBrain\Modules\Review\PostStatuses;
use AgentBrain\Modules\Review\ProposalService;
use AgentBrain\Modules\Review\ReviewActions;
use AgentBrain\Modules\Sensitivity\Ceiling;
use AgentBrain\Modules\Sensitivity\Marks;

/**
 * The brain's memory as PCP pages, for one reader.
 *
 * A page here is what the export writes for the same row or post (same
 * path, same id, same frontmatter: PageWriter builds both), minus what
 * this reader may not see. The reader's scopes are part of every query
 * (`scope_id IN (...)`, or the scope term join for posts): a page outside
 * them is never loaded, so it cannot leak through a later filter.
 *
 * Approved pages only: rows that are active (or rolled up, PCP: archived)
 * and approved knowledge and procedures. Proposals come with the review
 * tools.
 */
final class Pages {

	/** Memory row types that are PCP `semantic`; every other row type is `episodic`. */
	private const SEMANTIC_ROWS = ['fact', 'voice'];

	/** @var array<int, int> */
	private array $scopeIds;

	/** @var array<int, string>|null scope term id => partition name, readable ones only */
	private ?array $readable = null;

	private PrincipalMap $principals;

	/** #1551: whether the caller is an agent that may not read sensitive items. */
	private bool $ceiling = false;

	/**
	 * @param bool $sensitive Whether the reader holds `memory.sensitive:read`
	 *                        (SPEC §7.1). Without it a page marked sensitive
	 *                        is never built, so to this reader it does not
	 *                        exist: not found, never forbidden (SPEC §6.3).
	 */
	public function __construct(int $userId, private bool $sensitive = false) {
		// #1551: an agent under the sensitivity ceiling reads no sensitive
		// page, whatever its grant says, and no item marked sensitive.
		$this->ceiling = Ceiling::on((int) get_current_user_id());
		if ($this->ceiling) {
			$this->sensitive = false;
		}
		$this->scopeIds   = array_values(array_unique(array_map('intval', (new Scopes())->readScopeIds($userId))));
		$this->principals = new PrincipalMap();
	}

	/**
	 * The partitions this reader can read: scope term id => partition name.
	 *
	 * @return array<int, string>
	 */
	public function readable(): array {
		if ($this->readable === null) {
			$this->readable = [];
			foreach ($this->scopeIds as $termId) {
				$name = self::partitionName($termId);
				if ($name !== null) {
					$this->readable[$termId] = $name;
				}
			}
		}

		return $this->readable;
	}

	/** A scope's partition name; the export names an unnamed scope the same way. */
	public static function partitionName(int $termId): ?string {
		return $termId > 0 ? (Partitions::nameFor($termId) ?? Partitions::assign($termId, true)) : null;
	}

	/**
	 * The scope ids of the named partitions, among those the reader can
	 * read. A name the reader cannot read gives nothing, as a name that
	 * does not exist does.
	 *
	 * @param array<int, string> $names
	 * @return array<int, int>
	 */
	public function scopeIdsOf(array $names): array {
		return array_keys(array_intersect($this->readable(), $names));
	}

	// -----------------------------------------------------------------
	// One page
	// -----------------------------------------------------------------

	/**
	 * @return array{path:string, frontmatter:array<string, mixed>, body:string}|null
	 */
	public function byPath(string $path): ?array {
		$object = PageIndex::byPath($path);

		return $object !== null ? $this->find($object['kind'], $object['id'], true) : null;
	}

	/**
	 * @return array{path:string, frontmatter:array<string, mixed>, body:string}|null
	 */
	public function byId(string $pcpId): ?array {
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$rows = Db::getResults('SELECT object_kind, object_id FROM ' . PageIndex::table() . ' WHERE pcp_id = %s LIMIT 1', [$pcpId]);

		return isset($rows[0]) ? $this->find((string) $rows[0]['object_kind'], (int) $rows[0]['object_id'], true) : null;
	}

	/**
	 * The page of a memory row or post, when the reader can read it.
	 * $full adds `derived_from` (two more queries); summaries leave it out.
	 *
	 * @return array{path:string, frontmatter:array<string, mixed>, body:string}|null
	 */
	public function find(string $kind, int $id, bool $full = false): ?array {
		if ($this->scopeIds === [] || $id <= 0) {
			return null;
		}

		$index = PageIndex::get($kind, $id);
		if ($index === null) {
			return null;
		}

		// Through a further partition (SPEC §7.3 item 1): read, as if the
		// reader held read on the owner.
		$scopeIds = $this->scopeIds;
		if (array_intersect(AlsoIn::of($kind, $id), $scopeIds) !== []) {
			$scopeIds = array_values(array_unique(array_merge($scopeIds, self::ownersOf($kind, $id))));
		}

		if ($kind === PageIndex::KIND_MEMORY) {
			$row = (new MemoryRepository())->get($id, $scopeIds);
			if ($row === null || ! in_array((string) $row['status'], ['active', 'rolled_up'], true)) {
				return null;
			}

			return $this->rowPage($row + $index, $full);
		}

		$post = (new KnowledgeSearch())->getScoped($id, $scopeIds);

		return $post !== null ? $this->postPage($post + $index, $full) : null;
	}

	/**
	 * The scope a memory row is in, or the scopes of a post.
	 *
	 * @return array<int, int>
	 */
	private static function ownersOf(string $kind, int $id): array {
		if ($kind === PageIndex::KIND_MEMORY) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
			$rows = Db::getResults('SELECT scope_id FROM ' . MemoryRepository::memoryTable() . ' WHERE id = %d', [$id]);

			return isset($rows[0]) ? [(int) $rows[0]['scope_id']] : [];
		}
		$terms = wp_get_object_terms($id, Scopes::TAXONOMY, ['fields' => 'ids', 'orderby' => 'none']);

		return is_array($terms) ? array_map('intval', $terms) : [];
	}

	/**
	 * Pages this reader reaches through a further partition, for search:
	 * the brain's own search goes by the owner alone.
	 *
	 * @param array<int, int>|null $scopeIds Only through these (a partition filter).
	 * @return array<int, array{path:string, frontmatter:array<string, mixed>, body:string}>
	 */
	public function further(?array $scopeIds, int $limit = 500): array {
		$scopeIds = $scopeIds === null ? $this->scopeIds : array_values(array_intersect($this->scopeIds, $scopeIds));
		$pages    = [];
		foreach (AlsoIn::in($scopeIds, $limit) as $object) {
			$page = $this->find($object['kind'], $object['id']);
			if ($page !== null) {
				$pages[] = $page;
			}
		}

		return $pages;
	}

	// -----------------------------------------------------------------
	// Proposals (SPEC §5.4)
	// -----------------------------------------------------------------

	/**
	 * Pending proposals this reader may see (SPEC §5.4 item 4): the ones
	 * $authorId wrote and, for a reviewer, every one in a partition it
	 * reads. Never part of default retrieval.
	 *
	 * @param string|null $like Only proposals whose text or title holds this.
	 * @return array<int, array{path:string, frontmatter:array<string, mixed>, body:string}>
	 */
	public function proposals(bool $reviewer, int $authorId, ?string $like = null, int $limit = 100, ?string $path = null): array {
		global $wpdb;

		if ($this->scopeIds === []) {
			return [];
		}
		$table = MemoryRepository::memoryTable();
		$index = PageIndex::table();
		$marks = self::marks($this->scopeIds, '%d');
		$text  = $like !== null ? '%' . $wpdb->esc_like($like) . '%' : null;

		$where  = "m.scope_id IN ({$marks}) AND m.status = %s";
		$params = array_merge([PageIndex::KIND_MEMORY], $this->scopeIds, ['proposed']);
		if (! $reviewer) {
			$where   .= ' AND m.agent_id = %d';
			$params[] = $authorId;
		}
		if ($text !== null) {
			$where   .= ' AND m.content LIKE %s';
			$params[] = $text;
		}
		if ($path !== null) {
			$where   .= ' AND i.path = %s';
			$params[] = $path;
		}
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point.
		$rows = Db::getResults(
			"SELECT m.id, m.agent_id, m.scope_id, m.type, m.content, m.search_keys, m.importance, m.source_ids,
					m.status, m.agent_written, m.client, m.via, m.created, m.expires, m.pcp_extra, i.pcp_id, i.path
				FROM {$table} m
				INNER JOIN {$index} i ON i.object_kind = %s AND i.object_id = m.id
				WHERE {$where}
				ORDER BY i.path ASC
				LIMIT %d",
			array_merge($params, [$limit])
		);

		$kinds  = array_map(static fn (string $type): string => PageIndex::POST_KINDS[$type][0], KnowledgeSearch::POST_TYPES);
		$where  = '';
		$params = array_merge($kinds, KnowledgeSearch::POST_TYPES, [PostStatuses::PROPOSED, Scopes::TAXONOMY], $this->scopeIds);
		if (! $reviewer) {
			$where   .= ' AND p.post_author = %d';
			$params[] = $authorId;
		}
		if ($text !== null) {
			$where   .= ' AND (p.post_content LIKE %s OR p.post_title LIKE %s)';
			$params[] = $text;
			$params[] = $text;
		}
		if ($path !== null) {
			$where   .= ' AND i.path = %s';
			$params[] = $path;
		}
		$posts = Db::getResults(
			"SELECT p.ID, p.post_type, p.post_status, p.post_author, p.post_title, p.post_content,
					p.post_date_gmt, p.post_modified_gmt, i.pcp_id, i.path
				FROM {$wpdb->posts} p
				INNER JOIN {$index} i ON i.object_id = p.ID AND i.object_kind IN (" . self::marks($kinds, '%s') . ")
				WHERE p.post_type IN (" . self::marks(KnowledgeSearch::POST_TYPES, '%s') . ") AND p.post_status = %s
					AND EXISTS (
						SELECT 1 FROM {$wpdb->term_relationships} tr
						INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
						WHERE tr.object_id = p.ID AND tt.taxonomy = %s AND tt.term_id IN ({$marks})
					){$where}
				ORDER BY i.path ASC
				LIMIT %d",
			array_merge($params, [$limit])
		);
		// phpcs:enable

		$pages = [];
		foreach ($rows as $row) {
			$pages[] = $this->rowPage($row, false);
		}
		foreach ($posts as $post) {
			$pages[] = $this->postPage($post, false);
		}
		$pages = array_values(array_filter($pages));
		usort($pages, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']));

		return array_slice($pages, 0, $limit);
	}

	/**
	 * The pending proposal at $path, when this reader may see it.
	 *
	 * @return array{path:string, frontmatter:array<string, mixed>, body:string}|null
	 */
	public function proposal(string $path, bool $reviewer, int $authorId): ?array {
		return $this->proposals($reviewer, $authorId, null, 1, $path)[0] ?? null;
	}

	// -----------------------------------------------------------------
	// Lists
	// -----------------------------------------------------------------

	/**
	 * Pages in path order, after $after.
	 *
	 * @param array{prefix?:string, scope_ids?:array<int, int>, type?:string, archived?:bool} $filter
	 * @return array{0:array<int, array{path:string, frontmatter:array<string, mixed>, body:string}>, 1:?string} pages, and the path to continue after (null: the end)
	 */
	public function listed(array $filter, int $limit, string $after = ''): array {
		$scopeIds = $this->scopeIds;
		if (isset($filter['scope_ids'])) {
			$scopeIds = array_values(array_intersect($scopeIds, $filter['scope_ids']));
		}
		if ($scopeIds === []) {
			return [[], null];
		}

		$type  = $filter['type'] ?? null;
		$pages = [];
		// The last path up to which both queries are complete: a query that
		// filled its limit knows nothing after its last row.
		$bound = null;
		if ($type !== 'procedural') {
			$rows = $this->rows($scopeIds, $filter, $limit + 1, $after);
			AlsoIn::prime(PageIndex::KIND_MEMORY, array_map(static fn (array $row): int => (int) $row['id'], $rows));
			foreach ($rows as $row) {
				$pages[] = $this->rowPage($row, false);
			}
			$bound = self::bound($bound, $rows, $limit + 1);
		}
		if ($type !== 'episodic') {
			$posts = $this->posts($scopeIds, $filter, $limit + 1, $after);
			update_meta_cache('post', array_map(static fn (array $post): int => (int) $post['ID'], $posts));
			foreach ($posts as $post) {
				$pages[] = $this->postPage($post, false);
			}
			$bound = self::bound($bound, $posts, $limit + 1);
		}

		// An expired page is null.
		$pages = array_values(array_filter(
			$pages,
			static fn (?array $page): bool => $page !== null && ($bound === null || strcmp($page['path'], $bound) <= 0)
		));
		usort($pages, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']));

		if (count($pages) > $limit) {
			$pages = array_slice($pages, 0, $limit);

			return [$pages, $pages[$limit - 1]['path']];
		}

		return [$pages, $bound];
	}

	/**
	 * @param array<int, array<string, mixed>> $fetched In path order.
	 */
	private static function bound(?string $bound, array $fetched, int $asked): ?string {
		if (count($fetched) < $asked) {
			return $bound;
		}
		$last = (string) $fetched[count($fetched) - 1]['path'];

		return $bound === null || strcmp($last, $bound) < 0 ? $last : $bound;
	}

	/**
	 * @param array<int, int>      $scopeIds
	 * @param array<string, mixed> $filter
	 * @return array<int, array<string, mixed>>
	 */
	private function rows(array $scopeIds, array $filter, int $limit, string $after): array {
		$table    = MemoryRepository::memoryTable();
		$index    = PageIndex::table();
		$statuses = ! empty($filter['archived']) ? ['active', 'rolled_up'] : ['active'];

		$also   = AlsoIn::table();
		$marks  = self::marks($scopeIds, '%d');
		// The owner, or a further partition (SPEC §7.3 item 6). One row a page: never twice.
		$where  = "(m.scope_id IN ({$marks}) OR EXISTS (SELECT 1 FROM {$also} a WHERE a.object_kind = %s AND a.object_id = m.id AND a.scope_id IN ({$marks})))"
			. ' AND m.status IN (' . self::marks($statuses, '%s') . ')';
		$params = array_merge([PageIndex::KIND_MEMORY], $scopeIds, [PageIndex::KIND_MEMORY], $scopeIds, $statuses);

		if (isset($filter['type'])) {
			$where .= ' AND m.type ' . ($filter['type'] === 'semantic' ? 'IN' : 'NOT IN') . ' (' . self::marks(self::SEMANTIC_ROWS, '%s') . ')';
			$params = array_merge($params, self::SEMANTIC_ROWS);
		}
		[$pathSql, $pathParams] = self::pathClause($filter, $after);

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point.
		return Db::getResults(
			"SELECT m.id, m.agent_id, m.scope_id, m.type, m.content, m.search_keys, m.importance, m.source_ids,
					m.status, m.agent_written, m.client, m.via, m.created, m.expires, m.pcp_extra, i.pcp_id, i.path
				FROM {$table} m
				INNER JOIN {$index} i ON i.object_kind = %s AND i.object_id = m.id
				WHERE {$where}{$pathSql}
				ORDER BY i.path ASC
				LIMIT %d",
			array_merge($params, $pathParams, [$limit])
		);
		// phpcs:enable
	}

	/**
	 * @param array<int, int>      $scopeIds
	 * @param array<string, mixed> $filter
	 * @return array<int, array<string, mixed>>
	 */
	private function posts(array $scopeIds, array $filter, int $limit, string $after): array {
		global $wpdb;

		$index = PageIndex::table();
		$also  = AlsoIn::table();
		$types = KnowledgeSearch::POST_TYPES;
		if (isset($filter['type'])) {
			$types = [$filter['type'] === 'semantic' ? 'ab_knowledge' : 'ab_procedure'];
		}
		$kinds = array_map(static fn (string $type): string => PageIndex::POST_KINDS[$type][0], $types);

		[$pathSql, $pathParams] = self::pathClause($filter, $after);

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point.
		return Db::getResults(
			"SELECT p.ID, p.post_type, p.post_status, p.post_author, p.post_title, p.post_content,
					p.post_date_gmt, p.post_modified_gmt, i.pcp_id, i.path
				FROM {$wpdb->posts} p
				INNER JOIN {$index} i ON i.object_id = p.ID AND i.object_kind IN (" . self::marks($kinds, '%s') . ")
				WHERE p.post_type IN (" . self::marks($types, '%s') . ") AND p.post_status = %s
					AND (EXISTS (
						SELECT 1 FROM {$wpdb->term_relationships} tr
						INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
						WHERE tr.object_id = p.ID AND tt.taxonomy = %s AND tt.term_id IN (" . self::marks($scopeIds, '%d') . ")
					) OR EXISTS (
						SELECT 1 FROM {$also} a WHERE a.object_kind = i.object_kind AND a.object_id = p.ID AND a.scope_id IN (" . self::marks($scopeIds, '%d') . ")
					)){$pathSql}
				ORDER BY i.path ASC
				LIMIT %d",
			array_merge($kinds, $types, [KnowledgeSearch::STATUS, Scopes::TAXONOMY], $scopeIds, $scopeIds, $pathParams, [$limit])
		);
		// phpcs:enable
	}

	/**
	 * @param array<string, mixed> $filter
	 * @return array{0:string, 1:array<int, string>}
	 */
	private static function pathClause(array $filter, string $after): array {
		global $wpdb;

		$sql    = '';
		$params = [];
		if ($after !== '') {
			$sql     .= ' AND i.path > %s';
			$params[] = $after;
		}
		$prefix = (string) ($filter['prefix'] ?? '');
		if ($prefix !== '') {
			$sql     .= ' AND i.path LIKE %s';
			$params[] = $wpdb->esc_like($prefix) . '%';
		}

		return [$sql, $params];
	}

	/**
	 * @param array<int, mixed> $values
	 */
	private static function marks(array $values, string $mark): string {
		return implode(', ', array_fill(0, count($values), $mark));
	}

	// -----------------------------------------------------------------
	// Building a page
	// -----------------------------------------------------------------

	/**
	 * The sensitivity gate (SPEC §5.2, §7.1): a page marked sensitive is
	 * built only for a reader with `memory.sensitive:read`.
	 *
	 * @param array<string, mixed> $frontmatter
	 */
	private function hidden(array $frontmatter, string $kind = '', int $id = 0): bool {
		if (! $this->sensitive && ($frontmatter['sensitivity'] ?? 'normal') === 'sensitive') {
			return true;
		}

		return $this->ceiling && $id > 0 && Marks::is($kind, $id);
	}

	/**
	 * @param array<string, mixed> $row A memory row with pcp_id and path.
	 * @return array{path:string, frontmatter:array<string, mixed>, body:string}|null
	 */
	private function rowPage(array $row, bool $full): ?array {
		$extra = PageExtra::decode($row['pcp_extra'] ?? null);
		if (PageExtra::expired($extra)) {
			return null;
		}

		$id          = (int) $row['id'];
		$derivedFrom = [];
		if ($full) {
			$legacy      = json_decode((string) ($row['source_ids'] ?? ''), true);
			$derivedFrom = $this->sources('memory', $id, is_array($legacy) ? $legacy : []);
		}

		$via         = $row['via'] ?? null;
		$frontmatter = PageWriter::rowFrontmatter(
			$row,
			$this->principals->idFor((int) $row['agent_id']),
			$via !== null ? $this->principals->idFor((int) $via) : null,
			self::partitionName((int) $row['scope_id']) ?? Partitions::DEFAULT_NAME,
			$derivedFrom
		);

		$frontmatter = PageWriter::ordered(PageExtra::apply($frontmatter, $extra));
		if ($this->hidden($frontmatter, Marks::KIND_MEMORY, $id)) {
			return null;
		}
		unset($frontmatter['also_in']);
		$alsoIn = $this->names(AlsoIn::of(PageIndex::KIND_MEMORY, $id), (string) $frontmatter['partition']);
		if ($alsoIn !== []) {
			$frontmatter = PageWriter::ordered($frontmatter + ['also_in' => $alsoIn]);
		}

		return [
			'path'        => (string) $row['path'],
			'frontmatter' => $frontmatter,
			'body'        => (string) $row['content'],
		];
	}

	/**
	 * @param array<string, mixed> $post A post row with pcp_id and path.
	 * @return array{path:string, frontmatter:array<string, mixed>, body:string}|null
	 */
	private function postPage(array $post, bool $full): ?array {
		$id    = (int) $post['ID'];
		$extra = PageExtra::decode(get_post_meta($id, PageExtra::META, true));
		if (PageExtra::expired($extra)) {
			return null;
		}

		[$partition, $alsoIn] = $this->postPartitions($id);

		$proposerId = (int) get_post_meta($id, ProposalService::META_PROPOSING_AGENT, true);
		$reviewerId = (int) get_post_meta($id, ReviewActions::META_REVIEWED_BY, true);
		$legacy     = $full ? get_post_meta($id, ProposalService::META_SOURCE_MEMORY_IDS, true) : [];

		[$frontmatter] = PageWriter::postFrontmatter($post, [
			'author'         => $this->principals->idFor($proposerId > 0 ? $proposerId : (int) $post['post_author']),
			'by_agent'       => $proposerId > 0,
			'partition'      => $partition,
			// Further partitions are a page key here, below: only the names this reader can read.
			'also_in'        => [],
			'search_keys'    => (string) get_post_meta($id, ProposalService::META_SEARCH_KEYS, true),
			'importance'     => get_post_meta($id, ProposalService::META_IMPORTANCE, true),
			'reviewer'       => $reviewerId > 0 ? $this->principals->idFor($reviewerId) : null,
			'reviewed_at'    => (string) get_post_meta($id, ReviewActions::META_REVIEWED_AT, true),
			'review_outcome' => (string) get_post_meta($id, ReviewActions::META_REVIEW_OUTCOME, true),
			'derived_from'   => $full ? $this->sources('post', $id, is_array($legacy) ? $legacy : []) : [],
			'lifecycle'      => Lifecycle::of($id),
			'pinned'         => Pins::isPinned($id),
		]);

		$frontmatter = PageWriter::ordered(PageExtra::apply($frontmatter, $extra));
		if ($this->hidden($frontmatter, Marks::KIND_POST, $id)) {
			return null;
		}
		unset($frontmatter['also_in']);
		if ($alsoIn !== []) {
			$frontmatter = PageWriter::ordered($frontmatter + ['also_in' => $alsoIn]);
		}

		return [
			'path'        => (string) $post['path'],
			'frontmatter' => $frontmatter,
			'body'        => (string) $post['post_content'],
		];
	}

	/**
	 * The owner partition (the first scope by partition name, as in the
	 * export) and the further ones this reader can read (SPEC §7.3 item 5:
	 * a reader learns the owner's name, and no further name it cannot read).
	 *
	 * @return array{0:string, 1:array<int, string>}
	 */
	private function postPartitions(int $postId): array {
		$terms = wp_get_object_terms($postId, Scopes::TAXONOMY, ['fields' => 'ids', 'orderby' => 'none']);
		$names = [];
		foreach (is_array($terms) ? $terms : [] as $termId) {
			$name = self::partitionName((int) $termId);
			if ($name !== null) {
				$names[(int) $termId] = $name;
			}
		}
		asort($names, SORT_STRING);

		if ($names === []) {
			return [Partitions::DEFAULT_NAME, []];
		}

		$owner = (string) reset($names);
		$kind  = PageIndex::POST_KINDS[(string) get_post_type($postId)][0] ?? PageIndex::KIND_KNOWLEDGE;

		return [$owner, $this->names(array_merge(array_keys($names), AlsoIn::of($kind, $postId)), $owner)];
	}

	/**
	 * The names a reader is shown for a page's further partitions: only
	 * the ones it can read, never the owner, in name order (SPEC §7.3 item 5).
	 *
	 * @param array<int, int> $scopeIds
	 * @return array<int, string>
	 */
	private function names(array $scopeIds, string $owner): array {
		$names = array_values(array_unique(array_filter(
			array_intersect_key($this->readable(), array_flip(array_map('intval', $scopeIds))),
			static fn (string $name): bool => $name !== $owner
		)));
		sort($names, SORT_STRING);

		return $names;
	}

	/**
	 * Paths of the memory rows a row or post was derived from, among the
	 * rows this reader can read, in id order.
	 *
	 * @param array<int, mixed> $legacyIds
	 * @return array<int, string>
	 */
	private function sources(string $derivedKind, int $derivedId, array $legacyIds): array {
		$ids = [];
		foreach ($legacyIds as $sourceId) {
			if (is_numeric($sourceId) && (int) $sourceId > 0) {
				$ids[(int) $sourceId] = true;
			}
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$links = Db::getResults('SELECT source_id FROM ' . MemoryRepository::linksTable() . ' WHERE derived_kind = %s AND derived_id = %d', [$derivedKind, $derivedId]);
		foreach ($links as $link) {
			$ids[(int) $link['source_id']] = true;
		}
		if ($ids === []) {
			return [];
		}

		$ids   = array_keys($ids);
		$table = MemoryRepository::memoryTable();
		$index = PageIndex::table();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point.
		$rows = Db::getResults(
			"SELECT i.path FROM {$table} m
				INNER JOIN {$index} i ON i.object_kind = %s AND i.object_id = m.id
				WHERE m.id IN (" . self::marks($ids, '%d') . ") AND m.status IN ('active', 'rolled_up')
					AND m.scope_id IN (" . self::marks($this->scopeIds, '%d') . ')
				ORDER BY m.id ASC',
			array_merge([PageIndex::KIND_MEMORY], $ids, $this->scopeIds)
		);
		// phpcs:enable

		return array_map(static fn (array $row): string => (string) $row['path'], $rows);
	}

	// -----------------------------------------------------------------
	// Summaries
	// -----------------------------------------------------------------

	/**
	 * The summary of a page that the list, search and brief tools return
	 * (`$defs/page_summary`).
	 *
	 * @param array{path:string, frontmatter:array<string, mixed>, body:string} $page
	 * @return array<string, mixed>
	 */
	public static function summary(array $page): array {
		$fm     = $page['frontmatter'];
		$review = is_array($fm['review'] ?? null) ? (string) ($fm['review']['state'] ?? 'approved') : 'approved';

		$summary = [
			'path'         => $page['path'],
			'title'        => (string) ($fm['title'] ?? ''),
			'updated'      => (string) ($fm['updated'] ?? ''),
			'id'           => isset($fm['id']) ? (string) $fm['id'] : null,
			'type'         => $fm['type'] ?? null,
			'partition'    => $fm['partition'] ?? null,
			'also_in'      => $fm['also_in'] ?? null,
			'lifecycle'    => $fm['lifecycle'] ?? 'active',
			'review_state' => $review,
			'sensitivity'  => $fm['sensitivity'] ?? null,
			'valid_from'   => $fm['valid_from'] ?? null,
			'valid_until'  => $fm['valid_until'] ?? null,
		];

		return array_filter($summary, static fn ($value): bool => $value !== null);
	}

	/**
	 * Whether a page passes the lifecycle switches of list and search.
	 *
	 * @param array{path:string, frontmatter:array<string, mixed>, body:string} $page
	 */
	public static function shown(array $page, bool $stale, bool $archived): bool {
		$lifecycle = $page['frontmatter']['lifecycle'] ?? 'active';

		return ! (($lifecycle === 'stale' && ! $stale) || ($lifecycle === 'archived' && ! $archived));
	}
}
