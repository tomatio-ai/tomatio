<?php

declare(strict_types=1);

namespace AgentBrain\Core;

/**
 * B362: the one place that names the app a call came from, from what the
 * app sends the brain: the client label (clientInfo name/version, as
 * ClientContext records it), the user agent and the handshake fingerprint
 * (ClientContext::fingerprint()).
 *
 * The rules are what was observed on a live brain, not what Anthropic
 * documents, and any app update can change them, so they are data (RULES)
 * behind the filter tomatio/client_apps, and every answer that names an app
 * keeps the raw label next to it, so a wrong rule can be seen. Observed on
 * Nautilus (22 Dec 2026, plugin 1.11.11):
 *  - claude-code/<version>-ccs.sha<hash>: claude.ai chat, held from the
 *    Claude mobile app. claude.ai on the web was not observed yet.
 *  - claude-code/<version> with a plain version: Claude Code with its own
 *    MCP entry (terminal or local config).
 *  - Anthropic/ClaudeAI/1.0.0: the claude.ai connector, seen from the
 *    Claude Code desktop app. Cowork was not observed yet and may send the
 *    same, so the name says so instead of guessing.
 * Any other client keeps the name it gave, without its version.
 */
final class ClientApp {

	/** Filter name (fired as tomatio/client_apps through Core\Hooks). */
	public const FILTER = 'client_apps';

	public const UNKNOWN = 'unknown';

	/**
	 * Tried in order; the first rule whose patterns all match names the app.
	 * A rule has key and name, and at least one of client, ua and fp: a PCRE
	 * pattern tried on the client label, the user agent or the fingerprint.
	 */
	public const RULES = [
		[
			'key'    => 'claude-ai-chat',
			'name'   => 'claude.ai chat',
			'client' => '~^claude-code/[^/\s]*-ccs(\.|$)~i',
			'note'   => 'Seen from claude.ai chat in the Claude mobile app (22 Dec 2026); claude.ai on the web not observed yet.',
		],
		[
			'key'    => 'claude-code',
			'name'   => 'Claude Code (own MCP entry)',
			'client' => '~^claude-code(/|$)~i',
			'note'   => 'Claude Code with its own MCP entry (terminal or local config).',
		],
		[
			'key'    => 'claude-ai-connector',
			'name'   => 'claude.ai connector (Claude Code desktop; Cowork not known yet)',
			'client' => '~^Anthropic/ClaudeAI(/|$)~i',
			'note'   => 'Seen from the Claude Code desktop app using the claude.ai connector; whether Cowork sends the same is not known yet.',
		],
	];

	/**
	 * The app of one call: a stable key, a plain name, and the client label
	 * without its build hash (client), kept next to the name.
	 *
	 * @return array{key: string, name: string, client: string}
	 */
	public static function of(string $client, string $userAgent = '', string $fingerprint = ''): array {
		return self::match(self::rules(), $client, $userAgent, $fingerprint);
	}

	/**
	 * Pure core of of(), kept free of WordPress for unit tests.
	 *
	 * @param array<int, array<string, string>> $rules
	 * @return array{key: string, name: string, client: string}
	 */
	public static function match(array $rules, string $client, string $userAgent = '', string $fingerprint = ''): array {
		$client = trim($client);
		$label  = self::label($client);
		$values = [ 'client' => $client, 'ua' => trim($userAgent), 'fp' => trim($fingerprint) ];

		foreach ($rules as $rule) {
			$tried = 0;
			foreach ([ 'client', 'ua', 'fp' ] as $field) {
				$pattern = $rule[ $field ] ?? '';
				if ($pattern === '') {
					continue;
				}
				++$tried;
				if (@preg_match($pattern, $values[ $field ]) !== 1) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a filtered rule with a broken pattern must not break a read.
					continue 2;
				}
			}
			if ($tried > 0) {
				return [ 'key' => $rule['key'], 'name' => $rule['name'], 'client' => $label ];
			}
		}

		$bare = self::bareName($client);

		return $bare === ''
			? [ 'key' => self::UNKNOWN, 'name' => self::UNKNOWN, 'client' => '' ]
			: [ 'key' => 'client:' . strtolower($bare), 'name' => $bare, 'client' => $label ];
	}

	/**
	 * RULES through the filter, keeping only well-formed rules.
	 *
	 * @return array<int, array<string, string>>
	 */
	public static function rules(): array {
		$rules = self::RULES;
		if (function_exists('apply_filters')) {
			$filtered = Hooks::filter(self::FILTER, $rules);
			$rules    = is_array($filtered) ? $filtered : $rules;
		}

		$out = [];
		foreach ($rules as $rule) {
			if (! is_array($rule) || ! is_string($rule['key'] ?? null) || ! is_string($rule['name'] ?? null) || trim($rule['key']) === '' || trim($rule['name']) === '') {
				continue;
			}
			$clean = [ 'key' => trim($rule['key']), 'name' => trim($rule['name']), 'note' => is_string($rule['note'] ?? null) ? $rule['note'] : '' ];
			foreach ([ 'client', 'ua', 'fp' ] as $field) {
				if (is_string($rule[ $field ] ?? null) && $rule[ $field ] !== '') {
					$clean[ $field ] = $rule[ $field ];
				}
			}
			$out[] = $clean;
		}

		return $out;
	}

	/**
	 * The client label without a build hash: "claude-code/2.1.355-ccs.sha8cc60d526e53"
	 * is "claude-code/2.1.355-ccs". Anything else is kept as given.
	 */
	public static function label(string $client): string {
		$label = preg_replace('~[.+-]?sha[0-9a-f]{6,}$~i', '', trim($client));

		return is_string($label) ? $label : trim($client);
	}

	/** The client's name without its version: "Anthropic/ClaudeAI/1.0.0" is "Anthropic/ClaudeAI". */
	public static function bareName(string $client): string {
		$client = trim($client);
		$name   = preg_replace('~/v?\d[\w.+-]*$~', '', $client);

		return is_string($name) && $name !== '' ? $name : $client;
	}
}
