<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Backlog;

use AgentBrain\Modules\DataStore\StoreData;
use AgentBrain\Modules\DataStore\TioDayIds;
use AgentBrain\Modules\Extensions\TurnedOff;
use AgentBrain\Modules\Sharing\MembersAddress;

/**
 * B45 (vision task D4): the now-view. A TíoDay page reads `now` from its
 * own store address (window.tomatio.store.list('now')) and gets the part
 * of every Magic Backlog board its viewer may read that matters now:
 *
 *  - next:     Up next. The top of Now that nobody builds yet (TOP), then
 *              what else in Now is assigned to the viewer (YOURS_MAX).
 *  - building: what is being built, in rank order.
 *  - new:      the newest of the Inbox, not yet accepted.
 *  - shipped:  what shipped in the last SHIPPED_DAYS days, newest first.
 *  - meta:     one document with the counts and "since you last looked".
 *
 * Since you last looked: the brain remembers, per person, when they last
 * read the feed. A read more than GAP after the one before starts a new
 * look, and what changed on a board after the look before it is marked
 * (`fresh` on an entry, `changed` lines in all). The page writes nothing.
 *
 * Nothing is stored for the view itself: it is read from each board's
 * items and log when the page asks. As for the timeline (DayTimeline), a
 * public share link gets nothing, a viewer sees a board only when
 * Backlog::canRead says so, and a board turned off gives nothing.
 */
final class DayNow {

	public const COLLECTION = 'now';

	/** Up next: this many from the top of Now, per board. */
	public const TOP = 5;

	/** Up next: at most this many more of the viewer's own items in Now, per board. */
	public const YOURS_MAX = 5;

	public const BUILDING_MAX = 10;

	public const NEW_MAX = 5;

	public const SHIPPED_MAX = 8;

	public const SHIPPED_DAYS = 14;

	/** A read this long after the one before is a new look, in seconds. */
	public const GAP = 1800;

	/** User meta: {last: when the feed was last read, before: the look before this one}. */
	public const META_LOOKS = 'ab_tioday_now_looks';

	public static function register(): void {
		add_filter( 'tomatio/store_feed', [ self::class, 'feed' ], 10, 4 );
	}

	/**
	 * tomatio/store_feed: a TíoDay's `now`.
	 *
	 * @param mixed $docs
	 * @return mixed
	 */
	public static function feed( $docs, int $artifactId, string $collection, int $viewerId ) {
		if ( $collection !== self::COLLECTION || ! TioDayIds::isTioDay( $artifactId ) ) {
			return $docs;
		}

		return self::docs( $viewerId );
	}

