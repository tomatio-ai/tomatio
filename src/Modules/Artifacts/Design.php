<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Artifacts;

use AgentBrain\Modules\Admin\BrandChrome;
use AgentBrain\Modules\Admin\BrandIcon;
use AgentBrain\Modules\Admin\DesignSystem;

/**
 * #630: the brain design. One stylesheet (assets/brain.css) in TomaTío's
 * look, which every document and page of the brain follows, with the
 * brain's own accent, mark (Site Icon or monogram) and name on top. No
 * setup per brain: the tokens come from the brand settings it already has.
 *
 * - Documents (section artifacts) render with it on share links, the
 *   members address and print (ShareRoute::page()).
 * - HTML pages get it in their head by default, ahead of their own CSS, so
 *   anything the page styles itself wins. A page with no CSS of its own gets
 *   the full look; one with CSS gets the tokens and classes, plus the
 *   element look under class="ab-doc". `<meta name="tomatio-design"
 *   content="off">` leaves a page alone, and so does the artifact's
 *   `html_design` setting turned off (#1340).
 *
 * Inline, never a file: shared pages run sandboxed and documents allow no
 * stylesheets but inline ones.
 *
 * B306: when the brain names a design system (Admin\DesignSystem), its
 * colours light and dark, fonts, corners and heading case come after
 * brain.css and replace its tokens; outside fonts do not load on sandboxed
 * pages, so the system's fallback faces show there, unless the brain lists
 * their hosts (#1337: then the fonts stylesheet is imported first). `tomatio/design_tokens`
 * changes the tokens and `tomatio/design_css` the finished stylesheet.
 */
final class Design {

	public const ASSET    = '/assets/brain.css';
	public const OPT_OUT  = 'tomatio-design';
	public const STYLE_ID = 'tomatio-design';

	/** TomaTío's own accent set, used while the brain keeps the default accent. */
	private const TOMATIO_ACCENT = [ '#16a34a', '#dcfce7', '#15803d', '#4ade80', '#12301d' ];

	/** The near-black of the design, for text on a light accent. */
	private const NEAR_BLACK = '#0b0d12';

	/** The mark is inlined up to this size; a bigger Site Icon is linked instead. */
	private const MARK_MAX_BYTES = 48000;

	/** @var array<string, string> Built once per request, by scope. */
	private static array $cache = [];

