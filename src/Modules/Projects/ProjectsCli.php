<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Projects;

use AgentBrain\Modules\Portability\ExportFailed;
use AgentBrain\Modules\Portability\Exports;

/**
 * WP-CLI commands for projects (`wp tomatio projects ...`), #1283.
 */
final class ProjectsCli {

	/**
	 * Turns existing shared scopes into projects: each shared scope in no
	 * project becomes a project of the same name, with that scope as its
	 * shared scope. Nothing moves. Running it again creates nothing new.
	 *
	 * The new projects are team projects: everyone on the team (the
	 * administrators and curators, and the agents they issued) reads and
	 * writes their shared scope, and the dry run says who gets it. A scope
	 * that looks like one person's work (only one person and their own
	 * agents hold it while the team has more people, or its name sounds
	 * private) becomes a private project instead, which changes nobody's
	 * access. Say otherwise with --visibility, --team or --members-only.
	 * Nobody's access is taken away.
	 *
	 * A scope marked private (one person's own) is left alone. Scopes made
	 * before 1.11.1 carry no mark, so the dry run flags each scope only one
	 * person and their own agents can read, and each whose name sounds
	 * private, for you to check (#1305). It decides nothing: name the ones
	 * that are private with --private, and the run marks them private to
	 * that person instead of making them projects.
	 *
	 * ## OPTIONS
	 *
	 * [--private=<ids>]
	 * : Scope ids, comma-separated, that are one person's own: marked private and given no project.
	 *
	 * [--visibility=<visibility>]
	 * : team or private for every project it makes. Left out, each follows the dry run's suggestion (team unless it looks like one person's work).
	 *
	 * [--team=<ids>]
	 * : Scope ids, comma-separated, whose projects are team projects whatever the suggestion.
	 *
	 * [--members-only=<ids>]
	 * : Scope ids, comma-separated, whose projects are private: only the people who hold the scope now stay on it.
	 *
	 * [--dry-run]
	 * : List the projects it would create, the scopes to check and the scopes it leaves alone, and write nothing.
	 *
	 * [--yes]
	 * : Run without asking.
	 *
	 * ## EXAMPLES
	 *
	 *     wp tomatio projects upgrade --dry-run
	 *     wp tomatio projects upgrade --private=4,6 --dry-run
	 *     wp tomatio projects upgrade --private=4,6 --user=admin --yes
	 *     wp tomatio projects upgrade --members-only=9 --user=admin --yes
	 *
	 * @param array<int, string>    $args
	 * @param array<string, string> $assocArgs
	 */
	public function upgrade( array $args, array $assocArgs ): void {
		unset( $args );
		$private    = Upgrade::ids( $assocArgs['private'] ?? '' );
		$visibility = self::visibilityChoice( $assocArgs );
		$review     = Upgrade::review( $private, $visibility );
		$plan    = $review['create'];
		$marks   = 0;
		foreach ( $review['skip'] as $row ) {
			\WP_CLI::line( sprintf( 'skip: %s (%d): %s', $row['scope'], $row['scope_id'], Upgrade::reason( $row ) ) );
			$marks += $row['reason'] === Upgrade::SKIP_CHOSEN ? 1 : 0;
		}
		$checks = 0;
		$teams  = 0;
		foreach ( $plan as $row ) {
			$note    = Upgrade::checkNote( $row );
			$checks += $note !== '' ? 1 : 0;
			\WP_CLI::line( sprintf( 'create: %s (%s) from the scope %s (%d)%s', $row['name'], $row['slug'], $row['scope'], $row['scope_id'], $note !== '' ? ' [check: ' . $note . ']' : '' ) );
			\WP_CLI::line( '  ' . self::visibilityLine( $row['visibility'], $row['gains'] ) );
			$teams += $row['visibility'] === Visibility::TEAM ? 1 : 0;
		}
		if ( $review['refused'] !== [] ) {
			\WP_CLI::error( implode( ' ', $review['refused'] ) );
		}
		if ( $plan === [] && $marks === 0 ) {
			\WP_CLI::success( 'Every shared scope is in a project already: nothing to create.' );

			return;
		}
		if ( $checks > 0 ) {
			\WP_CLI::line( sprintf( '%d scopes to check: if one is a person\'s own, run again with --private=<ids> so it gets no project.', $checks ) );
		}
		if ( isset( $assocArgs['dry-run'] ) ) {
			\WP_CLI::success( sprintf( 'Dry run: %d projects would be created (%d team, %d private) and %d scopes marked private. Nothing was written.', count( $plan ), $teams, count( $plan ) - $teams, $marks ) );

			return;
		}
		\WP_CLI::confirm( sprintf( 'Create these %d projects (%d team, %d private) and mark %d scopes private?', count( $plan ), $teams, count( $plan ) - $teams, $marks ), $assocArgs );

		$result = Upgrade::run( (int) get_current_user_id(), $private, $visibility );
		foreach ( $result['skipped'] as $line ) {
			\WP_CLI::warning( $line );
		}
		\WP_CLI::success( sprintf( 'Created %d projects and marked %d scopes private.', count( $result['created'] ), count( $result['marked'] ) ) );
	}

