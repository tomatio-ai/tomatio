<?php

declare(strict_types=1);

namespace AgentBrain\Modules\DataStore;

use WP_Error;

/**
 * #1316 (B54): answered marks on comments, on a TíoDay and on a backlog.
 *
 * A mark is kept beside the comment, never in it: answered/<comment key>
 * holds {by, at, reply}. The comment stays the document its writer made
 * (the page may still edit it under the package's schema), and the mark
 * is the brain's: only the reply tools write it. Replying to a comment
 * (tomatio-project-comment with reply_to, tomatio-tioday-reply with
 * comment) marks it answered, unless the reply comes from the account
 * that wrote the comment.
 *
 * Besides a mark, a comment still counts as answered the way it did before
 * marks (#1136, Backlog\Waiting): another comment replies to it, or a later
 * comment on the same item comes from another account (unless that one is
 * a reply to some other comment). isAnswered() is the one rule, used by the
 * waiting list and the manager's daily task.
 *
 * The collection is the brain's own, like a backlog's `seen`: no page
 * reads it yet.
 */
final class Answered {

	public const COLLECTION = 'answered';

	/** Marks a store keeps before the ones whose comment is gone are dropped. */
	private const PRUNE_AT = 400;

	/**
	 * Every answered mark of a store, by comment key.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function marks( int $artifactId ): array {
		$out = [];
		foreach ( StoreData::list( $artifactId, self::COLLECTION ) as $doc ) {
			if ( is_array( $doc['value'] ) ) {
				$out[ (string) $doc['key'] ] = $doc['value'];
			}
		}

		return $out;
	}

	/**
	 * Mark comments/$commentKey answered by the comment $replyKey, written
	 * by the account $writerId. Nothing happens when the comment is gone,
	 * is that account's own, or already has a mark: the first answer stays.
	 *
	 * @param array{anonymous:bool,type:string,id:int|null,name:string|null} $by The store attribution of the reply.
	 */
	public static function mark( int $artifactId, string $commentKey, string $replyKey, int $writerId, string $name, array $by ): bool {
		$comment = StoreData::get( $artifactId, 'comments', $commentKey );
		if ( $comment === null || self::writerOf( $comment ) === $writerId ) {
			return false;
		}
		if ( StoreData::get( $artifactId, self::COLLECTION, $commentKey ) !== null ) {
			return false;
		}

		$value  = [
			'by'    => TioDay::text( $name, TioDay::MAX_NAME ),
			'at'    => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'reply' => $replyKey,
		];
		$stored = StoreData::write( $artifactId, self::COLLECTION, $commentKey, $value, $by, 'create', null, 0 );
		if ( $stored instanceof WP_Error ) {
			// A full collection: drop the marks whose comment is gone, and try once more.
			self::prune( $artifactId, 0 );
			$stored = StoreData::write( $artifactId, self::COLLECTION, $commentKey, $value, $by, 'create', null, 0 );
		} else {
			self::prune( $artifactId, self::PRUNE_AT );
		}

		return ! $stored instanceof WP_Error;
	}

	/**
	 * Whether the comment $row is answered, among $rows (every comment of
	 * the same store) and the store's $marks.
	 *
	 * @param array{key:string, on:string, at:string, writer:int, reply_to:string}             $row
	 * @param array<int, array{key:string, on:string, at:string, writer:int, reply_to:string}> $rows
	 * @param array<string, array<string, mixed>>                                              $marks
	 */
	public static function isAnswered( array $row, array $rows, array $marks ): bool {
		if ( isset( $marks[ $row['key'] ] ) ) {
			return true;
		}
		foreach ( $rows as $other ) {
			if ( $other['key'] === $row['key'] ) {
				continue;
			}
			if ( $other['reply_to'] === $row['key'] ) {
				return true;
			}
			// A reply to some other comment answers that one, not this one.
			if ( $other['reply_to'] === '' && $other['on'] === $row['on'] && strcmp( $other['at'], $row['at'] ) > 0 && $other['writer'] !== $row['writer'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The comments of a store as the rule reads them: who wrote each one
	 * comes from the store's own record (created_by), never from what the
	 * page claimed.
	 *
	 * @return array<int, array{key:string, on:string, at:string, text:string, by:string, to:string, type:string, writer:int, reply_to:string}>
	 */
	public static function rows( int $artifactId ): array {
		$rows = [];
		foreach ( StoreData::list( $artifactId, 'comments' ) as $doc ) {
			$v    = is_array( $doc['value'] ) ? $doc['value'] : [];
			$on   = is_string( $v['on'] ?? null ) ? $v['on'] : '';
			$text = is_string( $v['text'] ?? null ) ? trim( $v['text'] ) : '';
			if ( $on === '' || $text === '' ) {
				continue;
			}
			$writer = is_array( $doc['created_by'] ?? null ) ? $doc['created_by'] : [];
			$rows[] = [
				'key'      => (string) $doc['key'],
				'on'       => $on,
				'at'       => is_string( $v['at'] ?? null ) && $v['at'] !== '' ? $v['at'] : self::iso( (string) ( $doc['created_at'] ?? '' ) ),
				'text'     => $text,
				'by'       => is_string( $v['by'] ?? null ) && $v['by'] !== '' ? $v['by'] : (string) ( $writer['name'] ?? '' ),
				'to'       => is_string( $v['to'] ?? null ) ? trim( $v['to'] ) : '',
				'type'     => (string) ( $writer['type'] ?? '' ),
				'writer'   => (int) ( $writer['id'] ?? 0 ),
				'reply_to' => is_string( $v['reply_to'] ?? null ) ? $v['reply_to'] : '',
			];
		}

		return $rows;
	}

	/** A store time (Y-m-d H:i:s, UTC) as ISO 8601, so it sorts with the times pages write. */
	public static function iso( string $time ): string {
		$at = $time !== '' ? strtotime( str_ends_with( $time, 'Z' ) ? $time : $time . ' UTC' ) : false;

		return $at === false ? $time : gmdate( 'Y-m-d\TH:i:s\Z', $at );
	}

	/**
	 * The account that wrote a stored document, 0 for an anonymous writer.
	 *
	 * @param array<string, mixed> $doc
	 */
	private static function writerOf( array $doc ): int {
		$writer = is_array( $doc['created_by'] ?? null ) ? $doc['created_by'] : [];

		return (int) ( $writer['id'] ?? 0 );
	}

	/** Once a store holds more than $over marks, drop the ones whose comment is gone (archived or deleted). */
	private static function prune( int $artifactId, int $over ): void {
		$marks = StoreData::list( $artifactId, self::COLLECTION );
		if ( count( $marks ) <= $over ) {
			return;
		}
		$live = array_flip( array_map( static fn ( array $doc ): string => (string) $doc['key'], StoreData::list( $artifactId, 'comments' ) ) );
		foreach ( $marks as $doc ) {
			if ( ! isset( $live[ (string) $doc['key'] ] ) ) {
				StoreData::delete( $artifactId, self::COLLECTION, (string) $doc['key'], null, StoreData::anonymousAttribution() );
			}
		}
	}
}
