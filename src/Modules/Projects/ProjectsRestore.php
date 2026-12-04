<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Projects;

/**
 * #1282: projects and scope kinds back from an archive (ProjectsExport's
 * file), for a restore (a whole brain into an empty one) and a move
 * (chosen scopes into a brain in use).
 *
 * The writer that calls write() has already made the scopes and the
 * accounts: it passes the archive's partition names mapped to the scopes
 * here, and a function from a principal id to the user here. Then:
 *
 *  - each private_scopes entry marks its scope as that person's own, when
 *    both came along;
 *  - restore: every project comes back as it was (slug, name, description,
 *    status, who made it, when), with the links of the scopes that came
 *    along. A project whose scopes were all left behind stays behind;
 *  - move: a project with a scope that moved joins the project here with
 *    the same slug, or is created (active, made by the person moving);
 *    the moved scopes are linked with their roles. A link this brain's rules
 *    refuse (a scope that already belongs to another project, a second
 *    private scope for one person) is skipped and reported.
 *  - #1334: the people an archive lists as read only on a project read
 *    only on it here too (a move narrows them before the team rule opens
 *    the project, so it never gives them write); a restore also brings
 *    back who reads only by default. Only read only is ever applied: an
 *    archive never makes anyone a writer, and an archive that says
 *    nothing leaves a read-only member here as they are.
 *
 * No audit entries of their own: a restore brings the source's audit log,
 * and a move records its counts in its own audit entry.
 */
final class ProjectsRestore {

	/** @var array{projects:array<int, array<string, mixed>>, private_scopes:array<int, array<string, mixed>>, read_only_people:array<int, string>}|null */
	private ?array $doc = null;

	private ?string $reason = null;

	/** @var array<int, string> */
	private array $skipped = [];

	private int $projects = 0;

	private int $links = 0;

	private int $marks = 0;

	/** @var int[] Projects a move made or added scopes to, opened to the team once their scopes are linked. */
	private array $moved = [];

