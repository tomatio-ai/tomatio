<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Portability;

/**
 * #1293: what a project export holds. A PCP partial export (SPEC 8.1
 * item 3, coverage "partial") of the partitions named here and nothing
 * else: one project's shared and reference scopes, and the private scope
 * of the person exporting. Pages, artifacts with everything of theirs,
 * handoffs, page store data and uploads outside them are not written;
 * context.json lists only these partitions (and default, which PCP needs,
 * with an empty access list when it is not one of them), the principals
 * their access lists and the written files name, and no agent proposals.
 * The audit log is empty and erasure receipts are left out, both declared
 * in omitted by category only, never with names or counts (SPEC 8.1
 * item 3).
 *
 * ExportBuilder sets the scope for the length of one build (with()); every
 * writer asks keeps() before it writes a record. With no scope set, a
 * full export, keeps() is always true, so full archives are unchanged.
 */
final class ExportScope {

	private static ?self $current = null;

	/** @var array<string, true> principal ids the written files name */
	private array $named = [];

	/**
	 * @param string              $project    The project's slug.
	 * @param array<string, true> $partitions Partition names the archive holds.
	 * @param int                 $requester  Who exports (0 for WP-CLI without --user).
	 */
	public function __construct(private string $project, private array $partitions, private int $requester) {
	}

	public static function current(): ?self {
		return self::$current;
	}

	/**
	 * Runs $build with $scope set, and always clears it.
	 *
	 * @template T
	 * @param callable(): T $build
	 * @return T
	 */
	public static function with(?self $scope, callable $build) {
		$previous      = self::$current;
		self::$current = $scope;
		try {
			return $build();
		} finally {
			self::$current = $previous;
		}
	}

	/** Whether the running export writes records of this partition. */
	public static function keeps(string $partition): bool {
		return self::$current === null || isset(self::$current->partitions[$partition]);
	}

	/** keeps() for a scope term id; a term that is gone is the default partition. */
	public static function keepsScope(int $termId): bool {
		if (self::$current === null) {
			return true;
		}
		$name = $termId > 0 ? (Partitions::nameFor($termId) ?? Partitions::assign($termId, true)) : null;

		return self::keeps($name ?? Partitions::DEFAULT_NAME);
	}

	/** Notes a principal id a written file names, so context.json lists it. */
	public static function name(?string $principal): void {
		if ($principal !== null && self::$current !== null) {
			self::$current->named[$principal] = true;
		}
	}

	public function project(): string {
		return $this->project;
	}

	public function requester(): int {
		return $this->requester;
	}

	/** @return array<int, string> */
	public function partitions(): array {
		$names = array_map('strval', array_keys($this->partitions));
		sort($names, SORT_STRING);

		return $names;
	}

	public function names(string $principal): bool {
		return isset($this->named[$principal]);
	}

	/**
	 * The manifest's omitted entries: categories only (SPEC 8.1 item 3).
	 *
	 * @return array<int, array{what:string, reason:string, detail?:string}>
	 */
	public function omitted(): array {
		return [
			[
				'what'   => 'memory and extension data outside the project',
				'reason' => 'not_authorized',
				'detail' => 'A project export: it holds one project\'s scopes and the exporter\'s own private scope.',
			],
			['what' => 'audit', 'reason' => 'not_authorized'],
			['what' => 'erasures', 'reason' => 'not_authorized'],
		];
	}
}
