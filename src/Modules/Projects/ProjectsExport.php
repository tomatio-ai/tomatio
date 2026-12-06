<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Projects;

use AgentBrain\Modules\DataStore\TioDayDefault;
use AgentBrain\Modules\Identity\Scopes;
use AgentBrain\Modules\Portability\ArchiveFiles;
use AgentBrain\Modules\Portability\ExportFailed;
use AgentBrain\Modules\Portability\ExportFormat;
use AgentBrain\Modules\Portability\ExportScope;
use AgentBrain\Modules\Portability\ExtensionIds;
use AgentBrain\Modules\Portability\Partitions;
use AgentBrain\Modules\Portability\PrincipalMap;

/**
 * #1282: projects and scope kinds in a PCP export, as a TomaTío extension
 * (PCP v0.3 SPEC 6.5 and 8.5, no new spec field): one file,
 * `extensions/ai.tomatio.projects/projects.json`:
 *
 *   { "projects": [ { "slug": "apollo", "name": "Apollo",
 *       "description": "", "status": "active", "visibility": "team",
 *       "created_by": "human:…",
 *       "created_at": "…Z", "updated_at": "…Z",
 *       "scopes": [ { "partition": "apollo-team", "role": "shared" },
 *                   { "partition": "…", "role": "private", "owner": "human:…" } ] } ],
 *     "private_scopes": [ { "partition": "dennis", "owner": "human:…" } ] }
 *
 * Scopes travel as partition names and people as principal ids, like every
 * other record, and a project by its slug (ids differ between brains), so a
 * restore or a move maps them to what they become there
 * (ProjectsRestore). private_scopes is every scope marked as one person's
 * own (ScopeKind), in a project or not. visibility (#1311) is team or
 * private; an archive made before it has none, and ProjectsRestore then
 * decides. read_only (#1334) lists the people who only read a team
 * project, and read_only_people (whole-brain exports only) the people who
 * read only on every team project they have no level for; both are left
 * out when empty. Only read only travels, never write: an import can
 * narrow someone, never make them a writer. Fixed key order and sorted lists:
 * the bytes depend only on the data (SPEC 8.8). A brain with no projects
 * and no private scopes writes nothing, so its archive is what it was.
 */
final class ProjectsExport {

	public const FILE = 'projects.json';

	public const PROJECT_KEYS = [ 'slug', 'name', 'description', 'status', 'visibility', 'created_by', 'created_at', 'updated_at', 'scopes', 'read_only' ];

	public static function id(): string {
		return ExtensionIds::ID_BASE . '.projects';
	}

	public static function path(): string {
		return ExtensionIds::path( self::id() ) . self::FILE;
	}

	/**
	 * `tomatio/export_extensions` handler.
	 *
	 * @param mixed $entries
	 * @return array<int, array<string, mixed>>
	 */
	public static function extend( $entries, ArchiveFiles $files ): array {
		$entries = is_array( $entries ) ? $entries : [];
		$doc     = self::document( new PrincipalMap() );
		if ( $doc['projects'] === [] && $doc['private_scopes'] === [] && ( $doc['read_only_people'] ?? [] ) === [] ) {
			return $entries;
		}

		$files->write( self::path(), ExportFormat::document( $doc ) );
		$entries[] = [
			'id'      => self::id(),
			'path'    => ExtensionIds::path( self::id() ),
			'version' => ExtensionIds::LAYOUT_VERSION,
			'items'   => count( $doc['projects'] ) + count( $doc['private_scopes'] ),
		];

		return $entries;
	}

	/**
	 * The extension's document.
	 *
	 * @return array{projects:array<int, array<string, mixed>>, private_scopes:array<int, array{partition:string, owner:string}>, read_only_people?:array<int, string>}
	 */
	public static function document( PrincipalMap $principals ): array {
		$projects = [];
		$only     = ExportScope::current();
		$levels   = self::readOnly( $principals );
		foreach ( Repository::all() as $row ) {
			// #1293: a project export carries its own project only, with
			// the scopes it holds (so no other person's private scope).
			if ( $only !== null && (string) $row['slug'] !== $only->project() ) {
				continue;
			}
			$id     = (int) $row['id'];
			$scopes = [];
			foreach ( Repository::linksOf( $id ) as $link ) {
				$partition = self::partition( $link['scope_id'] );
				if ( $partition === null || ! ExportScope::keeps( $partition ) ) {
					continue;
				}
				$scope = [ 'partition' => $partition, 'role' => $link['role'] ];
				if ( $link['role'] === Projects::ROLE_PRIVATE ) {
					$owner = $principals->idFor( $link['owner_id'] );
					if ( $owner === null ) {
						continue;
					}
					$scope['owner'] = $owner;
				}
				$scopes[] = $scope;
			}
			usort( $scopes, static fn ( array $a, array $b ): int => strcmp( $a['partition'], $b['partition'] ) );

			$record = [
				'slug'        => (string) $row['slug'],
				'name'        => ExportFormat::validUtf8( (string) $row['name'] ),
				'description' => ExportFormat::validUtf8( (string) $row['description'] ),
				'status'      => (string) $row['status'],
				'visibility'  => Visibility::valid( (string) ( $row['visibility'] ?? '' ) ) ? (string) $row['visibility'] : Visibility::PRIVATE,
				'created_by'  => $principals->idFor( (int) $row['created_by'] ),
				'created_at'  => ExportFormat::utc( (string) $row['created_at'] ),
				'updated_at'  => ExportFormat::utc( (string) $row['updated_at'] ),
				'scopes'      => $scopes,
				'read_only'   => ( $levels['projects'][ $id ] ?? [] ) !== [] ? $levels['projects'][ $id ] : null,
			];
			$projects[ (string) $row['slug'] ] = array_filter( $record, static fn ( $v ): bool => $v !== null );
		}
		ksort( $projects, SORT_STRING );

		$doc = [ 'projects' => array_values( $projects ), 'private_scopes' => self::privateScopes( $principals ) ];
		// A person's own default is about the whole brain: not in the export of one project.
		if ( $only === null && $levels['people'] !== [] ) {
			$doc['read_only_people'] = $levels['people'];
		}

		return $doc;
	}

