<?php

declare(strict_types=1);

namespace AgentBrain\Modules\UsagePing;

use AgentBrain\Core\Config;
use AgentBrain\Core\Hooks;

/**
 * The anonymous usage count: how many sites run TomaTío, and how many are
 * still running it each month.
 *
 * Kind of address (docs/outward-calls.md): fixed. The code names the one
 * host, https://tomatio.ai/ping, so the checks for a supplied address do
 * not apply; the rules that do are kept here: no redirects, a 3 second
 * timeout, sent from WP-Cron and never inside a person's request, and
 * TOMATIO_NO_OUTWARD_CALLS stops it.
 *
 * The body, field by field, and nothing else:
 *  - id:    a random UUID v4 made once for this site (wp_generate_uuid4()).
 *           It is not derived from the site's address or anything else.
 *  - event: "install" once per id, then "active" at most every 30 days.
 *  - v:     the TomaTío version.
 *  - php:   PHP's major.minor version.
 *  - wp:    WordPress's major.minor version.
 *  - where: "local" on a site whose environment type is local (TomaTío on
 *           someone's own computer, as tomatio.ai/install-local sets it up),
 *           otherwise "site", so the two are counted apart.
 * No site address, user, content or counts. The User-Agent is the plain
 * word "TomaTío", because WordPress's default one carries the home URL.
 *
 * Off when any of these says so: the option (the checkbox at the bottom of
 * Settings), TOMATIO_NO_USAGE_PING, TOMATIO_NO_OUTWARD_CALLS, the filter
 * tomatio/usage_ping_enabled, or a development environment
 * (WP_ENVIRONMENT_TYPE), so developers' machines do not count as installs.
 * Brains that TomaTío hosts define TOMATIO_NO_USAGE_PING, so the count is
 * of the sites and computers people run TomaTío on themselves.
 * Turned off, nothing is sent and the daily event is removed.
 *
 * A failure is silent: the install event stays pending and the active one
 * stays due, and the next daily check tries again.
 */
final class Ping {

	public const URL = 'https://tomatio.ai/ping';

	/** '0' turns it off; absent or '1' is on. */
	public const OPTION = 'tomatio_usage_ping';

	public const OPTION_ID = 'tomatio_usage_ping_id';

	/** '1' while the install event has not reached tomatio.ai. */
	public const OPTION_PENDING = 'tomatio_usage_ping_install';

	/** Unix time of the last install or active event that reached tomatio.ai. */
	public const OPTION_LAST = 'tomatio_usage_ping_last';

	public const OPTIONS = [self::OPTION, self::OPTION_ID, self::OPTION_PENDING, self::OPTION_LAST];

	public const CRON_HOOK = 'tomatio_usage_ping_check';

	public const EVENT_INSTALL = 'install';
	public const EVENT_ACTIVE  = 'active';

	public const WHERE_SITE  = 'site';
	public const WHERE_LOCAL = 'local';

	public const INTERVAL   = 30 * 86400;
	public const TIMEOUT    = 3;
	public const USER_AGENT = 'TomaTío';

	/**
	 * The switches without WordPress: the option, the two constants and the
	 * environment type. Pure, for the unit tests.
	 */
	public static function allowed(bool $optionOn, bool $noUsagePing, bool $noOutwardCalls, string $environment): bool {
		if ($noUsagePing || $noOutwardCalls || ! $optionOn) {
			return false;
		}

		// A developer's machine is not an install: development sites never
		// send, so they do not inflate the count. Local sites do send, marked
		// "local" (see where()), and are counted apart.
		return $environment !== 'development';
	}

	/** "local" for a local environment type, "site" for any other. */
	public static function where(string $environment): string {
		return $environment === 'local' ? self::WHERE_LOCAL : self::WHERE_SITE;
	}

	/**
	 * Whether this site sends. The filter tomatio/usage_ping_enabled has the
	 * last word on the option and the environment, but never on the two
	 * wp-config.php constants.
	 */
	public static function enabled(): bool {
		$noPing    = Config::flag('NO_USAGE_PING');
		$noOutward = Config::flag('NO_OUTWARD_CALLS');
		if ($noPing || $noOutward) {
			return false;
		}

		$environment = function_exists('wp_get_environment_type') ? (string) wp_get_environment_type() : 'production';

		return (bool) Hooks::filter('usage_ping_enabled', self::allowed(self::optionOn(), false, false, $environment));
	}

	/** The checkbox's own state, before the constants, filter and environment. */
	public static function optionOn(): bool {
		return (string) get_option(self::OPTION, '1') !== '0';
	}

