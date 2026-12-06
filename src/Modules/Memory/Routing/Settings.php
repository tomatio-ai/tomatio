<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Memory\Routing;

use AgentBrain\Core\Hooks;
use AgentBrain\Core\SecretBox;
use AgentBrain\Core\SecretBoxException;

/**
 * The brain admin's choice of routing backend (#1365), in one option:
 * backend, the classifier service's address and key, Jev's address and key.
 * Keys are stored sealed (SecretBox) and never shown again.
 */
final class Settings {

	public const OPTION  = 'ab_memory_routing';
	public const PURPOSE = 'memory-routing';

	public const RULES   = 'rules';
	public const SERVICE = 'service';
	public const JEV     = 'jev';
	public const OFF     = 'off';

	public const BACKENDS = [ self::RULES, self::SERVICE, self::JEV, self::OFF ];

	/** Cut-offs the admin may set, each from MIN_CUT to MAX_CUT. */
	public const MIN_CUT = 0.3;
	public const MAX_CUT = 0.95;

	/** Filter: the backend in force, whatever the option says. */
	public const FILTER_BACKEND = 'memory_routing_backend';

	/** @return array{backend: string, service_url: string, service_key: string, jev_url: string, jev_key: string} */
	public static function all(): array {
		$stored = function_exists('get_option') ? get_option(self::OPTION, []) : [];
		$stored = is_array($stored) ? $stored : [];

		return [
			'backend'     => in_array($stored['backend'] ?? '', self::BACKENDS, true) ? (string) $stored['backend'] : self::RULES,
			'service_url' => (string) ( $stored['service_url'] ?? '' ),
			'service_key' => (string) ( $stored['service_key'] ?? '' ),
			'jev_url'     => (string) ( $stored['jev_url'] ?? '' ),
			'jev_key'     => (string) ( $stored['jev_key'] ?? '' ),
		];
	}

	/**
	 * The cut-offs in force, question id => probability.
	 *
	 * @return array<string, float>
	 */
	public static function cutoffs(): array {
		$stored = function_exists('get_option') ? get_option(self::OPTION, []) : [];
		$stored = is_array($stored) && isset($stored['cutoffs']) && is_array($stored['cutoffs']) ? $stored['cutoffs'] : [];
		$out    = [
			Router::Q_PROJECT   => Router::CONFIDENT,
			Router::Q_SENSITIVE => Router::SENSITIVE_AT,
			Router::Q_PERSONAL  => Router::PERSONAL_AT,
		];
		foreach ($out as $question => $default) {
			$value = $stored[ $question ] ?? null;
			if (is_numeric($value) && (float) $value >= self::MIN_CUT && (float) $value <= self::MAX_CUT) {
				$out[ $question ] = (float) $value;
			}
		}

		return $out;
	}

	public static function backend(): string {
		$backend = self::all()['backend'];
		if (function_exists('apply_filters')) {
			$backend = (string) Hooks::filter(self::FILTER_BACKEND, $backend);
		}

		return in_array($backend, self::BACKENDS, true) ? $backend : self::RULES;
	}

	/**
	 * Saves the form. An empty key keeps the stored one; $clear drops it.
	 *
	 * @param array{backend?: string, service_url?: string, service_key?: string, clear_service_key?: bool, jev_url?: string, jev_key?: string, clear_jev_key?: bool, cut_project?: string, cut_sensitive?: string, cut_personal?: string} $input
	 * @return string '' when saved, else an error code.
	 */
	public static function save(array $input): string {
		$all     = self::all();
		$backend = (string) ( $input['backend'] ?? $all['backend'] );
		if (! in_array($backend, self::BACKENDS, true)) {
			return 'backend';
		}

		foreach (['service', 'jev'] as $which) {
			$url = trim((string) ( $input[ $which . '_url' ] ?? $all[ $which . '_url' ] ));
			if ($url !== '' && ! self::validUrl($url)) {
				return $which . '_url';
			}
			$all[ $which . '_url' ] = rtrim($url, '/');

			$key = trim((string) ( $input[ $which . '_key' ] ?? '' ));
			if (! empty($input[ 'clear_' . $which . '_key' ])) {
				$all[ $which . '_key' ] = '';
			} elseif ($key !== '') {
				$all[ $which . '_key' ] = SecretBox::seal($key, SecretBox::currentMaterial(), self::PURPOSE);
			}
		}

		$cutoffs = self::cutoffs();
		foreach (array_keys($cutoffs) as $question) {
			if (! isset($input[ 'cut_' . $question ]) || trim((string) $input[ 'cut_' . $question ]) === '') {
				continue;
			}
			$value = trim((string) $input[ 'cut_' . $question ]);
			if (! is_numeric($value) || (float) $value < self::MIN_CUT || (float) $value > self::MAX_CUT) {
				return 'cutoff';
			}
			$cutoffs[ $question ] = round((float) $value, 2);
		}

		if ($backend === self::SERVICE && ( $all['service_url'] === '' || $all['service_key'] === '' )) {
			return 'service_missing';
		}
		if ($backend === self::JEV && ( $all['jev_url'] === '' || $all['jev_key'] === '' )) {
			return 'jev_missing';
		}

		$all['backend'] = $backend;
		$all['cutoffs'] = $cutoffs;
		update_option(self::OPTION, $all, false);

		return '';
	}

	/** An https address with a host, no user name, no query, no fragment. Outbound checks the rest at each call. */
	public static function validUrl(string $url): bool {
		$parts = parse_url($url);

		return is_array($parts)
			&& strtolower((string) ( $parts['scheme'] ?? '' )) === 'https'
			&& (string) ( $parts['host'] ?? '' ) !== ''
			&& ! isset($parts['user'])
			&& ! isset($parts['pass'])
			&& ! isset($parts['query'])
			&& ! isset($parts['fragment']);
	}

	/** The plaintext of a stored key, '' when none or unreadable. */
	public static function key(string $which): string {
		$envelope = self::all()[ $which . '_key' ] ?? '';
		if ($envelope === '') {
			return '';
		}
		foreach ([ SecretBox::currentMaterial(), SecretBox::previousMaterial() ] as $material) {
			if ($material === null) {
				continue;
			}
			try {
				return SecretBox::open($envelope, $material, self::PURPOSE);
			} catch (SecretBoxException $e) {
				continue;
			}
		}

		return '';
	}

	/** Whether a key is stored for 'service' or 'jev'. */
	public static function hasKey(string $which): bool {
		return ( self::all()[ $which . '_key' ] ?? '' ) !== '';
	}

	/** The backend in force, or null when routing is off. */
	public static function classifier(): ?Classifier {
		switch (self::backend()) {
			case self::OFF:
				return null;
			case self::SERVICE:
				return new HttpClassifier(self::SERVICE, self::all()['service_url'], self::key('service'));
			case self::JEV:
				return new HttpClassifier(self::JEV, self::all()['jev_url'], self::key('jev'));
			default:
				return new RulesClassifier();
		}
	}
}
