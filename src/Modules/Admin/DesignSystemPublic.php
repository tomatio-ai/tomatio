<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Admin;

/**
 * #805, B306: a brain publishes its design system, when a curator turns
 * that on (Settings > Site, off by default), so other brains, sites and
 * agents can use it:
 *
 * - /design/            a readable page: the colours light and dark, the
 *                       fonts, corners and heading case, and how to use it
 * - /design/tokens.css  the token contract as `--tomatio-*` custom
 *                       properties, light and dark (another brain can name
 *                       this address as its own design system)
 * - /design/tokens.json the same tokens as JSON
 *
 * Only the tokens, the brain's name and its mark: never brain content. The
 * contract is the brain's design system, or TomaTío's look with its accent
 * when it has none. Off, these addresses are left to WordPress.
 */
final class DesignSystemPublic {

	public const PATH = '/design';

	public static function register(): void {
		add_action('template_redirect', [self::class, 'maybeServe'], 0);
	}

	/** The published page's address. */
	public static function url(): string {
		return home_url(self::PATH . '/');
	}

	/** Whether the brain publishes its design system. */
	public static function on(): bool {
		return DesignSystem::setting()['publish'];
	}

	public static function maybeServe(): void {
		$response = self::respond(\AgentBrain\Modules\OAuth\WellKnown::requestPath());
		if ($response === null) {
			return;
		}

		status_header(200);
		foreach ($response['headers'] as $name => $value) {
			header($name . ': ' . $value);
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built escaped (page) or from checked token values (CSS, JSON).
		echo $response['body'];
		exit;
	}

	/**
	 * What a path gets, or null when it is not a published address (or
	 * publishing is off). Pure routing, testable without exiting.
	 *
	 * @return array{headers:array<string, string>, body:string}|null
	 */
	public static function respond(string $path): ?array {
		// Below the site's own path when WordPress lives in a folder.
		$base = untrailingslashit((string) wp_parse_url(home_url('/'), PHP_URL_PATH));
		$path = untrailingslashit($path);
		if ($base !== '' && str_starts_with($path, $base . '/')) {
			$path = substr($path, strlen($base));
		}
		if (! in_array($path, [self::PATH, self::PATH . '/tokens.css', self::PATH . '/tokens.json'], true) || ! self::on()) {
			return null;
		}

		$open = [
			'Access-Control-Allow-Origin' => '*',
			'Cache-Control'               => 'public, max-age=3600',
			'X-Content-Type-Options'      => 'nosniff',
		];
		if ($path === self::PATH . '/tokens.css') {
			return ['headers' => ['Content-Type' => 'text/css; charset=utf-8'] + $open, 'body' => self::css()];
		}
		if ($path === self::PATH . '/tokens.json') {
			return ['headers' => ['Content-Type' => 'application/json; charset=utf-8'] + $open, 'body' => (string) wp_json_encode(self::json(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)];
		}

		return [
			'headers' => [
				'Content-Type'            => 'text/html; charset=utf-8',
				'Cache-Control'           => 'public, max-age=600',
				'X-Content-Type-Options'  => 'nosniff',
				'Referrer-Policy'         => 'no-referrer',
				'Content-Security-Policy' => "default-src 'none'; img-src data: https:; style-src 'unsafe-inline' https:; font-src https: data:; base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
			],
			'body'    => self::page(),
		];
	}

	/** The contract as a stylesheet another brain or site can load or read. */
	public static function css(): string {
		$contract = DesignSystem::contract();
		$name     = BrandIcon::name();
		$fonts    = DesignSystem::validUrl($contract['fonts_url']);

		return ($fonts !== null ? '@import url("' . str_replace(['"', '\\'], ['%22', '%5C'], $fonts) . '");' . "\n" : '')
			. '/* ' . str_replace('*/', '* /', $name) . ': design tokens (TomaTío token contract, --tomatio-*), light and dark. ' . self::url() . " */\n"
			. str_replace(['{', ';', '}'], ["{\n  ", ";\n  ", "\n}\n"], DesignSystem::variablesCss($contract))
			. ':root{color-scheme:light dark}' . "\n";
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function json(): array {
		$contract = DesignSystem::contract();

		return [
			'name'      => BrandIcon::name(),
			'contract'  => 'tomatio/1',
			'light'     => $contract['light'],
			'dark'      => $contract['dark'],
			'shared'    => $contract['shared'],
			'fonts_url' => $contract['fonts_url'],
			'css'       => home_url(self::PATH . '/tokens.css'),
		];
	}

	/** The readable page, in the system itself. */
	public static function page(): string {
		$contract = DesignSystem::contract();
		$name     = BrandIcon::name();
		$logo     = esc_url(HomePage::logo(), ['https', 'http', 'data']);
		$cssUrl   = home_url(self::PATH . '/tokens.css');

		$rows = '';
		foreach (DesignSystem::COLORS as $token) {
			$rows .= '<tr><th><code>--tomatio-' . esc_html($token) . '</code></th>';
			foreach (['light', 'dark'] as $scheme) {
				$value = $contract[$scheme][$token];
				$rows .= '<td><span class="chip" style="background:' . esc_attr($value) . '"></span><code>' . esc_html($value) . '</code></td>';
			}
			$rows .= '</tr>';
		}
		$shared = '';
		foreach (DesignSystem::SHARED as $token) {
			$value   = $contract['shared'][$token];
			$sample  = str_starts_with($token, 'font-') ? '<span style="font-family:' . esc_attr($value) . '">' . esc_html__('The quick brown fox', 'tomatio') . '</span><br>' : '';
			$shared .= '<tr><th><code>--tomatio-' . esc_html($token) . '</code></th><td colspan="2">' . $sample . '<code>' . esc_html($value) . '</code></td></tr>';
		}

		$icons = has_site_icon() ? (static function (): string {
			ob_start();
			wp_site_icon();

			return (string) ob_get_clean();
		})() : BrandChrome::faviconTags();

		return '<!DOCTYPE html><html lang="' . esc_attr(get_bloginfo('language')) . '"><head><meta charset="utf-8">'
			. '<meta name="viewport" content="width=device-width, initial-scale=1">'
			/* translators: %s: site or brand name. */
			. '<title>' . esc_html(sprintf(__('%s design system', 'tomatio'), $name)) . '</title>'
			. $icons
			. DesignSystem::fontLink($contract['fonts_url'])
			. '<style>' . DesignSystem::variablesCss($contract) . self::pageCss() . '</style></head><body><main>'
			. '<header><img src="' . $logo . '" alt=""><span>' . esc_html($name) . '</span></header>'
			/* translators: %s: site or brand name. */
			. '<h1>' . esc_html(sprintf(__('%s design system', 'tomatio'), $name)) . '</h1>'
			. '<p class="lede">' . esc_html__('The design tokens this brain uses, light and dark, in TomaTío\'s token contract. Load the stylesheet, or name its address as another brain\'s design system.', 'tomatio') . '</p>'
			. '<p><code class="addr">' . esc_html($cssUrl) . '</code></p>'
			. '<pre><code>' . esc_html('<link rel="stylesheet" href="' . $cssUrl . '">') . "\n" . esc_html('color: var(--tomatio-ink); background: var(--tomatio-ground);') . '</code></pre>'
			. '<h2>' . esc_html__('Colours', 'tomatio') . '</h2>'
			. '<table><thead><tr><th>' . esc_html__('Token', 'tomatio') . '</th><th>' . esc_html__('Light', 'tomatio') . '</th><th>' . esc_html__('Dark', 'tomatio') . '</th></tr></thead><tbody>' . $rows . '</tbody></table>'
			. '<h2>' . esc_html__('Type and shape', 'tomatio') . '</h2>'
			. '<table><tbody>' . $shared . '</tbody></table>'
			. '<p class="btns"><a class="btn" href="' . esc_url($cssUrl) . '">tokens.css</a> <a class="btn ghost" href="' . esc_url(home_url(self::PATH . '/tokens.json')) . '">tokens.json</a></p>'
			. '<footer>' . esc_html__('Only design tokens are published here, never brain content.', 'tomatio') . '</footer>'
			. '</main></body></html>';
	}

	private static function pageCss(): string {
		return ':root{color-scheme:light dark}*{box-sizing:border-box}'
			. 'body{margin:0;background:var(--tomatio-ground);color:var(--tomatio-ink);font:16px/1.6 var(--tomatio-font-body);-webkit-font-smoothing:antialiased}'
			. 'main{max-width:880px;margin:0 auto;padding:32px 20px 64px}'
			. 'header{display:flex;align-items:center;gap:12px;padding-bottom:20px;border-bottom:1px solid var(--tomatio-rule);margin-bottom:40px;font-family:var(--tomatio-font-display);font-weight:700;text-transform:var(--tomatio-heading-case)}'
			. 'header img{width:32px;height:32px;border-radius:var(--tomatio-radius)}'
			. 'h1,h2{font-family:var(--tomatio-font-display);text-transform:var(--tomatio-heading-case);line-height:1.1;letter-spacing:-.01em}'
			. 'h1{font-size:clamp(32px,5vw,52px);margin:0 0 12px}h2{font-size:22px;margin:40px 0 12px}'
			. '.lede{color:var(--tomatio-ink-soft);max-width:60ch}'
			. 'code{font-family:var(--tomatio-font-mono);font-size:.88em}'
			. '.addr{display:inline-block;padding:8px 12px;background:var(--tomatio-elevated);border:1px solid var(--tomatio-rule-strong);border-radius:var(--tomatio-radius);overflow-wrap:anywhere}'
			. 'pre{background:var(--tomatio-card);border:1px solid var(--tomatio-rule);border-radius:var(--tomatio-radius);padding:12px 14px;overflow:auto}'
			. '.ab-draft pre{white-space:pre-wrap;overflow-wrap:anywhere}'
			. 'table{width:100%;border-collapse:collapse;background:var(--tomatio-elevated);border:1px solid var(--tomatio-rule);border-radius:var(--tomatio-radius);box-shadow:var(--tomatio-shadow)}'
			. 'th,td{text-align:left;padding:9px 12px;border-bottom:1px solid var(--tomatio-rule);vertical-align:middle}'
			. 'thead th{font-size:12px;text-transform:uppercase;letter-spacing:.08em;color:var(--tomatio-ink-mute)}'
			. '.chip{display:inline-block;width:22px;height:22px;border-radius:6px;border:1px solid var(--tomatio-rule-strong);vertical-align:middle;margin-right:8px}'
			. '.btn{display:inline-block;padding:10px 16px;border-radius:var(--tomatio-radius);background:var(--tomatio-accent);color:var(--tomatio-on-accent);text-decoration:none;font-weight:600}'
			. '.btn.ghost{background:transparent;color:var(--tomatio-ink);border:1px solid var(--tomatio-rule-strong)}'
			. '.btns{margin-top:28px}footer{margin-top:48px;padding-top:16px;border-top:1px solid var(--tomatio-rule);color:var(--tomatio-ink-mute);font-size:14px}';
	}
}
