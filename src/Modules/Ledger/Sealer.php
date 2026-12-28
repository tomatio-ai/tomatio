<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Ledger;

use AgentBrain\Core\Db;

/**
 * #1262: seals open entries into batches. A batch's seal covers the Merkle
 * root of its entries' leaf hashes and the previous batch's seal
 * (Hashing::seal()), so after sealing no entry can be changed, added or
 * removed without breaking every seal after it, and the timestamps on
 * those seals (Anchorer) show the break to anyone outside the brain.
 *
 * Runs from cron (Cron, every ten minutes) and from `wp tomatio ledger
 * seal`. One run at a time: a lock option, added atomically, taken over
 * when older than LOCK_TTL.
 */
final class Sealer {

	public const LOCK_OPTION = 'ab_ledger_seal_lock';

	public const LOCK_TTL = 300;

	public const MAX_BATCH = 5000;

	public const MAX_BATCHES_PER_RUN = 10;

	/**
	 * @return array<int, int> sequence numbers of the batches sealed
	 */
	public static function run(): array {
		if (! self::lock()) {
			return [];
		}

		$sealed = [];
		try {
			for ($i = 0; $i < self::MAX_BATCHES_PER_RUN; $i++) {
				$id = self::sealOne();
				if ($id === 0) {
					break;
				}
				$sealed[] = $id;
			}
		} finally {
			delete_option(self::LOCK_OPTION);
		}

		return $sealed;
	}

	/**
	 * Seals the next batch. Entries are first marked with the batch's
	 * sequence number and only then is the batch row written, so a run
	 * cut short in between leaves marked entries that the next run seals
	 * under that same number instead of a batch that does not verify.
	 */
	private static function sealOne(): int {
		global $wpdb;

		$last = Repository::lastBatch();
		$seq  = $last !== null ? (int) $last['seq'] + 1 : 1;

		$rows = Repository::batchEntries($seq);
		if ($rows === []) {
			$open = Repository::unsealed(self::MAX_BATCH);
			if ($open === []) {
				return 0;
			}

			$ids = array_map(static fn (array $r): int => (int) $r['id'], $open);
			foreach (array_chunk($ids, 500) as $chunk) {
				$in = implode(', ', array_fill(0, count($chunk), '%d'));
				// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point.
				$wpdb->query(Db::prepare(
					'UPDATE ' . Repository::entries() . " SET batch_seq = %d WHERE batch_seq IS NULL AND id IN ({$in})",
					array_merge([$seq], $chunk)
				));
				// phpcs:enable
			}

			$rows = Repository::batchEntries($seq);
			if ($rows === []) {
				return 0;
			}
		}

		$ids    = array_map(static fn (array $r): int => (int) $r['id'], $rows);
		$leaves = array_map(static fn (array $r): string => (string) $r['leaf_hash'], $rows);

		[, $sealedAt] = Recorder::now();
		$header       = self::header(
			$seq,
			$last !== null ? (string) $last['seal'] : Hashing::GENESIS,
			Merkle::root($leaves),
			count($ids),
			$ids[0],
			$ids[count($ids) - 1],
			$sealedAt
		);
		$seal = Hashing::seal($header);

		$stored = $wpdb->insert(
			Repository::batches(),
			[
				'seq'            => $seq,
				'sealed_at'      => $sealedAt,
				'first_entry_id' => $header['first'],
				'last_entry_id'  => $header['last'],
				'entry_count'    => $header['count'],
				'merkle_root'    => $header['root'],
				'prev_seal'      => $header['prev'],
				'seal'           => $seal,
				'header'         => Canonical::encode($header),
				'brain_key'      => BrainKey::available() ? BrainKey::publicKeyHex() : null,
				'brain_sig'      => BrainKey::available() ? BrainKey::sign($seal) : null,
			],
			['%d', '%s', '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s']
		);

		return ($stored === false || (int) $stored < 1) ? 0 : $seq;
	}

	/**
	 * The batch header the seal is taken over. `sealed_at` is the
	 * DATETIME(3) string as stored.
	 *
	 * @return array{v:int, seq:int, prev:string, root:string, count:int, first:int, last:int, sealed_at:string}
	 */
	public static function header(int $seq, string $prev, string $root, int $count, int $first, int $last, string $sealedAt): array {
		return [
			'v'         => Hashing::VERSION,
			'seq'       => $seq,
			'prev'      => $prev,
			'root'      => $root,
			'count'     => $count,
			'first'     => $first,
			'last'      => $last,
			'sealed_at' => $sealedAt,
		];
	}

	private static function lock(): bool {
		if (add_option(self::LOCK_OPTION, (string) time(), '', false)) {
			return true;
		}

		$held = (int) get_option(self::LOCK_OPTION, 0);
		if ($held > 0 && time() - $held < self::LOCK_TTL) {
			return false;
		}

		delete_option(self::LOCK_OPTION);

		return (bool) add_option(self::LOCK_OPTION, (string) time(), '', false);
	}
}
