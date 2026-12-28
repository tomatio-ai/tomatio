<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Provenance;

use AgentBrain\Core\Db;
use AgentBrain\Modules\Memory\MemoryRepository;
use InvalidArgumentException;

/**
 * B384: how a link between two items came to be. STATED: a person or an AI
 * recorded it, or the brain built one item from the other. INFERRED: the
 * brain worked it out. Every link table (ab_item_cites, ab_derived_from,
 * ab_memory_links) carries it in `origin`; the column's default is STATED,
 * which is what every link written before it was.
 *
 * A stated link wins: recording a link the brain had inferred makes it
 * stated, and inferring one that is stated already changes nothing.
 */
final class LinkOrigin {

	public const STATED   = 'stated';
	public const INFERRED = 'inferred';
	public const ALL      = [ self::STATED, self::INFERRED ];

	/** The column, as the CREATE TABLE statements spell it. */
	public const COLUMN_SQL = "origin VARCHAR(8) NOT NULL DEFAULT 'stated'";

	/** @throws InvalidArgumentException for anything but the two values. */
	public static function assert( string $origin ): void {
		if ( ! in_array( $origin, self::ALL, true ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- static enum list, not user output.
			throw new InvalidArgumentException( 'origin must be one of: ' . implode( ', ', self::ALL ) );
		}
	}

	/** @param mixed $value A stored value; anything unknown reads as stated. */
	public static function read( $value ): string {
		return $value === self::INFERRED ? self::INFERRED : self::STATED;
	}

	/**
	 * How each cite of an item was made, keyed "kind:id".
	 *
	 * @return array<string, string>
	 */
	public static function ofCites( string $itemKind, int $itemId ): array {
		return self::map(
			'SELECT cited_kind AS kind, cited_id AS id, origin FROM ' . ItemCites::table() . ' WHERE item_kind = %s AND item_id = %d',
			[ $itemKind, $itemId ]
		);
	}

	/**
	 * How each derived-from link of an item was made, keyed "kind:id".
	 *
	 * @return array<string, string>
	 */
	public static function ofSources( string $itemKind, int $itemId ): array {
		return self::map(
			'SELECT source_kind AS kind, source_id AS id, origin FROM ' . DerivedFrom::table() . ' WHERE item_kind = %s AND item_id = %d',
			[ $itemKind, $itemId ]
		);
	}

	/**
	 * Every link straight to an item, from the three tables: which item
	 * holds it, what kind of link it is and how it was made. No read check:
	 * Dependents owns that.
	 *
	 * @param string $kind memory, knowledge, section or artifact.
	 * @return array<int, array{kind:string, id:int, relation:string, origin:string}>
	 */
	public static function linksTo( string $kind, int $id ): array {
		$out = [];

		if ( in_array( $kind, ItemCites::CITED_KINDS, true ) ) {
			$rows = Db::getResults(
				'SELECT item_kind, item_id, origin FROM ' . ItemCites::table() . ' WHERE cited_kind = %s AND cited_id = %d ORDER BY item_kind, item_id',
				[ $kind, $id ]
			);
			foreach ( $rows as $row ) {
				$out[] = [ 'kind' => (string) $row['item_kind'], 'id' => (int) $row['item_id'], 'relation' => Dependents::CITES, 'origin' => self::read( $row['origin'] ) ];
			}
		}

		if ( in_array( $kind, DerivedFrom::SOURCE_KINDS, true ) ) {
			$rows = Db::getResults(
				'SELECT item_kind, item_id, origin FROM ' . DerivedFrom::table() . ' WHERE source_kind = %s AND source_id = %d ORDER BY item_kind, item_id',
				[ $kind, $id ]
			);
			foreach ( $rows as $row ) {
				$out[] = [ 'kind' => (string) $row['item_kind'], 'id' => (int) $row['item_id'], 'relation' => Dependents::BUILT_FROM, 'origin' => self::read( $row['origin'] ) ];
			}
		}

		if ( $kind === 'memory' ) {
			// A memory made from a deleted row took its place (memory-write
			// supersedes, memory-update): the rule MemoryEdit::earlier() uses.
			$rows = Db::getResults(
				'SELECT l.derived_kind, l.derived_id, l.origin, m.status FROM ' . MemoryRepository::linksTable() . ' l LEFT JOIN ' . MemoryRepository::memoryTable() . ' m ON m.id = l.source_id WHERE l.source_id = %d ORDER BY l.derived_kind, l.derived_id',
				[ $id ]
			);
			foreach ( $rows as $row ) {
				$out[] = [
					'kind'     => (string) $row['derived_kind'],
					'id'       => (int) $row['derived_id'],
					'relation' => (string) $row['derived_kind'] === 'memory' && (string) ( $row['status'] ?? '' ) === 'deleted' ? Dependents::REPLACES : Dependents::BUILT_FROM,
					'origin'   => self::read( $row['origin'] ),
				];
			}
		}

		return $out;
	}

	/**
	 * @param array<int, int|string> $params
	 * @return array<string, string>
	 */
	private static function map( string $sql, array $params ): array {
		$out = [];
		foreach ( Db::getResults( $sql, $params ) as $row ) {
			$out[ $row['kind'] . ':' . (int) $row['id'] ] = self::read( $row['origin'] );
		}

		return $out;
	}
}
