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
	 * shared scope. Nothing moves and no access changes. Running it again
	 * creates nothing new.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : List the projects it would create, and write nothing.
	 *
	 * [--yes]
	 * : Run without asking.
	 *
	 * ## EXAMPLES
	 *
	 *     wp tomatio projects upgrade --dry-run
	 *     wp tomatio projects upgrade --user=admin --yes
	 *
	 * @param array<int, string>    $args
	 * @param array<string, string> $assocArgs
	 */
	public function upgrade( array $args, array $assocArgs ): void {
		unset( $args );
		$plan = Upgrade::plan();
		if ( $plan === [] ) {
			\WP_CLI::success( 'Every shared scope is in a project already: nothing to create.' );

			return;
		}
		foreach ( $plan as $row ) {
			\WP_CLI::line( sprintf( '%s (%s) from the scope %s (%d)', $row['name'], $row['slug'], $row['scope'], $row['scope_id'] ) );
		}
		if ( isset( $assocArgs['dry-run'] ) ) {
			\WP_CLI::success( sprintf( 'Dry run: %d projects would be created. Nothing was written.', count( $plan ) ) );

			return;
		}
		\WP_CLI::confirm( sprintf( 'Create these %d projects?', count( $plan ) ), $assocArgs );

		$result = Upgrade::run( (int) get_current_user_id() );
		foreach ( $result['skipped'] as $line ) {
			\WP_CLI::warning( $line );
		}
		\WP_CLI::success( sprintf( 'Created %d projects.', count( $result['created'] ) ) );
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