	/**
	 * Repairs what the upgrade did before #1305, for the scopes you name: a
	 * person's own scope that became the only scope of a project. Each is
	 * marked private to its person (the one marked already, or the one
	 * person who, with their own agents, alone holds it) and the project
	 * around it is removed. The scope, its memories and every grant stay.
	 *
	 * Without --scopes it only lists the projects worth checking. It never
	 * repairs a scope you did not name.
	 *
	 * ## OPTIONS
	 *
	 * [--scopes=<ids>]
	 * : Scope ids, comma-separated, to repair.
	 *
	 * [--into=<slug>]
	 * : Instead of leaving each scope in no project, make it its person's private scope in this project.
	 *
	 * [--dry-run]
	 * : Show what it would do, and write nothing.
	 *
	 * [--yes]
	 * : Run without asking.
	 *
	 * ## EXAMPLES
	 *
	 *     wp tomatio projects repair-private
	 *     wp tomatio projects repair-private --scopes=4 --dry-run
	 *     wp tomatio projects repair-private --scopes=4 --user=admin --yes
	 *
	 * @subcommand repair-private
	 *
	 * @param array<int, string>    $args
	 * @param array<string, string> $assocArgs
	 */
	public function repair_private( array $args, array $assocArgs ): void {
		unset( $args );
		$scopes = Upgrade::ids( $assocArgs['scopes'] ?? '' );
		$into   = (string) ( $assocArgs['into'] ?? '' );
		if ( $scopes === [] ) {
			$candidates = Upgrade::repairCandidates();
			foreach ( $candidates as $row ) {
				\WP_CLI::line( sprintf(
					'check: project %s (%s, id %d) holds only the scope %s (%d), which only %s (%d) and their own agents can read%s',
					$row['project'],
					$row['slug'],
					$row['project_id'],
					$row['scope'],
					$row['scope_id'],
					self::name( $row['owner'] ),
					$row['owner'],
					$row['hint'] ? '; it is marked private or its name sounds private' : ''
				) );
			}
			\WP_CLI::success( $candidates === []
				? 'No project holds only a scope that could be one person\'s own: nothing to check.'
				: 'Nothing was written. To repair a scope that is one person\'s own, name it: --scopes=<ids>.' );

			return;
		}

		$plan = Upgrade::repairPlan( $scopes );
		foreach ( $plan['repair'] as $row ) {
			\WP_CLI::line( sprintf(
				'repair: project %s (%s, id %d) holds only the scope %s (%d): mark it private to %s (%d), %s',
				$row['project'],
				$row['slug'],
				$row['project_id'],
				$row['scope'],
				$row['scope_id'],
				self::name( $row['owner'] ),
				$row['owner'],
				$into !== '' ? sprintf( 'remove the project and make it their private scope in %s', $into ) : 'remove the project'
			) );
		}
		if ( $plan['refused'] !== [] ) {
			\WP_CLI::error( implode( ' ', $plan['refused'] ) );
		}
		if ( isset( $assocArgs['dry-run'] ) ) {
			\WP_CLI::success( sprintf( 'Dry run: %d projects would be repaired. Nothing was written.', count( $plan['repair'] ) ) );

			return;
		}
		\WP_CLI::confirm( sprintf( 'Repair these %d projects?', count( $plan['repair'] ) ), $assocArgs );

		$result = Upgrade::repair( (int) get_current_user_id(), $scopes, $into );
		foreach ( $result['skipped'] as $line ) {
			\WP_CLI::warning( $line );
		}
		\WP_CLI::success( sprintf( 'Repaired %d projects.', count( $result['repaired'] ) ) );
	}

