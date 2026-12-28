<?php

declare(strict_types=1);

namespace AgentBrain\Modules\DataStore;

/**
 * #1430: which open tasks a done item answers when the agent did not name
 * them with closes_task (a report from 6 Dec 2026: two of eight tasks
 * stayed open after the work that answered them was done).
 *
 * Two kinds of match, kept apart so a guess never closes anything:
 *
 * - A mention: the done item's title, detail or links name an issue or
 *   pull request (its address, or a number such as #1430, "PR 1430" or
 *   "issue 1430") that the task's title, why, how or links name too. The
 *   task closes, as one that links the same address does (#1206). A
 *   number names one thing only when no address on either side says it
 *   is in another repository.
 * - A likely match: most of the significant words of the task's title are
 *   in the done item's title or detail. Nothing closes; the answer lists
 *   the task under maybe_closes with a line asking whether it does.
 */
final class TioDayMatch {

	/** Smallest share of a task title's significant words a done item must have to be a likely match. */
	public const SHARE = 0.66;

	/** Fewest shared significant words for a likely match. */
	public const MIN_SHARED = 2;

	/** Most likely matches listed. */
	public const MAX_MAYBE = 3;

	/** Words that say nothing about what a task is, in English and Spanish. */
	private const STOP = [
		'the', 'and', 'for', 'with', 'from', 'into', 'onto', 'this', 'that', 'these', 'those', 'are', 'was', 'were', 'has', 'have', 'had',
		'not', 'but', 'all', 'any', 'can', 'will', 'should', 'would', 'could', 'about', 'after', 'before', 'over', 'under', 'out', 'our',
		'your', 'their', 'his', 'her', 'its', 'you', 'they', 'them', 'him', 'she', 'what', 'when', 'where', 'which', 'who', 'how', 'why',
		'then', 'than', 'there', 'here', 'via', 'per', 'also', 'just', 'now', 'new', 'get', 'got', 'make', 'made', 'done', 'task', 'todo',
		'los', 'las', 'del', 'por', 'para', 'con', 'una', 'uno', 'que', 'como', 'más', 'mas', 'sus', 'este', 'esta', 'esto', 'pero', 'sin',
	];

	/**
	 * The open tasks a done item answers: `close`, the keys of the tasks it
	 * mentions the same issue or pull request as; `maybe`, likely matches
	 * by title ({key, id, title}), best first, never one in `close`.
	 *
	 * @param array<string, mixed> $done The done item's value (title, detail, links).
	 * @return array{close: array<int, string>, maybe: array<int, array{key:string, id:string|null, title:string}>}
	 */
	public static function forDone( int $artifactId, array $done ): array {
		$doneText  = trim( (string) ( $done['title'] ?? '' ) . "\n" . (string) ( $done['detail'] ?? '' ) );
		$mentioned = self::mentions( $doneText, $done['links'] ?? [] );
		$doneWords = self::words( $doneText );

		$close = [];
		$maybe = [];
		foreach ( StoreData::list( $artifactId, 'tasks' ) as $doc ) {
			$task = is_array( $doc['value'] ) && ! array_is_list( $doc['value'] ) ? $doc['value'] : null;
			if ( $task === null || ! in_array( (string) ( $task['status'] ?? 'open' ), [ 'open', 'waiting' ], true ) ) {
				continue;
			}
			$key   = (string) $doc['key'];
			$title = (string) ( $task['title'] ?? '' );
			$text  = $title . "\n" . (string) ( $task['why'] ?? '' ) . "\n" . (string) ( $task['how'] ?? '' );
			if ( self::same( $mentioned, self::mentions( $text, $task['links'] ?? [] ) ) ) {
				$close[] = $key;
				continue;
			}
			$share = self::share( self::words( $title ), $doneWords );
			if ( $share !== null ) {
				$maybe[] = [ 'share' => $share, 'key' => $key, 'id' => is_string( $task[ TioDayIds::FIELD ] ?? null ) ? $task[ TioDayIds::FIELD ] : null, 'title' => $title ];
			}
		}

		usort( $maybe, static fn ( array $a, array $b ): int => [ $b['share'], $a['key'] ] <=> [ $a['share'], $b['key'] ] );
		$maybe = array_map(
			static fn ( array $m ): array => [ 'key' => $m['key'], 'id' => $m['id'], 'title' => $m['title'] ],
			array_slice( $maybe, 0, self::MAX_MAYBE )
		);

		return [ 'close' => $close, 'maybe' => $maybe ];
	}

