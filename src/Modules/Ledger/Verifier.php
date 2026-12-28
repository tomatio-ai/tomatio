<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Ledger;

/**
 * #1262: redoes every hash in the ledger and says where the first break
 * is. Checks, per batch in sequence order:
 *
 *  - the sequence has no gap and each batch names the previous seal;
 *  - every entry's content hash (when its data was not erased), leaf hash
 *    and query columns match what it holds;
 *  - the entry count, range and Merkle root match the batch header, and
 *    the seal matches the header;
 *  - the RFC 3161 token stamps this seal, and its time is close to the
 *    sealing time (a token got long after the fact would show
 *    backdating);
 *  - the OpenTimestamps file commits to this seal.
 *
 * What this cannot check on its own: the TSA's signature on its token
 * (`openssl ts -verify`) and the Bitcoin attestation (`ots verify`). Both
 * need nothing from this brain; the evidence export (a later issue) hands
 * over what they need. And a chain verifies just as well when its newest
 * batches were deleted: hold on to a recent seal outside the brain to rule
 * that out.
 */
final class Verifier {

	/** How long after sealing a timestamp token may be dated before it is flagged. */
	public const MAX_ANCHOR_DELAY = DAY_IN_SECONDS;

	/**
	 * @return array{ok:bool, batches:int, entries:int, erased:int, unsealed:int, tsa:int, ots:int, bitcoin:int, signed:int, last_seal:?string, problems:array<int, string>, warnings:array<int, string>}
	 */
	public static function run(int $fromSeq = 1, int $maxBatches = PHP_INT_MAX): array {
		$report = [
			'ok'        => true,
			'batches'   => 0,
			'entries'   => 0,
			'erased'    => 0,
			'unsealed'  => 0,
			'tsa'       => 0,
			'ots'       => 0,
			'bitcoin'   => 0,
			'signed'    => 0,
			'last_seal' => null,
			'problems'  => [],
			'warnings'  => [],
		];

		$fromSeq  = max(1, $fromSeq);
		$expected = $fromSeq;
		$prevSeal = null;
		if ($fromSeq > 1) {
			$before   = Repository::batch($fromSeq - 1);
			$prevSeal = $before !== null ? (string) $before['seal'] : null;
		} else {
			$prevSeal = Hashing::GENESIS;
		}

		$seen = 0;
		while ($seen < $maxBatches) {
			$page = Repository::batchesFrom($expected, min(100, $maxBatches - $seen));
			if ($page === []) {
				break;
			}

			foreach ($page as $batch) {
				$seq = (int) $batch['seq'];
				if ($seq !== $expected) {
					$report['problems'][] = sprintf('Batch %d is missing (the next one is %d).', $expected, $seq);
				}

				self::checkBatch($batch, $prevSeal, $report);
				$prevSeal            = (string) $batch['seal'];
				$report['last_seal'] = $prevSeal;
				$expected            = $seq + 1;
				$seen++;
				$report['batches']++;
			}
		}

		if ($maxBatches === PHP_INT_MAX) {
			foreach (Repository::batchEntries($expected) as $orphan) {
				self::checkEntry($orphan, $report);
			}
			$report['unsealed'] = Repository::countUnsealed();
		}

		$report['ok'] = $report['problems'] === [];

		return $report;
	}

	/**
	 * @param array<string, mixed> $batch
	 * @param array<string, mixed> $report
	 * @param-out array<string, mixed> $report
	 */
	private static function checkBatch(array $batch, ?string $prevSeal, array &$report): void {
		$seq    = (int) $batch['seq'];
		$header = json_decode((string) $batch['header'], true);

		if (! is_array($header)) {
			$report['problems'][] = sprintf('Batch %d: its header is not readable.', $seq);

			return;
		}

		if (! hash_equals(Hashing::seal($header), (string) $batch['seal'])) {
			$report['problems'][] = sprintf('Batch %d: the seal does not match its header.', $seq);
		}

		$columns = [
			'seq'       => (int) $batch['seq'],
			'prev'      => (string) $batch['prev_seal'],
			'root'      => (string) $batch['merkle_root'],
			'count'     => (int) $batch['entry_count'],
			'first'     => (int) $batch['first_entry_id'],
			'last'      => (int) $batch['last_entry_id'],
			'sealed_at' => (string) $batch['sealed_at'],
		];
		foreach ($columns as $key => $value) {
			if (($header[$key] ?? null) !== $value) {
				$report['problems'][] = sprintf('Batch %d: %s differs from its sealed header.', $seq, $key);
			}
		}

		if ($prevSeal !== null && ! hash_equals($prevSeal, (string) ($header['prev'] ?? ''))) {
			$report['problems'][] = sprintf('Batch %d: it does not follow the previous seal (the chain is broken here).', $seq);
		}

		$entries = Repository::batchEntries($seq);
		$leaves  = [];
		foreach ($entries as $entry) {
			$leaves[] = self::checkEntry($entry, $report);
		}

		if (count($entries) !== (int) ($header['count'] ?? -1)) {
			$report['problems'][] = sprintf('Batch %d: it holds %d entries, its seal says %d.', $seq, count($entries), (int) ($header['count'] ?? -1));
		}
		if ($entries !== [] && ((int) $entries[0]['id'] !== (int) ($header['first'] ?? -1) || (int) $entries[count($entries) - 1]['id'] !== (int) ($header['last'] ?? -1))) {
			$report['problems'][] = sprintf('Batch %d: its first or last entry is not the one sealed.', $seq);
		}
		if ($leaves === [] || ! hash_equals(Merkle::root($leaves), (string) ($header['root'] ?? ''))) {
			$report['problems'][] = sprintf('Batch %d: its entries do not add up to the sealed Merkle root.', $seq);
		}

		self::checkAnchors($batch, $report);
	}