	/**
	 * Shows or changes who is on a project. A team project is read and
	 * written by everyone on the team (the administrators and curators, and
	 * the agents they issued), now and when they join. A private project
	 * only by the people and agents added to it.
	 *
	 * Without a project it lists every project with its visibility, and
	 * the ones made before visibility existed with what is suggested for
	 * each. With a project and no visibility it shows who is on it. Making
	 * a project private takes back only what the team rule gave: access
	 * someone was given by hand stays, and --keep names who else stays.
	 *
	 * ## OPTIONS
	 *
	 * [<slug>]
	 * : The project's short name.
	 *
	 * [<visibility>]
	 * : team or private.
	 *
	 * [--keep=<ids>]
	 * : User ids, comma-separated, to keep on a project that goes private.
	 *
	 * [--dry-run]
	 * : Show who would get or lose access, and write nothing.
	 *
	 * [--yes]
	 * : Run without asking.
	 *
	 * ## EXAMPLES
	 *
	 *     wp tomatio projects visibility
	 *     wp tomatio projects visibility apollo team --dry-run
	 *     wp tomatio projects visibility apollo private --keep=4,7 --user=admin --yes
	 *
	 * @param array<int, string>    $args
	 * @param array<string, string> $assocArgs
	 */
	public function visibility( array $args, array $assocArgs ): void {
		$slug = (string) ( $args[0] ?? '' );
		if ( $slug === '' ) {
			$pending = array_flip( array_map( static fn ( array $p ): int => (int) $p['id'], Visibility::pending() ) );
			foreach ( Projects::all( true ) as $project ) {
				$note = '';
				if ( isset( $pending[ $project['id'] ] ) ) {
					$suggest = Visibility::suggestFor( $project );
					$note    = sprintf( ' [made before visibility; suggested: %s%s]', $suggest['visibility'], $suggest['sole'] > 0 ? sprintf( ', only %s and their own agents are on it', self::name( $suggest['sole'] ) ) : ( $suggest['hint'] ? ', its name sounds private' : '' ) );
				}
				\WP_CLI::line( sprintf( '%s (%s): %s%s%s', $project['name'], $project['slug'], $project['visibility'], $project['status'] === Projects::STATUS_ARCHIVED ? ', archived' : '', $note ) );
			}
			\WP_CLI::success( $pending === [] ? 'Nothing was written.' : sprintf( '%d projects were made before visibility and stay private until you choose: wp tomatio projects visibility <slug> team. Nothing was written.', count( $pending ) ) );

			return;
		}

		$project = Projects::bySlug( $slug );
		if ( $project === null ) {
			\WP_CLI::error( sprintf( 'There is no project %s.', $slug ) );
		}
		$to = (string) ( $args[1] ?? '' );
		if ( $to === '' ) {
			\WP_CLI::line( sprintf( '%s (%s) is a %s project.', $project['name'], $project['slug'], $project['visibility'] ) );
			foreach ( Projects::members( (int) $project['id'] ) as $member ) {
				\WP_CLI::line( sprintf( '  %s (%d): %s, %s', self::name( $member['user_id'] ), $member['user_id'], $member['level'], $member['by_rule'] ? ( $member['read_only'] ? 'by the team rule, read only' : 'by the team rule' ) : 'added by hand' ) );
			}

			return;
		}
		if ( ! Visibility::valid( $to ) ) {
			\WP_CLI::error( 'A project is team or private.' );
		}
		$keep  = Upgrade::ids( $assocArgs['keep'] ?? '' );
		$gains = Visibility::gainsWithLevel( (int) $project['id'], $to );
		$loses = array_values( array_diff( Visibility::loses( (int) $project['id'], $to ), $keep ) );
		// #1334: say what each gets, read and write or read only.
		foreach ( $gains as $userId => $level ) {
			\WP_CLI::line( sprintf( 'gets access: %s (%d): %s', self::name( $userId ), $userId, $level === Visibility::READ ? 'read only' : 'read and write' ) );
		}
		foreach ( $loses as $userId ) {
			\WP_CLI::line( sprintf( 'loses access: %s (%d)', self::name( $userId ), $userId ) );
		}
		$readers = count( array_filter( $gains, static fn ( string $level ): bool => $level === Visibility::READ ) );
		$counts  = sprintf( '%d accounts would get access (%d read and write, %d read only) and %d lose it', count( $gains ), count( $gains ) - $readers, $readers, count( $loses ) );
		if ( isset( $assocArgs['dry-run'] ) ) {
			\WP_CLI::success( sprintf( 'Dry run: %s would become a %s project; %s. Nothing was written.', $project['slug'], $to, $counts ) );

			return;
		}
		\WP_CLI::confirm( sprintf( 'Make %s a %s project? %s.', $project['slug'], $to, $counts ), $assocArgs );

		$result = Projects::setVisibility( (int) get_current_user_id(), (int) $project['id'], $to, $keep );
		if ( $result instanceof \WP_Error ) {
			\WP_CLI::error( $result->get_error_message() );
		}
		\WP_CLI::success( sprintf( '%s is a %s project: %d grants made, %d taken back.', $project['slug'], $to, $result['granted'], $result['revoked'] ) );
	}

