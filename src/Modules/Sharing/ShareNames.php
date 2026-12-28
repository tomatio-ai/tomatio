<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Sharing;

use AgentBrain\Core\Db;

/**
 * #1375 (B327): friendly names for public share links, such as
 * /share/objective-vs-intention instead of /share/{id}/{token}.
 *
 * A name is a second address of a public link (kind link). The link keeps
 * its random token, and that address keeps working. A request for the name
 * is rewritten inside ShareRoute to the token address, using the token
 * PublicLinks keeps sealed, so every check (turned off, expired, waiting
 * for approval, sharing disabled, artifact trashed) is the same one the
 * token address gets.
 *
 * Rules: 3 to 64 characters of a-z, 0-9 and hyphens, starting and ending
 * with a letter or digit, not only digits, not a reserved word, unique in
 * the brain. A name whose link was turned off or ran out stays held for 30
 * days; so does a name a link was renamed away from, and that one also
 * redirects to the new name for those 30 days. The artifact that held a
 * name may take it again at once.
 */
final class ShareNames {

	public const HOLD_DAYS    = 30;
	public const OPTION_MOVES = 'ab_share_name_moves';
	public const MIN_LENGTH   = 3;
	public const MAX_LENGTH   = 64;

	/**
	 * Words a name may not be: paths of this site and words that would
	 * confuse people reading the address.
	 */
	public const RESERVED = [
		'a', 'about', 'admin', 'administrator', 'agent-brain', 'api', 'app', 'apps', 'ask', 'assets', 'auth',
		'brain', 'download', 'downloads', 'edit', 'embed', 'feed', 'files', 'help', 'home', 'index', 'invite',
		'invites', 'login', 'logout', 'member', 'members', 'new', 'null', 'oauth', 'register', 'root', 'settings',
		'share', 'signin', 'signout', 'signup', 'static', 'store', 'support', 'tomatio', 'undefined', 'uploads',
		'viewer', 'whoami', 'wp-admin', 'wp-content', 'wp-includes', 'wp-json', 'wp-login', 'www', 'xmlrpc',
	];

	/**
	 * A share path whose first segment is a name, with the same file tail
	 * the token address allows. Used by the gates that let share requests
	 * through (Preview, PreviewGate, the private-mode filter).
	 */
	public const PATH_PATTERN = '#^/share/(?!\d+(?:/|$))[a-z0-9][a-z0-9-]{1,62}[a-z0-9](?:/(?:[A-Za-z0-9_-](?:[A-Za-z0-9._ -]|%20)*/?)*)?$#';

	/**
	 * The path below the name a named request is being served for (for
	 * example /share/objective-vs-intention/), '' otherwise. HtmlSite adds
	 * it to the page's own sources, so a page opened by name may fetch its
	 * files and store by name too. Set and cleared by ShareRoute.
	 */
	public static string $servingAlias = '';

	/**
	 * Lowercases and trims a name as typed.
	 */
	public static function normalize( string $name ): string {
		return strtolower( trim( $name ) );
	}

	/**
	 * Why a name is not well formed ('format', 'digits', 'reserved'), or ''
	 * when it is. Pure: no database.
	 */
	public static function formatProblem( string $name ): string {
		$length = strlen( $name );
		if ( $length < self::MIN_LENGTH || $length > self::MAX_LENGTH || preg_match( '/^[a-z0-9][a-z0-9-]*[a-z0-9]$/', $name ) !== 1 ) {
			return 'format';
		}

		if ( ctype_digit( $name ) ) {
			return 'digits';
		}

		return in_array( $name, self::RESERVED, true ) ? 'reserved' : '';
	}

