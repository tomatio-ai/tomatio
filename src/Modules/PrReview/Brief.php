<?php

declare(strict_types=1);

namespace AgentBrain\Modules\PrReview;

use AgentBrain\Core\Untrusted;
use AgentBrain\Modules\Backlog\Sources\IssuesSource;
use AgentBrain\Modules\Backlog\Sources\Tracker;
use AgentBrain\Modules\Identity\Scopes;
use AgentBrain\Modules\Recall\Recall;
use WP_Error;

/**
 * #1295: one context pack for everyone reviewing a pull request.
 *
 * The pull request comes from the brain's issue tracker (Settings >
 * Extensions, Issue tracker; read-only): its title, description, state,
 * the files it changes and the issues it closes or names. The brain adds
 * what the caller may read: memories and decisions about the same topic
 * and area, the team's procedures and knowledge (conventions), the
 * findings reviewers have reported on this pull request so far, and
 * earlier findings on the same files. Two reviewers who can read the same
 * scopes get the same brief, so they review against the same decisions.
 *
 * The tracker part is kept for CACHE_TTL seconds per pull request, so a
 * team of reviewers costs the tracker one set of reads, not one per agent.
 */
final class Brief {

	public const CACHE_TTL = 300;

	public const MAX_FILES      = 150;
	public const MAX_ISSUES     = 3;
	public const MAX_MEMORIES   = 10;
	public const MAX_KNOWLEDGE  = 8;
	public const MAX_BODY       = 4000;
	public const MAX_ISSUE_BODY = 600;
	public const MAX_AREA_WORDS = 12;

	private const CACHE_PREFIX = 'ab_pr_brief_';

	/** Path parts that say nothing about the area of a change. */
	private const GENERIC = [ 'src', 'lib', 'app', 'plugin', 'plugins', 'test', 'tests', 'unit', 'integration', 'modules', 'module', 'docs', 'doc', 'index', 'main', 'php', 'js', 'ts', 'tsx', 'jsx', 'json', 'css', 'scss', 'html', 'md', 'yml', 'yaml', 'txt', 'spec', 'assets', 'dist', 'build', 'vendor', 'node_modules', 'public', 'includes', 'class', 'the', 'and', 'for' ];

	/**
	 * The tracker's address for $url ("git.example.com/team/project#12"),
	 * or an error naming why it is not a pull request this brain can read.
	 */
	public static function ref( string $url ): string|WP_Error {
		$prefix = Tracker::prefix();
		if ( $prefix === '' ) {
			return new WP_Error( 'ab_no_tracker', __( 'This brain has no issue tracker connected, so it cannot read pull requests. A manager connects one in Settings > Extensions, Issue tracker.', 'tomatio' ), [ 'status' => 400 ] );
		}
		$number = Tracker::number( $url );
		if ( $number <= 0 ) {
			/* translators: %s: the tracker's repository, such as git.example.com/team/project */
			return new WP_Error( 'ab_invalid_input', sprintf( __( 'pr_url must be a pull request in this brain\'s issue tracker (%s), such as https://%s/pulls/12.', 'tomatio' ), $prefix, $prefix ), [ 'status' => 400 ] );
		}

		return $prefix . '#' . $number;
	}

	/** The pull request number in a ref. */
	public static function number( string $ref ): int {
		$hash = strrpos( $ref, '#' );

		return $hash === false ? 0 : (int) substr( $ref, $hash + 1 );
	}

