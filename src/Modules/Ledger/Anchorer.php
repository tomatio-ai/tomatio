<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Ledger;

use AgentBrain\Core\Hooks;

/**
 * #1262: gets each sealed batch timestamped outside the brain: an RFC 3161
 * token from a timestamp authority and an OpenTimestamps proof (Bitcoin).
 * Either one alone shows the seal existed by then; both together do not
 * depend on any single company. A batch counts as anchored once it has
 * both; until then each run retries what is missing, up to MAX_ATTEMPTS.
 *
 * Off by default: on only when the option `ab_ledger_anchoring` is '1'
 * (Settings > Ledger) or the filter `tomatio/ledger_anchoring_enabled`
 * says true, so an upgrade never starts calling outside services on its
 * own. Only the 32-byte seal leaves the brain.
 */
final class Anchorer {

	public const OPTION_ENABLED = 'ab_ledger_anchoring';

	public const MAX_ATTEMPTS = 24;

	public const PER_RUN = 10;

	public static function enabled(): bool {
		$option = function_exists('get_option') ? get_option(self::OPTION_ENABLED, '0') : '0';

		return (bool) Hooks::filter('ledger_anchoring_enabled', (string) $option === '1');
	}

	/**
	 * @return array{anchored:int, failed:int}
	 */
	public static function run(): array {
		$done = ['anchored' => 0, 'failed' => 0];
		if (! self::enabled()) {
			return $done;
		}

		foreach (Repository::unanchored(self::MAX_ATTEMPTS, self::PER_RUN) as $batch) {
			if (self::anchor($batch)) {
				$done['anchored']++;
			} else {
				$done['failed']++;
			}
		}

		return $done;
	}

	/**
	 * @param array<string, mixed> $batch
	 */
	public static function anchor(array $batch): bool {
		global $wpdb;

		$seal    = (string) $batch['seal'];
		$update  = [];
		$errors  = [];
		$haveTsa = ! empty($batch['tsa_response']);
		$haveOts = ! empty($batch['ots_proof']);

		if (! $haveTsa) {
			$tsa = Tsa::stampRfc3161($seal);
			if ($tsa['ok']) {
				$update['tsa_url']      = (string) $tsa['url'];
				$update['tsa_response'] = base64_encode((string) $tsa['response']);
				$update['tsa_time']     = $tsa['gen_time'];
				$haveTsa                = true;
			} else {
				$errors[] = 'RFC 3161: ' . $tsa['error'];
			}
		}

		if (! $haveOts) {
			$ots = Tsa::stampOpenTimestamps($seal);
			if ($ots['ok']) {
				$update['ots_calendar'] = (string) $ots['url'];
				$update['ots_proof']    = base64_encode((string) $ots['file']);
				$haveOts                = true;
			} else {
				$errors[] = 'OpenTimestamps: ' . $ots['error'];
			}
		}

		$update['anchor_attempts'] = (int) $batch['anchor_attempts'] + 1;
		$update['anchor_error']    = $errors === [] ? null : substr(implode(' | ', $errors), 0, 2000);
		if ($haveTsa && $haveOts) {
			[, $update['anchored_at']] = Recorder::now();
		}

		$wpdb->update(Repository::batches(), $update, ['id' => (int) $batch['id']]);

		return $haveTsa && $haveOts;
	}
}