	/**
	 * @param string             $dir   The unpacked archive.
	 * @param array<int, string> $files The archive's extension files (ArchiveCheck).
	 */
	public function __construct( string $dir, array $files ) {
		if ( ! in_array( ProjectsExport::path(), $files, true ) ) {
			return;
		}
		$raw = file_get_contents( $dir . '/' . ProjectsExport::path() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a file of the unpacked archive.
		$doc = is_string( $raw ) ? json_decode( $raw, true ) : null;
		if ( ! is_array( $doc ) || ! is_array( $doc['projects'] ?? null ) || ! is_array( $doc['private_scopes'] ?? [] ) ) {
			$this->reason = 'its projects file is not a projects list';

			return;
		}
		foreach ( $doc['projects'] as $project ) {
			if ( ! is_array( $project ) || ! is_string( $project['slug'] ?? null ) || Projects::cleanSlugFor( $project['slug'] ) !== $project['slug'] || ! is_string( $project['name'] ?? null ) || ! is_array( $project['scopes'] ?? [] ) ) {
				$this->reason = 'a project in its projects file has no valid slug or name';

				return;
			}
		}
		$this->doc = [
			'projects'       => array_values( $doc['projects'] ),
			'private_scopes' => array_values( array_filter( (array) ( $doc['private_scopes'] ?? [] ), 'is_array' ) ),
			'read_only_people' => self::principals( $doc['read_only_people'] ?? [] ),
		];
	}

	/** True when the archive has projects or private scopes to bring back. */
	public function rebuilds(): bool {
		return $this->doc !== null;
	}

	/** Why the archive's projects cannot be read, or null. */
	public function reason(): ?string {
		return $this->reason;
	}

	/** Whether an archive path is this extension's (not kept verbatim when rebuilt). */
	public static function owns( string $path ): bool {
		return str_starts_with( $path, \AgentBrain\Modules\Portability\ExtensionIds::path( ProjectsExport::id() ) );
	}

	/**
	 * The archive's projects, by slug: name and the partitions they hold.
	 *
	 * @return array<string, array{name:string, scopes:array<int, array<string, mixed>>}>
	 */
	public function projects(): array {
		$out = [];
		foreach ( $this->doc['projects'] ?? [] as $project ) {
			$out[ (string) $project['slug'] ] = [ 'name' => (string) $project['name'], 'scopes' => array_values( array_filter( (array) ( $project['scopes'] ?? [] ), 'is_array' ) ) ];
		}

		return $out;
	}

	/**
	 * The partitions a move of one project brings: its shared and reference
	 * scopes, and the private scope of $principal (who made the export).
	 *
	 * @return array<int, string>|null Null when the archive has no such project.
	 */
	public function partitionsOf( string $slug, ?string $principal ): ?array {
		$project = $this->projects()[ $slug ] ?? null;
		if ( $project === null ) {
			return null;
		}
		$out = [];
		foreach ( $project['scopes'] as $scope ) {
			$role = (string) ( $scope['role'] ?? '' );
			if ( $role !== Projects::ROLE_PRIVATE || ( $principal !== null && ( $scope['owner'] ?? null ) === $principal ) ) {
				$out[] = (string) ( $scope['partition'] ?? '' );
			}
		}

		return array_values( array_unique( array_filter( $out, static fn ( string $p ): bool => $p !== '' ) ) );
	}

	/**
	 * @param array<string, int>        $terms  Archive partition => scope id here.
	 * @param callable(mixed): int      $userOf Archive principal id => user id here (0: none).
	 * @param bool                      $move   A move into a brain in use, not a restore.
	 * @param int                       $actor  Who moves (the new projects' maker), 0 for a restore.
	 * @return array{projects:int, links:int, private_scopes:int}
	 */
	public function write( array $terms, callable $userOf, bool $move = false, int $actor = 0 ): array {
		if ( $this->doc === null ) {
			return $this->counts();
		}

		foreach ( $this->doc['private_scopes'] as $entry ) {
			$scopeId = $terms[ (string) ( $entry['partition'] ?? '' ) ] ?? 0;
			$owner   = $userOf( $entry['owner'] ?? null );
			if ( $scopeId > 0 && $owner > 0 && ScopeKind::owner( $scopeId ) !== $owner && ScopeKind::markPrivate( $scopeId, $owner ) ) {
				++$this->marks;
			}
		}

		// #1334: a person's own default, on a restore only (a move brings
		// one project, not how someone works on the whole brain).
		if ( ! $move ) {
			foreach ( $this->doc['read_only_people'] as $principal ) {
				$person = $userOf( $principal );
				if ( $person > 0 ) {
					update_user_meta( $person, Visibility::META_LEVEL, Visibility::READ );
				}
			}
		}

		foreach ( $this->doc['projects'] as $project ) {
			$here = [];
			foreach ( (array) ( $project['scopes'] ?? [] ) as $scope ) {
				$scopeId = is_array( $scope ) ? ( $terms[ (string) ( $scope['partition'] ?? '' ) ] ?? 0 ) : 0;
				if ( $scopeId > 0 ) {
					$here[] = [ 'scope_id' => $scopeId, 'role' => (string) ( $scope['role'] ?? '' ), 'owner' => $userOf( $scope['owner'] ?? null ), 'partition' => (string) $scope['partition'] ];
				}
			}
			if ( $here === [] && ( $move || (array) ( $project['scopes'] ?? [] ) !== [] ) ) {
				continue;
			}

			$projectId = $this->project( $project, $userOf, $move, $actor );
			if ( $projectId <= 0 ) {
				continue;
			}
			foreach ( $here as $link ) {
				$this->link( $projectId, (string) $project['slug'], $link, $actor );
			}
			$this->readOnly( $projectId, self::principals( $project['read_only'] ?? [] ), $userOf, $move );
			if ( $move ) {
				$this->moved[] = $projectId;
			}
		}

		// #1311: a project a move made or added scopes to follows this
		// brain's team rule at once (nothing for a private project). A
		// restore leaves grants exactly as archived.
		foreach ( array_unique( $this->moved ) as $projectId ) {
			Visibility::open( $projectId );
		}
		$this->moved = [];

		return $this->counts();
	}

	/**
	 * #1334: the archive's read-only members read only on the project here.
	 * A restore records it (the grants came back as archived); a move also
	 * takes back write the team rule gave them here, before it opens the
	 * project. Never write.
	 *
	 * @param array<int, string>   $principals
	 * @param callable(mixed): int $userOf
	 */
	private function readOnly( int $projectId, array $principals, callable $userOf, bool $move ): void {
		foreach ( $principals as $principal ) {
			$person = $userOf( $principal );
			if ( $person <= 0 || ( Visibility::levels( $person )[ $projectId ] ?? '' ) === Visibility::READ ) {
				continue;
			}
			if ( $move ) {
				Visibility::setLevel( $projectId, $person, Visibility::READ );
			} else {
				Visibility::markReadOnly( $projectId, $person );
			}
		}
	}

	/**
	 * A list of principal ids from the archive (strings only).
	 *
	 * @param mixed $list
	 * @return array<int, string>
	 */
	private static function principals( $list ): array {
		return array_values( array_unique( array_filter( is_array( $list ) ? $list : [], static fn ( $p ): bool => is_string( $p ) && $p !== '' ) ) );
	}

	/**
	 * What a move reports it skipped.
	 *
	 * @return array<int, string>
	 */
	public function skipped(): array {
		return $this->skipped;
	}

	/** @return array{projects:int, links:int, private_scopes:int} */
	public function counts(): array {
		return [ 'projects' => $this->projects, 'links' => $this->links, 'private_scopes' => $this->marks ];
	}

	/**
	 * The project here: the one with the same slug (a move), or a new one.
	 *
	 * @param array<string, mixed> $project
	 * @param callable(mixed): int $userOf
	 */
	private function project( array $project, callable $userOf, bool $move, int $actor ): int {
		$slug     = (string) $project['slug'];
		$existing = Repository::findBySlug( $slug );
		if ( $existing !== null ) {
			if ( ! $move ) {
				$this->skipped[] = sprintf( 'The project %s is here already.', $slug );
			}

			return (int) $existing['id'];
		}

		// #1311: what the archive says. One made before visibility says
		// nothing: a restore then keeps the project private (its grants come
		// back as they were, and nobody else gets in), a move makes a team
		// project, like every project made on purpose here.
		$said       = is_string( $project['visibility'] ?? null ) ? $project['visibility'] : '';
		$visibility = Visibility::valid( $said ) ? $said : ( $move ? Visibility::TEAM : Visibility::PRIVATE );
		$now        = gmdate( 'Y-m-d H:i:s' );
		$status = $move ? Projects::STATUS_ACTIVE : ( ( $project['status'] ?? '' ) === Projects::STATUS_ARCHIVED ? Projects::STATUS_ARCHIVED : Projects::STATUS_ACTIVE );
		$id     = Repository::insert(
			[
				'slug'        => $slug,
				'name'        => mb_substr( trim( (string) $project['name'] ), 0, 191 ),
				'description' => (string) ( $project['description'] ?? '' ),
				'status'      => $status,
				'visibility'  => $visibility,
				'created_by'  => $move ? max( 0, $actor ) : max( 0, $userOf( $project['created_by'] ?? null ) ),
				'created_at'  => $move ? $now : self::mysql( $project['created_at'] ?? null, $now ),
				'updated_at'  => $move ? $now : self::mysql( $project['updated_at'] ?? null, $now ),
			]
		);
		if ( $id > 0 ) {
			++$this->projects;
		}

		return $id;
	}

	/**
	 * @param array{scope_id:int, role:string, owner:int, partition:string} $link
	 */
	private function link( int $projectId, string $slug, array $link, int $actor ): void {
		$scopeId = $link['scope_id'];
		$role    = $link['role'];
		$owner   = $role === Projects::ROLE_PRIVATE ? $link['owner'] : 0;
		$refused = static fn ( string $why ): string => sprintf( '%s is not linked to the project %s: %s', $link['partition'], $slug, $why );

		if ( ! in_array( $role, Projects::ROLES, true ) ) {
			$this->skipped[] = $refused( 'its role is unknown.' );

			return;
		}
		if ( $role === Projects::ROLE_PRIVATE && ( $owner <= 0 || ScopeKind::owner( $scopeId ) !== $owner ) ) {
			$this->skipped[] = $refused( 'its owner did not come along.' );

			return;
		}
		foreach ( Repository::linksOfScope( $scopeId ) as $other ) {
			if ( $other['project_id'] === $projectId ) {
				return;
			}
			if ( $role !== Projects::ROLE_REFERENCE && $other['role'] !== Projects::ROLE_REFERENCE ) {
				$this->skipped[] = $refused( 'that scope belongs to another project here.' );

				return;
			}
		}
		if ( $role === Projects::ROLE_PRIVATE ) {
			foreach ( Repository::linksOf( $projectId ) as $other ) {
				if ( $other['role'] === Projects::ROLE_PRIVATE && $other['owner_id'] === $owner ) {
					$this->skipped[] = $refused( 'that person has a private scope in it already.' );

					return;
				}
			}
		}
		if ( Repository::addLink( $projectId, $scopeId, $role, $owner, max( 0, $actor ) ) ) {
			if ( $role === Projects::ROLE_PRIVATE ) {
				update_term_meta( $scopeId, Projects::SCOPE_PROJECT_META, (string) $projectId );
			}
			++$this->links;
		}
	}

	/** An archive time (UTC, ISO 8601) as a MySQL datetime, or $fallback. */
	private static function mysql( mixed $value, string $fallback ): string {
		$time = is_string( $value ) ? strtotime( $value ) : false;

		return $time !== false ? gmdate( 'Y-m-d H:i:s', $time ) : $fallback;
	}
}
