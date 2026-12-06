<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Artifacts;

/**
 * Sandboxed artifact previews (#55) and share-link serving (#286).
 *
 * Two modes, preview host takes precedence:
 *
 * - Preview-host mode (a saved `ab_preview_host`): share pages are served
 *   only on that exact host, exactly as before #286.
 * - Same-address mode (the default, no preview host configured): share
 *   pages are served at this site's own address under /share/{id}/{token}/,
 *   so sharing works on a fresh install with no DNS, no extra certificate
 *   and no settings. The same strict sandbox CSP is applied per response;
 *   the render path also forces the request logged-out so a signed-in
 *   wp-admin session is never honoured while serving a share page.
 */
class Preview {

	public const OPTION_HOST = 'ab_preview_host';

	public const CSP = "default-src 'none'; img-src data: https:; style-src 'unsafe-inline'; sandbox";

	/** #1337: CSP with the brain's font hosts (Admin\DesignSystem), when it lists any. */
	public static function csp(): string {
		return \AgentBrain\Modules\Admin\DesignSystem::withFontHosts( self::CSP );
	}

	public const MODE_PREVIEW_HOST = 'preview_host';
	public const MODE_SITE_ADDRESS = 'site_address';

	/**
	 * Whether share pages can be served at all: an effective host exists.
	 * Since #286 this is effectively always true (the site address is the
	 * fallback); the sharing kill switch lives in Sharing\Config.
	 */
	public static function isEnabled(): bool {
		return self::effectiveHost()['host'] !== '';
	}

	/**
	 * #800: the preview host the hosting supplies when nothing is saved (a
	 * default_option_ filter, such as AB_PREVIEW_HOST on hosted brains), or ''.
	 */
	public static function defaultHost(): string {
		return strtolower( trim( (string) apply_filters( 'default_option_' . self::OPTION_HOST, '', self::OPTION_HOST, false ) ) );
	}

	public static function configuredHost(): string {
		return trim( (string) get_option( self::OPTION_HOST, '' ) );
	}

	/**
	 * The address share links are served on, and where it came from.
	 *
	 * @return array{host:string,mode:string,source:string} mode is one of the
	 *         MODE_* constants; source is a human-readable origin of the value.
	 */
	public static function effectiveHost(): array {
		$configured = self::configuredHost();
		if ( $configured !== '' ) {
			// wp_load_alloptions() is read before any option_ /
			// default_option_ filter, so this tells a saved row apart from a
			// value a filter or the environment supplies at runtime.
			$saved = function_exists( 'wp_load_alloptions' ) && array_key_exists( self::OPTION_HOST, wp_load_alloptions() );

			return [
				'host'   => $configured,
				'mode'   => self::MODE_PREVIEW_HOST,
				'source' => $saved ? __( 'preview host (saved setting)', 'tomatio' ) : __( 'preview host (a filter or the environment)', 'tomatio' ),
			];
		}

		$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );

