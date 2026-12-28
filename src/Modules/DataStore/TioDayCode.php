<?php

declare(strict_types=1);

namespace AgentBrain\Modules\DataStore;

use WP_Error;

/**
 * #1276: code work in flight says where it happens.
 *
 * An in-flight item can carry `files` (the repository paths or globs the
 * work changes), `branch` and `repo`. Then:
 *
 * 1. Writing such an item answers with `overlaps`: the other open
 *    in-flight items that share a file (or a glob or folder that covers
 *    it) or the branch, in the same repository or with none named, so
 *    two agents working in parallel stop before they edit the same code.
 * 2. The briefing lists the code work in flight, with how long ago each
 *    item was updated, and marks an item nobody has updated for
 *    QUIET_HOURS as maybe abandoned: an agent that crashed leaves its
 *    item behind, and its files may hold uncommitted changes.
 *
 * The 3-day "Still going?" (#1088) is unchanged.
 */
final class TioDayCode {

	/** Paths an item may name. */
	public const MAX_FILES = 50;

	/** Characters in one path, a branch or a repository. */
	public const MAX_PATH = 300;

	/** Hours without an update after which code work may be abandoned. */
	public const QUIET_HOURS = 4;

	/** Items named in the briefing; the rest are counted. */
	public const LISTED = 8;

	/** Paths shown per item in the briefing and in an overlap. */
	private const SHOWN = 5;

	/**
	 * The files an input gives: a list, or one string split on commas and
	 * new lines. Each is trimmed, uses forward slashes and loses a leading
	 * `./` or `/`; duplicates and empty ones go.
	 *
	 * @param mixed $raw
	 * @return array<int, string>|WP_Error
	 */
	public static function files( $raw ) {
		if ( is_string( $raw ) ) {
			$raw = preg_split( '/[,\n]+/', $raw ) ?: [];
		}
		if ( ! is_array( $raw ) ) {
			return new WP_Error( 'ab_invalid', __( 'files is a list of repository paths, such as ["src/Foo.php", "tests/*"].', 'tomatio' ), [ 'status' => 400 ] );
		}
		$out = [];
		foreach ( $raw as $path ) {
			if ( ! is_string( $path ) ) {
				return new WP_Error( 'ab_invalid', __( 'files is a list of repository paths, such as ["src/Foo.php", "tests/*"].', 'tomatio' ), [ 'status' => 400 ] );
			}
			$path = self::path( $path );
			if ( $path !== '' ) {
				$out[ $path ] = true;
			}
		}
		if ( count( $out ) > self::MAX_FILES ) {
			/* translators: %d: how many paths. */
			return new WP_Error( 'ab_invalid', sprintf( __( 'files names at most %d paths: name a folder or a glob instead, such as src/Modules/Backlog/.', 'tomatio' ), self::MAX_FILES ), [ 'status' => 400 ] );
		}

		return array_keys( $out );
	}

	/** One path, normalized; '' when nothing is left. */
	public static function path( string $path ): string {
		$path = str_replace( '\\', '/', trim( $path ) );
		$path = (string) preg_replace( '#/{2,}#', '/', $path );
		while ( str_starts_with( $path, './' ) ) {
			$path = substr( $path, 2 );
		}

		return mb_substr( ltrim( $path, '/' ), 0, self::MAX_PATH );
	}

	/**
	 * A branch or repository name, trimmed and cut to MAX_PATH.
	 *
	 * @param mixed $raw
	 */
	public static function name( $raw ): string {
		return is_string( $raw ) ? mb_substr( trim( $raw ), 0, self::MAX_PATH ) : '';
	}

	/**
	 * Whether two paths can touch the same file: the same path, a folder
	 * (ending in /) that holds the other, or a glob that matches it. Two
	 * globs overlap when the literal part before one's first wildcard
	 * starts with the other's.
	 */
	public static function touches( string $a, string $b ): bool {
		if ( $a === '' || $b === '' ) {
			return false;
		}
		if ( $a === $b ) {
			return true;
		}
		foreach ( [ [ $a, $b ], [ $b, $a ] ] as [ $x, $y ] ) {
			if ( str_ends_with( $x, '/' ) && str_starts_with( $y, $x ) ) {
				return true;
			}
		}
		$globA = self::isGlob( $a );
		$globB = self::isGlob( $b );
		if ( $globA && $globB ) {
			$pa = self::literal( $a );
			$pb = self::literal( $b );

			return str_starts_with( $pa, $pb ) || str_starts_with( $pb, $pa );
		}
		if ( $globA ) {
			return self::glob( $a, $b );
		}
		if ( $globB ) {
			return self::glob( $b, $a );
		}

		return false;
	}