	/**
	 * The brief for $url as $userId may read it.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public static function build( string $url, int $userId ) {
		$ref = self::ref( $url );
		if ( $ref instanceof WP_Error ) {
			return $ref;
		}
		$tracker = self::tracker( $ref );
		if ( $tracker instanceof WP_Error ) {
			return $tracker;
		}

		$readScopes = $userId > 0 ? array_values( array_map( 'intval', ( new Scopes() )->readScopeIds( $userId ) ) ) : [];
		$paths      = array_map( static fn ( array $f ): string => (string) $f['file'], $tracker['files'] );
		$topic      = trim( $tracker['pr']['title'] . ' ' . implode( ' ', array_map( static fn ( array $i ): string => (string) $i['title'], $tracker['linked_issues'] ) ) );
		$area       = implode( ' ', self::areaWords( $paths ) );
		[ $memories, $conventions ] = self::context( $userId, $topic, $area );

		$pr         = $tracker['pr'];
		$pr['body'] = Untrusted::wrap( (string) $pr['body'], [ 'source' => 'pull_request', 'agent_written' => 0 ] );
		$issues     = array_map(
			static function ( array $issue ): array {
				$issue['body'] = Untrusted::wrap( (string) $issue['body'], [ 'source' => 'issue', 'agent_written' => 0 ] );

				return $issue;
			},
			$tracker['linked_issues']
		);

		return [
			'pr_ref'                 => $ref,
			'pr'                     => $pr,
			'files'                  => $tracker['files'],
			'files_note'             => $tracker['files_note'],
			'linked_issues'          => $issues,
			'area'                   => $area,
			'decisions_and_memories' => $memories,
			'conventions'            => $conventions,
			'findings'               => self::wrapFindings( Findings::forPull( $ref, $readScopes, '', 100 ) ),
			'earlier_findings'       => self::wrapFindings( Findings::earlier( $paths, $ref, $readScopes, 20 ) ),
			'data_note'              => Untrusted::preamble(),
			'next'                   => __( 'Review the change against these decisions and conventions. Report each finding with tomatio-pr-finding-add (file, line_start, severity, claim); when a finding above already says what you found, pass agrees_with with its finding_id instead of rewording it. Read what the others found with tomatio-pr-finding-list.', 'tomatio' ),
		];
	}

	/**
	 * Words for the area a change touches, from its file paths: folder
	 * and file names split into words, the most frequent first, without
	 * parts every project has (src, tests, index, ...).
	 *
	 * @param array<int, string> $paths
	 * @return array<int, string>
	 */
	public static function areaWords( array $paths ): array {
		$count = [];
		foreach ( $paths as $path ) {
			$seen = [];
			foreach ( explode( '/', Findings::file( $path ) ) as $part ) {
				$part = (string) preg_replace( '~\.[A-Za-z0-9]+$~', '', $part );
				// CamelCase and snake_case into words: MemoryScopedSearch -> memory scoped search.
				$part  = (string) preg_replace( '~(?<=[a-z0-9])(?=[A-Z])~', ' ', $part );
				$words = preg_split( '~[^A-Za-z0-9]+~', strtolower( $part ) );
				foreach ( is_array( $words ) ? $words : [] as $word ) {
					if ( strlen( $word ) < 3 || ctype_digit( $word ) || in_array( $word, self::GENERIC, true ) || isset( $seen[ $word ] ) ) {
						continue;
					}
					$seen[ $word ]  = true;
					$count[ $word ] = ( $count[ $word ] ?? 0 ) + 1;
				}
			}
		}
		uksort(
			$count,
			static fn ( string $a, string $b ): int => [ $count[ $b ], $a ] <=> [ $count[ $a ], $b ]
		);

		return array_slice( array_map( 'strval', array_keys( $count ) ), 0, self::MAX_AREA_WORDS );
	}

	/** Forget what the tracker said about $ref (tests, and after a push). */
	public static function forget( string $ref ): void {
		delete_transient( self::CACHE_PREFIX . md5( $ref ) );
	}

	/**
	 * The tracker's part of the brief, kept CACHE_TTL seconds.
	 *
	 * @return array{pr: array<string, mixed>, files: array<int, array{file:string, status:string, additions:int, deletions:int}>, files_note: string, linked_issues: array<int, array<string, mixed>>}|WP_Error
	 */
	private static function tracker( string $ref ) {
		$key    = self::CACHE_PREFIX . md5( $ref );
		$cached = get_transient( $key );
		if ( is_array( $cached ) && isset( $cached['pr'], $cached['files'], $cached['linked_issues'] ) ) {
			return $cached;
		}

		$source = IssuesSource::configured();
		if ( is_string( $source ) ) {
			return new WP_Error( 'ab_no_tracker', $source, [ 'status' => 400 ] );
		}
		$number = self::number( $ref );
		$raw    = $source->pull( $number );
		if ( $raw === null ) {
			/* translators: %d: a pull request number */
			return new WP_Error( 'ab_not_found', sprintf( __( 'The issue tracker has no pull request #%d, or did not answer. An issue is not a pull request.', 'tomatio' ), $number ), [ 'status' => 404 ] );
		}

		$files = [];
		$note  = '';
		$got   = $source->files( $number, self::MAX_FILES );
		if ( $got instanceof WP_Error ) {
			$note = $got->get_error_message();
		} else {
			foreach ( $got as $file ) {
				if ( ! is_array( $file ) || ! is_string( $file['filename'] ?? null ) ) {
					continue;
				}
				$files[] = [
					'file'      => Findings::file( $file['filename'] ),
					'status'    => is_string( $file['status'] ?? null ) ? $file['status'] : '',
					'additions' => (int) ( $file['additions'] ?? 0 ),
					'deletions' => (int) ( $file['deletions'] ?? 0 ),
				];
			}
			if ( count( $got ) >= self::MAX_FILES ) {
				/* translators: %d: how many files are listed */
				$note = sprintf( __( 'Only the first %d files are listed.', 'tomatio' ), self::MAX_FILES );
			}
		}

		$body    = is_string( $raw['body'] ?? null ) ? $raw['body'] : '';
		$title   = is_string( $raw['title'] ?? null ) ? $raw['title'] : '';
		$closes  = array_map( 'intval', array_keys( IssuesSource::closes( [ $raw ] ) ) );
		$numbers = array_values( array_unique( array_merge( $closes, IssuesSource::refs( $title . "\n" . $body ) ) ) );
		$numbers = array_slice( array_values( array_filter( $numbers, static fn ( int $n ): bool => $n > 0 && $n !== $number ) ), 0, self::MAX_ISSUES );
		$issues  = [];
		foreach ( $numbers as $n ) {
			$issue = $source->raw( $n );
			if ( $issue === null || is_array( $issue['pull_request'] ?? null ) ) {
				continue;
			}
			$issues[] = [
				'number' => $n,
				'title'  => is_string( $issue['title'] ?? null ) ? $issue['title'] : '',
				'state'  => is_string( $issue['state'] ?? null ) ? $issue['state'] : '',
				'url'    => self::https( $issue['html_url'] ?? '' ),
				'closes' => in_array( $n, $closes, true ),
				'body'   => mb_substr( is_string( $issue['body'] ?? null ) ? $issue['body'] : '', 0, self::MAX_ISSUE_BODY ),
			];
		}

		$merged = ! empty( $raw['merged'] ) || ! empty( $raw['merged_at'] );
		$out    = [
			'pr'            => [
				'number'   => $number,
				'url'      => self::https( $raw['html_url'] ?? '' ),
				'title'    => $title,
				'state'    => ( $raw['state'] ?? '' ) === 'closed' ? ( $merged ? 'merged' : 'closed' ) : 'open',
				'author'   => is_string( $raw['user']['login'] ?? null ) ? $raw['user']['login'] : '',
				'base'     => is_string( $raw['base']['ref'] ?? null ) ? $raw['base']['ref'] : '',
				'head'     => is_string( $raw['head']['ref'] ?? null ) ? $raw['head']['ref'] : '',
				'head_sha' => is_string( $raw['head']['sha'] ?? null ) ? $raw['head']['sha'] : '',
				'body'     => mb_substr( $body, 0, self::MAX_BODY ),
			],
			'files'         => $files,
			'files_note'    => $note,
			'linked_issues' => $issues,
		];
		set_transient( $key, $out, self::CACHE_TTL );

		return $out;
	}

