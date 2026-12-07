<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Backlog;

use AgentBrain\Modules\DataStore\StoreData;
use AgentBrain\Modules\Projects\PageProjects;
use AgentBrain\Modules\Projects\Projects as ProjectObjects;
use WP_Error;

/**
 * Dennis, 14 Nov: every board item, idea and release carries a `project`
 * field from now on, so each project can get its own board when projects
 * (2.0 pillar 1) land, with no migration. Until then a brain has one
 * project, its default: the brain's slug (the first label of its address,
 * nautilus.tomatio.ai: "nautilus"). It is set on create (Change::write,
 * Project::release), backfilled once on upgrade (maybeBackfill), and the
 * project tools take an optional `project` that defaults to it.
 *
 * #1281: with projects (2.0), `project` may also name a real project (its
 * short name). project-log puts a new item in it, project-edit moves an
 * item with in_project, project-get lists only its items, and the board
 * shows a project switcher once its items are in more than one project.
 * The brain's default stays the project of everything else.
 */
final class Projects {

	/** Set once every board's items and releases carry their project. */
	public const BACKFILL_OPTION  = 'agent_brain_backlog_project_backfill';
	public const BACKFILL_VERSION = '1';

	public static function register(): void {
		add_action( 'init', [ self::class, 'maybeBackfill' ], 31 );
	}

	/** The brain's one project for now: its slug. */
	public static function slug(): string {
		$host  = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$parts = array_values( array_filter( explode( '.', $host ), static fn ( string $p ): bool => $p !== '' && $p !== 'www' ) );
		$slug  = sanitize_title( (string) ( $parts[0] ?? '' ) );

		return $slug !== '' ? $slug : 'default';
	}

	/**
	 * A project tool's optional `project`: left out, empty or the brain's
	 * own is fine, and so is an active project's short name (#1281); any
	 * other is not a project on this brain.
	 *
	 * @param array<string, mixed> $input
	 * @return true|WP_Error
	 */
	public static function check( array $input ) {
		return self::named( $input['project'] ?? null, 'project' );
	}

	/**
	 * $value as a project: '' or the brain's default or an active project.
	 *
	 * @param mixed $value
	 * @return true|WP_Error
	 */
	public static function named( $value, string $field ) {
		$asked = is_string( $value ) ? sanitize_title( trim( $value ) ) : '';
		if ( $asked === '' || $asked === self::slug() ) {
			return true;
		}
		$project = ProjectObjects::bySlug( $asked );
		if ( $project !== null && $project['status'] === ProjectObjects::STATUS_ACTIVE ) {
			return true;
		}
		$known = array_merge( [ self::slug() ], array_map( static fn ( array $p ): string => (string) $p['slug'], ProjectObjects::all() ) );

		return new WP_Error(
			'ab_backlog_project_unknown',
			/* translators: 1: the field, 2: the projects on this brain. */
			sprintf( __( '%1$s is not a project on this brain. Projects: %2$s.', 'tomatio' ), $field, implode( ', ', array_unique( $known ) ) ),
			[ 'status' => 404 ]
		);
	}

	/**
	 * The project $value names, checked by named(): the brain's default
	 * when it is empty.
	 *
	 * @param mixed $value
	 */
	public static function slugOf( $value ): string {
		$asked = is_string( $value ) ? sanitize_title( trim( $value ) ) : '';

		return $asked !== '' ? $asked : self::slug();
	}

	/**
	 * The project an item is in: its own, else the brain's default.
	 *
	 * @param array<string, mixed> $value
	 */
	public static function of( array $value ): string {
		return is_string( $value['project'] ?? null ) && $value['project'] !== '' ? $value['project'] : self::slug();
	}

	/** #1281: keep the board's meta/projects (the switcher's names) current. */
	public static function note( int $artifactId, string $slug ): void {
		$brain = trim( wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) );
		PageProjects::syncBoard( $artifactId, $slug === self::slug() ? '' : $slug, [ 'slug' => self::slug(), 'name' => $brain !== '' ? $brain : self::slug() ] );
	}

	/**
	 * $value with its project: the one it has, else the brain's.
	 *
	 * @param array<string, mixed> $value
	 * @return array<string, mixed>
	 */
	public static function stamp( array $value ): array {
		if ( ! is_string( $value['project'] ?? null ) || $value['project'] === '' ) {
			$value['project'] = self::slug();
		}

		return $value;
	}

	/** Once per brain (and per BACKFILL_VERSION): every board gets its project on what it already has. */
	public static function maybeBackfill(): void {
		if ( get_option( self::BACKFILL_OPTION ) === self::BACKFILL_VERSION ) {
			return;
		}
		foreach ( Backlog::all() as $artifactId ) {
			self::backfill( (int) $artifactId );
		}
		update_option( self::BACKFILL_OPTION, self::BACKFILL_VERSION, false );
	}

	/**
	 * Give $artifactId's items (ideas included) and planned releases the
	 * brain's project where they have none. Returns how many items changed.
	 */
	public static function backfill( int $artifactId ): int {
		$by      = StoreData::anonymousAttribution();
		$changed = 0;
		foreach ( StoreData::list( $artifactId, 'items' ) as $doc ) {
			$value = is_array( $doc['value'] ?? null ) ? $doc['value'] : null;
			if ( $value === null || ( is_string( $value['project'] ?? null ) && $value['project'] !== '' ) ) {
				continue;
			}
			$done = StoreData::write( $artifactId, 'items', (string) $doc['key'], self::stamp( $value ), $by, 'replace', null, (int) $doc['version'] );
			if ( ! $done instanceof WP_Error ) {
				++$changed;
			}
		}

		$meta = StoreData::get( $artifactId, 'meta', 'project' );
		if ( $meta !== null && is_array( $meta['value'] ) && is_array( $meta['value']['releases'] ?? null ) ) {
			$project  = $meta['value'];
			$releases = array_map( static fn ( $r ) => is_array( $r ) ? self::stamp( $r ) : $r, $project['releases'] );
			if ( $releases !== $project['releases'] ) {
				$project['releases'] = $releases;
				StoreData::write( $artifactId, 'meta', 'project', $project, $by, 'replace', null, (int) $meta['version'] );
			}
		}

		return $changed;
	}
}