	/**
	 * Whether $artifactId may take $name now: a WP_Error with a plain
	 * message, or true.
	 *
	 * @param int $exceptLinkId A link whose own use of the name does not count (rename).
	 * @return true|\WP_Error
	 */
	public static function check( string $name, int $artifactId, int $now, int $exceptLinkId = 0 ) {
		$problem = self::formatProblem( $name );
		if ( $problem === 'reserved' ) {
			/* translators: %s: the link name. */
			return new \WP_Error( 'ab_share_name_reserved', sprintf( __( 'The name "%s" is reserved. Choose another.', 'tomatio' ), $name ), [ 'status' => 422 ] );
		}
		if ( $problem !== '' ) {
			return new \WP_Error( 'ab_share_name_format', __( 'A link name is 3 to 64 lowercase letters, digits and hyphens, starts and ends with a letter or digit, and is not only digits.', 'tomatio' ), [ 'status' => 422 ] );
		}

		$state = self::availability( $name, $artifactId, $now, $exceptLinkId );
		if ( $state === 'taken' ) {
			/* translators: %s: the link name. */
			return new \WP_Error( 'ab_share_name_taken', sprintf( __( 'The name "%s" is already in use on this brain. Choose another.', 'tomatio' ), $name ), [ 'status' => 409 ] );
		}
		if ( $state === 'held' ) {
			/* translators: 1: the link name, 2: number of days. */
			return new \WP_Error( 'ab_share_name_held', sprintf( __( 'The name "%1$s" was used by another page in the last %2$d days and is held so old links do not open a different page. Choose another.', 'tomatio' ), $name, self::HOLD_DAYS ), [ 'status' => 409 ] );
		}

		return true;
	}

	/**
	 * 'taken' (a link that is not turned off or run out uses it, on any
	 * artifact), 'held' (another artifact gave it up less than 30 days ago),
	 * or '' (free for $artifactId).
	 */
	public static function availability( string $name, int $artifactId, int $now, int $exceptLinkId = 0 ): string {
		$table = ShareLinks::table();
		$at    = gmdate( 'Y-m-d H:i:s', $now );
		$since = gmdate( 'Y-m-d H:i:s', $now - self::HOLD_DAYS * DAY_IN_SECONDS );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table name from Db::table().
		$rows = Db::getResults( "SELECT id, artifact_id, revoked_at, expires_at FROM {$table} WHERE name = %s AND id <> %d", [ $name, $exceptLinkId ] );
		$held = false;
		foreach ( $rows as $row ) {
			$revoked = $row['revoked_at'] !== null ? (string) $row['revoked_at'] : null;
			$expires = (string) $row['expires_at'];
			if ( $revoked === null && $expires > $at ) {
				return 'taken';
			}
			$endedAt = $revoked ?? $expires;
			if ( (int) $row['artifact_id'] !== $artifactId && $endedAt > $since ) {
				$held = true;
			}
		}

		$move = self::moves( $now )[ $name ] ?? null;
		if ( $move !== null && (int) $move['artifact'] !== $artifactId && (int) $move['link'] !== $exceptLinkId ) {
			$held = true;
		}

		return $held ? 'held' : '';
	}

	/**
	 * The newest link that carries $name (in any state; ShareLinks::validate
	 * decides whether it opens), or null.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function findLink( string $name ): ?array {
		$table = ShareLinks::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table name from Db::table().
		$rows = Db::getResults( "SELECT * FROM {$table} WHERE name = %s ORDER BY (revoked_at IS NULL) DESC, id DESC LIMIT 1", [ $name ] );

		return $rows[0] ?? null;
	}

	/**
	 * The address of a named link.
	 */
	public static function url( string $name ): string {
		return ShareLinks::baseUrl() . '/share/' . $name;
	}