	/**
	 * The stylesheet: the brain's tokens, then brain.css. $wholePage applies
	 * the element rules to the whole page (documents, pages without CSS of
	 * their own); otherwise they apply under .ab-doc only.
	 */
	public static function css( bool $wholePage = true ): string {
		$key = $wholePage ? 'page' : 'scoped';
		if ( isset( self::$cache[ $key ] ) ) {
			return self::$cache[ $key ];
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a bundled plugin file, read-only.
		$sheet = defined( 'AGENT_BRAIN_PLUGIN_DIR' ) ? file_get_contents( \AGENT_BRAIN_PLUGIN_DIR . self::ASSET ) : false;
		// B306: the brain's design system, after brain.css so it wins ('' without one).
		$sheet = self::minify( is_string( $sheet ) ? $sheet : '' ) . DesignSystem::artifactCss();
		if ( $wholePage ) {
			$sheet = str_replace( [ '.ab-doc{', '.ab-doc ' ], [ ':where(body){', '' ], $sheet );
		}

		// B306: `tomatio/design_css` gets the whole stylesheet last (true for the whole-page look).
		// #1337: the fonts stylesheet goes first (an @import anywhere else is
		// ignored), only when its host is on the brain's font-host list.
		return self::$cache[ $key ] = (string) \AgentBrain\Core\Hooks::filter( 'design_css', DesignSystem::fontImport() . self::tokens() . $sheet, $wholePage );
	}

	/** The stylesheet as a style element. */
	public static function styleTag( bool $wholePage = true ): string {
		return '<style id="' . self::STYLE_ID . '">' . str_ireplace( '</style', '<\/style', self::css( $wholePage ) ) . '</style>';
	}

	/**
	 * The brain's own custom properties: accent (with its soft and ink
	 * shades and the text colour on it, light and dark), mark and name.
	 */
	public static function tokens(): string {
		return ':root{' . self::accentTokens()
			. ';--ab-mark:url("' . self::cssString( self::markUri() ) . '")'
			. ';--ab-name:"' . self::cssString( BrandIcon::name() ) . '"}';
	}

	/**
	 * #1089: the accent declarations alone (no selector, no mark), for a
	 * page with CSS of its own that follows the brain's accent: the home
	 * page puts them in its own :root. The -dark ones are the dark-mode
	 * values; brain.css switches --ab-accent and its shades to them.
	 */
	public static function accentTokens(): string {
		$accent = BrandIcon::accent();
		// B306: the design system's own light and dark accents, while the brand accent is its.
		$system = DesignSystem::accentTokens( $accent );
		if ( $system !== null ) {
			return $system;
		}
		if ( $accent === BrandIcon::DEFAULT_ACCENT ) {
			[ $light, $soft, $ink, $dark, $softDark ] = self::TOMATIO_ACCENT;
			$onDark                                   = self::onColor( $dark );
		} else {
			$light    = $accent;
			$soft     = 'color-mix(in srgb, ' . $accent . ' 14%, #fff)';
			$ink      = 'color-mix(in srgb, ' . $accent . ' 82%, #000)';
			$dark     = 'color-mix(in srgb, ' . $accent . ' 60%, #fff)';
			$softDark = 'color-mix(in srgb, ' . $accent . ' 24%, #111318)';
			$onDark   = self::onColor( self::mix( $accent, '#ffffff', 0.6 ) );
		}

		return '--ab-accent:' . $light . ';--ab-accent-soft:' . $soft . ';--ab-accent-ink:' . $ink
			. ';--ab-accent-dark:' . $dark . ';--ab-accent-soft-dark:' . $softDark
			. ';--ab-on-accent:' . self::onColor( $light ) . ';--ab-on-accent-dark:' . $onDark;
	}

	/**
	 * #1089: the text colour that reads best on $hex (six-digit): white or
	 * the near-black of the design, whichever has the higher WCAG contrast.
	 */
	public static function onColor( string $hex ): string {
		$on = self::luminance( $hex );

		return ( 1.05 / ( $on + 0.05 ) ) > ( ( $on + 0.05 ) / ( self::luminance( self::NEAR_BLACK ) + 0.05 ) ) ? '#fff' : self::NEAR_BLACK;
	}

	/** Relative luminance (WCAG 2) of a six-digit hex colour. */
	private static function luminance( string $hex ): float {
		$sum = 0.0;
		foreach ( [ 0.2126, 0.7152, 0.0722 ] as $i => $weight ) {
			$channel = hexdec( substr( $hex, 1 + 2 * $i, 2 ) ) / 255;
			$sum    += $weight * ( $channel <= 0.04045 ? $channel / 12.92 : ( ( $channel + 0.055 ) / 1.055 ) ** 2.4 );
		}

		return $sum;
	}

	/** $share of $hex mixed with $with in sRGB, as color-mix() does: a six-digit hex. */
	private static function mix( string $hex, string $with, float $share ): string {
		$out = '#';
		foreach ( [ 1, 3, 5 ] as $at ) {
			$out .= str_pad( dechex( (int) round( $share * hexdec( substr( $hex, $at, 2 ) ) + ( 1 - $share ) * hexdec( substr( $with, $at, 2 ) ) ) ), 2, '0', STR_PAD_LEFT );
		}

		return $out;
	}

	/**
	 * The brain's mark: the Site Icon (its 180 px size when WordPress made
	 * one) as a data: URI, so it shows on sandboxed pages and offline; a
	 * Site Icon too big to inline by URL; otherwise the monogram. B306: through
	 * `tomatio/brand_logo_url`, like the home, sign-in and consent pages, so a
	 * brain's own logo shows on its documents too.
	 */
	public static function markUri(): string {
		$mark = self::ownMark();

		return \AgentBrain\Core\Hooks::has( 'brand_logo_url' ) ? (string) \AgentBrain\Core\Hooks::filter( 'brand_logo_url', $mark ) : $mark;
	}

	/** The Site Icon (inlined when small) or the monogram, before the filter. */
	private static function ownMark(): string {
		if ( ! function_exists( 'has_site_icon' ) || ! has_site_icon() ) {
			return BrandIcon::uri();
		}

		$id    = (int) get_option( 'site_icon' );
		$file  = null;
		$small = image_get_intermediate_size( $id, [ 180, 180 ] );
		$base  = wp_get_upload_dir()['basedir'] ?? '';
		if ( is_array( $small ) && $base !== '' && is_readable( $base . '/' . $small['path'] ) ) {
			$file = $base . '/' . $small['path'];
		} else {
			$full = get_attached_file( $id );
			$file = is_string( $full ) && is_readable( $full ) ? $full : null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local image file, read-only.
		$bytes = $file !== null && filesize( $file ) <= self::MARK_MAX_BYTES ? file_get_contents( $file ) : false;
		$type  = $file !== null ? (string) wp_check_filetype( $file )['type'] : '';
		if ( is_string( $bytes ) && $bytes !== '' && str_starts_with( $type, 'image/' ) ) {
			return 'data:' . $type . ';base64,' . base64_encode( $bytes );
		}

		return (string) get_site_icon_url( 180 );
	}

	/**
	 * The brand line of a document: the brain's mark and name.
	 */
	public static function brandLine(): string {
		return '<div class="ab-brand">' . esc_html( BrandIcon::name() ) . '</div>';
	}

	/**
	 * B43: the reader's View control for a document: a wide column and
	 * three text sizes. A checkbox and radio buttons that brain.css
	 * follows with :has(), so it needs no script and works on share links
	 * (no scripts allowed) and in the sandboxed members frame alike. The
	 * choice lasts while the page is open; it is not remembered.
	 */
	public static function viewControl(): string {
		$sizes = [
			[ 'A', __( 'Normal text', 'tomatio' ) ],
			[ 'A+', __( 'Larger text', 'tomatio' ) ],
			[ 'A++', __( 'Largest text', 'tomatio' ) ],
		];
		$text  = '';
		foreach ( $sizes as $i => [ $label, $name ] ) {
			$text .= '<label title="' . esc_attr( $name ) . '"><input type="radio" name="ab-view-text" id="ab-view-text-' . $i . '" aria-label="' . esc_attr( $name ) . '"' . ( $i === 0 ? ' checked' : '' ) . '>' . esc_html( $label ) . '</label>';
		}

		return '<div class="ab-view" role="group" aria-label="' . esc_attr__( 'View', 'tomatio' ) . '">'
			. '<span class="ab-view-group ab-view-wide"><label title="' . esc_attr__( 'Wide column', 'tomatio' ) . '"><input type="checkbox" id="ab-view-wide">' . esc_html__( 'Wide', 'tomatio' ) . '</label></span>'
			. '<span class="ab-view-group" role="radiogroup" aria-label="' . esc_attr__( 'Text size', 'tomatio' ) . '">' . $text . '</span>'
			. '</div>';
	}

	/**
	 * The brain's favicon set for a document: the Site Icon as data: URIs
	 * when it is local, else the monogram's set (SVG, 32 px PNG, 180 px
	 * apple-touch-icon).
	 */
	public static function faviconTags(): string {
		if ( function_exists( 'has_site_icon' ) && has_site_icon() ) {
			$mark = self::markUri();

			return '<link rel="icon" href="' . esc_url( $mark, [ 'https', 'http', 'data' ] ) . '">'
				. '<link rel="apple-touch-icon" href="' . esc_url( $mark, [ 'https', 'http', 'data' ] ) . '">';
		}

		return BrandChrome::faviconTags();
	}

	/** Whether an HTML page asked to be left alone (`<meta name="tomatio-design" content="off">`). */
	public static function optedOut( string $html ): bool {
		if ( preg_match_all( '#<meta\b[^>]*>#i', $html, $metas ) < 1 ) {
			return false;
		}
		foreach ( $metas[0] as $tag ) {
			if ( preg_match( '#\bname\s*=\s*(["\']?)\s*' . self::OPT_OUT . '\s*\1#i', $tag ) === 1
				&& preg_match( '#\bcontent\s*=\s*(["\']?)\s*(?:off|none|false|0)\s*\1#i', $tag ) === 1 ) {
				return true;
			}
		}

		return false;
	}

	/** Whether an HTML page brings CSS of its own (a style element or a stylesheet link). */
	public static function hasOwnCss( string $html ): bool {
		return preg_match( '#<style\b|<link\b[^>]*\brel\s*=\s*(["\']?)\s*stylesheet\b#i', $html ) === 1;
	}

	/**
	 * #1340: whether an HTML page is left out of the brain design: by its
	 * own meta tag, or by the artifact's setting (HtmlFiles::design(), when
	 * $artifactId names the artifact). Either one turns it off.
	 */
	public static function leftOut( string $html, int $artifactId = 0 ): bool {
		return self::optedOut( $html ) || ( $artifactId > 0 && ! HtmlFiles::design( $artifactId ) );
	}

	/**
	 * The style element for an HTML page, or '' when it is left out: the
	 * whole look when the page has no CSS of its own, else the tokens and
	 * classes with the element look under .ab-doc.
	 */
	public static function pageTag( string $html, int $artifactId = 0 ): string {
		return self::leftOut( $html, $artifactId ) ? '' : self::styleTag( ! self::hasOwnCss( $html ) );
	}

	/**
	 * Put the design into an HTML page, right after <head> (or <html>, or
	 * the doctype) so a doctype stays first and the page's own CSS comes
	 * after it.
	 */
	public static function inject( string $html, int $artifactId = 0 ): string {
		$tag = self::pageTag( $html, $artifactId );
		if ( $tag === '' ) {
			return $html;
		}

		foreach ( [ '#<head\b[^>]*>#i', '#<html\b[^>]*>#i', '#<!doctype\b[^>]*>#i' ] as $anchor ) {
			$count = 0;
			$out   = preg_replace( $anchor, '$0' . str_replace( [ '\\', '$' ], [ '\\\\', '\\$' ], $tag ), $html, 1, $count );
			if ( $count === 1 && is_string( $out ) ) {
				return $out;
			}
		}

		return $tag . $html;
	}

	/** Forget the per-request cache (tests change the brand between requests). */
	public static function reset(): void {
		self::$cache = [];
		DesignSystem::reset();
	}

	/** A value safe inside a double-quoted CSS string (and inside a style element). */
	private static function cssString( string $value ): string {
		return (string) preg_replace_callback(
			'/[\\\\"<>\x00-\x1f\x7f]/',
			static fn ( array $m ): string => '\\' . dechex( ord( $m[0] ) ) . ' ',
			$value
		);
	}

	/** Comments out, whitespace collapsed. */
	private static function minify( string $css ): string {
		$css = (string) preg_replace( '#/\*.*?\*/#s', '', $css );
		$css = (string) preg_replace( '/\s+/', ' ', $css );
		$css = (string) preg_replace( '/\s*([{};])\s*/', '$1', $css );

		return trim( $css );
	}
}
