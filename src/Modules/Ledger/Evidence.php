<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Ledger;

use AgentBrain\Core\Db;

/**
 * #1264: the evidence export. One archive with everything a third party
 * needs to check, without this brain, that a set of ledger entries was
 * recorded, sealed and timestamped as it says:
 *
 *   README.md          what the bundle is, what it shows and does not show,
 *                      and the commands to check it
 *   report.html        the same entries as a readable page (static, no
 *                      scripts, no outside resources)
 *   entries.json       each entry with its header, data (unless erased),
 *                      salt, hashes and Merkle audit path
 *   batches/<seq>.json the batch row: header, seal, times, brain signature
 *   batches/<seq>.tsr  the RFC 3161 TimeStampResp (DER)
 *   batches/<seq>.ots  the OpenTimestamps proof
 *   signoffs.json      passkey sign-offs that cover an included entry
 *   brain.json         the brain, plugin version and public key
 *   verify.py          an offline checker (Python 3, standard library)
 *   manifest.json      SHA-256 of every file above
 *   manifest.sig       the brain's Ed25519 signature over manifest.json
 *
 * Only sealed entries go in: an entry not yet in a batch has no
 * timestamp to show. The report says how many matched but were left out.
 */
final class Evidence {

	public const MAX_ENTRIES = 20000;

	public const SIGNOFF_EVENT = SignOff::EVENT;

	/**
	 * @param array<string, mixed> $filter user_id, post_id, memory_id, from, to, entry_ids
	 * @return array{path:string, name:string, entries:int, unsealed:int, sha256:string}
	 */
	public static function build(array $filter): array {
		$filter = self::normalizeFilter($filter);
		$rows   = self::matching($filter);

		$sealed   = array_values(array_filter($rows, static fn (array $r): bool => $r['batch_seq'] !== null));
		$unsealed = count($rows) - count($sealed);

		$staging = rtrim(get_temp_dir(), '/') . '/tomatio-evidence-' . bin2hex(random_bytes(8));
		if (! wp_mkdir_p($staging . '/batches')) {
			throw new \RuntimeException('Could not create the staging folder.');
		}

		try {
			[$entries, $batches] = self::entriesWithProofs($sealed);
			$signoffs            = self::signoffsFor(array_map(static fn (array $e): int => (int) $e['entry_id'], $entries));
			$users               = self::people($entries, $signoffs);
			$brain               = self::brainInfo();

			$files = [];
			foreach ($batches as $seq => $batch) {
				$files[ 'batches/' . $seq . '.json' ] = self::json(self::batchDoc($batch));
				if (! empty($batch['tsa_response'])) {
					$files[ 'batches/' . $seq . '.tsr' ] = (string) base64_decode((string) $batch['tsa_response'], true);
				}
				if (! empty($batch['ots_proof'])) {
					$files[ 'batches/' . $seq . '.ots' ] = (string) base64_decode((string) $batch['ots_proof'], true);
				}
			}

			$files['entries.json']  = self::json($entries);
			$files['signoffs.json'] = self::json($signoffs);
			$files['brain.json']    = self::json($brain);
			$files['report.html']   = EvidenceReport::render([
				'brain'     => $brain,
				'filter'    => $filter,
				'entries'   => $entries,
				'batches'   => array_map([self::class, 'batchDoc'], $batches),
				'signoffs'  => $signoffs,
				'users'     => $users,
				'unsealed'  => $unsealed,
				'generated' => gmdate('Y-m-d H:i:s'),
			]);
			$files['README.md']     = EvidenceReport::readme($brain, $filter, count($entries), $unsealed);
			$files['verify.py']     = (string) file_get_contents(__DIR__ . '/verify.py');

			ksort($files, SORT_STRING);
			$manifest = ['version' => 1, 'generated' => gmdate('Y-m-d\TH:i:s\Z'), 'files' => []];
			foreach ($files as $name => $bytes) {
				$manifest['files'][ $name ] = hash('sha256', $bytes);
			}
			$files['manifest.json'] = self::json($manifest);

			$signature = self::signManifest(hash('sha256', $files['manifest.json']));
			if ($signature !== null) {
				$files['manifest.sig'] = $signature;
			}

			foreach ($files as $name => $bytes) {
				if (file_put_contents($staging . '/' . $name, $bytes) === false) {
					throw new \RuntimeException('Could not write ' . $name . '.');
				}
			}

			$host    = (string) (wp_parse_url(home_url(), PHP_URL_HOST) ?: 'brain');
			$host    = preg_replace('/[^a-z0-9.-]/i', '-', $host) ?? 'brain';
			$useZip  = class_exists(\ZipArchive::class);
			$name    = 'tomatio-evidence-' . $host . '-' . gmdate('Ymd-His') . ($useZip ? '.zip' : '.tar');
			$archive = rtrim(get_temp_dir(), '/') . '/' . bin2hex(random_bytes(8)) . '-' . $name;

			self::pack($staging, array_keys($files), $archive, $useZip);
		} finally {
			self::removeTree($staging);
		}

		return [
			'path'     => $archive,
			'name'     => $name,
			'entries'  => count($entries),
			'unsealed' => $unsealed,
			'sha256'   => (string) hash_file('sha256', $archive),
		];
	}

