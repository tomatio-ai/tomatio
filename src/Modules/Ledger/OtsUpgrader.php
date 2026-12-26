<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Ledger;

use AgentBrain\Core\Db;
use AgentBrain\Core\Hooks;

/**
 * #1264: completes OpenTimestamps proofs. A calendar's first answer is
 * pending: it commits to the seal but waits for a Bitcoin block. A few
 * hours later the calendar can hand over the path to that block. This job
 * asks for it (GET <calendar>/timestamp/<message>), grafts it onto the
 * stored proof (as `ots upgrade` does) and records the block height, so
 * an evidence bundle needs no network call to the calendar.
 *
 * It asks only calendars with an https address on opentimestamps.org or
 * one of the configured calendars, through wp_safe_remote_get, at most
 * once an hour per batch, from two hours after sealing, for up to 30 days.
 */
final class OtsUpgrader {

	public const WAIT = 2 * HOUR_IN_SECONDS;

	public const GIVE_UP = 30 * DAY_IN_SECONDS;

	public const PER_RUN = 20;

	/**
	 * @param int|null $now Unix time to run as (tests); default now.
	 * @return array{upgraded:int, pending:int}
	 */
	public static function run(?int $now = null): array {
		$done = ['upgraded' => 0, 'pending' => 0];
		if (! Anchorer::enabled()) {
			return $done;
		}

		$now   = $now ?? time();
		$rows  = Db::getResults(
			'SELECT * FROM ' . Repository::batches()
			. ' WHERE ots_proof IS NOT NULL AND bitcoin_height IS NULL AND sealed_at < %s AND sealed_at > %s'
			. ' AND ( ots_checked_at IS NULL OR ots_checked_at < %s ) ORDER BY seq ASC LIMIT %d',
			[
				gmdate('Y-m-d H:i:s', $now - self::WAIT),
				gmdate('Y-m-d H:i:s', $now - self::GIVE_UP),
				gmdate('Y-m-d H:i:s', $now - HOUR_IN_SECONDS),
				self::PER_RUN,
			]
		);

		foreach ($rows as $batch) {
			if (self::upgrade($batch, $now)) {
				$done['upgraded']++;
			} else {
				$done['pending']++;
			}
		}

		return $done;
	}

	/**
	 * @param array<string, mixed> $batch
	 */
	public static function upgrade(array $batch, ?int $now = null): bool {
		global $wpdb;

		$update = ['ots_checked_at' => gmdate('Y-m-d H:i:s', $now ?? time())];
		$file   = base64_decode((string) $batch['ots_proof'], true);
		$done   = false;

		try {
			$ts      = OtsTimestamp::fromDetachedFile($file === false ? '' : $file);
			$changed = false;

			foreach ($ts->pending() as $pending) {
				$upgrade = self::ask($pending['uri'], $pending['msg']);
				if ($upgrade !== null && $ts->merge($pending['msg'], $upgrade) > 0) {
					$changed = true;
				}
			}

			$bitcoin = $ts->bitcoin();
			if ($changed) {
				$update['ots_proof'] = base64_encode($ts->toDetachedFile());
			}
			if ($bitcoin !== null) {
				$update['bitcoin_height'] = $bitcoin['height'];
				[, $update['ots_upgraded_at']] = Recorder::now();
				$done = true;
			}
		} catch (\UnexpectedValueException $e) {
			$update['anchor_error'] = substr('OpenTimestamps upgrade: ' . $e->getMessage(), 0, 2000);
		}

		$wpdb->update(Repository::batches(), $update, ['id' => (int) $batch['id']]);

		return $done;
	}

	private static function ask(string $uri, string $msgHex): ?OtsTimestamp {
		if (! self::allowed($uri)) {
			return null;
		}

		$answer = wp_safe_remote_get(rtrim($uri, '/') . '/timestamp/' . $msgHex, [
			'timeout'     => 15,
			'redirection' => 2,
			'headers'     => ['Accept' => 'application/vnd.opentimestamps.v1'],
		]);
		if (is_wp_error($answer) || (int) wp_remote_retrieve_response_code($answer) !== 200) {
			return null;
		}

		$body = (string) wp_remote_retrieve_body($answer);
		if ($body === '' || strlen($body) > 65536) {
			return null;
		}

		try {
			return OtsTimestamp::read($body, (string) hex2bin($msgHex));
		} catch (\UnexpectedValueException $e) {
			return null;
		}
	}

	public static function allowed(string $uri): bool {
		$parts = wp_parse_url($uri);
		if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || ! is_string($parts['host'] ?? null)) {
			return false;
		}

		$host = strtolower($parts['host']);
		if ($host === 'opentimestamps.org' || str_ends_with($host, '.opentimestamps.org')) {
			return true;
		}

		$configured = [];
		foreach (Tsa::urls(Tsa::OPTION_OTS_CALENDARS, Tsa::DEFAULT_OTS_CALENDARS, 'ledger_ots_calendars') as $calendar) {
			$h = wp_parse_url($calendar, PHP_URL_HOST);
			if (is_string($h)) {
				$configured[] = strtolower($h);
			}
		}

		return in_array($host, (array) Hooks::filter('ledger_ots_upgrade_hosts', $configured), true);
	}
}
