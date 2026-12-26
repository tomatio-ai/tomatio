<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Ledger;

/**
 * #1262: stamps a batch seal at an RFC 3161 timestamp authority and at an
 * OpenTimestamps calendar. Only the 32-byte seal is sent.
 *
 * The services are lists, tried in order until one answers: the option
 * value (one URL per line) when set, else the defaults below, and the
 * filters `tomatio/ledger_tsa_urls` and `tomatio/ledger_ots_calendars`
 * have the final say. For the presumption eIDAS gives a qualified
 * electronic timestamp, set a qualified TSA (paid, usually per stamp; one
 * stamp per batch keeps it to a few a day).
 */
final class Tsa {

	public const OPTION_TSA_URLS = 'ab_ledger_tsa_urls';

	public const OPTION_OTS_CALENDARS = 'ab_ledger_ots_calendars';

	/** Free RFC 3161 services with long track records. HTTP is fine: the token is signed. */
	public const DEFAULT_TSA_URLS = [
		'http://timestamp.digicert.com',
		'https://freetsa.org/tsr',
	];

	public const DEFAULT_OTS_CALENDARS = [
		'https://a.pool.opentimestamps.org',
		'https://b.pool.opentimestamps.org',
	];

	private const TIMEOUT = 15;

	/**
	 * @return array{ok:bool, url:?string, response:?string, gen_time:?string, error:?string}
	 *         response is the raw TimeStampResp DER.
	 */
	public static function stampRfc3161(string $sealHex): array {
		$errors = [];

		foreach (self::urls(self::OPTION_TSA_URLS, self::DEFAULT_TSA_URLS, 'ledger_tsa_urls') as $url) {
			$request = Der::timeStampRequest($sealHex, random_bytes(8));
			$answer  = wp_remote_post($url, [
				'timeout'     => self::TIMEOUT,
				'redirection' => 2,
				'headers'     => ['Content-Type' => 'application/timestamp-query', 'Accept' => 'application/timestamp-reply'],
				'body'        => $request,
			]);

			$error = self::httpError($answer);
			if ($error !== null) {
				$errors[] = $url . ': ' . $error;
				continue;
			}

			$body = (string) wp_remote_retrieve_body($answer);
			try {
				$read = Der::readTimeStampResponse($body);
			} catch (\UnexpectedValueException $e) {
				$errors[] = $url . ': ' . $e->getMessage();
				continue;
			}

			if ($read['status'] !== 0 && $read['status'] !== 1) {
				$errors[] = $url . ': refused (status ' . $read['status'] . ')';
				continue;
			}
			if ($read['imprint'] === null || ! hash_equals(strtolower($sealHex), $read['imprint'])) {
				$errors[] = $url . ': the token stamps a different hash';
				continue;
			}

			return ['ok' => true, 'url' => $url, 'response' => $body, 'gen_time' => $read['gen_time'], 'error' => null];
		}

		return ['ok' => false, 'url' => null, 'response' => null, 'gen_time' => null, 'error' => self::joinErrors($errors)];
	}

	/**
	 * @return array{ok:bool, url:?string, file:?string, error:?string}
	 *         file is a detached `.ots` file (OpenTimestamps::detachedFile()).
	 */
	public static function stampOpenTimestamps(string $sealHex): array {
		$errors = [];
		$digest = (string) hex2bin($sealHex);

		foreach (self::urls(self::OPTION_OTS_CALENDARS, self::DEFAULT_OTS_CALENDARS, 'ledger_ots_calendars') as $calendar) {
			$answer = wp_remote_post(rtrim($calendar, '/') . '/digest', [
				'timeout'     => self::TIMEOUT,
				'redirection' => 2,
				'headers'     => ['Accept' => 'application/vnd.opentimestamps.v1', 'Content-Type' => 'application/octet-stream'],
				'body'        => $digest,
			]);

			$error = self::httpError($answer);
			if ($error !== null) {
				$errors[] = $calendar . ': ' . $error;
				continue;
			}

			$body = (string) wp_remote_retrieve_body($answer);
			if ($body === '' || strlen($body) > 65536) {
				$errors[] = $calendar . ': unexpected answer';
				continue;
			}

			return ['ok' => true, 'url' => $calendar, 'file' => OpenTimestamps::detachedFile($sealHex, $body), 'error' => null];
		}

		return ['ok' => false, 'url' => null, 'file' => null, 'error' => self::joinErrors($errors)];
	}

	/**
	 * @param array<int, string> $defaults
	 * @return array<int, string>
	 */
	public static function urls(string $option, array $defaults, string $filter): array {
		$stored = function_exists('get_option') ? get_option($option, '') : '';
		$urls   = is_string($stored) && trim($stored) !== ''
			? preg_split('/\s+/', trim($stored))
			: $defaults;
		$urls   = \AgentBrain\Core\Hooks::filter($filter, is_array($urls) ? $urls : $defaults);

		$clean = [];
		foreach (is_array($urls) ? $urls : [] as $url) {
			if (is_string($url) && preg_match('#^https?://[^\s]+$#i', $url) === 1) {
				$clean[] = $url;
			}
		}

		return array_values(array_unique($clean));
	}

	/**
	 * @param mixed $answer
	 */
	private static function httpError($answer): ?string {
		if (is_wp_error($answer)) {
			return $answer->get_error_message();
		}

		$code = (int) wp_remote_retrieve_response_code($answer);

		return ($code >= 200 && $code < 300) ? null : 'HTTP ' . $code;
	}

	/**
	 * @param array<int, string> $errors
	 */
	private static function joinErrors(array $errors): string {
		return $errors === [] ? 'no service is configured' : implode('; ', $errors);
	}
}
