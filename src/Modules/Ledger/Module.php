<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Ledger;

use AgentBrain\Core\ModuleInterface;

/**
 * Ledger module (#1262): a tamper-evident record of who did and decided
 * what. Every write is an entry with a salted content hash (Recorder);
 * every ten minutes the open entries are sealed into a batch, a Merkle
 * tree chained to the batch before it (Sealer), and the seal is
 * timestamped by an RFC 3161 authority and OpenTimestamps (Anchorer).
 * `wp tomatio ledger verify` redoes every hash; `wp tomatio ledger proof`
 * shows one entry's way to its timestamps. Forget erases an entry's
 * content and keeps its hashes, so the chain still verifies.
 *
 * Design and verification steps: docs/ledger.md.
 */
class Module implements ModuleInterface {

	public function id(): string {
		return 'ledger';
	}

	public function register(): void {
		Recorder::register();
		Cron::register();
		add_action('wp_abilities_api_init', [Abilities::class, 'register']);
		add_action('wp_abilities_api_init', [OutsideChanges::class, 'register']);
		EvidenceDownload::register();
		Screen::register();

		add_filter('tomatio/forget_collect', [Forget::class, 'collect'], 10, 2);
		add_action('tomatio/forget_delete', [Forget::class, 'delete'], 10, 2);
		add_action('tomatio/forget_propagate', [Forget::class, 'propagate'], 10, 2);
		add_filter('tomatio/forget_propagation_result', [Forget::class, 'propagationResult'], 10, 2);

		if (defined('WP_CLI') && WP_CLI && class_exists('\WP_CLI')) {
			\WP_CLI::add_command('tomatio ledger', Cli::class);
		}
	}

	/**
	 * @return array<int, callable|string>
	 */
	public function migrations(): array {
		return [
			1 => static function (): void {
				global $wpdb;

				$charsetCollate = $wpdb->get_charset_collate();
				$entries        = Repository::entries();
				$batches        = Repository::batches();

				$sqlEntries = "CREATE TABLE {$entries} (
					id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
					ts DATETIME(3) NOT NULL,
					kind VARCHAR(16) NOT NULL,
					event VARCHAR(191) NOT NULL,
					actor_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
					via_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
					object_type VARCHAR(64) NOT NULL DEFAULT '',
					object_id VARCHAR(191) NOT NULL DEFAULT '',
					header TEXT NOT NULL,
					content_hash CHAR(64) NOT NULL,
					salt CHAR(64) NULL,
					data LONGTEXT NULL,
					leaf_hash CHAR(64) NOT NULL,
					batch_seq BIGINT(20) UNSIGNED NULL,
					ref_type VARCHAR(32) NULL,
					ref_id BIGINT(20) UNSIGNED NULL,
					erased_at DATETIME(3) NULL,
					PRIMARY KEY  (id),
					KEY batch_seq (batch_seq),
					KEY ts (ts),
					KEY actor (actor_id),
					KEY object (object_type, object_id),
					KEY ref (ref_type, ref_id)
				) {$charsetCollate};";

				$sqlBatches = self::batchesSql($batches, $charsetCollate);

				if (! function_exists('dbDelta')) {
					require_once ABSPATH . 'wp-admin/includes/upgrade.php';
				}

				dbDelta($sqlEntries);
				dbDelta($sqlBatches);
			},
			// #1264: brain signature per seal, completed OpenTimestamps proofs.
			// dbDelta adds the columns the table does not have yet.
			2 => static function (): void {
				global $wpdb;

				if (! function_exists('dbDelta')) {
					require_once ABSPATH . 'wp-admin/includes/upgrade.php';
				}

				dbDelta(self::batchesSql(Repository::batches(), $wpdb->get_charset_collate()));
			},
		];
	}

	private static function batchesSql(string $table, string $charsetCollate): string {
		return "CREATE TABLE {$table} (
					id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
					seq BIGINT(20) UNSIGNED NOT NULL,
					sealed_at DATETIME(3) NOT NULL,
					first_entry_id BIGINT(20) UNSIGNED NOT NULL,
					last_entry_id BIGINT(20) UNSIGNED NOT NULL,
					entry_count INT(11) UNSIGNED NOT NULL,
					merkle_root CHAR(64) NOT NULL,
					prev_seal CHAR(64) NOT NULL,
					seal CHAR(64) NOT NULL,
					header TEXT NOT NULL,
					tsa_url VARCHAR(255) NULL,
					tsa_response LONGTEXT NULL,
					tsa_time DATETIME NULL,
					ots_calendar VARCHAR(255) NULL,
					ots_proof LONGTEXT NULL,
					anchor_attempts INT(11) UNSIGNED NOT NULL DEFAULT 0,
					anchor_error TEXT NULL,
					anchored_at DATETIME(3) NULL,
					brain_key VARCHAR(64) NULL,
					brain_sig VARCHAR(128) NULL,
					bitcoin_height INT(11) UNSIGNED NULL,
					ots_upgraded_at DATETIME(3) NULL,
					ots_checked_at DATETIME NULL,
					PRIMARY KEY  (id),
					UNIQUE KEY seq (seq),
					KEY anchored (anchored_at)
				) {$charsetCollate};";
	}

	public function activate(): void {
		Cron::schedule();
	}

	public function deactivate(): void {
		Cron::unschedule();
	}
}
