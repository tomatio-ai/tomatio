<?php

declare(strict_types=1);

namespace AgentBrain\Modules\AgentRegistration;

use AgentBrain\Core\ModuleInterface;

/**
 * Registration by key (docs/rfc/agent-id-fqdn.md section 6) and the per-agent
 * lifecycle actions on the Agents page.
 */
class Module implements ModuleInterface {

	public function id(): string {
		return 'agent-registration';
	}

	public function register(): void {
		if ( ! function_exists( 'add_action' ) ) {
			return;
		}

		KeyAuth::registerHooks();
		add_action( 'wp_abilities_api_init', [ RegistrationAbilities::class, 'register' ] );
		AdminUi::registerHooks();
		AgentActions::registerHooks();
		AgentNames::registerHooks();
	}

	/**
	 * @return array<int, callable|string>
	 */
	public function migrations(): array {
		return [
			1 => [ self::class, 'createTable' ],
			// #807: keys for several bots (a use limit and a use count).
			2 => [ self::class, 'createTable' ],
			// #1188: a key can carry a parent (a proxy agent) and the job of the agent it makes.
			// Checked: dbDelta() can fail without saying so, and a step recorded
			// with the columns missing would stop every key from being made.
			3 => [ self::class, 'upgradeProxyColumns' ],
		];
	}

	/**
	 * The registrations table as it is now. dbDelta() makes it or adds the
	 * columns it lacks, so every migration step can run the same definition.
	 */
	public static function createTable(): void {
		global $wpdb;

		$table          = RegistrationStore::table();
		$charsetCollate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			key_hash VARCHAR(64) NOT NULL,
			register_id VARCHAR(8) NOT NULL,
			status VARCHAR(12) NOT NULL DEFAULT 'pending',
			agent_class VARCHAR(16) NOT NULL,
			read_scopes TEXT NOT NULL,
			write_scopes TEXT NOT NULL,
			agent_name VARCHAR(32) NULL,
			issued_by BIGINT(20) UNSIGNED NOT NULL,
			created DATETIME NOT NULL,
			expires DATETIME NOT NULL,
			spent_at DATETIME NULL,
			agent_user_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			max_uses INT(10) UNSIGNED NOT NULL DEFAULT 1,
			uses INT(10) UNSIGNED NOT NULL DEFAULT 0,
			parent_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			job TEXT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY key_hash (key_hash),
			UNIQUE KEY register_id (register_id),
			KEY status_expires (status, expires),
			KEY parent_status (parent_id, status)
		) ENGINE=InnoDB {$charsetCollate};";

		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		dbDelta( $sql );
	}

	/**
	 * Migration step 3, fail-loud: the same table definition, then a check
	 * that parent_id, job and the parent_status index exist. A failure throws,
	 * so the runner does not record the step and the next boot tries again.
	 *
	 * @throws \RuntimeException when the schema is not in place afterwards.
	 */
	public static function upgradeProxyColumns(): void {
		self::createTable();
		self::verifyProxySchema();
	}

	/**
	 * @throws \RuntimeException naming what is missing from $table (default: the registrations table), or why it could not be read.
	 */
	public static function verifyProxySchema( ?string $table = null ): void {
		// Unreadable is not missing: say what the database said, so the notice shows the real cause.
		$unreadable = RegistrationStore::schemaReadError( $table );
		if ( $unreadable !== null ) {
			throw new \RuntimeException( sprintf( 'Registration migration 3 could not read the table structure of %s: %s', esc_html( $table ?? RegistrationStore::table() ), esc_html( $unreadable ) ) );
		}

		$missing = RegistrationStore::missingProxySchema( $table );
		if ( $missing !== [] ) {
			throw new \RuntimeException( sprintf( 'Registration migration 3 did not leave %s: missing %s.', esc_html( $table ?? RegistrationStore::table() ), esc_html( implode( ', ', $missing ) ) ) );
		}
	}

	public function activate(): void {
		// Nothing beyond migrations.
	}

	public function deactivate(): void {
		// Registration records are registry data; keep them.
	}
}