	/**
	 * Link that downloads a bundle for $filter (EvidenceDownload checks who
	 * may).
	 *
	 * @param array<string, mixed> $filter
	 */
	public static function downloadUrl(array $filter): string {
		$args = ['action' => EvidenceDownload::ACTION];
		foreach (self::normalizeFilter($filter) as $key => $value) {
			if ($key === 'entry_ids') {
				continue;
			}
			if ($value !== null && $value !== '' && $value !== 0) {
				$args[ $key ] = (string) $value;
			}
		}

		return wp_nonce_url(add_query_arg($args, admin_url('admin-post.php')), EvidenceDownload::ACTION);
	}

	/**
	 * @param array<string, mixed> $filter
	 * @return array{user_id:int, post_id:int, memory_id:int, from:?string, to:?string, entry_ids:array<int, int>}
	 */
	public static function normalizeFilter(array $filter): array {
		$ids = is_array($filter['entry_ids'] ?? null) ? $filter['entry_ids'] : [];

		return [
			'user_id'   => max(0, (int) ($filter['user_id'] ?? 0)),
			'post_id'   => max(0, (int) ($filter['post_id'] ?? 0)),
			'memory_id' => max(0, (int) ($filter['memory_id'] ?? 0)),
			'from'      => self::day($filter['from'] ?? null),
			'to'        => self::day($filter['to'] ?? null),
			'entry_ids' => array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0))),
		];
	}

	/**
	 * @param mixed $value
	 */
	private static function day($value): ?string {
		if (! is_string($value) || trim($value) === '') {
			return null;
		}

		$time = strtotime(trim($value) . (strlen(trim($value)) === 10 ? ' 00:00:00 UTC' : ''));

		return $time === false ? null : gmdate('Y-m-d', $time);
	}

	/**
	 * @param array{user_id:int, post_id:int, memory_id:int, from:?string, to:?string, entry_ids:array<int, int>} $filter
	 * @return array<int, array<string, mixed>>
	 */
	private static function matching(array $filter): array {
		$where  = ['1=1'];
		$params = [];

		if ($filter['user_id'] > 0) {
			$where[]  = '( actor_id = %d OR via_id = %d )';
			$params[] = $filter['user_id'];
			$params[] = $filter['user_id'];
		}
		if ($filter['post_id'] > 0) {
			$where[]  = "( ( ref_type = 'post' AND ref_id = %d ) OR ( kind = 'content' AND object_id = %s ) )";
			$params[] = $filter['post_id'];
			$params[] = (string) $filter['post_id'];
		}
		if ($filter['memory_id'] > 0) {
			$where[]  = "( ref_type = 'memory' AND ref_id = %d )";
			$params[] = $filter['memory_id'];
		}
		if ($filter['from'] !== null) {
			$where[]  = 'ts >= %s';
			$params[] = $filter['from'] . ' 00:00:00';
		}
		if ($filter['to'] !== null) {
			$where[]  = 'ts <= %s';
			$params[] = $filter['to'] . ' 23:59:59.999';
		}
		if ($filter['entry_ids'] !== []) {
			$where[] = 'id IN (' . implode(', ', array_fill(0, count($filter['entry_ids']), '%d')) . ')';
			$params  = array_merge($params, $filter['entry_ids']);
		}
		$params[] = self::MAX_ENTRIES;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed fragments; Db::prepare() is the enforcement point.
		return Db::getResults(
			'SELECT * FROM ' . Repository::entries() . ' WHERE ' . implode(' AND ', $where) . ' ORDER BY id ASC LIMIT %d',
			$params
		);
		// phpcs:enable
	}

	/**
	 * The entries in the shape Proof::forEntry() gives, without the
	 * timestamp blobs (those go per batch), computing each batch's leaves
	 * once.
	 *
	 * @param array<int, array<string, mixed>> $rows sealed entries
	 * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>}
	 */
	private static function entriesWithProofs(array $rows): array {
		$entries = [];
		$batches = [];
		$leaves  = [];
		$index   = [];

		foreach ($rows as $row) {
			$seq = (int) $row['batch_seq'];
			if (! isset($batches[ $seq ])) {
				$batch = Repository::batch($seq);
				if ($batch === null) {
					continue;
				}
				$batches[ $seq ] = $batch;
				$leaves[ $seq ]  = [];
				$index[ $seq ]   = [];
				foreach (Repository::batchEntries($seq) as $i => $member) {
					$leaves[ $seq ][]                      = (string) $member['leaf_hash'];
					$index[ $seq ][ (int) $member['id'] ] = $i;
				}
			}

			$id = (int) $row['id'];
			if (! isset($index[ $seq ][ $id ])) {
				continue;
			}

			$header = json_decode((string) $row['header'], true);
			$header = is_array($header) ? $header : [];
			$at     = $index[ $seq ][ $id ];
			$path   = Merkle::proof($leaves[ $seq ], $at);
			$root   = (string) $batches[ $seq ]['merkle_root'];

			$entries[] = [
				'entry_id'     => $id,
				'header'       => $header,
				'data'         => $row['data'] !== null ? json_decode((string) $row['data'], true) : null,
				'data_json'    => $row['data'],
				'salt'         => $row['salt'],
				'erased'       => $row['data'] === null,
				'content_hash' => (string) $row['content_hash'],
				'leaf_input'   => Hashing::leafInput($header, (string) $row['content_hash']),
				'leaf_hash'    => (string) $row['leaf_hash'],
				'sealed'       => true,
				'merkle'       => [
					'index'     => $at,
					'tree_size' => count($leaves[ $seq ]),
					'path'      => $path,
					'root'      => $root,
					'verified'  => Merkle::verifyProof((string) $row['leaf_hash'], $at, count($leaves[ $seq ]), $path, $root),
				],
				'batch'        => [
					'seq'          => $seq,
					'header'       => (string) $batches[ $seq ]['header'],
					'seal'         => (string) $batches[ $seq ]['seal'],
					'sealed_at'    => (string) $batches[ $seq ]['sealed_at'],
					'tsa_url'      => $batches[ $seq ]['tsa_url'] ?? null,
					'tsa_time'     => $batches[ $seq ]['tsa_time'] ?? null,
					'ots_calendar' => $batches[ $seq ]['ots_calendar'] ?? null,
				],
			];
		}

		ksort($batches);

		return [$entries, $batches];
	}

	/**
	 * @param array<string, mixed> $batch
	 * @return array<string, mixed>
	 */
	public static function batchDoc(array $batch): array {
		return [
			'seq'             => (int) $batch['seq'],
			'header'          => (string) $batch['header'],
			'seal'            => (string) $batch['seal'],
			'prev_seal'       => (string) $batch['prev_seal'],
			'merkle_root'     => (string) $batch['merkle_root'],
			'entry_count'     => (int) $batch['entry_count'],
			'sealed_at'       => (string) $batch['sealed_at'],
			'tsa_url'         => $batch['tsa_url'] ?? null,
			'tsa_time'        => $batch['tsa_time'] ?? null,
			'ots_calendar'    => $batch['ots_calendar'] ?? null,
			'ots_upgraded_at' => $batch['ots_upgraded_at'] ?? null,
			'bitcoin_height'  => isset($batch['bitcoin_height']) ? (int) $batch['bitcoin_height'] : null,
			'brain_sig'       => $batch['brain_sig'] ?? null,
			'brain_key'       => $batch['brain_key'] ?? null,
			'has_tsr'         => ! empty($batch['tsa_response']),
			'has_ots'         => ! empty($batch['ots_proof']),
		];
	}

	/**
	 * Passkey sign-offs (kind signoff) that cover one of $entryIds.
	 *
	 * @param array<int, int> $entryIds
	 * @return array<int, array<string, mixed>>
	 */
	private static function signoffsFor(array $entryIds): array {
		if ($entryIds === []) {
			return [];
		}

		$wanted = array_flip($entryIds);
		$rows   = Db::getResults(
			'SELECT id, ts, actor_id, batch_seq, leaf_hash, data FROM ' . Repository::entries() . " WHERE kind = 'signoff' AND event = %s AND data IS NOT NULL ORDER BY id ASC",
			[self::SIGNOFF_EVENT]
		);

		$out = [];
		foreach ($rows as $row) {
			$data = json_decode((string) $row['data'], true);
			if (! is_array($data) || ! is_array($data['entries'] ?? null)) {
				continue;
			}
			$covers = array_values(array_filter(array_map('intval', $data['entries']), static fn (int $id): bool => isset($wanted[ $id ])));
			if ($covers === []) {
				continue;
			}
			$out[] = [
				'signoff_entry_id' => (int) $row['id'],
				'ts'               => (string) $row['ts'],
				'user_id'          => (int) ($data['user_id'] ?? $row['actor_id']),
				'batch_seq'        => $row['batch_seq'] !== null ? (int) $row['batch_seq'] : null,
				'covers'           => $covers,
				'data'             => $data,
			];
		}

		return $out;
	}

	/**
	 * Names of everyone named in the entries, for the report.
	 *
	 * @param array<int, array<string, mixed>> $entries
	 * @param array<int, array<string, mixed>> $signoffs
	 * @return array<int, array{name:string, fqdn:?string}>
	 */
	private static function people(array $entries, array $signoffs): array {
		$ids = [];
		foreach ($entries as $entry) {
			$ids[] = (int) ($entry['header']['actor'] ?? 0);
			$ids[] = (int) ($entry['header']['via'] ?? 0);
		}
		foreach ($signoffs as $signoff) {
			$ids[] = (int) $signoff['user_id'];
		}

		$out = [];
		foreach (array_unique(array_filter($ids)) as $id) {
			$user = get_userdata($id);
			$fqdn = get_user_meta($id, 'ab_agent_fqdn', true);
			$out[ $id ] = [
				'name' => $user instanceof \WP_User ? (string) $user->display_name : 'user ' . $id,
				'fqdn' => is_string($fqdn) && $fqdn !== '' ? $fqdn : null,
			];
		}

		return $out;
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function brainInfo(): array {
		$key = BrainKey::available() ? BrainKey::publicKeyHex() : '';

		return [
			'site'           => home_url('/'),
			'name'           => (string) get_bloginfo('name'),
			'plugin'         => 'TomaTío',
			'plugin_version' => defined('TOMATIO_VERSION') ? (string) TOMATIO_VERSION : null,
			'public_key'     => $key !== '' ? $key : null,
			'known_keys'     => BrainKey::available() ? BrainKey::knownKeys() : [],
			'key_alg'        => $key !== '' ? 'ed25519' : null,
			'exported_at'    => gmdate('Y-m-d\TH:i:s\Z'),
		];
	}

	/**
	 * The brain's Ed25519 signature over the manifest's SHA-256, base64,
	 * or null when the brain has no key to sign with.
	 */
	private static function signManifest(string $manifestSha256): ?string {
		if (! BrainKey::available()) {
			return null;
		}

		$signature = BrainKey::signEvidence($manifestSha256);

		return $signature !== '' ? $signature : null;
	}

	/**
	 * @param mixed $value
	 */
	private static function json($value): string {
		$json = wp_json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

		return is_string($json) ? $json . "\n" : "null\n";
	}

	/**
	 * @param array<int, string> $names
	 */
	private static function pack(string $staging, array $names, string $archive, bool $zip): void {
		if (! $zip) {
			\AgentBrain\Modules\Backup\TarWriter::createFromFiles($staging, $names, $archive);

			return;
		}

		$out = new \ZipArchive();
		if ($out->open($archive, \ZipArchive::CREATE | \ZipArchive::EXCL) !== true) {
			throw new \RuntimeException('Could not create the archive file.');
		}
		foreach ($names as $name) {
			$out->addFile($staging . '/' . $name, $name);
		}
		if (! $out->close()) {
			throw new \RuntimeException('Could not write the archive file.');
		}
	}

	private static function removeTree(string $dir): void {
		if (! is_dir($dir)) {
			return;
		}

		$items = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ($items as $item) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- temp staging files we wrote.
			$item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
		}
		rmdir($dir);
	}
}
