<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Admin;

use AgentBrain\Modules\Identity\Capabilities;
use WP_Error;

/**
 * #805, B306: a brain's design system. One setting per brain, the address
 * of a design-system stylesheet (for example
 * https://phantazein.com/design/phantazein.css), which TomaTío reads into
 * its token contract. Without it nothing changes: every page keeps
 * TomaTío's look and the brain's accent, mark and name.
 *
 * The token contract, light and dark, as CSS custom properties named
 * `--tomatio-<token>`:
 *
 * - colours (per scheme): ground, elevated, card, ink, ink-soft, ink-mute,
 *   rule, rule-strong, accent, on-accent
 * - shared: font-display, font-body, font-mono, radius, shadow,
 *   heading-case (none or uppercase)
 *
 * The stylesheet is read on the server when the setting is saved and twice
 * a day after that (WP-Cron), never while a page renders; the last good
 * reading stays when a later one fails. Its `:root` custom properties map
 * onto the contract: `--tomatio-*` names first, then common names (`--bg`,
 * `--ink`, `--rule`, `--accent`, `--bg-card`, `--ink-soft`, ...). Light and
 * dark follow the file (`color-scheme`, `[data-theme]` and
 * `prefers-color-scheme` blocks), so a change there reaches the brain.
 * Only values go through: no selectors, rules or url() from the file.
 *
 * Every surface reads the same contract: the home pages, the sign-in page,
 * the OAuth consent page and the artifacts (Artifacts\Design). Each page
 * points its own variables at `--tomatio-*`, so its layout stays its own.
 * The brand accent, and with it the monogram and favicons, follows the
 * system's accent; `tomatio/brand_accent` still wins.
 *
 * Hooks:
 *  - `tomatio/design_tokens` (filter): the resolved tokens, or null when the
 *    brain has no design system; return an array of the same shape to set
 *    tokens from code.
 *  - `tomatio/design_head` (action): extra tags in the head of the home
 *    pages, the sign-in page and the consent page.
 *
 * DesignSystemPublic publishes the contract at /design/ when a curator
 * turns that on.
 */
final class DesignSystem {

	public const OPTION      = 'ab_design_system';
	public const ACTION      = 'agent_brain_save_design_system';
	public const CRON_HOOK   = 'agent_brain_design_system_refresh';
	public const AUDIT_EVENT = 'design_system.updated';
	public const STYLE_ID    = 'tomatio-design-system';

	/** The largest stylesheet read. */
	public const MAX_BYTES = 262144;

	public const MAX_URL = 2048;

	/** Colour tokens, one value per scheme. */
	public const COLORS = ['ground', 'elevated', 'card', 'ink', 'ink-soft', 'ink-mute', 'rule', 'rule-strong', 'accent', 'on-accent'];

	/** Tokens shared by both schemes. */
	public const SHARED = ['font-display', 'font-body', 'font-mono', 'radius', 'shadow', 'heading-case'];

	/**
	 * TomaTío's own look (assets/brain.css), for tokens a system leaves out
	 * and for the published contract of a brain without a system.
	 *
	 * @var array{light:array<string,string>, dark:array<string,string>, shared:array<string,string>}
	 */
	public const DEFAULTS = [
		'light'  => [
			'ground' => '#f6f7f9', 'elevated' => '#ffffff', 'card' => '#ffffff', 'ink' => '#16181d', 'ink-soft' => '#3f4450',
			'ink-mute' => '#5d6370', 'rule' => '#dde1e8', 'rule-strong' => '#c5cbd5', 'accent' => '#16a34a', 'on-accent' => '#0b0d12',
		],
		'dark'   => [
			'ground' => '#111318', 'elevated' => '#191c23', 'card' => '#1f232b', 'ink' => '#e8eaf0', 'ink-soft' => '#c3c8d2',
			'ink-mute' => '#9aa1ae', 'rule' => '#2c313b', 'rule-strong' => '#3a404c', 'accent' => '#4ade80', 'on-accent' => '#0b0d12',
		],
		'shared' => [
			'font-display' => 'system-ui, -apple-system, "Segoe UI", "Helvetica Neue", Arial, sans-serif',
			'font-body'    => 'system-ui, -apple-system, "Segoe UI", "Helvetica Neue", Arial, sans-serif',
			'font-mono'    => 'ui-monospace, SFMono-Regular, Menlo, Consolas, monospace',
			'radius'       => '10px',
			'shadow'       => '0 1px 2px rgba(16, 24, 40, .05), 0 6px 18px rgba(16, 24, 40, .07)',
			'heading-case' => 'none',
		],
	];

	/**
	 * Names a stylesheet may use for each token, best first (without the
	 * leading --). `tomatio-<token>` is always checked before these.
	 */
	public const ALIASES = [
		'ground'       => ['bg', 'background', 'ground', 'color-bg', 'bg-color', 'page-bg'],
		'elevated'     => ['bg-elev', 'bg-elevated', 'elevated', 'surface', 'color-surface', 'panel'],
		'card'         => ['bg-card', 'card', 'card-bg', 'surface-2', 'color-card'],
		'ink'          => ['ink', 'fg', 'text', 'foreground', 'color-text', 'text-color'],
		'ink-soft'     => ['ink-soft', 'soft', 'text-soft', 'fg-soft', 'body-text', 'text-secondary'],
		'ink-mute'     => ['ink-mute', 'mute', 'muted', 'text-muted', 'fg-muted', 'text-tertiary'],
		'rule'         => ['rule', 'line', 'border', 'hairline', 'color-border'],
		'rule-strong'  => ['rule-hi', 'rule-strong', 'border-strong', 'line-strong', 'border-hi'],
		'accent'       => ['accent', 'brand', 'primary', 'color-accent', 'color-primary'],
		'on-accent'    => ['on-accent', 'accent-contrast', 'on-primary', 'accent-text'],
		'font-display' => ['display', 'font-display', 'font-heading', 'heading-font'],
		'font-body'    => ['sans', 'font-body', 'font-sans', 'body-font', 'font'],
		'font-mono'    => ['mono', 'font-mono', 'code-font', 'font-code'],
		'radius'       => ['radius', 'border-radius', 'radius-md'],
		'shadow'       => ['shadow', 'shadow-md', 'box-shadow'],
		'heading-case' => ['heading-case'],
	];