	/**
	 * The request body. Exactly six fields.
	 *
	 * @return array{id: string, event: string, v: string, php: string, wp: string, where: string}
	 */
	public static function payload(string $id, string $event, string $version, string $php, string $wp, string $where = self::WHERE_SITE): array {
		return [
			'id'    => $id,
			'event' => $event,
			'v'     => $version,
			'php'   => self::majorMinor($php),
			'wp'    => self::majorMinor($wp),
			'where' => $where === self::WHERE_LOCAL ? self::WHERE_LOCAL : self::WHERE_SITE,
		];
	}

	/** "8.3.14" => "8.3", "7.1-RC1" => "7.1"; '' when it has no major.minor. */
	public static function majorMinor(string $version): string {
		return preg_match('/^(\d+)\.(\d+)/', $version, $m) === 1 ? $m[1] . '.' . $m[2] : '';
	}

	/** Whether an active event is due, $last being the last one that arrived (0: never). */
	public static function due(int $last, int $now): bool {
		return $last <= 0 || $now - $last >= self::INTERVAL;
	}

	/**
	 * The arguments for wp_remote_post(): a short timeout, no redirects, and
	 * a User-Agent without the site's address.
	 *
	 * @return array<string, mixed>
	 */
	public static function requestArgs(string $body): array {
		return [
			'timeout'     => self::TIMEOUT,
			'redirection' => 0,
			'sslverify'   => true,
			'user-agent'  => self::USER_AGENT,
			'headers'     => ['Content-Type' => 'application/json'],
			'body'        => $body,
		];
	}

	/**
	 * Bring the site in line with the switches: when it sends, it has an id
	 * (a new id queues the install event) and the daily check is scheduled;
	 * when it does not, the daily check is removed. Runs on activation, on
	 * the first run after an update, on admin screens and when the checkbox
	 * is saved.
	 *
	 * $existing: the site ran TomaTío before it got an id (the first run
	 * after updating from a version without this count). Its new id queues
	 * no install event, so the first ping is "active": updating is not
	 * installing, and release day does not count every existing site as new.
	 */
	public static function sync(bool $existing = false): void {
		if (! self::enabled()) {
			wp_clear_scheduled_hook(self::CRON_HOOK);

			return;
		}

		$id = get_option(self::OPTION_ID);
		if (! is_string($id) || $id === '') {
			update_option(self::OPTION_ID, wp_generate_uuid4());
			if (! $existing) {
				update_option(self::OPTION_PENDING, '1');
			}
		}

		if (wp_next_scheduled(self::CRON_HOOK) === false) {
			// The first check runs at the next WP-Cron tick, which sends a
			// pending install event; after that, once a day.
			wp_schedule_event(time(), 'daily', self::CRON_HOOK);
		}
	}

	/**
	 * The daily check: the install event while it is pending, otherwise an
	 * active event once 30 days have passed since the last one arrived.
	 * Returns the event sent and arrived, or ''.
	 */
	public static function run(): string {
		if (! self::enabled()) {
			wp_clear_scheduled_hook(self::CRON_HOOK);

			return '';
		}

		$id = get_option(self::OPTION_ID);
		if (! is_string($id) || $id === '') {
			self::sync();
			$id = (string) get_option(self::OPTION_ID);
		}

		$now = time();
		if ((string) get_option(self::OPTION_PENDING, '') === '1') {
			$event = self::EVENT_INSTALL;
		} elseif (self::due((int) get_option(self::OPTION_LAST, 0), $now)) {
			$event = self::EVENT_ACTIVE;
		} else {
			return '';
		}

		if (! self::send($id, $event)) {
			return '';
		}

		if ($event === self::EVENT_INSTALL) {
			delete_option(self::OPTION_PENDING);
		}
		// The install counts as the first sign of life: the first active
		// event follows 30 days later.
		update_option(self::OPTION_LAST, $now);

		return $event;
	}

	/** The WP-Cron callback (an action returns nothing). */
	public static function onCron(): void {
		self::run();
	}

	/** One POST to tomatio.ai. True when it answered 2xx. */
	private static function send(string $id, string $event): bool {
		if (Config::flag('NO_OUTWARD_CALLS') || Config::flag('NO_USAGE_PING')) {
			return false;
		}

		$version = defined('AGENT_BRAIN_VERSION') ? (string) AGENT_BRAIN_VERSION : '';
		$where   = self::where(function_exists('wp_get_environment_type') ? (string) wp_get_environment_type() : 'production');
		$body    = (string) wp_json_encode(self::payload($id, $event, $version, PHP_VERSION, (string) get_bloginfo('version'), $where));

		$response = wp_remote_post(self::URL, self::requestArgs($body));
		if (is_wp_error($response)) {
			return false;
		}

		$code = (int) wp_remote_retrieve_response_code($response);

		return $code >= 200 && $code < 300;
	}
}