	/**
	 * The other open in-flight items that share a file or the branch with
	 * $value, the item stored under $key. Empty when $value names neither.
	 *
	 * @param array<string, mixed> $value
	 * @return array<int, array{ref:string, id:string|null, title:string, who:string, branch?:string, files?:array<int, string>, updated_at:string}>
	 */
	public static function overlaps( int $artifactId, string $key, array $value ): array {
		$files  = self::stored( $value['files'] ?? [] );
		$branch = self::name( $value['branch'] ?? '' );
		if ( $files === [] && $branch === '' ) {
			return [];
		}
		$repo = self::name( $value['repo'] ?? '' );
		$out  = [];
		foreach ( StoreData::list( $artifactId, 'inflight' ) as $doc ) {
			if ( (string) $doc['key'] === $key || ! is_array( $doc['value'] ) || array_is_list( $doc['value'] ) ) {
				continue;
			}
			$other     = $doc['value'];
			$otherRepo = self::name( $other['repo'] ?? '' );
			if ( $repo !== '' && $otherRepo !== '' && strcasecmp( $repo, $otherRepo ) !== 0 ) {
				continue;
			}
			$shared = [];
			foreach ( self::stored( $other['files'] ?? [] ) as $theirs ) {
				foreach ( $files as $mine ) {
					if ( self::touches( $mine, $theirs ) ) {
						$shared[ $theirs ] = true;
						break;
					}
				}
			}
			$sameBranch = $branch !== '' && self::name( $other['branch'] ?? '' ) === $branch;
			if ( $shared === [] && ! $sameBranch ) {
				continue;
			}
			$out[] = [
				'ref'        => 'f:' . $doc['key'],
				'id'         => is_string( $other[ TioDayIds::FIELD ] ?? null ) ? $other[ TioDayIds::FIELD ] : null,
				'title'      => (string) ( $other['title'] ?? $doc['key'] ),
				'who'        => (string) ( $other['who'] ?? '' ),
				'updated_at' => self::iso( (string) $doc['updated_at'] ),
			] + ( $sameBranch ? [ 'branch' => $branch ] : [] ) + ( $shared !== [] ? [ 'files' => array_keys( $shared ) ] : [] );
		}

		return $out;
	}

	/**
	 * The hint an in-flight answer carries with its overlaps.
	 *
	 * @param array<int, array<string, mixed>> $overlaps
	 */
	public static function hint( array $overlaps ): string {
		$names = [];
		foreach ( $overlaps as $row ) {
			$names[] = sprintf( '%s “%s”%s', $row['id'] ?? $row['ref'], mb_substr( (string) $row['title'], 0, 80 ), (string) $row['who'] !== '' ? ' (' . $row['who'] . ')' : '' );
		}

		return sprintf(
			/* translators: %s: the overlapping items, such as F12 “Ship the brief” (Claude · demo session). */
			__( 'Other work in flight touches the same files or branch: %s. Before you edit them, check with the person or the agent doing it, or pick other files; if that work was abandoned, clear its item.', 'tomatio' ),
			implode( ', ', $names )
		);
	}

	/**
	 * The code work in flight on this TíoDay, newest first, each with the
	 * hours since its last update and whether it is quiet (QUIET_HOURS or
	 * more).
	 *
	 * @return array<int, array{ref:string, id:string|null, title:string, who:string, branch:string, repo:string, files:array<int, string>, updated_at:string, hours:int, quiet:bool}>
	 */
	public static function inFlight( int $artifactId, ?int $now = null ): array {
		$now = $now ?? time();
		$out = [];
		foreach ( StoreData::list( $artifactId, 'inflight' ) as $doc ) {
			if ( ! is_array( $doc['value'] ) || array_is_list( $doc['value'] ) ) {
				continue;
			}
			$v      = $doc['value'];
			$files  = self::stored( $v['files'] ?? [] );
			$branch = self::name( $v['branch'] ?? '' );
			if ( $files === [] && $branch === '' ) {
				continue;
			}
			$at    = self::time( (string) $doc['updated_at'] );
			$hours = $at === null ? 0 : max( 0, (int) floor( ( $now - $at ) / HOUR_IN_SECONDS ) );
			$out[] = [
				'ref'        => 'f:' . $doc['key'],
				'id'         => is_string( $v[ TioDayIds::FIELD ] ?? null ) ? $v[ TioDayIds::FIELD ] : null,
				'title'      => (string) ( $v['title'] ?? $doc['key'] ),
				'who'        => (string) ( $v['who'] ?? '' ),
				'branch'     => $branch,
				'repo'       => self::name( $v['repo'] ?? '' ),
				'files'      => $files,
				'updated_at' => self::iso( (string) $doc['updated_at'] ),
				'hours'      => $hours,
				'quiet'      => $hours >= self::QUIET_HOURS,
			];
		}
		usort( $out, static fn ( array $a, array $b ): int => $a['hours'] <=> $b['hours'] );

		return $out;
	}