	/** @var array{light:array<string,string>, dark:array<string,string>, shared:array<string,string>, fonts_url:string, source:string}|null|false Per request; false while unread. */
	private static $resolved = false;

	public static function register(): void {
		add_action('admin_post_' . self::ACTION, [self::class, 'handleSave']);
		add_action(self::CRON_HOOK, [self::class, 'refresh']);
		add_action('login_enqueue_scripts', [self::class, 'loginStyle'], 20);
		add_action('login_head', [self::class, 'loginHead'], 20);
	}

	// The setting ----------------------------------------------------------

	/**
	 * The stored setting, normalised.
	 *
	 * @return array{url:string, fonts_url:string, publish:bool, tokens:?array<string, mixed>, fetched_at:int, error:string}
	 */
	public static function setting(): array {
		$stored = get_option(self::OPTION, []);
		$stored = is_array($stored) ? $stored : [];

		return [
			'url'        => is_string($stored['url'] ?? null) ? $stored['url'] : '',
			'fonts_url'  => is_string($stored['fonts_url'] ?? null) ? $stored['fonts_url'] : '',
			'publish'    => ! empty($stored['publish']),
			'tokens'     => is_array($stored['tokens'] ?? null) ? $stored['tokens'] : null,
			'fetched_at' => (int) ($stored['fetched_at'] ?? 0),
			'error'      => is_string($stored['error'] ?? null) ? $stored['error'] : '',
		];
	}

	/**
	 * The brain's tokens: the stylesheet's, filled from TomaTío's look where
	 * it is silent, through `tomatio/design_tokens`; null when the brain has
	 * no design system.
	 *
	 * @return array{light:array<string,string>, dark:array<string,string>, shared:array<string,string>, fonts_url:string, source:string}|null
	 */
	public static function tokens(): ?array {
		if (self::$resolved !== false) {
			return self::$resolved;
		}

		$setting = self::setting();
		$tokens  = null;
		if ($setting['url'] !== '' && is_array($setting['tokens'])) {
			$tokens = self::complete($setting['tokens']);
			$tokens['source']    = $setting['url'];
			$tokens['fonts_url'] = $setting['fonts_url'] !== '' ? $setting['fonts_url'] : (string) ($setting['tokens']['fonts_url'] ?? '');
		}

		$filtered = function_exists('apply_filters') ? \AgentBrain\Core\Hooks::filter('design_tokens', $tokens) : $tokens;
		if (is_array($filtered)) {
			$clean = self::complete($filtered);
			$clean['source']    = is_string($filtered['source'] ?? null) ? $filtered['source'] : '';
			$clean['fonts_url'] = is_string($filtered['fonts_url'] ?? null) ? (string) self::validUrl($filtered['fonts_url']) : '';

			return self::$resolved = $clean;
		}

		return self::$resolved = null;
	}

	/** Whether the brain has a design system. */
	public static function active(): bool {
		return self::tokens() !== null;
	}

	/**
	 * The contract the brain stands by: its system's tokens, or TomaTío's
	 * look with the brain's accent.
	 *
	 * @return array{light:array<string,string>, dark:array<string,string>, shared:array<string,string>, fonts_url:string, source:string}
	 */
	public static function contract(): array {
		$tokens = self::tokens();
		if ($tokens !== null) {
			return $tokens;
		}

		$contract = self::complete([]);
		$accent   = BrandIcon::accent();
		if ($accent !== BrandIcon::DEFAULT_ACCENT) {
			$contract['light']['accent']    = $accent;
			$contract['dark']['accent']     = $accent;
			$contract['light']['on-accent'] = \AgentBrain\Modules\Artifacts\Design::onColor($accent);
			$contract['dark']['on-accent']  = $contract['light']['on-accent'];
		}
		$contract['fonts_url'] = '';
		$contract['source']    = '';

		return $contract;
	}

	/**
	 * The system's accent (light), a six-digit hex, or null: BrandIcon uses
	 * it as the brand accent, so the monogram and favicons follow it.
	 */
	public static function accent(): ?string {
		$tokens = self::tokens();
		$accent = $tokens['light']['accent'] ?? '';

		return preg_match('/^#[0-9a-f]{6}$/', $accent) === 1 ? $accent : null;
	}

	/** Forget the per-request reading (tests, and after a save). */
	public static function reset(): void {
		self::$resolved = false;
	}

	public static function canManage(int $actorId): bool {
		return $actorId > 0 && user_can($actorId, Capabilities::CAP_MANAGE);
	}

