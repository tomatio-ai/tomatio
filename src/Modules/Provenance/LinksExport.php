<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Provenance;

use AgentBrain\Core\Db;
use AgentBrain\Modules\Artifacts\Cpts;
use AgentBrain\Modules\Memory\MemoryRepository;
use AgentBrain\Modules\Portability\ArchiveFiles;
use AgentBrain\Modules\Portability\ExportFormat;
use AgentBrain\Modules\Portability\ExportScope;
use AgentBrain\Modules\Portability\ExtensionIds;
use AgentBrain\Modules\Portability\Kept;
use AgentBrain\Modules\Portability\PageIndex;

/**
 * B384: the inferred label of a link in PCP exports, without a change to
 * the spec: a tool extension, extensions/<ExtensionIds::ID_BASE>.links/,
 * with one file, links.json.
 *
 * It lists the inferred links only. A link that is not in it is stated,
 * which is what an archive without the extension says of every link, so a
 * brain with no inferred links exports the same bytes as before.
 *
 * Memories and knowledge are named by the path of their page in the
 * archive, sections and artifacts by the id the documents extension keeps.
 * A link is written only when both its ends are in the archive.
 */
final class LinksExport {

	/** The three link tables, by the name a record gives them. */
	private const CITES   = 'cites';
	private const DERIVED = 'derived_from';
	private const MEMORY  = 'memory_link';

	public static function id(): string {
		return ExtensionIds::ID_BASE . '.links';
	}

	public static function file(): string {
		return ExtensionIds::path( self::id() ) . 'links.json';
	}

	/**
	 * tomatio/pcp_extensions: append the file and its manifest entry.
	 *
	 * @param mixed $entries
	 * @return array<int, array<string, mixed>>
	 */
	public static function collect( $entries, ArchiveFiles $files ): array {
		$entries = is_array( $entries ) ? $entries : [];
		$links   = [];

		foreach ( self::inferred() as $row ) {
			$files->tick();
			$from = self::ref( (string) $row['item_kind'], (int) $row['item_id'], $files );
			$to   = self::ref( (string) $row['to_kind'], (int) $row['to_id'], $files );
			if ( $from === null || $to === null ) {
				continue;
			}
			$links[] = [
				'type'    => (string) $row['type'],
				'from'    => $from,
				'to'      => $to,
				'version' => $row['to_version'] !== null ? (int) $row['to_version'] : null,
				'origin'  => LinkOrigin::INFERRED,
			];
		}

		if ( $links === [] ) {
			return $entries;
		}

		// By what they join, not by row order, so a restored brain writes
		// the same file.
		usort( $links, static fn ( array $a, array $b ): int => strcmp( (string) wp_json_encode( $a ), (string) wp_json_encode( $b ) ) );
		$files->write( self::file(), ExportFormat::document( [ 'links' => $links ] ) );

		$entries[] = [
			'id'      => self::id(),
			'path'    => ExtensionIds::path( self::id() ),
			'slot'    => 'doc',
			'version' => ExtensionIds::LAYOUT_VERSION,
			'items'   => count( $links ),
		];

		return $entries;
	}

	/**
	 * tomatio/restore_written: the restore has kept the file as it keeps
	 * any extension it does not know. Give the links their label back and
	 * let the kept copy go, so the next export writes it from the tables.
	 */
	public static function restore(): void {
		$bodies = [];
		Kept::each( Kept::KIND_EXTENSION, static function ( string $path, string $body ) use ( &$bodies ): void {
			if ( $path === self::file() ) {
				$bodies[] = $body;
			}
		} );
		if ( $bodies === [] ) {
			return;
		}

		foreach ( $bodies as $body ) {
			$data = json_decode( $body, true );
			foreach ( is_array( $data ) && is_array( $data['links'] ?? null ) ? $data['links'] : [] as $link ) {
				if ( is_array( $link ) && ( $link['origin'] ?? null ) === LinkOrigin::INFERRED ) {
					self::restoreLink( $link );
				}
			}
		}

		global $wpdb;
		$wpdb->delete( Kept::table(), [ 'kind' => Kept::KIND_EXTENSION, 'path' => self::file() ], [ '%s', '%s' ] );
		$wpdb->delete( Kept::table(), [ 'kind' => Kept::KIND_EXTENSION_ENTRY, 'path' => ExtensionIds::path( self::id() ) ], [ '%s', '%s' ] );
	}