	/**
	 * The now-view of $viewerId, as {key, value} documents.
	 *
	 * An entry's value: {kind: next|building|new|shipped, n (its place),
	 * on: B12, title, status, project, url, board, owner?, yours?, release?,
	 * urgent?, at? (when it shipped), fresh? (changed since the look before)}.
	 * The meta document: {kind: meta, boards, next, building, new (the whole
	 * Inbox), shipped, since (ISO, '' on a first look), changed}.
	 *
	 * @return list<array{key: string, value: array<string, mixed>}>
	 */
	public static function docs( int $viewerId, ?int $now = null ): array {
		if ( $viewerId <= 0 ) {
			return [];
		}
		$boards = array_values( array_filter( Backlog::all(), static fn ( int $board ): bool => Backlog::canRead( $viewerId, $board ) && ! TurnedOff::pageOff( $board ) ) );
		if ( $boards === [] ) {
			return [];
		}
		$now    = $now ?? time();
		$since  = self::look( $viewerId, $now );
		$mark   = $since > 0 ? gmdate( 'Y-m-d\TH:i:s\Z', $since ) : '';
		$from   = gmdate( 'Ymd\THis', $now - self::SHIPPED_DAYS * DAY_IN_SECONDS );
		$viewer = get_userdata( $viewerId );
		$names  = $viewer instanceof \WP_User ? array_filter( [ mb_strtolower( trim( (string) $viewer->display_name ) ), mb_strtolower( (string) $viewer->user_login ) ] ) : [];
		$news   = static fn ( array $doc ): bool => is_array( $doc['value'] ) && in_array( $doc['value']['what'] ?? '', DayTimeline::WHATS, true );

		$out    = [];
		$counts = [ 'boards' => count( $boards ), 'next' => 0, 'building' => 0, 'new' => 0, 'shipped' => 0, 'changed' => 0 ];
		foreach ( $boards as $board ) {
			[ $project ] = Project::project( $board );
			$url         = MembersAddress::url( $board );
			$name        = trim( wp_specialchars_decode( (string) get_post_field( 'post_title', $board ), ENT_QUOTES ) );

			// What changed on the board in the days the view covers: which items shipped and when, and which changed since the look before.
			$shippedAt = [];
			$fresh     = [];
			foreach ( StoreData::page( $board, 'log', '', 'desc', null, $from, StoreData::QUERY_MAX_LIMIT, $news )['docs'] as $doc ) {
				$line = (array) $doc['value'];
				$on   = self::text( $line['on'] ?? '' );
				$at   = self::text( $line['at'] ?? '' );
				if ( $mark !== '' && strcmp( $at, $mark ) > 0 ) {
					++$counts['changed'];
					if ( $on !== '' ) {
						$fresh[ $on ] = true;
					}
				}
				if ( $on !== '' && ( $line['what'] ?? '' ) === 'status' && ( $line['to'] ?? '' ) === 'shipped' && ! isset( $shippedAt[ $on ] ) ) {
					$shippedAt[ $on ] = $at;
				}
			}

			$now_band = [];
			$building = [];
			$inbox    = [];
			$shipped  = [];
			foreach ( StoreData::list( $board, 'items' ) as $doc ) {
				$row = Item::summary( $doc, $project );
				$id  = self::text( $row['id'] ?? '' );
				if ( $id === '' ) {
					continue;
				}
				$row['project'] = Projects::of( is_array( $doc['value'] ) ? $doc['value'] : [] );
				$status         = (string) $row['status'];
				if ( $status === 'building' ) {
					$building[] = $row;
				} elseif ( $status === 'inbox' ) {
					$inbox[] = $row;
				} elseif ( $status === 'shipped' && isset( $shippedAt[ $id ] ) ) {
					$shipped[] = $row + [ 'at' => $shippedAt[ $id ] ];
				} elseif ( ( $row['band'] ?? '' ) === 'now' ) {
					$now_band[] = $row;
				}
			}
			$byRank = static fn ( array $a, array $b ): int => strcmp( (string) ( $a['rank'] ?? '~' ), (string) ( $b['rank'] ?? '~' ) );
			usort( $now_band, $byRank );
			usort( $building, $byRank );
			// Newest first: B IDs grow as items are added.
			usort( $inbox, static fn ( array $a, array $b ): int => (int) substr( (string) $b['id'], 1 ) <=> (int) substr( (string) $a['id'], 1 ) );
			usort( $shipped, static fn ( array $a, array $b ): int => strcmp( (string) $b['at'], (string) $a['at'] ) );

			$mine  = static fn ( array $row ): bool => is_string( $row['owner'] ?? null ) && in_array( mb_strtolower( trim( $row['owner'] ) ), $names, true );
			$next  = array_slice( $now_band, 0, self::TOP );
			$yours = array_slice( array_values( array_filter( array_slice( $now_band, self::TOP ), $mine ) ), 0, self::YOURS_MAX );

			$counts['new'] += count( $inbox );
			foreach ( [
				'next'     => array_merge( $next, $yours ),
				'building' => array_slice( $building, 0, self::BUILDING_MAX ),
				'new'      => array_slice( $inbox, 0, self::NEW_MAX ),
				'shipped'  => array_slice( $shipped, 0, self::SHIPPED_MAX ),
			] as $kind => $rows ) {
				if ( $kind !== 'new' ) {
					$counts[ $kind ] += count( $rows );
				}
				foreach ( $rows as $n => $row ) {
					$id    = (string) $row['id'];
					$value = [
						'kind'    => $kind,
						'n'       => $n,
						'on'      => $id,
						'title'   => self::text( $row['title'] ?? '' ),
						'status'  => (string) $row['status'],
						'project' => (string) $row['project'],
						'url'     => $url . '#item=' . rawurlencode( $id ),
						'board'   => $name,
					];
					foreach ( [ 'owner', 'release', 'at' ] as $field ) {
						$text = self::text( $row[ $field ] ?? '' );
						if ( $text !== '' ) {
							$value[ $field ] = $text;
						}
					}
					if ( $mine( $row ) ) {
						$value['yours'] = true;
					}
					if ( ! empty( $row['urgent'] ) ) {
						$value['urgent'] = true;
					}
					if ( isset( $fresh[ $id ] ) ) {
						$value['fresh'] = true;
					}
					$out[] = [
						'key'   => $kind . '.b' . $board . '.' . $id,
						'value' => $value,
					];
				}
			}
		}
		array_unshift(
			$out,
			[
				'key'   => 'meta',
				'value' => [ 'kind' => 'meta', 'since' => $mark ] + $counts,
			]
		);

		return $out;
	}

	/**
	 * Note this read and answer when the look before this one was (0 on a
	 * first look). Reads less than GAP apart are one look, so a page that
	 * reads again every few minutes keeps its marks while it stays open.
	 */
	public static function look( int $viewerId, int $now ): int {
		$stored = get_user_meta( $viewerId, self::META_LOOKS, true );
		$last   = is_array( $stored ) ? (int) ( $stored['last'] ?? 0 ) : 0;
		$before = is_array( $stored ) ? (int) ( $stored['before'] ?? 0 ) : 0;
		if ( $last > 0 && $now - $last > self::GAP ) {
			$before = $last;
		}
		// A minute's grain is enough, and saves a write on every read.
		if ( $now - $last >= MINUTE_IN_SECONDS || $now < $last ) {
			update_user_meta( $viewerId, self::META_LOOKS, [ 'last' => $now, 'before' => $before ] );
		}

		return $before;
	}

	/** @param mixed $value */
	private static function text( $value ): string {
		return is_scalar( $value ) ? mb_substr( trim( (string) $value ), 0, 500 ) : '';
	}
}