	/**
	 * @param array<string, mixed> $batch
	 * @param array<string, mixed> $report
	 * @param-out array<string, mixed> $report
	 */
	private static function checkAnchors(array $batch, array &$report): void {
		$seq  = (int) $batch['seq'];
		$seal = (string) $batch['seal'];

		if (! empty($batch['tsa_response'])) {
			$der = base64_decode((string) $batch['tsa_response'], true);
			try {
				$read = Der::readTimeStampResponse($der === false ? '' : $der);
				if ($read['imprint'] === null || ! hash_equals($seal, $read['imprint'])) {
					$report['problems'][] = sprintf('Batch %d: its RFC 3161 token stamps another hash.', $seq);
				} else {
					$report['tsa']++;
					$tokenTime = $read['gen_time'] !== null ? strtotime($read['gen_time'] . ' UTC') : false;
					$sealTime  = strtotime(substr((string) $batch['sealed_at'], 0, 19) . ' UTC');
					if ($tokenTime !== false && $sealTime !== false && ($tokenTime - $sealTime > self::MAX_ANCHOR_DELAY || $sealTime - $tokenTime > 300)) {
						$report['warnings'][] = sprintf('Batch %d: sealed %s but timestamped %s.', $seq, (string) $batch['sealed_at'], (string) $read['gen_time']);
					}
				}
			} catch (\UnexpectedValueException $e) {
				$report['problems'][] = sprintf('Batch %d: its RFC 3161 token is not readable (%s).', $seq, $e->getMessage());
			}
		}

		if (! empty($batch['ots_proof'])) {
			$file = base64_decode((string) $batch['ots_proof'], true);
			$digest = $file === false ? null : OpenTimestamps::digestOf($file);
			if ($digest === null || ! hash_equals($seal, $digest)) {
				$report['problems'][] = sprintf('Batch %d: its OpenTimestamps proof is for another hash.', $seq);
			} else {
				$report['ots']++;
			}
		}

		if (! empty($batch['bitcoin_height'])) {
			$report['bitcoin']++;
		}

		if (! empty($batch['brain_sig'])) {
			$key = (string) ($batch['brain_key'] ?? '');
			if (! BrainKey::available()) {
				$report['warnings'][] = sprintf('Batch %d: its brain signature is not checked here (no libsodium).', $seq);
			} elseif (! BrainKey::verify($seal, (string) $batch['brain_sig'], $key)) {
				$report['problems'][] = sprintf('Batch %d: its brain signature does not match its seal.', $seq);
			} else {
				$report['signed']++;
				if (! in_array($key, BrainKey::knownKeys(), true)) {
					$report['warnings'][] = sprintf('Batch %d: signed by a key this brain does not hold (%s).', $seq, substr($key, 0, 16));
				}
			}
		}

		if (empty($batch['anchored_at']) && ! empty($batch['anchor_error'])) {
			$report['warnings'][] = sprintf('Batch %d: not fully timestamped yet (%s).', $seq, (string) $batch['anchor_error']);
		}
	}

	/**
	 * Checks one entry and returns the leaf hash it should have (its
	 * recomputed one when it can be recomputed).
	 *
	 * @param array<string, mixed> $entry
	 * @param array<string, mixed> $report
	 * @param-out array<string, mixed> $report
	 */
	private static function checkEntry(array $entry, array &$report): string {
		$id = (int) $entry['id'];
		$report['entries']++;

		$header = json_decode((string) $entry['header'], true);
		if (! is_array($header)) {
			$report['problems'][] = sprintf('Entry %d: its header is not readable.', $id);

			return (string) $entry['leaf_hash'];
		}

		$content = (string) $entry['content_hash'];
		if ($entry['salt'] !== null && $entry['data'] !== null) {
			if (! Hashing::isHash((string) $entry['salt']) || ! hash_equals(Hashing::contentOfJson((string) $entry['salt'], (string) $entry['data']), $content)) {
				$report['problems'][] = sprintf('Entry %d: its content does not match its content hash.', $id);
			}
		} else {
			$report['erased']++;
		}

		$leaf = Hashing::leaf($header, $content);
		if (! hash_equals($leaf, (string) $entry['leaf_hash'])) {
			$report['problems'][] = sprintf('Entry %d: its leaf hash does not match what it holds.', $id);
		}

		$columns = [
			'kind'        => (string) $entry['kind'],
			'event'       => (string) $entry['event'],
			'actor'       => (int) $entry['actor_id'],
			'via'         => (int) $entry['via_id'],
			'object_type' => (string) $entry['object_type'],
			'object_id'   => (string) $entry['object_id'],
		];
		foreach ($columns as $key => $value) {
			if (($header[$key] ?? null) !== $value) {
				$report['problems'][] = sprintf('Entry %d: %s differs from its hashed header.', $id, $key);
			}
		}
		if (substr((string) $entry['ts'], 0, 19) !== str_replace('T', ' ', substr((string) ($header['ts'] ?? ''), 0, 19))) {
			$report['problems'][] = sprintf('Entry %d: its time differs from its hashed header.', $id);
		}

		return $leaf;
	}
}
