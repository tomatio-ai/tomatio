<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Ledger;

/**
 * #1262: `wp tomatio ledger` — the tamper-evident record of who did and
 * decided what.
 */
final class Cli {

	/**
	 * Shows how many entries and batches there are and how many are
	 * timestamped.
	 *
	 * ## EXAMPLES
	 *
	 *     wp tomatio ledger status
	 *
	 * @param array<int, string>    $args
	 * @param array<string, string> $assocArgs
	 */
	public function status(array $args, array $assocArgs): void {
		unset($args, $assocArgs);

		$counts = Repository::batchCounts();
		$last   = Repository::lastBatch();

		\WP_CLI::line(sprintf('Entries: %d (%d not sealed yet)', Repository::countEntries(), Repository::countUnsealed()));
		\WP_CLI::line(sprintf('Batches: %d, %d fully timestamped (RFC 3161: %d, OpenTimestamps: %d)', $counts['batches'], $counts['anchored'], $counts['tsa'], $counts['ots']));
		\WP_CLI::line(sprintf('Recording: %s, timestamping: %s', Recorder::enabled() ? 'on' : 'off', Anchorer::enabled() ? 'on' : 'off'));
		\WP_CLI::line(BrainKey::available() ? 'Brain key: ' . BrainKey::publicKeyHex() : 'Brain key: none (libsodium is missing, seals are not signed)');
		if ($last !== null) {
			\WP_CLI::line(sprintf('Latest seal: batch %d, %s, sealed %s UTC', (int) $last['seq'], (string) $last['seal'], (string) $last['sealed_at']));
		}
	}

	/**
	 * Redoes every hash and reports the first break.
	 *
	 * ## OPTIONS
	 *
	 * [--from=<seq>]
	 * : Start at this batch (default 1).
	 *
	 * [--format=<format>]
	 * : table or json.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array<int, string>    $args
	 * @param array<string, string> $assocArgs
	 */
	public function verify(array $args, array $assocArgs): void {
		unset($args);

		$report = Verifier::run(max(1, (int) ($assocArgs['from'] ?? 1)));

		if (($assocArgs['format'] ?? 'table') === 'json') {
			\WP_CLI::line((string) wp_json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
		} else {
			\WP_CLI::line(sprintf('Batches %d (%d signed by the brain), entries %d (%d erased, %d not sealed yet), RFC 3161 tokens %d, OpenTimestamps proofs %d (%d in Bitcoin)', $report['batches'], $report['signed'], $report['entries'], $report['erased'], $report['unsealed'], $report['tsa'], $report['ots'], $report['bitcoin']));
			if ($report['last_seal'] !== null) {
				\WP_CLI::line('Latest seal: ' . $report['last_seal']);
			}
			foreach ($report['warnings'] as $warning) {
				\WP_CLI::warning($warning);
			}
			foreach ($report['problems'] as $problem) {
				\WP_CLI::line('PROBLEM: ' . $problem);
			}
		}

		if ($report['ok']) {
			\WP_CLI::success('The ledger verifies.');
		} else {
			\WP_CLI::error(sprintf('The ledger does not verify: %d problems.', count($report['problems'])));
		}
	}

	/**
	 * Prints the inclusion proof of one entry as JSON.
	 *
	 * ## OPTIONS
	 *
	 * <entry>
	 * : The entry id.
	 *
	 * @param array<int, string>    $args
	 * @param array<string, string> $assocArgs
	 */
	public function proof(array $args, array $assocArgs): void {
		unset($assocArgs);

		$proof = Proof::forEntry((int) ($args[0] ?? 0));
		if ($proof === null) {
			\WP_CLI::error('No such entry.');
		}

		\WP_CLI::line((string) wp_json_encode($proof, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
	}

	/**
	 * Seals the open entries and timestamps new batches now, instead of
	 * waiting for cron.
	 *
	 * @param array<int, string>    $args
	 * @param array<string, string> $assocArgs
	 */
	public function seal(array $args, array $assocArgs): void {
		unset($args, $assocArgs);

		$run = Cron::run();
		\WP_CLI::success(sprintf('Sealed %d batches; %d timestamped, %d still waiting; %d OpenTimestamps proofs now in Bitcoin.', count($run['sealed']), $run['anchored'], $run['failed'], $run['upgraded']));
	}

	/**
	 * Builds an evidence bundle: the entries, their proofs, the timestamps,
	 * a readable report and verify.py, in one zip (tar without ZipArchive).
	 *
	 * ## OPTIONS
	 *
	 * [--user=<id>]
	 * : Only what this person or their agents did.
	 *
	 * [--post=<id>]
	 * : Only entries about this post (a document, a knowledge page).
	 *
	 * [--memory=<id>]
	 * : Only entries about this memory.
	 *
	 * [--from=<date>]
	 * : First day, YYYY-MM-DD (UTC).
	 *
	 * [--to=<date>]
	 * : Last day, YYYY-MM-DD (UTC).
	 *
	 * [--out=<path>]
	 * : Where to write the bundle. Defaults to the temp folder.
	 *
	 * @param array<int, string>    $args
	 * @param array<string, string> $assocArgs
	 */
	public function export(array $args, array $assocArgs): void {
		unset($args);

		try {
			$bundle = Evidence::build(
				[
					'user_id'   => (int) ($assocArgs['user'] ?? 0),
					'post_id'   => (int) ($assocArgs['post'] ?? 0),
					'memory_id' => (int) ($assocArgs['memory'] ?? 0),
					'from'      => (string) ($assocArgs['from'] ?? ''),
					'to'        => (string) ($assocArgs['to'] ?? ''),
				]
			);
		} catch (\Throwable $e) {
			\WP_CLI::error('Could not build the bundle: ' . $e->getMessage());
		}

		$path = $bundle['path'];
		$out  = (string) ($assocArgs['out'] ?? '');
		if ($out !== '') {
			if (is_dir($out)) {
				$out = rtrim($out, '/') . '/' . $bundle['name'];
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- a CLI move of our own temp file.
			if (! @rename($path, $out) && ! (@copy($path, $out) && @unlink($path))) {
				\WP_CLI::error('Could not write ' . $out . '; the bundle is at ' . $path);
			}
			$path = $out;
		}

		\WP_CLI::line('Bundle: ' . $path);
		\WP_CLI::line(sprintf('Entries: %d (%d more matched but are not sealed yet)', $bundle['entries'], $bundle['unsealed']));
		\WP_CLI::line('SHA-256: ' . $bundle['sha256']);
		\WP_CLI::success('Unpack it and run: python3 verify.py');
	}
}
