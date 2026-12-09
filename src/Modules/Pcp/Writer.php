<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Pcp;

use AgentBrain\Core\AuthorizedBy;
use AgentBrain\Core\ClientContext;
use AgentBrain\Core\Db;
use AgentBrain\Modules\Identity\Capabilities;
use AgentBrain\Modules\Identity\Scopes;
use AgentBrain\Modules\Mcp\ObserverGuard;
use AgentBrain\Modules\Memory\MemoryRepository;
use AgentBrain\Modules\Portability\AlsoIn;
use AgentBrain\Modules\Portability\ImportFailed;
use AgentBrain\Modules\Portability\Names;
use AgentBrain\Modules\Portability\PageExtra;
use AgentBrain\Modules\Portability\PageFile;
use AgentBrain\Modules\Portability\PageIndex;
use AgentBrain\Modules\Portability\PageWriter;
use AgentBrain\Modules\Portability\PrincipalMap;
use AgentBrain\Modules\Portability\WritesTables;
use AgentBrain\Modules\Review\Lifecycle;
use AgentBrain\Modules\Review\PostStatuses;
use AgentBrain\Modules\Review\ProposalService;

/**
 * `memory_write` and `memory_propose` (PCP SPEC §5.2.2, §5.4, §6.2): one
 * page in, stored the way an import stores it (Portability\ImportWriter),
 * so it reads, exports and reviews like every other page of the brain.
 *
 *  - An episodic page (the default) is a memory row. With `memory:write`
 *    and the write right on the partition it is saved at once.
 *  - A semantic or procedural page is knowledge or a procedure. Those are
 *    reviewed here: a curator's write is approved at once, anyone else's
 *    becomes a proposal in the Review Queue, and the answer says so
 *    (`applied: false`, SPEC §5.4 item 2).
 *  - `memory_propose` always makes a proposal.
 *
 * What the columns cannot hold (the title of a row, tags, sensitivity,
 * validity dates, keys of other servers) is kept next to the item
 * (Portability\PageExtra) and comes back on every read and export.
 *
 * The rules of the brain's own write tools apply here too, because these
 * tools do not run through them: an observer cannot write, the size limit
 * holds, the access list decides where.
 */
final class Writer {

	use WritesTables;

	/** Keys the server stamps (SPEC §5.2.3): a client's values are ignored. */
	private const STAMPED = ['id', 'updated', 'recorded_at', 'review'];

	/** Keys a client may set inside `source`; the rest of it is stamped. */
	private const SOURCE_KEYS = ['basis', 'session'];

	private const TYPES = ['episodic', 'semantic', 'procedural'];

	private const ALSO_IN = 'frontmatter.also_in is a list of partitions you can read, other than the page\'s own, each once';

	private Scopes $scopes;

	private PrincipalMap $principals;

	public function __construct(private int $userId) {
		$this->scopes     = new Scopes();
		$this->principals = new PrincipalMap();
	}

	/**
	 * @param array<string, mixed> $args    path, body, frontmatter?, expected_updated?
	 * @param bool                 $propose memory_propose: always a proposal.
	 * @return array<string, mixed> path, applied, id, updated, review_state, revision (when a proposal), target_exists
	 */
	public function put(array $args, bool $propose): array {
		if (ObserverGuard::isObserver($this->userId)) {
			throw Failure::forbidden('this account only observes: it cannot write');
		}

		$path = $args['path'] ?? null;
		if (! is_string($path) || ! Names::isPath($path) || strlen($path) > Names::PATH_MAX) {
			throw Failure::invalidInput('path is a page path: segments of letters, digits, dots, dashes and underscores, separated by /');
		}
		[$fm, $body] = self::input($args);

		$existing = self::existing($path);
		if ($existing !== null && $existing['path'] !== $path) {
			// A path that differs only in case from one that is held (SPEC §5.1 item 1).
			throw Failure::conflict('that path is taken');
		}

		try {
			return $existing === null
				? $this->create($path, $fm, $body, $propose)
				: $this->replace($existing, $path, $fm, $body, $propose, $args['expected_updated'] ?? null);
		} catch (ImportFailed $failed) {
			throw $failed->errorCode() === 'conflict' ? Failure::conflict('that path is taken') : Failure::internal();
		}
	}