		return [
			'host'   => $host,
			'mode'   => self::MODE_SITE_ADDRESS,
			'source' => __( 'this site\'s own address (default: no preview host configured)', 'tomatio' ),
		];
	}

	public static function isPreviewHost( string $requestHost ): bool {
		$configured = self::configuredHost();

		return $configured !== '' && hash_equals( strtolower( $configured ), strtolower( trim( $requestHost ) ) );
	}

	/**
	 * The hosts this WordPress install answers to (home and site URLs),
	 * compared without ports and case-insensitively.
	 *
	 * @return string[]
	 */
	public static function siteHosts(): array {
		$hosts = [];
		foreach ( [ home_url(), site_url() ] as $url ) {
			$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
			if ( $host !== '' ) {
				$hosts[ $host ] = true;
			}
		}

		return array_keys( $hosts );
	}

	/**
	 * #286: whether this request's host may be served share pages. The
	 * preview host, when configured, is the ONLY answer (precedence); with no
	 * preview host, the site's own address serves them (same-address mode).
	 */
	public static function servesShareRequests( string $requestHost ): bool {
		if ( self::isPreviewHost( $requestHost ) ) {
			return true;
		}

		if ( self::configuredHost() !== '' ) {
			return false;
		}

		return self::isSiteHost( $requestHost );
	}

	/**
	 * #857: whether a request's Host header names this site. siteHosts() has
	 * no ports, but the header keeps one (127.0.0.1:9400 on a local
	 * WordPress Playground brain, example.com:8080), so the port is dropped
	 * before comparing.
	 */
	public static function isSiteHost( string $requestHost ): bool {
		$requestHost = self::withoutPort( strtolower( trim( $requestHost ) ) );
		foreach ( self::siteHosts() as $site ) {
			if ( hash_equals( $site, $requestHost ) ) {
				return true;
			}
		}

		return false;
	}

	/** A Host header without its port: example.com:8080 → example.com, [::1]:9400 → [::1]. */
	public static function withoutPort( string $host ): string {
		if ( str_starts_with( $host, '[' ) ) {
			$end = strpos( $host, ']' );

			return $end === false ? $host : substr( $host, 0, $end + 1 );
		}

		return preg_replace( '/:\d+$/', '', $host ) ?? $host;
	}

	/**
	 * #286: the /share/ path shapes the same-address entry point intercepts
	 * on the main host (mirrors the private-mode allowlist): the reachability
	 * probe and token paths, including the files below a token.
	 */
	public static function isSharePath( string $path ): bool {
		return preg_match( '#^/share/_whoami$#', $path ) === 1
			|| preg_match( '#^/share/\d+/[A-Za-z0-9_-]+(?:/(?:[A-Za-z0-9_-](?:[A-Za-z0-9._ -]|%20)*/?)*)?$#', $path ) === 1
			// #1375: a friendly name of a public link.
			|| preg_match( \AgentBrain\Modules\Sharing\ShareNames::PATH_PATTERN, $path ) === 1;
	}

	/**
	 * Runs on template_redirect.
	 *
	 * Preview-host mode: unchanged from #55 — activates only on the exact
	 * configured host, sets the strict CSP for every response there and
	 * forces the request logged-out.
	 *
	 * Same-address mode (no preview host): activates only on a site host and
	 * only for /share/ paths; forces the request logged-out (the signed-in
	 * wp-admin session must not leak into share rendering) and lets
	 * ShareRoute answer. The blanket CSP header is NOT set here — on the main
	 * host it would break every normal page; ShareRoute applies the strict
	 * policy to its own responses instead.
	 *
	 * #643: on the share page path only, the signed-in person is read first
	 * (shareMember) and handed to ShareRoute for the page editor. #867: on
	 * the preview host, the member comes from ShareMember's cookie instead.
	 */
	public static function maybeServe(): void {
		$requestHost = isset( $_SERVER['HTTP_HOST'] ) ? (string) $_SERVER['HTTP_HOST'] : '';
		$path        = (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH );

		if ( self::isPreviewHost( $requestHost ) ) {
			if ( ! headers_sent() ) {
				header( 'Content-Security-Policy: ' . self::csp() );
			}

			// No auth cookies honoured on the preview host: force a logged-out
			// request regardless of any cookie the browser sent.
			wp_set_current_user( 0 );

			// #867: the brain's pages tell the share address who is signed in.
			if ( $path === \AgentBrain\Modules\Sharing\ShareMember::PATH ) {
				\AgentBrain\Modules\Sharing\ShareMember::serve();

				return;
			}

			// #867: the member the share address knows, for the share page only.
			$member = \AgentBrain\Modules\Sharing\ShareRoute::parsePath( $path ) !== null
				? \AgentBrain\Modules\Sharing\ShareMember::fromCookie( $requestHost, null, time() )
				: 0;

			// Serves /share/{artifactId}/{token}; no-op for any other path.
			\AgentBrain\Modules\Sharing\ShareRoute::serve( $member );

			return;
		}

		// #800: a subdomain waiting to be checked answers only the identity
		// probe, logged out, so "Check and switch" can prove it reaches here.
		if ( $path === \AgentBrain\Modules\Sharing\Whoami::PATH && \AgentBrain\Modules\Sharing\OwnSubdomain::isPendingHost( $requestHost ) && ! self::servesShareRequests( $requestHost ) ) {
			wp_set_current_user( 0 );
			\AgentBrain\Modules\Sharing\ShareRoute::serve();

			return;
		}

		// #1413: a promoted page at /{slug} on the site's own host.
		if ( self::isSiteHost( $requestHost ) ) {
			\AgentBrain\Modules\Sharing\PromotedPages::maybeServe( $requestHost );
		}

		if ( ! self::servesShareRequests( $requestHost ) || ! self::isSharePath( $path ) ) {
			return;
		}

		// #643: who is signed in, for the page editor only (ShareEditor).
		$member = self::shareMember( $requestHost, $path );

		// Same-address mode on the site's own host: treat the share request
		// as anonymous even when the browser sends wp-admin cookies.
		wp_set_current_user( 0 );

		\AgentBrain\Modules\Sharing\ShareRoute::serve( $member );
	}

	/**
	 * #643: the person signed in on this site for a share PAGE request
	 * (/share/{id}/{token}/, nothing below it) in same-address mode: the
	 * WordPress session check the members address uses (get_current_user_id),
	 * read before maybeServe() forces the request logged out. 0 on the
	 * preview host, which never honours a session (ShareMember tells it who
	 * the member is, #867), and for any other path.
	 * ShareRoute only ever offers the page editor with it.
	 */
	public static function shareMember( string $requestHost, string $path ): int {
		if ( self::configuredHost() !== '' || ! self::servesShareRequests( $requestHost ) || \AgentBrain\Modules\Sharing\ShareRoute::parsePath( $path ) === null ) {
			return 0;
		}

		return get_current_user_id();
	}

	/**
	 * Sandboxed iframe for a share link. Tokens are stored hashed and cannot
	 * be recovered, so a working URL exists only for a token the caller has
	 * just minted; with no token this returns ''.
	 * Never call this with a token read from storage into the wp-admin DOM.
	 */
	public static function iframeMarkup( int $artifactId, string $token = '' ): string {
		if ( ! \AgentBrain\Modules\Sharing\Token::isWellFormed( $token ) ) {
			return '';
		}

		$url = \AgentBrain\Modules\Sharing\ShareLinks::url( $artifactId, $token );

		return sprintf(
			'<iframe sandbox src="%s" style="width:100%%;height:600px;border:0"></iframe>',
			esc_url( $url )
		);
	}
}