	/**
	 * What a request for /share/{name}[/...] becomes, or null when the path
	 * is not a name path:
	 * - serve: the same request on the token address (uri), served as alias;
	 * - redirect: a name the link was renamed away from, to its new name;
	 * - not_found: anything else (the uniform 404).
	 *
	 * #1413: $aliasBase is the address the request came in on when it is
	 * not /share/{name}/ (a promoted page, /{slug}/). A /share/{name}
	 * request for a name that is a promoted page redirects (301) there.
	 *
	 * @return array{action:string, uri?:string, alias?:string, location?:string, artifact_id?:int, bare?:bool}|null
	 */
	public static function resolve( string $uri, int $now, string $aliasBase = '' ): ?array {
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		if ( preg_match( '#^/share/([^/]+)(?:(/)(.*))?$#', $path, $m ) !== 1 || ctype_digit( $m[1] ) ) {
			return null;
		}

		$name = $m[1];
		if ( self::formatProblem( $name ) === 'format' || self::formatProblem( $name ) === 'digits' ) {
			return null;
		}

		$rest  = ( $m[2] ?? '' ) . ( $m[3] ?? '' );
		$query = (string) wp_parse_url( $uri, PHP_URL_QUERY );
		$query = $query !== '' ? '?' . $query : '';

		if ( $aliasBase === '' && isset( PromotedPages::pages()[ $name ] ) ) {
			return [ 'action' => 'redirect', 'location' => PromotedPages::url( $name ) . $rest . $query ];
		}

		$link = self::findLink( $name );
		if ( $link !== null && $link['revoked_at'] === null ) {
			$token = PublicLinks::open( $link );
			if ( $token === null || ! PublicLinks::qualifies( (string) $link['privacy'], (string) $link['kind'] ) ) {
				return [ 'action' => 'not_found' ];
			}

			return [
				'action'      => 'serve',
				'uri'         => '/share/' . (int) $link['artifact_id'] . '/' . rawurlencode( $token ) . $rest . $query,
				'alias'       => $aliasBase !== '' ? $aliasBase : '/share/' . $name . '/',
				'artifact_id' => (int) $link['artifact_id'],
				'bare'        => $rest === '',
			];
		}

		$to = self::movedTo( $name, $now );
		if ( $to !== null ) {
			return [ 'action' => 'redirect', 'location' => '/share/' . $to . $rest . $query ];
		}

		return [ 'action' => 'not_found' ];
	}

	/**
	 * The current name of the link $name was renamed away from, while the
	 * redirect lasts and that link is not turned off; else null.
	 */
	public static function movedTo( string $name, int $now ): ?string {
		$move = self::moves( $now )[ $name ] ?? null;
		if ( $move === null ) {
			return null;
		}

		$row = ShareLinks::find( (int) $move['link'] );
		if ( $row === null || $row['revoked_at'] !== null || (string) ( $row['name'] ?? '' ) === '' || (string) $row['name'] === $name ) {
			return null;
		}

		return (string) $row['name'];
	}

	/**
	 * Old names that still redirect, without the ones past their 30 days.
	 *
	 * @return array<string, array{link:int, artifact:int, until:int}>
	 */
	public static function moves( int $now ): array {
		$stored = get_option( self::OPTION_MOVES, [] );
		$out    = [];
		foreach ( is_array( $stored ) ? $stored : [] as $name => $move ) {
			if ( is_array( $move ) && (int) ( $move['until'] ?? 0 ) > $now ) {
				$out[ (string) $name ] = [
					'link'     => (int) ( $move['link'] ?? 0 ),
					'artifact' => (int) ( $move['artifact'] ?? 0 ),
					'until'    => (int) $move['until'],
				];
			}
		}

		return $out;
	}

	/**
	 * Remembers that link $linkId left $oldName: it redirects and stays
	 * held for 30 days. A name taken again drops out.
	 */
	public static function recordMove( string $oldName, string $newName, int $linkId, int $artifactId, int $now ): void {
		$moves = self::moves( $now );
		unset( $moves[ $newName ] );
		if ( $oldName !== '' ) {
			$moves[ $oldName ] = [
				'link'     => $linkId,
				'artifact' => $artifactId,
				'until'    => $now + self::HOLD_DAYS * DAY_IN_SECONDS,
			];
		}

		update_option( self::OPTION_MOVES, $moves, false );
	}

	/**
	 * A name the same artifact takes again no longer redirects elsewhere.
	 */
	public static function forgetMove( string $name, int $now ): void {
		$moves = self::moves( $now );
		if ( isset( $moves[ $name ] ) ) {
			unset( $moves[ $name ] );
			update_option( self::OPTION_MOVES, $moves, false );
		}
	}
}