	// -----------------------------------------------------------------
	// A new page
	// -----------------------------------------------------------------

	/**
	 * @param array<string, mixed> $fm
	 * @return array<string, mixed>
	 */
	private function create(string $path, array $fm, string $body, bool $propose): array {
		$termId = $this->partition($fm['partition'] ?? null);
		$links  = $this->alsoIn($fm['also_in'] ?? null, $termId, []);
		unset($fm['also_in']);
		$type   = $fm['type'] ?? 'episodic';
		$asRow  = $type === 'episodic';

		$direct = ! $propose && Grant::has(Grant::WRITE) && ($asRow || $this->curator());
		if (! $direct && ! Grant::has(Grant::PROPOSE)) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a constant of this plugin, not output.
			throw Failure::forbidden('this page needs review, and the connection cannot propose', [Grant::PROPOSE]);
		}

		// A page under style/ is sensitive unless the writer says otherwise (SPEC §5.7).
		if (! isset($fm['sensitivity']) && str_starts_with($path, 'style/')) {
			$fm['sensitivity'] = 'sensitive';
		}

		$now       = gmdate('Y-m-d H:i:s');
		$author    = (string) $this->principals->idFor($this->userId);
		$viaUser   = AuthorizedBy::id();
		$via       = $viaUser > 0 ? $this->principals->idFor($viaUser) : null;
		$partition = (string) Pages::partitionName($termId);
		$title     = self::title($fm, $path);

		if ($asRow) {
			$data  = [
				'agent_id'      => $this->userId,
				'scope_id'      => $termId,
				'type'          => 'episode',
				'content'       => $body,
				'importance'    => self::importance($fm) ?? 50,
				'status'        => $direct ? 'active' : 'proposed',
				// Written through a tool, not by a consolidation job.
				'agent_written' => 1,
				'client'        => ClientContext::current(),
				'via'           => $viaUser > 0 ? $viaUser : null,
				'created'       => $now,
			];
			$rowId = $this->insertRow($data, ['%d', '%d', '%s', '%s', '%d', '%s', '%d', '%s', '%d', '%s']);
			$pcpId = self::pcpId('ab-memory-' . $rowId);
			$this->index(PageIndex::KIND_MEMORY, $rowId, $pcpId, $path);
			AlsoIn::set(PageIndex::KIND_MEMORY, $rowId, $links ?? []);

			$native = PageWriter::rowFrontmatter(['id' => $rowId, 'pcp_id' => $pcpId, 'search_keys' => null, 'expires' => null] + $data, $author, $via, $partition, []);
			$page   = $this->page($fm, $native, $title, null);
			$this->keepExtra('memory', $rowId, $page, $native);

			return self::answer($path, $direct, $pcpId, (string) $page['updated']);
		}

		$postType = $type === 'procedural' ? 'ab_procedure' : 'ab_knowledge';
		$status   = $direct ? 'private' : PostStatuses::PROPOSED;
		$segments = explode('/', $path);
		$postId   = $this->insertPost([
			'post_author'       => $this->userId,
			'post_date'         => get_date_from_gmt($now),
			'post_date_gmt'     => $now,
			'post_content'      => $body,
			'post_title'        => $title,
			'post_status'       => $status,
			'post_name'         => substr(strtolower((string) end($segments)), 0, 200),
			'post_modified'     => get_date_from_gmt($now),
			'post_modified_gmt' => $now,
			'post_parent'       => 0,
			'post_type'         => $postType,
		]);
		$importance = self::importance($fm);
		if ($importance !== null) {
			$this->setPostMeta($postId, ProposalService::META_IMPORTANCE, $importance);
		}
		$lifecycle = Lifecycle::stored($fm['lifecycle'] ?? null);
		if ($lifecycle !== null) {
			$this->setPostMeta($postId, Lifecycle::META, $lifecycle);
		}
		$this->relate($postId, $termId);

