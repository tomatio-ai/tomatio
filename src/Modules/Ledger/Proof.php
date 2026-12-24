<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Ledger;

/**
 * #1262: everything needed to show one entry is in the ledger, sealed at
 * a time and timestamped outside the brain, without revealing any other
 * entry: the entry's header and content (or only its content hash, when
 * erased), its leaf hash, the Merkle audit path to its batch root, the
 * batch header and seal, and both timestamp proofs.
 *
 * To check it by hand: SHA-256 of
 *   "tomatio-ledger-content-v1\0" || salt || data   gives content_hash,
 *   0x00 || leaf_input                              gives leaf_hash,
 * the audit path (RFC 9162 section 2.1.3.2) gives the batch root,
 *   0x02 || batch_header                            gives the seal, and
 * `openssl ts -verify -digest <seal> -in tsa.tsr -CAfile <TSA chain>` and
 * `ots verify -d <seal> seal.ots` check the two timestamps.
 */
final class Proof {

	/**
	 * @return array<string, mixed>|null null when there is no such entry
	 */
	public static function forEntry(int $entryId): ?array {
		$entry = Repository::entry($entryId);
		if ($entry === null) {
			return null;
		}

		$header = json_decode((string) $entry['header'], true);
		$header = is_array($header) ? $header : [];
		$out    = [
			'entry_id'     => $entryId,
			'header'       => $header,
			'data'         => $entry['data'] !== null ? json_decode((string) $entry['data'], true) : null,
			'data_json'    => $entry['data'],
			'salt'         => $entry['salt'],
			'erased'       => $entry['data'] === null,
			'content_hash' => (string) $entry['content_hash'],
			'leaf_input'   => Hashing::leafInput($header, (string) $entry['content_hash']),
			'leaf_hash'    => (string) $entry['leaf_hash'],
			'sealed'       => false,
		];

		if ($entry['batch_seq'] === null) {
			return $out;
		}

		$seq   = (int) $entry['batch_seq'];
		$batch = Repository::batch($seq);
		if ($batch === null) {
			return $out;
		}

		$leaves = [];
		$index  = -1;
		foreach (Repository::batchEntries($seq) as $i => $row) {
			$leaves[] = (string) $row['leaf_hash'];
			if ((int) $row['id'] === $entryId) {
				$index = $i;
			}
		}
		if ($index < 0) {
			return $out;
		}

		$path = Merkle::proof($leaves, $index);
		$root = (string) $batch['merkle_root'];

		$out['sealed'] = true;
		$out['merkle'] = [
			'index'     => $index,
			'tree_size' => count($leaves),
			'path'      => $path,
			'root'      => $root,
			'verified'  => Merkle::verifyProof((string) $entry['leaf_hash'], $index, count($leaves), $path, $root),
		];
		$out['batch']  = [
			'seq'          => $seq,
			'header'       => (string) $batch['header'],
			'seal'         => (string) $batch['seal'],
			'sealed_at'    => (string) $batch['sealed_at'],
			'tsa_url'      => $batch['tsa_url'],
			'tsa_time'     => $batch['tsa_time'],
			'tsa_response' => $batch['tsa_response'],
			'ots_calendar' => $batch['ots_calendar'],
			'ots_proof'    => $batch['ots_proof'],
		];

		return $out;
	}
}