	/**
	 * Gives a person or an agent access to a project, or takes it away.
	 *
	 * On a team project everyone on the team is on it already: you can make
	 * one of them read only (and their agents with them), or let them write
	 * again, but not take them off. Read only lasts: joining again, a role
	 * change, a new shared scope or making the project team again never
	 * gives them write back.
	 *
	 * ## OPTIONS
	 *
	 * <slug>
	 * : The project's short name.
	 *
	 * <user>
	 * : User id, login or email.
	 *
	 * <level>
	 * : none, read or write.
	 *
	 * ## EXAMPLES
	 *
	 *     wp tomatio projects access apollo maria read --user=admin
	 *     wp tomatio projects access apollo 9 write --user=admin
	 *
	 * @param array<int, string>    $args
	 * @param array<string, string> $assocArgs
	 */
	public function access( array $args, array $assocArgs ): void {
		unset( $assocArgs );
		$project = Projects::bySlug( (string) ( $args[0] ?? '' ) );
		if ( $project === null ) {
			\WP_CLI::error( sprintf( 'There is no project %s.', (string) ( $args[0] ?? '' ) ) );
		}
		$who  = (string) ( $args[1] ?? '' );
		$user = ctype_digit( $who ) ? get_userdata( (int) $who ) : get_user_by( 'login', $who );
		if ( ! $user instanceof \WP_User && ! ctype_digit( $who ) ) {
			$user = get_user_by( 'email', $who );
		}
		if ( ! $user instanceof \WP_User ) {
			\WP_CLI::error( sprintf( 'There is no user %s.', $who ) );
		}
		$level  = (string) ( $args[2] ?? '' );
		$result = Projects::setAccess( (int) get_current_user_id(), (int) $project['id'], (int) $user->ID, $level );
		if ( $result instanceof \WP_Error ) {
			\WP_CLI::error( $result->get_error_message() );
		}
		$byRule = Visibility::isTeamPerson( (int) $user->ID ) && Visibility::covers( $project, (int) $user->ID );
		\WP_CLI::success( sprintf(
			'%s (%d) %s on %s%s.',
			self::name( (int) $user->ID ),
			(int) $user->ID,
			$level === Projects::ACCESS_NONE ? 'is no longer' : ( $level === Projects::ACCESS_READ ? 'reads only' : 'reads and writes' ),
			$project['slug'],
			$byRule && $level === Projects::ACCESS_READ ? ', and so do their agents; the team rule keeps it that way' : ''
		) );
	}