	/**
	 * Memories and decisions (memory rows, TíoDay copies included), and
	 * conventions (procedures and approved knowledge) about the topic and
	 * the area, as $userId may read them; each search at most once.
	 *
	 * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>}
	 */
	private static function context( int $userId, string $topic, string $area ): array {
		if ( $userId <= 0 ) {
			return [ [], [] ];
		}
		$recall = new Recall();
		$best   = [];
		foreach ( array_unique( array_filter( [ $topic, $area ] ) ) as $q ) {
			foreach ( $recall->search( $userId, $q, [ 'limit' => self::MAX_MEMORIES + self::MAX_KNOWLEDGE ] ) as $row ) {
				$key = $row['kind'] . ':' . $row['id'];
				if ( ! isset( $best[ $key ] ) || $row['score'] > $best[ $key ]['score'] ) {
					$best[ $key ] = $row;
				}
			}
		}
		uasort(
			$best,
			static fn ( array $a, array $b ): int => [ $b['score'], $a['kind'], $a['id'] ] <=> [ $a['score'], $b['kind'], $b['id'] ]
		);

		$memories    = [];
		$conventions = [];
		foreach ( $best as $row ) {
			$item = [
				'kind'      => $row['kind'],
				'id'        => $row['id'],
				'scope_id'  => $row['scope_id'],
				'relevance' => $row['relevance'],
				'created'   => $row['created'],
				'origin'    => $row['origin'],
				'text'      => (string) $row['excerpt'],
				'excerpt'   => Untrusted::wrap(
					(string) $row['excerpt'],
					[
						'source'    => $row['kind'],
						'agent_id'  => $row['agent_id'],
						'memory_id' => $row['id'],
						'client'    => $row['client'],
						'lifecycle' => $row['lifecycle'],
						'origin'    => $row['origin'],
					]
				),
			];
			if ( $row['kind'] === 'memory' ) {
				if ( count( $memories ) < self::MAX_MEMORIES ) {
					$memories[] = $item;
				}
			} elseif ( count( $conventions ) < self::MAX_KNOWLEDGE ) {
				$conventions[] = $item;
			}
		}

		return [ $memories, $conventions ];
	}

	/**
	 * Findings with each claim wrapped as data.
	 *
	 * @param array<int, array<string, mixed>> $findings
	 * @return array<int, array<string, mixed>>
	 */
	public static function wrapFindings( array $findings ): array {
		foreach ( $findings as $i => $finding ) {
			$findings[ $i ]['text']  = (string) $finding['claim'];
			$findings[ $i ]['claim'] = Untrusted::wrap( (string) $finding['claim'], [ 'source' => 'pr_finding', 'agent_id' => (int) ( $finding['agents'][0]['agent_id'] ?? 0 ) ] );
		}

		return $findings;
	}

	/** @param mixed $url */
	private static function https( $url ): string {
		return is_string( $url ) && str_starts_with( $url, 'https://' ) ? $url : '';
	}
}