	/**
	 * One record back into its table. The archive is somebody else's data:
	 * a type, kind or end that does not fit is left out.
	 *
	 * @param array<string, mixed> $link
	 */
	private static function restoreLink( array $link ): void {
		global $wpdb;

		$from = self::object( $link['from'] ?? null );
		$to   = self::object( $link['to'] ?? null );
		if ( $from === null || $to === null ) {
			return;
		}
		$version = is_int( $link['version'] ?? null ) && $link['version'] > 0 ? $link['version'] : null;

		switch ( $link['type'] ?? null ) {
			case self::CITES:
				if ( in_array( $from['kind'], ItemCites::ITEM_KINDS, true ) && in_array( $to['kind'], ItemCites::CITED_KINDS, true ) ) {
					( new ItemCites() )->link( $from['kind'], $from['id'], [ [ 'kind' => $to['kind'], 'id' => $to['id'], 'version' => $to['kind'] === 'section' ? $version : null ] ], null, LinkOrigin::INFERRED );
				}
				break;
			case self::DERIVED:
				$itemKind = $from['kind'] === 'knowledge' ? 'post' : $from['kind'];
				if ( in_array( $itemKind, DerivedFrom::ITEM_KINDS, true ) && in_array( $to['kind'], DerivedFrom::SOURCE_KINDS, true ) ) {
					( new DerivedFrom() )->link( $itemKind, $from['id'], [ [ 'kind' => $to['kind'], 'id' => $to['id'] ] + ( $version !== null ? [ 'version' => $version ] : [] ) ], LinkOrigin::INFERRED );
				}
				break;
			case self::MEMORY:
				$itemKind = $from['kind'] === 'knowledge' ? 'post' : $from['kind'];
				if ( in_array( $itemKind, MemoryRepository::LINK_KINDS, true ) && $to['kind'] === 'memory' ) {
					// The page's own derived_from has already put this link
					// back, as stated.
					( new MemoryRepository() )->link( $itemKind, $from['id'], [ $to['id'] ], LinkOrigin::INFERRED );
					$wpdb->update(
						MemoryRepository::linksTable(),
						[ 'origin' => LinkOrigin::INFERRED ],
						[ 'derived_kind' => $itemKind, 'derived_id' => $from['id'], 'source_id' => $to['id'] ],
						[ '%s' ],
						[ '%s', '%d', '%d' ]
					);
				}
				break;
		}
	}

	/** @return array<int, array<string, mixed>> */
	private static function inferred(): array {
		$inferred = [ LinkOrigin::INFERRED ];

		return array_merge(
			Db::getResults( "SELECT 'cites' AS type, item_kind, item_id, cited_kind AS to_kind, cited_id AS to_id, cited_version AS to_version FROM " . ItemCites::table() . ' WHERE origin = %s', $inferred ),
			Db::getResults( "SELECT 'derived_from' AS type, item_kind, item_id, source_kind AS to_kind, source_id AS to_id, source_version AS to_version FROM " . DerivedFrom::table() . ' WHERE origin = %s', $inferred ),
			Db::getResults( "SELECT 'memory_link' AS type, derived_kind AS item_kind, derived_id AS item_id, 'memory' AS to_kind, source_id AS to_id, NULL AS to_version FROM " . MemoryRepository::linksTable() . ' WHERE origin = %s', $inferred )
		);
	}

	/**
	 * How the archive names an item, or null when the item is not in it.
	 *
	 * @return array<string, int|string>|null
	 */
	private static function ref( string $kind, int $id, ArchiveFiles $files ): ?array {
		if ( $kind === 'section' || $kind === 'artifact' ) {
			$artifactId = $kind === 'section' ? (int) wp_get_post_parent_id( $id ) : $id;

			return get_post_type( $id ) === self::postType( $kind ) && ExportScope::keepsScope( (int) get_post_meta( $artifactId, Cpts::META_SCOPE_ID, true ) )
				? [ $kind => $id ]
				: null;
		}

		$indexKind = $kind === 'memory' ? 'memory' : ( get_post_type( $id ) === 'ab_procedure' ? 'procedure' : 'knowledge' );
		$page      = PageIndex::get( $indexKind, $id );

		return $page !== null && $files->has( 'memory/' . $page['path'] . '.md' ) ? [ 'page' => $page['path'] ] : null;
	}

	/**
	 * The item here that a record's end names.
	 *
	 * @param mixed $ref
	 * @return array{kind:string, id:int}|null
	 */
	private static function object( $ref ): ?array {
		if ( ! is_array( $ref ) ) {
			return null;
		}
		if ( is_string( $ref['page'] ?? null ) ) {
			$object = PageIndex::byPath( $ref['page'] );

			return $object === null ? null : [ 'kind' => $object['kind'] === 'memory' ? 'memory' : 'knowledge', 'id' => $object['id'] ];
		}
		foreach ( [ 'section', 'artifact' ] as $kind ) {
			$id = $ref[ $kind ] ?? null;
			if ( is_int( $id ) && $id > 0 && get_post_type( $id ) === self::postType( $kind ) ) {
				return [ 'kind' => $kind, 'id' => $id ];
			}
		}

		return null;
	}

	private static function postType( string $kind ): string {
		return $kind === 'section' ? Cpts::SECTION_POST_TYPE : Cpts::ARTIFACT_POST_TYPE;
	}
}