	/**
	 * #1334: who reads only, per project (by project id) and as their own
	 * default, as sorted principal ids. Write is never exported.
	 *
	 * @return array{projects:array<int, array<int, string>>, people:array<int, string>}
	 */
	private static function readOnly( PrincipalMap $principals ): array {
		$ids = get_users( [
			'meta_query'  => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- export: one query over the people with a level.
				'relation' => 'OR',
				[ 'key' => Visibility::META_LEVELS, 'compare' => 'EXISTS' ],
				[ 'key' => Visibility::META_LEVEL, 'value' => Visibility::READ ],
			],
			'fields'      => 'ID',
			'number'      => -1,
			'count_total' => false,
		] );
		$projects = [];
		$people   = [];
		foreach ( array_map( 'intval', (array) $ids ) as $userId ) {
			$principal = $principals->idFor( $userId );
			if ( $principal === null ) {
				continue;
			}
			foreach ( Visibility::levels( $userId ) as $projectId => $level ) {
				if ( $level === Visibility::READ ) {
					$projects[ $projectId ][] = $principal;
				}
			}
			if ( (string) get_user_meta( $userId, Visibility::META_LEVEL, true ) === Visibility::READ ) {
				$people[] = $principal;
			}
		}
		foreach ( $projects as $projectId => $list ) {
			$list = array_values( array_unique( $list ) );
			sort( $list, SORT_STRING );
			$projects[ $projectId ] = $list;
		}
		$people = array_values( array_unique( $people ) );
		sort( $people, SORT_STRING );

		return [ 'projects' => $projects, 'people' => $people ];
	}

	/**
	 * Every scope marked as one person's own, by partition.
	 *
	 * @return array<int, array{partition:string, owner:string}>
	 */
	private static function privateScopes( PrincipalMap $principals ): array {
		$terms = get_terms(
			[
				'taxonomy'   => Scopes::TAXONOMY,
				'hide_empty' => false,
				'fields'     => 'ids',
				'meta_key'   => TioDayDefault::SCOPE_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- export: one query over the scope terms.
			]
		);
		$out = [];
		foreach ( is_array( $terms ) ? $terms : [] as $termId ) {
			$owner     = ScopeKind::owner( (int) $termId );
			$partition = $owner > 0 ? self::partition( (int) $termId ) : null;
			$principal = $partition !== null && ExportScope::keeps( $partition ) ? $principals->idFor( $owner ) : null;
			if ( $partition !== null && $principal !== null ) {
				$out[ $partition ] = [ 'partition' => $partition, 'owner' => $principal ];
			}
		}
		ksort( $out, SORT_STRING );

		return array_values( $out );
	}

	/**
	 * #1293: what an export of one project holds: its shared and reference
	 * scopes, and the private scope of the person exporting (nobody
	 * else's).
	 *
	 * @throws ExportFailed When there is no such project, or it has no scope to export.
	 */
	public static function scope( string $slug, int $userId ): ExportScope {
		$project = Repository::findBySlug( trim( $slug ) );
		if ( $project === null ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where it is shown.
			throw new ExportFailed( 'not_found', sprintf( 'This brain has no project %s.', sanitize_title( $slug ) ) );
		}

		$partitions = [];
		foreach ( Repository::linksOf( (int) $project['id'] ) as $link ) {
			if ( $link['role'] === Projects::ROLE_PRIVATE && ( $userId <= 0 || $link['owner_id'] !== $userId ) ) {
				continue;
			}
			$partition = self::partition( $link['scope_id'] );
			if ( $partition !== null ) {
				$partitions[ $partition ] = true;
			}
		}
		if ( $partitions === [] ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where it is shown.
			throw new ExportFailed( 'not_found', sprintf( 'The project %s has no scopes to export yet.', (string) $project['name'] ) );
		}

		return new ExportScope( (string) $project['slug'], $partitions, $userId );
	}

	private static function partition( int $scopeId ): ?string {
		if ( ! ScopeKind::exists( $scopeId ) ) {
			return null;
		}

		return Partitions::nameFor( $scopeId ) ?? Partitions::assign( $scopeId, true );
	}
}