	/**
	 * The issues and pull requests a text and its links name: `refs`, as
	 * TioDayLinks::ref() gives them (host/owner/name#number), from links and
	 * from addresses in the text; `nums`, every number named, from those
	 * addresses and from "#1430", "PR 1430", "pull request 1430", "issue
	 * 1430" or "MR 1430" in the text or a link's label. Numbers under 10 are
	 * left out: "#1" is more often a rank than an issue.
	 *
	 * @param mixed $links
	 * @return array{refs: array<int, string>, nums: array<int, int>}
	 */
	public static function mentions( string $text, $links ): array {
		$refs   = TioDayLinks::refs( $links );
		$labels = '';
		foreach ( is_array( $links ) ? $links : [] as $link ) {
			if ( is_array( $link ) && is_string( $link['label'] ?? null ) ) {
				$labels .= "\n" . $link['label'];
			}
		}
		if ( preg_match_all( '#https?://[^\s<>"\'()\[\]]+#i', $text, $m ) > 0 ) {
			foreach ( $m[0] as $url ) {
				$ref = TioDayLinks::ref( rtrim( $url, '.,;:!?' ) );
				if ( $ref !== null && ! in_array( $ref, $refs, true ) ) {
					$refs[] = $ref;
				}
			}
		}

		$nums = [];
		foreach ( $refs as $ref ) {
			$nums[] = (int) substr( $ref, (int) strrpos( $ref, '#' ) + 1 );
		}
		// Addresses are counted above; a #fragment in one is not a number.
		$plain = (string) preg_replace( '#https?://\S+#i', ' ', $text . $labels );
		if ( preg_match_all( '/(?:(?<![\p{L}\p{N}&])#|\b(?:PR|MR|pull request|issue)\s*#?)(\d{2,7})\b/iu', $plain, $m ) > 0 ) {
			foreach ( $m[1] as $n ) {
				$nums[] = (int) $n;
			}
		}

		return [ 'refs' => $refs, 'nums' => array_values( array_unique( $nums ) ) ];
	}

	/**
	 * Whether two mentions name the same issue or pull request: the same
	 * address, or the same number (10 or more) unless both sides have an
	 * address with that number and none of them is the same.
	 *
	 * @param array{refs: array<int, string>, nums: array<int, int>} $a
	 * @param array{refs: array<int, string>, nums: array<int, int>} $b
	 */
	public static function same( array $a, array $b ): bool {
		if ( array_intersect( $a['refs'], $b['refs'] ) !== [] ) {
			return true;
		}
		$withNumber = static fn ( array $refs, int $n ): array => array_values( array_filter( $refs, static fn ( string $r ): bool => str_ends_with( $r, '#' . $n ) ) );
		foreach ( array_intersect( $a['nums'], $b['nums'] ) as $n ) {
			if ( $n < 10 ) {
				continue;
			}
			// Both sides say where the number lives, and the places differ: another repository's.
			if ( $withNumber( $a['refs'], $n ) !== [] && $withNumber( $b['refs'], $n ) !== [] ) {
				continue;
			}

			return true;
		}

		return false;
	}

	/**
	 * The significant words of a text: lower case, three letters or more,
	 * not only digits, not a stop word, with a plural "s" taken off.
	 *
	 * @return array<int, string>
	 */
	public static function words( string $text ): array {
		$text  = (string) preg_replace( '#https?://\S+#i', ' ', $text );
		$parts = preg_split( '/[^\p{L}\p{N}]+/u', mb_strtolower( $text ) );
		$out   = [];
		foreach ( is_array( $parts ) ? $parts : [] as $word ) {
			if ( mb_strlen( $word ) < 3 || ctype_digit( $word ) || in_array( $word, self::STOP, true ) ) {
				continue;
			}
			if ( mb_strlen( $word ) > 4 && str_ends_with( $word, 's' ) && ! str_ends_with( $word, 'ss' ) ) {
				$word = mb_substr( $word, 0, -1 );
			}
			$out[ $word ] = true;
		}

		return array_map( 'strval', array_keys( $out ) );
	}

	/**
	 * The share of a task title's words the done item has, when it is a
	 * likely match (at least MIN_SHARED words and SHARE of them); null
	 * otherwise.
	 *
	 * @param array<int, string> $taskWords
	 * @param array<int, string> $doneWords
	 */
	public static function share( array $taskWords, array $doneWords ): ?float {
		if ( count( $taskWords ) < self::MIN_SHARED ) {
			return null;
		}
		$shared = count( array_intersect( $taskWords, $doneWords ) );
		$share  = $shared / count( $taskWords );

		return $shared >= self::MIN_SHARED && $share >= self::SHARE ? $share : null;
	}
}
