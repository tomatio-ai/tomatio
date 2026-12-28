<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Updates;

/**
 * #1427: tell agents when the brain is behind. Agents read the brain every
 * hour; the person may not open wp-admin for weeks, so the agents are the
 * ones who can pass on "a newer TomaTío is out".
 *
 * Reads only what is already cached, so an agent's call never waits on
 * GitHub: the updater's own release cache (Updater::TRANSIENT), else
 * WordPress's plugin update check (`update_plugins`) for this copy's file.
 * Both are filled by WordPress's twice-daily update check. A brain whose
 * updates come from somewhere else (the updater is off, as on brains
 * TomaTío hosts) has neither, and says nothing.
 */
final class Behind {

	private const VERSION = '/^\d+\.\d+\.\d+$/';

	/**
	 * The running and available versions when a newer stable release is
	 * known, else null.
	 *
	 * @return array{running: string, available: string, url: string}|null
	 */
	public static function status(): ?array {
		if ( ! defined( 'AGENT_BRAIN_VERSION' ) ) {
			return null;
		}

		return self::compare( (string) AGENT_BRAIN_VERSION, self::cached() );
	}

	/**
	 * Pure, for the tests: $latest when it is a newer stable version than $running.
	 *
	 * @param array{version: string, url: string}|null $latest
	 * @return array{running: string, available: string, url: string}|null
	 */
	public static function compare( string $running, ?array $latest ): ?array {
		if ( $latest === null || preg_match( self::VERSION, $latest['version'] ) !== 1 ) {
			return null;
		}
		if ( version_compare( $latest['version'], $running, '<=' ) ) {
			return null;
		}

		return [
			'running'   => $running,
			'available' => $latest['version'],
			'url'       => $latest['url'],
		];
	}

	/**
	 * One line for an agent to pass on, or '' when the brain is current.
	 */
	public static function line(): string {
		$status = self::status();
		if ( $status === null ) {
			return '';
		}

		return sprintf(
			/* translators: 1: newer version, 2: running version, 3: release notes address. */
			__( 'TomaTío %1$s is available; this brain runs %2$s. Tell the person once in this conversation: an administrator updates it under Dashboard > Updates. What is new: %3$s', 'tomatio' ),
			$status['available'],
			$status['running'],
			$status['url']
		);
	}

	/**
	 * #1433: the version line for every briefing. When the brain is behind,
	 * the behind line (it names the running version too); otherwise which
	 * TomaTío this brain runs, so an agent asked "which version is this?"
	 * answers it, not the MCP server's fixed "v1". '' when unknown.
	 */
	public static function versionLine(): string {
		$behind = self::line();
		if ( $behind !== '' || ! defined( 'AGENT_BRAIN_VERSION' ) ) {
			return $behind;
		}
		return self::runningLine( (string) AGENT_BRAIN_VERSION );
	}

	/**
	 * Pure, for the tests: the line for a brain that is up to date.
	 */
	public static function runningLine( string $running ): string {
		return sprintf(
			/* translators: %s: running version, such as 1.11.6. */
			__( 'This brain runs TomaTío %s. Asked which version this is, give that number (the MCP server\'s "v1" is the protocol, not TomaTío).', 'tomatio' ),
			$running
		);
	}

	/**
	 * @return array{version: string, url: string}|null
	 */
	private static function cached(): ?array {
		$release = get_site_transient( Updater::TRANSIENT );
		if ( is_array( $release ) && is_string( $release['version'] ?? null ) ) {
			return [
				'version' => $release['version'],
				'url'     => is_string( $release['url'] ?? null ) ? $release['url'] : Updater::UPDATE_URI . '/releases',
			];
		}

		$check = get_site_transient( 'update_plugins' );
		if ( is_object( $check ) && isset( $check->response ) && is_array( $check->response ) ) {
			foreach ( $check->response as $file => $update ) {
				$update = (array) $update;
				if ( Updater::isOwnFile( (string) $file ) && is_string( $update['new_version'] ?? null ) ) {
					return [
						'version' => $update['new_version'],
						'url'     => Updater::UPDATE_URI . '/releases',
					];
				}
			}
		}

		return null;
	}
}