	/**
	 * The briefing line on code work in flight: what each item touches,
	 * and which may be abandoned. '' when no in-flight item names files
	 * or a branch.
	 */
	public static function briefing( int $artifactId, ?int $now = null ): string {
		$items = self::inFlight( $artifactId, $now );
		if ( $items === [] ) {
			return '';
		}
		$listed = [];
		foreach ( array_slice( $items, 0, self::LISTED ) as $row ) {
			$where = [];
			if ( $row['branch'] !== '' ) {
				/* translators: %s: a branch name. */
				$where[] = sprintf( __( 'branch %s', 'tomatio' ), $row['branch'] );
			}
			if ( $row['files'] !== [] ) {
				$shown   = array_slice( $row['files'], 0, self::SHOWN );
				$more    = count( $row['files'] ) - count( $shown );
				$where[] = implode( ', ', $shown ) . ( $more > 0 ? ' ' . sprintf( /* translators: %d: how many more paths. */ __( 'and %d more', 'tomatio' ), $more ) : '' );
			}
			$when = $row['quiet']
				/* translators: %d: hours. */
				? sprintf( _n( 'no update for %d hour: may be abandoned, with uncommitted changes', 'no update for %d hours: may be abandoned, with uncommitted changes', $row['hours'], 'tomatio' ), $row['hours'] )
				: ( $row['hours'] === 0
					? __( 'updated within the hour', 'tomatio' )
					/* translators: %d: hours. */
					: sprintf( _n( 'updated %d hour ago', 'updated %d hours ago', $row['hours'], 'tomatio' ), $row['hours'] ) );
			$listed[] = sprintf(
				'%s “%s”%s (%s; %s)',
				$row['id'] ?? $row['ref'],
				mb_substr( $row['title'], 0, 80 ),
				$row['who'] !== '' ? ' ' . sprintf( /* translators: %s: who works on it. */ __( 'by %s', 'tomatio' ), $row['who'] ) : '',
				implode( '; ', $where ),
				$when
			);
		}
		if ( count( $items ) > self::LISTED ) {
			/* translators: %d: how many more items. */
			$listed[] = sprintf( __( 'and %d more', 'tomatio' ), count( $items ) - self::LISTED );
		}

		return sprintf(
			/* translators: %s: the items, such as F12 “Ship the brief” by Claude (branch feat/x; src/Foo.php; updated 1 hour ago). */
			__( 'TíoDay, code in flight: %s. Before you edit any of these files or branches, check whether that work is still going; where it may be abandoned, look for uncommitted changes and ask the person before you clear its item.', 'tomatio' ),
			implode( ', ', $listed )
		);
	}

	/**
	 * A stored files value as a list of strings.
	 *
	 * @param mixed $raw
	 * @return array<int, string>
	 */
	private static function stored( $raw ): array {
		return is_array( $raw ) ? array_values( array_filter( $raw, static fn ( $p ): bool => is_string( $p ) && $p !== '' ) ) : [];
	}

	private static function isGlob( string $path ): bool {
		return strpbrk( $path, '*?[' ) !== false;
	}

	/** A glob's literal start, before its first wildcard. */
	private static function literal( string $glob ): string {
		$at = strcspn( $glob, '*?[' );

		return substr( $glob, 0, $at );
	}

	/** Whether $glob matches $path; `*` crosses folders, as people expect of src/*. */
	private static function glob( string $glob, string $path ): bool {
		$regex = '';
		$len   = strlen( $glob );
		for ( $i = 0; $i < $len; $i++ ) {
			$c = $glob[ $i ];
			if ( $c === '*' ) {
				$regex .= '.*';
			} elseif ( $c === '?' ) {
				$regex .= '.';
			} elseif ( $c === '[' && ( $end = strpos( $glob, ']', $i + 1 ) ) !== false ) {
				$regex .= '[' . str_replace( [ '\\', '#' ], [ '\\\\', '\\#' ], substr( $glob, $i + 1, $end - $i - 1 ) ) . ']';
				$i      = $end;
			} else {
				$regex .= preg_quote( $c, '#' );
			}
		}
		if ( preg_match( '#^' . $regex . '$#', $path ) === 1 ) {
			return true;
		}

		// A folder (src/Modules/) overlaps a glob that matches files inside it (src/*.php).
		$literal = self::literal( $glob );

		return str_ends_with( $path, '/' ) && ( str_starts_with( $literal, $path ) || str_starts_with( $path, $literal ) );
	}

	private static function time( string $time ): ?int {
		$at = strtotime( str_ends_with( $time, 'Z' ) ? $time : $time . ' UTC' );

		return $at === false ? null : $at;
	}

	private static function iso( string $time ): string {
		$at = self::time( $time );

		return $at === null ? $time : gmdate( 'Y-m-d\TH:i:s\Z', $at );
	}
}