		$kind  = $postType === 'ab_procedure' ? PageIndex::KIND_PROCEDURE : PageIndex::KIND_KNOWLEDGE;
		$pcpId = self::pcpId('ab-' . $kind . '-' . $postId);
		$this->index($kind, $postId, $pcpId, $path);
		AlsoIn::set($kind, $postId, $links ?? []);

		[$native] = PageWriter::postFrontmatter([
			'ID'                => $postId,
			'post_type'         => $postType,
			'post_status'       => $status,
			'post_title'        => $title,
			'post_content'      => $body,
			'post_date_gmt'     => $now,
			'post_modified_gmt' => $now,
			'path'              => $path,
			'pcp_id'            => $pcpId,
		], [
			'author'         => $author,
			'by_agent'       => false,
			'partition'      => $partition,
			'also_in'        => [],
			'search_keys'    => '',
			'importance'     => $importance,
			'reviewer'       => null,
			'reviewed_at'    => '',
			'review_outcome' => '',
			'derived_from'   => [],
			'lifecycle'      => $lifecycle,
			'pinned'         => false,
		]);
		$page = $this->page($fm, $native, $title, $lifecycle);
		$this->keepExtra('post', $postId, $page, $native);
		clean_post_cache($postId);

		return self::answer($path, $direct, $pcpId, (string) $page['updated']);
	}

	// -----------------------------------------------------------------
	// A page that exists
	// -----------------------------------------------------------------

	/**
	 * @param array{kind:string, id:int, path:string} $existing
	 * @param array<string, mixed>                    $fm
	 * @param mixed                                   $expected
	 * @return array<string, mixed>
	 */
	private function replace(array $existing, string $path, array $fm, string $body, bool $propose, $expected): array {
		// What the writer may know of the page: what it could read (SPEC §5.2.2).
		$current = Grant::has(Grant::READ)
			? (new Pages($this->userId, Grant::has(Grant::SENSITIVE_READ)))->find($existing['kind'], $existing['id'])
			: null;
		if ($current === null) {
			throw Failure::conflict('that path is taken');
		}
		if ($propose) {
			// A pending revision of an approved page is not stored yet.
			throw Failure::unsupported('this server cannot hold a proposed change to a page that exists; write a new page');
		}

		$was    = $current['frontmatter'];
		$termId = (int) array_search($was['partition'] ?? '', (new Pages($this->userId))->readable(), true);
		if (! Grant::has(Grant::WRITE) || $termId <= 0 || ! $this->scopes->canWrite($this->userId, $termId)) {
			throw Failure::forbidden('you cannot change that page');
		}
		$isRow = $existing['kind'] === PageIndex::KIND_MEMORY;
		if (! $isRow && ! $this->curator()) {
			throw Failure::forbidden('knowledge and procedures are changed by a curator here');
		}
		if (isset($fm['type']) && $fm['type'] !== ($was['type'] ?? null)) {
			throw Failure::invalidInput('the type of a page that exists cannot change');
		}

		// Changing a sensitive page, and changing what is sensitive in either
		// direction, needs memory.sensitive:write. Left out, the key keeps its
		// stored value: an update never downgrades a page by omission (SPEC §5.2.2).
		$stored = ($was['sensitivity'] ?? 'normal') === 'sensitive' ? 'sensitive' : 'normal';
		$wanted = $fm['sensitivity'] ?? $stored;
		if (($stored === 'sensitive' || $wanted !== $stored) && ! Grant::has(Grant::SENSITIVE_WRITE)) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a constant of this plugin, not output.
			throw Failure::forbidden('changing a sensitive page, or what is sensitive, needs another scope', [Grant::SENSITIVE_WRITE]);
		}
		if ($wanted === 'sensitive') {
			$fm['sensitivity'] = 'sensitive';
		}

		if ($expected !== null && $expected !== ($was['updated'] ?? null)) {
			throw Failure::conflict('the page changed since you read it');
		}

		// An update never moves a page by leaving the key out; a move needs the write right there too.
		$target = isset($fm['partition']) ? $this->partition($fm['partition']) : $termId;

		// Further partitions: left out, the stored list stays. A page that
		// moves to a partition its list names loses that name (SPEC §5.3, §7.3).
		$stored = AlsoIn::of($existing['kind'], $existing['id']);
		$links  = $this->alsoIn($fm['also_in'] ?? null, $target, $stored) ?? $stored;
		$links  = array_values(array_diff($links, [$target]));
		unset($fm['also_in']);
		AlsoIn::set($existing['kind'], $existing['id'], $links);

		global $wpdb;
		$title = self::title($fm, $path);
		if ($isRow) {
			$wpdb->update(MemoryRepository::memoryTable(), ['content' => $body, 'scope_id' => $target, 'pcp_extra' => null], ['id' => $existing['id']], ['%s', '%d', '%s'], ['%d']);
			$row = (new MemoryRepository())->get($existing['id'], [$target]);
			if ($row === null) {
				throw Failure::internal();
			}
			$via    = $row['via'] ?? null;
			$native = PageWriter::rowFrontmatter(
				$row + ['pcp_id' => (string) $was['id']],
				$this->principals->idFor((int) $row['agent_id']),
				$via !== null ? $this->principals->idFor((int) $via) : null,
				(string) Pages::partitionName($target),
				[]
			);
			$page = $this->page($fm, $native, $title, null, gmdate('Y-m-d\TH:i:s\Z'));
			$this->keepExtra('memory', $existing['id'], $page, $native);

			return self::answer($path, true, (string) $was['id'], (string) $page['updated']);
		}

		wp_update_post([
			'ID'           => $existing['id'],
			'post_content' => $body,
			'post_title'   => $title,
		]);
		if ($target !== $termId) {
			wp_set_object_terms($existing['id'], [$target], Scopes::TAXONOMY);
		}
		delete_post_meta($existing['id'], PageExtra::META);
		$after = (new Pages($this->userId, true))->find($existing['kind'], $existing['id']);
		if ($after === null) {
			throw Failure::internal();
		}
		$native = $after['frontmatter'];
		$page   = $this->page($fm, $native, $title, Lifecycle::stored($fm['lifecycle'] ?? null));
		// The review of an approved page stays as the brain recorded it.
		$page['review'] = $native['review'] ?? null;
		$page           = array_filter($page, static fn ($v): bool => $v !== null);
		unset($page['also_in'], $native['also_in']);
		$this->keepExtra('post', $existing['id'], $page, $native);
		clean_post_cache($existing['id']);

		return self::answer($path, true, (string) $was['id'], (string) $page['updated']);
	}

	// -----------------------------------------------------------------
	// Helpers
	// -----------------------------------------------------------------

	/**
	 * The frontmatter and the body of a call (SPEC §5.2.2): `frontmatter`
	 * as given, or the block the body starts with, never both.
	 *
	 * @param array<string, mixed> $args
	 * @return array{0:array<string, mixed>, 1:string}
	 */
	private static function input(array $args): array {
		$body = $args['body'] ?? null;
		if (! is_string($body)) {
			throw Failure::invalidInput('body is the page text');
		}
		if (strlen($body) > MemoryRepository::maxContentBytes()) {
			throw Failure::tooLarge('the page is larger than this server stores');
		}

		$given = array_key_exists('frontmatter', $args);
		$fm    = $given ? $args['frontmatter'] : [];
		if ($fm instanceof \stdClass) {
			$fm = (array) $fm;
		}
		if (! is_array($fm) || ($fm !== [] && array_is_list($fm))) {
			throw Failure::invalidInput('frontmatter is an object');
		}

		if (preg_match('/^---\r?\n/', $body) === 1) {
			if ($given) {
				throw Failure::invalidInput('give the frontmatter once: as frontmatter, or as the block the body starts with');
			}
			try {
				$parsed = PageFile::parse($body);
			} catch (\InvalidArgumentException $e) {
				throw Failure::invalidInput('the frontmatter block of the body cannot be read');
			}
			$fm   = $parsed['frontmatter'];
			$body = $parsed['body'];
		}

		return [self::checked($fm), $body];
	}

	/**
	 * The frontmatter a client may set, checked; server-stamped keys removed.
	 *
	 * @param array<string, mixed> $fm
	 * @return array<string, mixed>
	 */
	private static function checked(array $fm): array {
		foreach (self::STAMPED as $key) {
			unset($fm[$key]);
		}
		if (isset($fm['source'])) {
			$fm['source'] = is_array($fm['source']) ? array_intersect_key($fm['source'], array_flip(self::SOURCE_KEYS)) : [];
			if ($fm['source'] === []) {
				unset($fm['source']);
			}
		}

		$rules = [
			'title'       => static fn ($v): bool => is_string($v) && trim($v) !== '' && mb_strlen($v) <= 300,
			'type'        => static fn ($v): bool => in_array($v, self::TYPES, true),
			'sensitivity' => static fn ($v): bool => in_array($v, ['normal', 'sensitive'], true),
			'partition'   => static fn ($v): bool => is_string($v) && Names::isPartition($v),
			'lifecycle'   => static fn ($v): bool => in_array($v, ['active', 'stale', 'archived'], true),
			'importance'  => static fn ($v): bool => (is_int($v) || is_float($v)) && $v >= 0 && $v <= 1,
			'confidence'  => static fn ($v): bool => (is_int($v) || is_float($v)) && $v >= 0 && $v <= 1,
			'tags'        => static fn ($v): bool => is_array($v) && array_is_list($v) && array_filter($v, static fn ($t): bool => ! is_string($t) || $t === '') === [],
		];
		foreach ($rules as $key => $valid) {
			if (array_key_exists($key, $fm) && ! $valid($fm[$key])) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a constant of this plugin, not output.
				throw Failure::invalidInput('frontmatter.' . $key . ' is not valid');
			}
		}
		if (array_key_exists('also_in', $fm) && (! is_array($fm['also_in']) || ! array_is_list($fm['also_in']))) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a constant of this plugin, not output.
			throw Failure::invalidInput(self::ALSO_IN);
		}
		if (strlen((string) wp_json_encode($fm)) > 16384) {
			throw Failure::tooLarge('the frontmatter is larger than this server stores');
		}

		return $fm;
	}

	/**
	 * The page as it reads back: the client's keys on top of what the
	 * columns give, with the server's stamps.
	 *
	 * @param array<string, mixed> $fm
	 * @param array<string, mixed> $native
	 * @return array<string, mixed>
	 */
	private function page(array $fm, array $native, string $title, ?string $lifecycle, ?string $updated = null): array {
		$page = $fm + $native;

		foreach (['id', 'partition', 'recorded_at', 'type', 'review'] as $key) {
			if (array_key_exists($key, $native)) {
				$page[$key] = $native[$key];
			} else {
				unset($page[$key]);
			}
		}
		$page['title']   = $title;
		$page['updated'] = $updated ?? ($native['updated'] ?? $native['recorded_at'] ?? null);
		$page['source']  = (array) ($native['source'] ?? []) + (array) ($fm['source'] ?? []);
		if ($lifecycle !== null) {
			$page['lifecycle'] = $lifecycle;
		}
		if (! isset($fm['importance'])) {
			if (array_key_exists('importance', $native)) {
				$page['importance'] = $native['importance'];
			} else {
				unset($page['importance']);
			}
		}

		return array_filter($page, static fn ($v): bool => $v !== null);
	}

	/**
	 * The partition a new page goes to: the one named, or the writer's
	 * first. Either way one the writer may write to; an unknown name and
	 * one out of reach get the same answer.
	 *
	 * @param mixed $name
	 */
	private function partition($name): int {
		$writable = array_map('intval', $this->scopes->writeScopeIds($this->userId));
		$readable = (new Pages($this->userId))->readable();

		if ($name === null) {
			$mine = array_values(array_intersect(array_keys($readable), $writable));
			sort($mine);
			if ($mine === []) {
				throw Failure::forbidden('you cannot write to any partition');
			}

			return $mine[0];
		}

		$termId = (int) array_search($name, $readable, true);
		if ($termId <= 0 || ! in_array($termId, $writable, true)) {
			throw Failure::forbidden('you cannot write to that partition');
		}

		return $termId;
	}

	/**
	 * The further partitions a write asks for, as the list to store
	 * (SPEC §7.3 items 2 to 4); null when the write leaves the list as it is.
	 *
	 * @param mixed           $names  `also_in` of the call, or null when left out.
	 * @param array<int, int> $stored The stored list.
	 * @return array<int, int>|null
	 */
	private function alsoIn($names, int $owner, array $stored): ?array {
		if (! is_array($names)) {
			return null;
		}

		$readable = (new Pages($this->userId))->readable();
		$wanted   = [];
		foreach ($names as $name) {
			$termId = is_string($name) ? (int) array_search($name, $readable, true) : 0;
			// Not a partition, not one the caller reads, the owner, or twice: one answer for all (SPEC §5.3 item 5).
			if ($termId <= 0 || $termId === $owner || in_array($termId, $wanted, true)) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a constant of this plugin, not output.
				throw Failure::invalidInput(self::ALSO_IN);
			}
			$wanted[] = $termId;
		}

		// Only the names the caller can read are its to change: the others stay.
		$shown   = array_values(array_intersect($stored, array_keys($readable)));
		$added   = array_diff($wanted, $shown);
		$removed = array_diff($shown, $wanted);
		if ($added === [] && $removed === []) {
			return null;
		}

		if (! Grant::has(Grant::WRITE) || ! $this->scopes->canWrite($this->userId, $owner)) {
			throw Failure::forbidden('changing also_in needs the write right on the page\'s own partition');
		}
		foreach ($added as $termId) {
			if (! $this->scopes->canWrite($this->userId, $termId)) {
				throw Failure::forbidden('listing a page in a partition needs the write right there');
			}
		}
		Tools::touched('partition');

		$kept = array_values(array_unique(array_merge(array_diff($stored, array_keys($readable)), $wanted)));
		sort($kept);

		return $kept;
	}

	private function curator(): bool {
		return user_can($this->userId, Capabilities::CAP_APPROVE_KNOWLEDGE) && ! Capabilities::isPureAgent($this->userId);
	}

	/**
	 * @param array<string, mixed> $fm
	 */
	private static function title(array $fm, string $path): string {
		if (isset($fm['title'])) {
			return (string) $fm['title'];
		}
		$segments = explode('/', $path);

		return (string) end($segments);
	}

	/**
	 * @param array<string, mixed> $fm
	 */
	private static function importance(array $fm): ?int {
		return isset($fm['importance']) ? (int) round(((float) $fm['importance']) * 100) : null;
	}

	/**
	 * The page this brain holds at $path, ignoring case.
	 *
	 * @return array{kind:string, id:int, path:string}|null
	 */
	private static function existing(string $path): ?array {
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$rows = Db::getResults('SELECT object_kind, object_id, path FROM ' . PageIndex::table() . ' WHERE path_lower = %s LIMIT 1', [strtolower($path)]);

		return $rows === [] ? null : ['kind' => (string) $rows[0]['object_kind'], 'id' => (int) $rows[0]['object_id'], 'path' => (string) $rows[0]['path']];
	}

	private function relate(int $postId, int $termId): void {
		global $wpdb;

		$term = get_term($termId, Scopes::TAXONOMY);
		if ($term instanceof \WP_Term) {
			$wpdb->insert($wpdb->term_relationships, ['object_id' => $postId, 'term_taxonomy_id' => (int) $term->term_taxonomy_id, 'term_order' => 0], ['%d', '%d', '%d']);
		}
	}

	private static function pcpId(string $wanted): string {
		for ($n = 1; $n < 1000; $n++) {
			$id = $n === 1 ? $wanted : $wanted . '-' . $n;
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
			if (Db::getResults('SELECT 1 FROM ' . PageIndex::table() . ' WHERE pcp_id = %s LIMIT 1', [$id]) === []) {
				return $id;
			}
		}

		throw Failure::internal();
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function answer(string $path, bool $applied, string $id, string $updated): array {
		return [
			'path'          => $path,
			'applied'       => $applied,
			'id'            => $id,
			'updated'       => $updated,
			'review_state'  => $applied ? 'approved' : 'proposed',
			'revision'      => $applied ? null : $id,
			'target_exists' => false,
		];
	}
}
