<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Updates;

use AgentBrain\Core\ModuleInterface;

/**
 * Built-in updates from GitHub Releases for self-hosted copies (#353). See
 * Updater. Owns no tables; the release is cached in a site transient.
 */
class Module implements ModuleInterface {

	public function id(): string {
		return 'updates';
	}

	public function register(): void {
		if ( ! function_exists( 'add_filter' ) || ! Updater::enabledFor( Updater::headerUpdateUri() ) ) {
			return;
		}

		add_filter( 'update_plugins_github.com', [ Updater::class, 'offer' ], 10, 3 );
		add_filter( 'upgrader_pre_download', [ Updater::class, 'verifiedDownload' ], 10, 2 );
		add_filter( 'plugins_api', [ Updater::class, 'details' ], 10, 3 );
		// Before wp_update_plugins (priority 10) on the same hook.
		add_action( 'load-update-core.php', [ Updater::class, 'forgetOnCheckAgain' ], 9 );
	}

	/**
	 * @return array<int, callable|string>
	 */
	public function migrations(): array {
		return [];
	}

	public function activate(): void {
		// WordPress 7.2 checks for plugin updates during the activation request,
		// before register() has hooked update_plugins_github.com, and caches
		// "no update" for this plugin (#1525). Drop that cache so the next admin
		// page checks again with the updater in place.
		if ( function_exists( 'delete_site_transient' ) && Updater::enabledFor( Updater::headerUpdateUri() ) ) {
			delete_site_transient( 'update_plugins' );
		}
	}

	public function deactivate(): void {
		delete_site_transient( Updater::TRANSIENT );
	}
}