	/**
	 * Set the design system: read the stylesheet, store its tokens, audit.
	 * An empty URL clears it (the brain goes back to TomaTío's look).
	 * Publishing is kept apart, so a brain can publish TomaTío's look too.
	 *
	 * @return array<string, mixed>|WP_Error The new setting.
	 */
	public static function set(int $actorId, string $url, string $fontsUrl = '', ?bool $publish = null, string $via = 'settings') {
		$url      = trim($url);
		$fontsUrl = trim($fontsUrl);
		$before   = self::setting();
		$publish  = $publish ?? $before['publish'];

		$stored = ['url' => '', 'fonts_url' => '', 'publish' => $publish, 'tokens' => null, 'fetched_at' => 0, 'error' => ''];
		if ($url !== '') {
			$clean = self::validUrl($url);
			if ($clean === null) {
				return new WP_Error('ab_invalid_input', __('The design system must be a full https:// address of a stylesheet.', 'tomatio'), ['status' => 422, 'field' => 'url']);
			}
			$fonts = '';
			if ($fontsUrl !== '') {
				$fonts = (string) self::validUrl($fontsUrl);
				if ($fonts === '') {
					return new WP_Error('ab_invalid_input', __('The fonts stylesheet must be a full https:// address.', 'tomatio'), ['status' => 422, 'field' => 'fonts_url']);
				}
			}

			$tokens = self::fetch($clean);
			if ($tokens instanceof WP_Error) {
				return $tokens;
			}
			$stored = ['url' => $clean, 'fonts_url' => $fonts, 'publish' => $publish, 'tokens' => $tokens, 'fetched_at' => time(), 'error' => ''];
		}

		update_option(self::OPTION, $stored, true);
		self::reset();
		self::schedule($stored['url'] !== '');

		$after = self::setting();
		if ($after['url'] !== $before['url'] || $after['fonts_url'] !== $before['fonts_url'] || $after['publish'] !== $before['publish'] || $after['tokens'] !== $before['tokens']) {
			self::audit($actorId, $via, $before, $after);
		}

		return $after;
	}

	/**
	 * Read the stylesheet again (WP-Cron, twice a day). A failed reading
	 * keeps the last good tokens and records the error for Settings.
	 */
	public static function refresh(): void {
		$setting = self::setting();
		if ($setting['url'] === '') {
			return;
		}

		$tokens = self::fetch($setting['url']);
		$stored = get_option(self::OPTION, []);
		$stored = is_array($stored) ? $stored : [];
		if ($tokens instanceof WP_Error) {
			$stored['error'] = $tokens->get_error_message();
		} else {
			$stored['tokens']     = $tokens;
			$stored['fetched_at'] = time();
			$stored['error']      = '';
		}
		update_option(self::OPTION, $stored, true);
		self::reset();
	}

	/** The twice-daily reading while a stylesheet is set. */
	public static function schedule(bool $on): void {
		if (! function_exists('wp_next_scheduled')) {
			return;
		}
		if (! $on) {
			wp_clear_scheduled_hook(self::CRON_HOOK);

			return;
		}
		if (! wp_next_scheduled(self::CRON_HOOK)) {
			wp_schedule_event(time() + 12 * HOUR_IN_SECONDS, 'twicedaily', self::CRON_HOOK);
		}
	}

	/** An https address (http only for a local test host), else null. */
	public static function validUrl(string $url): ?string {
		$url = trim($url);
		if ($url === '' || strlen($url) > self::MAX_URL || preg_match('/[\s\x00-\x1f\x7f]/', $url) === 1) {
			return null;
		}

		$parts  = wp_parse_url($url);
		$scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
		$host   = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
		if ($host === '' || ($scheme !== 'https' && ! ($scheme === 'http' && in_array($host, ['localhost', '127.0.0.1'], true)))) {
			return null;
		}

		$clean = esc_url_raw($url, ['https', 'http']);

		return $clean !== '' ? $clean : null;
	}

