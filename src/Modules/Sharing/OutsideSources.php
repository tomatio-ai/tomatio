<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Sharing;

use AgentBrain\Modules\Artifacts\ObjectAccess;
use AgentBrain\Modules\Identity\Capabilities;
use WP_Error;

/**
 * #1415 (B334): the brain's outside sources. One list of https hosts, each
 * tagged with what share pages may load from it (script, style, font,
 * connect, img). Every share page policy (HTML pages, section pages, static
 * or interactive, and their frames on the members address) adds them to the
 * matching directives. Empty by default, which leaves every policy as it was.
 *
 * Kept beside the older single-purpose lists (Interactive script hosts,
 * ab_html_connect_hosts, the design system's font hosts), which still work.
 */
final class OutsideSources {

	public const OPTION    = 'ab_outside_sources';
	public const MAX_HOSTS = 30;
	public const KINDS     = [ 'script', 'style', 'font', 'connect', 'img' ];

	/** The ready-made entries a curator can add by name. */
	public const PRESETS = [
		'plausible'    => [
			[ 'host' => 'plausible.io', 'kinds' => [ 'script', 'connect' ] ],
		],
		'google-fonts' => [
			[ 'host' => 'fonts.googleapis.com', 'kinds' => [ 'style' ] ],
			[ 'host' => 'fonts.gstatic.com', 'kinds' => [ 'font' ] ],
		],
	];

	private const DIRECTIVE = [
		'script'  => 'script-src',
		'style'   => 'style-src',
		'font'    => 'font-src',
		'connect' => 'connect-src',
		'img'     => 'img-src',
	];

	/**
	 * The saved list, in order.
	 *
	 * @return array<int, array{host: string, kinds: array<int, string>}>
	 */
	public static function all(): array {
		$raw = get_option( self::OPTION, [] );

		return is_array( $raw ) ? self::parse( $raw )['sources'] : [];
	}

	/**
	 * The hosts tagged with $kind.
	 *
	 * @return array<int, string>
	 */
	public static function hosts( string $kind ): array {
		$out = [];
		foreach ( self::all() as $source ) {
			if ( in_array( $kind, $source['kinds'], true ) ) {
				$out[] = $source['host'];
			}
		}

		return $out;
	}

