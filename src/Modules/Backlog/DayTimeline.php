<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Backlog;

use AgentBrain\Modules\DataStore\StoreData;
use AgentBrain\Modules\DataStore\TioDayIds;
use AgentBrain\Modules\Extensions\TurnedOff;
use AgentBrain\Modules\Identity\Capabilities;
use AgentBrain\Modules\Sharing\MembersAddress;

/**
 * #1314 (B48, vision task D7): Magic Backlog's side of TíoDay's done
 * timeline. A TíoDay page reads `timeline` from its own store address
 * (window.tomatio.store.list('timeline')) and gets, newest first, the
 * change-log lines of every board its viewer may read: what changed on
 * which item, who changed it and where the item is. The page joins them
 * with its own Done, Decided and release lists.
 *
 * Nothing is stored for it: the lines are read from each board's `log`
 * (Change) when the page asks. Read only, and for a signed-in viewer
 * only: a public share link of a TíoDay gets no line, and a viewer sees a
 * board's lines only when Backlog::canRead says they may read that board.
 * A board whose extension is turned off gives none.
 *
 * Only the changes that answer "what happened?" are sent (WHATS). The
 * planning sync's read, snapshot and linked lines, and edits to a rank or
 * a description, stay on the board's own log.
 */
final class DayTimeline {

	public const COLLECTION = 'timeline';

	/** How far back the lines go, in days: about what a TíoDay's own lists keep before they move to its archive. */
	public const DAYS = 30;

	/** The most lines one read answers, over every board. */
	public const MAX = 300;

	/** The changes that are news: an item added, moved, assigned, merged, shipped or dropped. */
	public const WHATS = [ 'added', 'status', 'declined', 'merged', 'release', 'cut', 'promoted', 'restored', 'assignee', 'owner', 'delivery' ];

	/** Pages of a board's log one read walks at most (each scans up to StoreData::PAGE_SCAN rows). */
	private const MAX_PAGES = 6;

	public static function register(): void {
		add_filter( 'tomatio/store_feed', [ self::class, 'feed' ], 10, 4 );
	}

	/**
	 * tomatio/store_feed: a TíoDay's `timeline`.
	 *
	 * @param mixed $docs
	 * @return mixed
	 */
	public static function feed( $docs, int $artifactId, string $collection, int $viewerId ) {
		if ( $collection !== self::COLLECTION || ! TioDayIds::isTioDay( $artifactId ) ) {
			return $docs;
		}

		return self::lines( $viewerId );
	}

	/**
	 * The lines $viewerId may read, newest first, at most MAX.
	 *
	 * Each is {key: "b<board>.<log key>", value: {kind: "backlog", at, by,
	 * by_kind: person|agent|'', by_name, for?, what, from?, to?, reason?,
	 * on: B12, title, project, url, board}}.
	 *
	 * @return list<array{key: string, value: array<string, mixed>}>
	 */
	public static function lines( int $viewerId, ?int $now = null ): array {
		if ( $viewerId <= 0 ) {
			return [];
		}
		$now   = $now ?? time();
		$since = gmdate( 'Ymd\THis', $now - self::DAYS * DAY_IN_SECONDS );
		$keep  = static fn ( array $doc ): bool => is_array( $doc['value'] ) && in_array( $doc['value']['what'] ?? '', self::WHATS, true );
		$out   = [];
		$who   = [];

		foreach ( Backlog::all() as $board ) {
			if ( ! Backlog::canRead( $viewerId, $board ) || TurnedOff::pageOff( $board ) ) {
				continue;
			}

			$lines  = [];
			$before = null;
			for ( $page = 0; $page < self::MAX_PAGES; $page++ ) {
				$read   = StoreData::page( $board, 'log', '', 'desc', $before, $since, StoreData::QUERY_MAX_LIMIT, $keep );
				$lines  = array_merge( $lines, $read['docs'] );
				$before = $read['next'];
				if ( $before === null || count( $lines ) >= self::MAX ) {
					break;
				}
			}
			if ( $lines === [] ) {
				continue;
			}

			$items = self::items( $board );
			$url   = MembersAddress::url( $board );
			$name  = trim( wp_specialchars_decode( (string) get_post_field( 'post_title', $board ), ENT_QUOTES ) );
			foreach ( $lines as $doc ) {
				$line = (array) $doc['value'];
				$on   = self::text( $line['on'] ?? '' );
				$item = $items[ $on ] ?? null;
				$by   = self::text( $line['by'] ?? '' );
				if ( ! isset( $who[ $by ] ) ) {
					$who[ $by ] = self::who( $by );
				}
				$value = [
					'kind'    => 'backlog',
					'at'      => self::text( $line['at'] ?? '' ),
					'by'      => $by,
					'by_kind' => $who[ $by ]['kind'],
					'by_name' => $who[ $by ]['name'],
					'what'    => self::text( $line['what'] ?? '' ),
					'on'      => $on,
					'title'   => $item !== null ? $item['title'] : '',
					'project' => $item !== null ? $item['project'] : '',
					'url'     => $item !== null ? $url . '#item=' . rawurlencode( $on ) : $url,
					'board'   => $name,
				];
				foreach ( [ 'for', 'from', 'to', 'reason' ] as $field ) {
					$text = self::text( $line[ $field ] ?? '' );
					if ( $text !== '' ) {
						$value[ $field ] = $text;
					}
				}
				$out[] = [
					'key'   => 'b' . $board . '.' . (string) $doc['key'],
					'value' => $value,
				];
			}
		}

		usort(
			$out,
			static fn ( array $a, array $b ): int => strcmp( (string) $b['value']['at'], (string) $a['value']['at'] ) ?: strcmp( $b['key'], $a['key'] )
		);

		return array_slice( $out, 0, self::MAX );
	}

	/**
	 * A board's items by their B ID: the title and the project of each.
	 *
	 * @return array<string, array{title: string, project: string}>
	 */
	private static function items( int $board ): array {
		$out = [];
		foreach ( StoreData::list( $board, 'items' ) as $doc ) {
			$value = is_array( $doc['value'] ) ? $doc['value'] : [];
			$id    = self::text( $value['id'] ?? '' );
			if ( $id !== '' ) {
				$out[ $id ] = [
					'title'   => self::text( $value['title'] ?? '' ),
					'project' => self::text( $value['project'] ?? '' ),
				];
			}
		}

		return $out;
	}

	/**
	 * Who a log line's `by` is: an account of this brain is a person or an
	 * agent (by its role), with its display name; a source such as
	 * "forgejo-source" is neither.
	 *
	 * @return array{kind: string, name: string}
	 */
	private static function who( string $by ): array {
		$user = $by !== '' ? get_user_by( 'login', $by ) : false;
		if ( ! $user instanceof \WP_User ) {
			return [ 'kind' => '', 'name' => '' ];
		}

		return [
			'kind' => in_array( Capabilities::ROLE_AGENT, (array) $user->roles, true ) ? 'agent' : 'person',
			'name' => mb_substr( (string) $user->display_name, 0, 80 ),
		];
	}

	/** @param mixed $value */
	private static function text( $value ): string {
		return is_scalar( $value ) ? mb_substr( trim( (string) $value ), 0, 500 ) : '';
	}
}