	/**
	 * Fetch a stylesheet and read its tokens.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public static function fetch(string $url) {
		$response = wp_safe_remote_get($url, [
			'timeout'             => 10,
			'redirection'         => 3,
			'limit_response_size' => self::MAX_BYTES,
			// Not WordPress's default, which names the site.
			'user-agent'          => 'TomaTio/' . (defined('AGENT_BRAIN_VERSION') ? AGENT_BRAIN_VERSION : '0'),
			'headers'             => ['Accept' => 'text/css,*/*;q=0.1'],
		]);
		if (is_wp_error($response)) {
			/* translators: %s: the error from the request. */
			return new WP_Error('ab_design_fetch', sprintf(__('The stylesheet could not be read: %s', 'tomatio'), $response->get_error_message()), ['status' => 422, 'field' => 'url']);
		}

		$code = (int) wp_remote_retrieve_response_code($response);
		if ($code !== 200) {
			/* translators: %d: HTTP status code. */
			return new WP_Error('ab_design_fetch', sprintf(__('The stylesheet could not be read: the server answered %d.', 'tomatio'), $code), ['status' => 422, 'field' => 'url']);
		}

		$tokens = self::parse((string) wp_remote_retrieve_body($response));
		if (! self::found($tokens)) {
			return new WP_Error('ab_design_empty', __('No design tokens were found in that stylesheet: it needs custom properties such as --bg, --ink and --accent (or --tomatio-ground, --tomatio-ink, --tomatio-accent) on :root.', 'tomatio'), ['status' => 422, 'field' => 'url']);
		}

		return $tokens;
	}

	/**
	 * @param array<string, mixed> $tokens parse()
	 */
	private static function found(array $tokens): bool {
		$light = (array) ($tokens['light'] ?? []);

		return isset($light['accent']) || (isset($light['ground']) && isset($light['ink']));
	}

	// Reading a stylesheet ---------------------------------------------------

	/**
	 * Read a design-system stylesheet into the contract (only the tokens it
	 * names; complete() fills the rest). Pure: no WordPress needed.
	 *
	 * @return array{light:array<string,string>, dark:array<string,string>, shared:array<string,string>, fonts_url:string, scheme:string}
	 */
	public static function parse(string $css): array {
		$css = (string) preg_replace('#/\*.*?\*/#s', '', $css);

		$fontsUrl = '';
		if (preg_match('/@import\s+(?:url\(\s*)?["\']?(https:\/\/[^"\')\s;]+)/i', $css, $import) === 1) {
			$fontsUrl = $import[1];
		}

		$vars = ['base' => [], 'light' => [], 'dark' => []];
		$baseScheme = 'light';
		$upper      = false;
		foreach (self::blocks($css) as [$media, $selector, $body]) {
			$decls = self::declarations($body);
			$scheme = self::schemeOf($selector, $media);
			if ($scheme === null) {
				// Heading case: a display face set in capitals.
				if (preg_match('/font-family\s*:\s*var\(\s*--(?:display|font-display|font-heading)\b/i', $body) === 1
					&& preg_match('/text-transform\s*:\s*uppercase/i', $body) === 1) {
					$upper = true;
				}
				continue;
			}
			if ($scheme === 'base' && isset($decls['color-scheme']) && preg_match('/^\s*dark\b/i', $decls['color-scheme']) === 1) {
				$baseScheme = 'dark';
			}
			foreach ($decls as $name => $value) {
				if (str_starts_with($name, '--')) {
					$vars[$scheme][substr($name, 2)] = $value;
				}
			}
		}

		// Each scheme is the unqualified :root plus its own block, whichever
		// scheme the file starts in (Phantazein is dark first, with a light
		// block; most systems are light first, with a dark one).
		$light = array_merge($vars['base'], $vars['light']);
		$dark  = array_merge($vars['base'], $vars['dark']);

		$out = ['light' => [], 'dark' => [], 'shared' => [], 'fonts_url' => $fontsUrl, 'scheme' => $baseScheme];
		foreach (['light' => $light, 'dark' => $dark] as $scheme => $map) {
			foreach (self::COLORS as $token) {
				$value = self::pick($token, $map);
				// The accent must be hex: the monogram, favicons and text-on-accent contrast need one.
				$value = $token === 'accent' && $value !== null ? self::hex($value) : $value;
				if ($value !== null) {
					$out[$scheme][$token] = $value;
				}
			}
		}
		$shared = $vars['base'];
		foreach (self::SHARED as $token) {
			$value = self::pick($token, $shared);
			if ($value !== null) {
				$out['shared'][$token] = $value;
			}
		}
		if (! isset($out['shared']['heading-case']) && $upper) {
			$out['shared']['heading-case'] = 'uppercase';
		}
		if (isset($out['shared']['heading-case']) && ! in_array($out['shared']['heading-case'], ['none', 'uppercase'], true)) {
			unset($out['shared']['heading-case']);
		}

		return $out;
	}

	/**
	 * Fill what a reading leaves out from TomaTío's look, and make the
	 * tokens safe to print.
	 *
	 * @param array<string, mixed> $tokens
	 * @return array{light:array<string,string>, dark:array<string,string>, shared:array<string,string>}
	 */
	public static function complete(array $tokens): array {
		$out = ['light' => [], 'dark' => [], 'shared' => []];
		foreach (['light', 'dark'] as $scheme) {
			$given = is_array($tokens[$scheme] ?? null) ? $tokens[$scheme] : [];
			foreach (self::COLORS as $token) {
				$value = is_string($given[$token] ?? null) ? self::safeValue($given[$token]) : null;
				if ($token === 'accent' && $value !== null) {
					$value = self::hex($value);
				}
				$out[$scheme][$token] = $value ?? self::DEFAULTS[$scheme][$token];
			}
		}
		// A system with one accent uses it in both schemes.
		$givenLight = is_array($tokens['light'] ?? null) ? $tokens['light'] : [];
		$givenDark  = is_array($tokens['dark'] ?? null) ? $tokens['dark'] : [];
		if (isset($givenLight['accent']) && ! isset($givenDark['accent'])) {
			$out['dark']['accent'] = $out['light']['accent'];
		}
		foreach (['light', 'dark'] as $scheme) {
			$given = $scheme === 'light' ? $givenLight : $givenDark;
			if (! isset($given['on-accent']) && preg_match('/^#[0-9a-f]{6}$/', $out[$scheme]['accent']) === 1) {
				$out[$scheme]['on-accent'] = \AgentBrain\Modules\Artifacts\Design::onColor($out[$scheme]['accent']);
			}
		}

		$shared = is_array($tokens['shared'] ?? null) ? $tokens['shared'] : [];
		foreach (self::SHARED as $token) {
			$value = is_string($shared[$token] ?? null) ? self::safeValue($shared[$token]) : null;
			if ($value !== null && str_starts_with($token, 'font-')) {
				$value = self::fontStack($value, self::DEFAULTS['shared'][$token]);
			}
			if ($token === 'heading-case' && ! in_array($value, ['none', 'uppercase'], true)) {
				$value = null;
			}
			$out['shared'][$token] = $value ?? self::DEFAULTS['shared'][$token];
		}

		return $out;
	}

	/**
	 * Top-level rule blocks: [media condition, selector, declarations],
	 * one level of @media deep. Other at-rules are skipped.
	 *
	 * @return array<int, array{0:string, 1:string, 2:string}>
	 */
	private static function blocks(string $css, string $media = ''): array {
		$out = [];
		$len = strlen($css);
		$i   = 0;
		while ($i < $len) {
			$open = strpos($css, '{', $i);
			if ($open === false) {
				break;
			}
			$head  = trim(substr($css, $i, $open - $i));
			$depth = 1;
			$j     = $open + 1;
			while ($j < $len && $depth > 0) {
				if ($css[$j] === '{') {
					++$depth;
				} elseif ($css[$j] === '}') {
					--$depth;
				}
				++$j;
			}
			$body = substr($css, $open + 1, max(0, $j - $open - 2));
			// A statement at-rule (@import ...;) before the block belongs to nobody.
			$head = trim((string) preg_replace('/^(?:@[a-z-]+[^;{]*;\s*)+/i', '', $head));
			if (str_starts_with($head, '@media')) {
				if ($media === '') {
					$out = array_merge($out, self::blocks($body, $head));
				}
			} elseif ($head !== '' && $head[0] !== '@') {
				$out[] = [$media, $head, $body];
			}
			$i = $j;
		}

		return $out;
	}

	/**
	 * @return array<string, string> property => value (last one wins)
	 */
	private static function declarations(string $body): array {
		$out = [];
		foreach (explode(';', $body) as $decl) {
			$at = strpos($decl, ':');
			if ($at === false) {
				continue;
			}
			$name = strtolower(trim(substr($decl, 0, $at)));
			$value = trim(substr($decl, $at + 1));
			if ($name !== '' && $value !== '' && preg_match('/^(?:--[a-z0-9_-]+|color-scheme)$/', $name) === 1) {
				$out[$name] = $value;
			}
		}

		return $out;
	}

	/**
	 * Which scheme a :root block sets: 'base', 'light', 'dark', or null
	 * for any other rule.
	 */
	private static function schemeOf(string $selector, string $media): ?string {
		$fromMedia = preg_match('/prefers-color-scheme\s*:\s*(light|dark)/i', $media, $m) === 1 ? strtolower($m[1]) : null;
		if ($media !== '' && $fromMedia === null) {
			return null;
		}

		$best = null;
		foreach (explode(',', $selector) as $one) {
			$s = strtolower((string) preg_replace('/[\s"\']+/', '', $one));
			if (preg_match('/^(?::root|html)/', $s) !== 1 && ! str_starts_with($s, '[data-theme')) {
				continue;
			}
			$rest = (string) preg_replace('/^(?::root|html)/', '', $s);
			$rest = (string) preg_replace('/:not\([^)]*\)/', '', $rest);
			if ($rest === '') {
				$best = $fromMedia ?? 'base';
				break;
			}
			if (preg_match('/^(?:\[data-(?:theme|color-scheme|mode)=(light|dark)\]|\.(light|dark)(?:-theme|-mode)?)$/', $rest, $t) === 1) {
				$best = $t[1] !== '' ? $t[1] : $t[2];
			}
		}

		return $best;
	}

	/**
	 * A token's value from a stylesheet's variables, resolving var()
	 * references within it; null when absent or unusable.
	 *
	 * @param array<string, string> $map
	 */
	private static function pick(string $token, array $map): ?string {
		foreach (array_merge(['tomatio-' . $token], self::ALIASES[$token]) as $name) {
			if (! isset($map[$name])) {
				continue;
			}
			$value = self::resolve($map[$name], $map);
			$value = $value !== null ? self::safeValue($value) : null;
			if ($value !== null) {
				return $value;
			}
		}

		return null;
	}

	/**
	 * @param array<string, string> $map
	 */
	private static function resolve(string $value, array $map, int $depth = 0): ?string {
		if ($depth > 6) {
			return null;
		}
		if (preg_match('/var\(\s*--([a-z0-9_-]+)\s*(?:,\s*([^()]*))?\)/i', $value, $m) !== 1) {
			return $value;
		}
		$name = strtolower($m[1]);
		$with = isset($map[$name]) ? $map[$name] : (isset($m[2]) && trim($m[2]) !== '' ? trim($m[2]) : null);
		if ($with === null) {
			return null;
		}

		return self::resolve(str_replace($m[0], $with, $value), $map, $depth + 1);
	}

	/**
	 * A value fit to print inside a declaration: colours, font stacks,
	 * lengths and shadows only. No url(), no escapes, nothing that ends
	 * the declaration or the style element.
	 */
	public static function safeValue(string $value): ?string {
		$value = trim((string) preg_replace('/\s+/', ' ', $value));
		if ($value === '' || strlen($value) > 300) {
			return null;
		}
		if (preg_match('/[;{}<>\\\\@!]|url\s*\(|expression|javascript:|var\s*\(/i', $value) === 1) {
			return null;
		}

		return preg_match('/^[#a-zA-Z0-9\s,.%()"\'+\/-]+$/', $value) === 1 ? $value : null;
	}

	/** A colour as six-digit lower-case hex, or null when it is not hex. */
	public static function hex(string $value): ?string {
		$value = strtolower(trim($value));
		if (preg_match('/^#([0-9a-f])([0-9a-f])([0-9a-f])$/', $value, $m) === 1) {
			return '#' . $m[1] . $m[1] . $m[2] . $m[2] . $m[3] . $m[3];
		}

		return preg_match('/^#[0-9a-f]{6}$/', $value) === 1 ? $value : null;
	}

	/**
	 * A font stack that ends in a generic family, so a face that does not
	 * load (sandboxed pages load no outside fonts) falls back acceptably; a
	 * "Black" display face falls back to Arial Black first.
	 */
	private static function fontStack(string $stack, string $fallback): string {
		$generic = '/\b(?:sans-serif|serif|monospace|system-ui|ui-sans-serif|ui-serif|ui-monospace|cursive|fantasy)\b/i';
		if (preg_match('/^\s*["\']?[^,"\']*\bBlack\b/i', $stack) === 1 && stripos($stack, 'Arial Black') === false) {
			$parts = array_map('trim', explode(',', $stack));
			array_splice($parts, 1, 0, ['"Arial Black"']);
			$stack = implode(', ', $parts);
		}

		return preg_match($generic, $stack) === 1 ? $stack : $stack . ', ' . $fallback;
	}

	// Printing ---------------------------------------------------------------

	/**
	 * The contract as `--tomatio-*` custom properties: light on :root, dark
	 * under prefers-color-scheme (unless the page forces light) and under
	 * [data-theme="dark"].
	 *
	 * @param array{light:array<string,string>, dark:array<string,string>, shared:array<string,string>} $tokens
	 */
	public static function variablesCss(array $tokens): string {
		$light = self::declare($tokens['light']);
		$dark  = self::declare($tokens['dark']);

		return ':root{' . $light . ';' . self::declare($tokens['shared']) . '}'
			. '@media (prefers-color-scheme: dark){:root:not([data-theme="light"]){' . $dark . '}}'
			. ':root[data-theme="dark"]{' . $dark . '}';
	}

	/**
	 * @param array<string, string> $values
	 */
	private static function declare(array $values): string {
		$out = [];
		foreach ($values as $token => $value) {
			$out[] = '--tomatio-' . $token . ':' . $value;
		}

		return implode(';', $out);
	}

	/**
	 * The tags a page puts in its head to follow the brain's design system:
	 * the fonts stylesheet, then a style element with the contract and the
	 * page's own $pageCss, which points its variables at `--tomatio-*`.
	 * '' when the brain has no design system.
	 */
	public static function headTags(string $pageCss): string {
		$tokens = self::tokens();
		if ($tokens === null) {
			return '';
		}

		return self::fontLink($tokens['fonts_url'])
			. '<style id="' . self::STYLE_ID . '">' . str_ireplace('</style', '<\/style', self::variablesCss($tokens) . $pageCss) . '</style>';
	}

	/** The fonts stylesheet's link tag, or ''. */
	public static function fontLink(string $url): string {
		$url = self::validUrl($url);

		return $url !== null ? '<link rel="stylesheet" href="' . esc_url($url, ['https', 'http']) . '">' : '';
	}

	/** Echo `tomatio/design_head` into a string. */
	public static function designHead(): string {
		if (! \AgentBrain\Core\Hooks::has('design_head')) {
			return '';
		}
		ob_start();
		\AgentBrain\Core\Hooks::action('design_head');

		return (string) ob_get_clean();
	}

	/**
	 * The artifacts' part (Artifacts\Design, appended after brain.css): the
	 * contract, brain.css's tokens pointed at it (strong enough to beat
	 * brain.css's dark blocks), and the heading case. '' without a system.
	 */
	public static function artifactCss(): string {
		$tokens = self::tokens();
		if ($tokens === null) {
			return '';
		}

		return self::variablesCss($tokens)
			. ':root:root:root{--ab-bg:var(--tomatio-ground);--ab-surface:var(--tomatio-elevated);--ab-fg:var(--tomatio-ink);'
			. '--ab-muted:var(--tomatio-ink-soft);--ab-line:var(--tomatio-rule);--ab-font-display:var(--tomatio-font-display);'
			. '--ab-font-body:var(--tomatio-font-body);--ab-font-mono:var(--tomatio-font-mono);--ab-radius:var(--tomatio-radius);--ab-shadow:var(--tomatio-shadow)}'
			. ':where(.ab-doc h1, .ab-doc h2, .ab-doc h3){text-transform:var(--tomatio-heading-case)}'
			// The brand line looks like the home page's lockup: the system's case and corners.
			. '.ab-brand{text-transform:var(--tomatio-heading-case)}.ab-brand::before,.ab-brand img{border-radius:var(--tomatio-radius)}';
	}

	/**
	 * Accent declarations for Artifacts\Design::accentTokens() when the
	 * brand accent is the system's: its own light and dark accents and the
	 * text on them. null otherwise.
	 */
	public static function accentTokens(string $brandAccent): ?string {
		$tokens = self::tokens();
		if ($tokens === null || $brandAccent !== ($tokens['light']['accent'] ?? '')) {
			return null;
		}

		$light = $tokens['light'];
		$dark  = $tokens['dark'];

		return '--ab-accent:' . $light['accent'] . ';--ab-accent-soft:color-mix(in srgb, ' . $light['accent'] . ' 14%, ' . $light['ground'] . ')'
			. ';--ab-accent-ink:' . $light['accent'] . ';--ab-accent-dark:' . $dark['accent']
			. ';--ab-accent-soft-dark:color-mix(in srgb, ' . $dark['accent'] . ' 24%, ' . $dark['ground'] . ')'
			. ';--ab-on-accent:' . $light['on-accent'] . ';--ab-on-accent-dark:' . $dark['on-accent'];
	}

	// The sign-in page -------------------------------------------------------

	/** The sign-in page in the system's colours, fonts and corners. */
	public static function loginStyle(): void {
		$tokens = self::tokens();
		if ($tokens === null || ! DedicatedSite::enabled()) {
			return;
		}

		if ($tokens['fonts_url'] !== '' && self::validUrl($tokens['fonts_url']) !== null) {
			wp_enqueue_style('agent-brain-design-fonts', (string) self::validUrl($tokens['fonts_url']), [], null); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- an outside stylesheet; its own address carries any version.
		}
		wp_register_style('agent-brain-design', false, [], null); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- inline only.
		wp_enqueue_style('agent-brain-design');
		wp_add_inline_style('agent-brain-design', self::variablesCss($tokens) . self::loginCss());
	}

	/** `tomatio/design_head` on the sign-in page of a dedicated brain. */
	public static function loginHead(): void {
		if (DedicatedSite::enabled()) {
			echo self::designHead(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- tags printed by the site's own hooks.
		}
	}

	private static function loginCss(): string {
		return ':root{color-scheme:light dark}'
			. 'body.login{background:var(--tomatio-ground);color:var(--tomatio-ink);font-family:var(--tomatio-font-body)}'
			. '.login form{background:var(--tomatio-elevated);border:1px solid var(--tomatio-rule);border-radius:var(--tomatio-radius);box-shadow:var(--tomatio-shadow)}'
			. '.login label,.login .description{color:var(--tomatio-ink-soft)}'
			. '.login input[type=text],.login input[type=password],.login input[type=email]{background:var(--tomatio-ground);color:var(--tomatio-ink);border-color:var(--tomatio-rule-strong);border-radius:var(--tomatio-radius)}'
			. '.login input:focus{border-color:var(--tomatio-accent);box-shadow:0 0 0 1px var(--tomatio-accent)}'
			. '.wp-core-ui .button-primary{background:var(--tomatio-accent);border-color:var(--tomatio-accent);color:var(--tomatio-on-accent);border-radius:var(--tomatio-radius);font-family:var(--tomatio-font-display);text-transform:var(--tomatio-heading-case)}'
			. '.wp-core-ui .button-primary:hover,.wp-core-ui .button-primary:focus{background:var(--tomatio-accent);border-color:var(--tomatio-accent);color:var(--tomatio-on-accent);filter:brightness(1.08)}'
			. '.wp-core-ui .button-secondary,.login .button.wp-hide-pw{color:var(--tomatio-ink-soft)}'
			. '.login #nav a,.login #backtoblog a,.login .privacy-policy-page-link a,.login .ab-app-link{color:var(--tomatio-ink-soft)}'
			. '.login #nav a:hover,.login #backtoblog a:hover{color:var(--tomatio-accent)}'
			. '.login .message,.login .notice,.login .success{background:var(--tomatio-elevated);color:var(--tomatio-ink);border-left-color:var(--tomatio-accent)}'
			. '.login #login_error,.login .notice-error{background:var(--tomatio-elevated);color:var(--tomatio-ink)}'
			. 'input[type=checkbox]{accent-color:var(--tomatio-accent)}';
	}

	// Settings > Site ------------------------------------------------------

	/** Settings > Site: the design system card (SettingsHub checked the capability). */
	public static function renderBody(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only result flags set by our own redirect.
		if (isset($_GET['ab_design_saved'])) {
			echo Notices::html('success', __('Design system saved.', 'tomatio')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Notices::html() escapes.
		}
		$error = isset($_GET['ab_design_error']) ? get_transient('ab_design_error_' . get_current_user_id()) : false;
		if (is_string($error) && $error !== '') {
			echo Notices::html('error', $error); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Notices::html() escapes.
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$setting = self::setting();
		$tokens  = self::tokens();

		$now = $setting['url'] !== ''
			? '<code>' . esc_html($setting['url']) . '</code> · '
				/* translators: %s: a human time difference such as "3 hours". */
				. esc_html(sprintf(__('read %s ago', 'tomatio'), human_time_diff(max(1, $setting['fetched_at']), time())))
			: esc_html__('None: TomaTío\'s own look with the brain\'s accent.', 'tomatio');
		if ($setting['error'] !== '') {
			/* translators: %s: why the last reading failed. */
			$now .= '<br><b>' . esc_html(sprintf(__('The last reading failed, so the one before stays: %s', 'tomatio'), $setting['error'])) . '</b>';
		}

		echo '<section class="ab-ui-card"><h3 class="ab-ui-kicker">' . esc_html__('Design system', 'tomatio') . '</h3>';
		echo '<p class="description">' . esc_html__('The address of your design system\'s stylesheet. Its colours (light and dark), fonts, corners and heading case then style the home pages, the sign-in and consent pages, and every document and HTML page of the brain. The stylesheet is read now and twice a day; only its values are used. Leave it empty for TomaTío\'s own look.', 'tomatio') . '</p>';
		echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
		wp_nonce_field(self::ACTION);
		echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '" />';
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui escapes what it emits.
		echo Ui::setting(
			__('Stylesheet', 'tomatio'),
			$now,
			'<input type="url" name="ab_design_url" id="ab-design-url" class="regular-text" placeholder="https://" value="' . esc_attr($setting['url']) . '" />',
			'ab-design-url',
			'<p>' . esc_html__('Custom properties on :root are read: --tomatio-ground, --tomatio-ink, --tomatio-accent and the rest of the contract, or common names such as --bg, --ink, --ink-soft, --rule, --accent and --on-accent. Dark values come from a prefers-color-scheme: dark block or [data-theme="dark"].', 'tomatio') . '</p>'
		);
		echo Ui::setting(
			__('Fonts stylesheet', 'tomatio'),
			$setting['fonts_url'] !== '' ? '<code>' . esc_html($setting['fonts_url']) . '</code>' : esc_html__('Optional. Without it, the system\'s fonts fall back to system fonts.', 'tomatio'),
			'<input type="url" name="ab_design_fonts_url" id="ab-design-fonts-url" class="regular-text" placeholder="https://fonts.googleapis.com/css2?family=…" value="' . esc_attr($setting['fonts_url']) . '" />',
			'ab-design-fonts-url',
			'<p>' . esc_html__('Loaded on the home pages and the sign-in and consent pages. Shared documents and pages run sandboxed and load no outside fonts, so they use the fallback faces in the system\'s font stacks.', 'tomatio') . '</p>'
		);
		$published = DesignSystemPublic::url();
		echo Ui::setting(
			__('Publish the design system', 'tomatio'),
			$setting['publish']
				/* translators: %s: the address of the published design system. */
				? sprintf(esc_html__('On: anyone can read it at %s', 'tomatio'), '<code>' . esc_html($published) . '</code>')
				: esc_html__('Off. When on, other brains, sites and agents can use this brain\'s tokens. Only the tokens, the brain\'s name and its mark are shown, never brain content.', 'tomatio'),
			Ui::toggle('ab_design_publish', 'ab-design-publish', $setting['publish']),
			'ab-design-publish'
		);
		echo Ui::saveBar('ab_design_submit', __('Save design system', 'tomatio'));
		// phpcs:enable
		echo '</form>';
		if ($tokens !== null) {
			echo self::swatches($tokens); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- swatches() escapes; values passed safeValue().
		}
		echo '</section>';
	}

	/**
	 * A row of colour chips per scheme, for Settings and the published page.
	 *
	 * @param array{light:array<string,string>, dark:array<string,string>, shared:array<string,string>} $tokens
	 */
	public static function swatches(array $tokens): string {
		$out = '';
		foreach (['light' => __('Light', 'tomatio'), 'dark' => __('Dark', 'tomatio')] as $scheme => $label) {
			$out .= '<div class="ab-design-swatches" style="display:flex;flex-wrap:wrap;gap:6px;align-items:center;margin:8px 0">'
				. '<span style="min-width:4em">' . esc_html($label) . '</span>';
			foreach (self::COLORS as $token) {
				$out .= '<span title="' . esc_attr($token . ': ' . $tokens[$scheme][$token]) . '" style="display:inline-block;width:28px;height:28px;border-radius:6px;border:1px solid rgba(127,127,127,.35);background:' . esc_attr($tokens[$scheme][$token]) . '"></span>';
			}
			$out .= '</div>';
		}

		return $out;
	}

	public static function handleSave(): void {
		if (! current_user_can(SettingsHub::CAPABILITY)) {
			wp_die(esc_html__('You do not have permission to manage TomaTío settings.', 'tomatio'), 403);
		}

		check_admin_referer(self::ACTION);

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- set() validates every field.
		$result = self::saveFromRequest((array) wp_unslash($_POST), get_current_user_id());
		if ($result instanceof WP_Error) {
			set_transient('ab_design_error_' . get_current_user_id(), $result->get_error_message(), 5 * MINUTE_IN_SECONDS);
			wp_safe_redirect(SettingsHub::url(SettingsHub::TAB_SITE, ['ab_design_error' => '1']));
			exit;
		}

		wp_safe_redirect(SettingsHub::url(SettingsHub::TAB_SITE, ['ab_design_saved' => '1']));
		exit;
	}

	/**
	 * The Settings form's save, without the redirect (testable).
	 *
	 * @param array<string, mixed> $post Unslashed request fields.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function saveFromRequest(array $post, int $actorId) {
		if (! self::canManage($actorId)) {
			return new WP_Error('ab_forbidden', __('Only administrators and managers can change the design system.', 'tomatio'), ['status' => 403]);
		}

		$url   = is_string($post['ab_design_url'] ?? null) ? $post['ab_design_url'] : '';
		$fonts = is_string($post['ab_design_fonts_url'] ?? null) ? $post['ab_design_fonts_url'] : '';

		// Every save reads the stylesheet again, so Save is also "check now".
		return self::set($actorId, $url, $fonts, ! empty($post['ab_design_publish']), 'settings');
	}

	/**
	 * @param array<string, mixed> $before
	 * @param array<string, mixed> $after
	 */
	private static function audit(int $actorId, string $via, array $before, array $after): void {
		\AgentBrain\Core\Hooks::action('audit', [
			'actor_id'    => $actorId,
			'event'       => self::AUDIT_EVENT,
			'status'      => 'ok',
			'object_type' => 'option',
			'object_id'   => self::OPTION,
			'meta'        => [
				'via'       => $via,
				'url'       => $after['url'],
				'fonts_url' => $after['fonts_url'],
				'publish'   => $after['publish'],
				'previous'  => $before['url'],
			],
		]);
	}
}