	/**
	 * --visibility, --team and --members-only as Upgrade::review() takes them.
	 *
	 * @param array<string, string> $assocArgs
	 * @return string|array<int, string>|null
	 */
	private static function visibilityChoice( array $assocArgs ) {
		$all = (string) ( $assocArgs['visibility'] ?? '' );
		if ( $all !== '' && ! Visibility::valid( $all ) ) {
			\WP_CLI::error( '--visibility is team or private.' );
		}
		$each = [];
		foreach ( Upgrade::ids( $assocArgs['team'] ?? '' ) as $scopeId ) {
			$each[ $scopeId ] = Visibility::TEAM;
		}
		foreach ( Upgrade::ids( $assocArgs['members-only'] ?? '' ) as $scopeId ) {
			$each[ $scopeId ] = Visibility::PRIVATE;
		}
		if ( $each === [] ) {
			return $all !== '' ? $all : null;
		}
		if ( $all !== '' ) {
			// A scope named on its own wins over the choice for all.
			foreach ( Upgrade::review()['create'] as $row ) {
				$each[ $row['scope_id'] ] ??= $all;
			}
		}

		return $each;
	}

	/**
	 * One dry-run line: the visibility a new project gets and who gets its scope.
	 *
	 * @param int[] $gains
	 */
	private static function visibilityLine( string $visibility, array $gains ): string {
		if ( $visibility !== Visibility::TEAM ) {
			return 'private project: only whoever holds the scope now is on it. Nobody\'s access changes.';
		}
		if ( $gains === [] ) {
			return 'team project: everyone on the team holds the scope already.';
		}

		return sprintf( 'team project: %d accounts get the scope: %s', count( $gains ), implode( ', ', array_map( [ self::class, 'name' ], $gains ) ) );
	}

	private static function name( int $userId ): string {
		$user = get_userdata( $userId );

		return $user instanceof \WP_User ? (string) $user->display_name : '#' . $userId;
	}

	/**
	 * Exports one project as a PCP archive (#1293): its shared and
	 * reference scopes, and the private scope of the --user running it
	 * (nobody else's). Nothing from other scopes goes in the file. Bring it
	 * into another brain with `wp tomatio move-scopes <file>`. Prints counts
	 * and the SHA-256, never content.
	 *
	 * ## OPTIONS
	 *
	 * <slug>
	 * : The project's short name.
	 *
	 * --output=<file>
	 * : Write the archive to this file (it must not exist yet).
	 *
	 * ## EXAMPLES
	 *
	 *     wp tomatio projects export apollo --user=admin --output=/tmp/apollo.pcp.zip
	 *
	 * @param array<int, string>    $args
	 * @param array<string, string> $assocArgs
	 */
	public function export( array $args, array $assocArgs ): void {
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 0 );
		}
		$output = (string) ( $assocArgs['output'] ?? '' );
		if ( $output === '' ) {
			\WP_CLI::error( 'Name the file to write with --output=<file>.' );
		}
		if ( file_exists( $output ) ) {
			\WP_CLI::error( 'The output file already exists.' );
		}

		$user = (int) get_current_user_id();
		try {
			$file = ( new Exports() )->createProjectFile( $user, ProjectsExport::scope( (string) ( $args[0] ?? '' ), $user ), 0.0 );
		} catch ( ExportFailed $e ) {
			\WP_CLI::error( $e->getMessage() );
		}
		if ( ! rename( $file['path'], $output ) ) {
			wp_delete_file( $file['path'] );
			\WP_CLI::error( 'Could not write the output file.' );
		}
		chmod( $output, 0600 );

		\WP_CLI::line( sprintf( 'file: %s', $output ) );
		\WP_CLI::line( sprintf( 'sha256: %s', $file['sha256'] ) );
		\WP_CLI::line( sprintf( 'bytes: %d', $file['bytes'] ) );
		\WP_CLI::line( sprintf( 'page_count: %d', (int) $file['manifest']['memory']['page_count'] ) );
		\WP_CLI::success( $user > 0 ? 'Project exported, with your private scope.' : 'Project exported (no --user, so no private scope).' );
	}
}