	/** Whether $host is listed for $kind, exactly or under a leading *. entry. */
	public static function allows( string $kind, string $host ): bool {
		$host = strtolower( $host );
		foreach ( self::hosts( $kind ) as $listed ) {
			if ( $listed === $host || ( str_starts_with( $listed, '*.' ) && str_ends_with( $host, substr( $listed, 1 ) ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Normalise a list. Each entry is {host, kinds} or one line of text
	 * "host kind kind" (an https:// prefix and a trailing slash are fine). A
	 * host is a plain name, or one leading *. wildcard; no other scheme, no
	 * port, no path. The same host twice merges its kinds.
	 *
	 * @param array<int|string, mixed> $entries
	 * @return array{sources: array<int, array{host: string, kinds: array<int, string>}>, invalid: array<int, string>}
	 */
	public static function parse( array $entries ): array {
		$byHost  = [];
		$invalid = [];
		foreach ( $entries as $entry ) {
			if ( is_string( $entry ) ) {
				$parts = preg_split( '/[\s,]+/', trim( $entry ) ) ?: [];
				$parts = array_values( array_filter( $parts, static fn ( string $p ): bool => $p !== '' ) );
				if ( $parts === [] ) {
					continue;
				}
				$entry = [ 'host' => array_shift( $parts ), 'kinds' => $parts ];
			}
			if ( ! is_array( $entry ) ) {
				$invalid[] = is_scalar( $entry ) ? (string) $entry : '?';
				continue;
			}

			$given = strtolower( trim( (string) ( $entry['host'] ?? '' ) ) );
			$host  = self::host( $given );
			$kinds = $entry['kinds'] ?? [];
			$kinds = is_string( $kinds ) ? ( preg_split( '/[\s,]+/', $kinds ) ?: [] ) : ( is_array( $kinds ) ? $kinds : [] );
			$kinds = array_values( array_unique( array_map( static fn ( $k ): string => strtolower( trim( (string) $k ) ), $kinds ) ) );
			$kinds = array_values( array_filter( $kinds, static fn ( string $k ): bool => $k !== '' ) );
			$bad   = array_diff( $kinds, self::KINDS );

			if ( $host === '' || $kinds === [] || $bad !== [] ) {
				$invalid[] = $given !== '' ? $given . ( $bad !== [] ? ' (' . implode( ', ', $bad ) . ')' : ( $kinds === [] ? ' (no kind)' : '' ) ) : '?';
				continue;
			}

			$byHost[ $host ] = array_values( array_unique( array_merge( $byHost[ $host ] ?? [], $kinds ) ) );
		}

		$sources = [];
		foreach ( $byHost as $host => $kinds ) {
			// The order of KINDS, so equal lists compare equal.
			$sources[] = [ 'host' => (string) $host, 'kinds' => array_values( array_intersect( self::KINDS, $kinds ) ) ];
		}

		return [ 'sources' => $sources, 'invalid' => $invalid ];
	}

	/** A host name from "host", "https://host" or "https://host/", or '' when not valid. */
	private static function host( string $given ): string {
		$host = preg_replace( '#^https://#', '', $given );
		$host = is_string( $host ) ? rtrim( $host, '/' ) : '';

		return preg_match( '/^(?:\*\.)?(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}$/', $host ) === 1 ? $host : '';
	}

	/**
	 * The entries of named presets.
	 *
	 * @param array<int, mixed> $names
	 * @return array{sources: array<int, array{host: string, kinds: array<int, string>}>, unknown: array<int, string>}
	 */
	public static function presets( array $names ): array {
		$sources = [];
		$unknown = [];
		foreach ( $names as $name ) {
			$name = strtolower( trim( (string) $name ) );
			if ( isset( self::PRESETS[ $name ] ) ) {
				$sources = array_merge( $sources, self::PRESETS[ $name ] );
			} elseif ( $name !== '' ) {
				$unknown[] = $name;
			}
		}

		return [ 'sources' => $sources, 'unknown' => $unknown ];
	}

	/**
	 * What $after allows that $before did not: "host: kind" lines.
	 *
	 * @param array<int, array{host: string, kinds: array<int, string>}> $before
	 * @param array<int, array{host: string, kinds: array<int, string>}> $after
	 * @return array<int, string>
	 */
	public static function widening( array $before, array $after ): array {
		$had = [];
		foreach ( $before as $source ) {
			$had[ $source['host'] ] = $source['kinds'];
		}

		$out = [];
		foreach ( $after as $source ) {
			$new = array_diff( $source['kinds'], $had[ $source['host'] ] ?? [] );
			if ( $new !== [] ) {
				$out[] = $source['host'] . ': ' . implode( ', ', $new );
			}
		}

		return $out;
	}

	/**
	 * Save a list (already parsed) and audit the change.
	 *
	 * @param array<int, array{host: string, kinds: array<int, string>}> $sources
	 * @return true|WP_Error
	 */
	public static function save( array $sources, int $actorId ) {
		if ( count( $sources ) > self::MAX_HOSTS ) {
			/* translators: %d: the most hosts allowed */
			return new WP_Error( 'ab_outside_sources_too_many', sprintf( __( 'List at most %d outside hosts.', 'tomatio' ), self::MAX_HOSTS ), [ 'status' => 422 ] );
		}

		$before = self::all();
		if ( $before === $sources ) {
			return true;
		}

		update_option( self::OPTION, $sources, true );

		\AgentBrain\Core\Hooks::action(
			'audit',
			[
				'actor_id'    => $actorId,
				'event'       => 'outside_sources_changed',
				'status'      => 'ok',
				'object_type' => 'setting',
				'object_id'   => self::OPTION,
				'meta'        => [
					'before'   => $before,
					'after'    => $sources,
					'widening' => self::widening( $before, $sources ),
				],
			]
		);

		return true;
	}

	/** A curator or a manager: who may change the list. */
	public static function canChange( int $userId ): bool {
		return $userId > 0 && ! Capabilities::isPureAgent( $userId )
			&& ( ObjectAccess::userIsCurator( $userId ) || user_can( $userId, Capabilities::CAP_MANAGE ) );
	}

	/**
	 * Add the listed hosts to a policy. A directive the policy has gets the
	 * hosts ('none' dropped); a missing one is added only under
	 * default-src 'none', where adding it can only widen. Scripts and
	 * connections are added only to a policy that already runs scripts, so a
	 * static page stays without scripts. With an empty list the policy comes
	 * back unchanged.
	 */
	public static function extend( string $policy ): string {
		$sources = self::all();
		if ( $sources === [] ) {
			return $policy;
		}

		$runsScripts = preg_match( "/(?:^|;)\s*script-src\s+(?!'none'\s*(?:;|$))[^;]+/i", $policy ) === 1;
		$defaultNone = preg_match( "/(?:^|;)\s*default-src\s+'none'\s*(?:;|$)/i", $policy ) === 1;

		foreach ( self::DIRECTIVE as $kind => $directive ) {
			$hosts = self::hosts( $kind );
			if ( $hosts === [] || ( ( $kind === 'script' || $kind === 'connect' ) && ! $runsScripts ) ) {
				continue;
			}
			$add     = ' https://' . implode( ' https://', $hosts );
			$pattern = '/((?:^|;)\s*' . $directive . ')(\s[^;]*)?(?=;|$)/i';

			if ( preg_match( $pattern, $policy ) === 1 ) {
				$policy = (string) preg_replace_callback(
					$pattern,
					static function ( array $m ) use ( $add ): string {
						$kept = trim( (string) preg_replace( "/'none'/i", '', $m[2] ?? '' ) );

						return $m[1] . ( $kept !== '' ? ' ' . $kept : '' ) . $add;
					},
					$policy,
					1
				);
			} elseif ( $defaultNone ) {
				$policy = (string) preg_replace( '/^(\s*default-src\b[^;]*)/i', '$1; ' . $directive . $add, $policy, 1 );
			}
		}

		return $policy;
	}

	/**
	 * Outside https hosts an HTML page refers to (src, href, @import and
	 * url()) that no list allows: for the artifact-html-put warning.
	 *
	 * @return array<int, string>
	 */
	public static function unlisted( string $html ): array {
		// src= on any tag, href= on <link> only (a plain link to another site loads nothing), and CSS.
		preg_match_all( '#(?:\bsrc\s*=\s*["\']?|@import\s+(?:url\(\s*)?["\']?|url\(\s*["\']?)https://([a-z0-9.-]+)#i', $html, $m );
		preg_match_all( '#<link\b[^>]*\bhref\s*=\s*["\']?https://([a-z0-9.-]+)#i', $html, $links );

		$out = [];
		foreach ( array_unique( array_map( 'strtolower', array_merge( $m[1], $links[1] ) ) ) as $host ) {
			$listed = false;
			foreach ( self::KINDS as $kind ) {
				$listed = $listed || self::allows( $kind, $host );
			}
			$listed = $listed || in_array( $host, Interactive::scriptHosts(), true )
				|| \AgentBrain\Modules\Admin\DesignSystem::fontHostAllowed( $host );
			if ( ! $listed ) {
				$out[] = $host;
			}
		}

		return $out;
	}
}
