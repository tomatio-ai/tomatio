<?php

declare(strict_types=1);

namespace AgentBrain\Modules\ReadLog;

use AgentBrain\Core\ModuleInterface;

/**
 * The read log (#1532): what each agent read. The Audit Log says that an
 * agent called a read tool; this says what the call was about and what it
 * gave back: the search text, the scopes touched and the ids of the items
 * returned. Ids and search text only, never the content of an item.
 *
 * Its own table, written in one statement per request (Recorder), with its
 * own retention (Cron). People see it per agent on the Agents page (Page),
 * and the same facts, without the search text, ride on the call's Audit Log
 * entry so a PCP export and `audit_list` carry them (AuditFacts).
 */
class Module implements ModuleInterface {

	public function id(): string {
		return 'read-log';
	}

	public function register(): void {
		Recorder::register();
		AuditFacts::register();
		Page::register();
		Cron::register();

		// #1539: an agent's limits, on every read tool and on the PCP address.
		add_filter('wp_register_ability_args', [LimitGuard::class, 'guardArgs'], 20, 2);
		add_filter('tomatio/pcp_tool_refusal', [LimitGuard::class, 'pcpRefusal'], 10, 2);
		add_filter('tomatio/pcp_tool_out', [LimitGuard::class, 'pcpCut'], 10, 2);
		add_filter('is_protected_meta', [Limits::class, 'protect'], 10, 2);

		add_filter('tomatio/forget_collect', [Forget::class, 'collect'], 10, 2);
		add_action('tomatio/forget_delete', [Forget::class, 'delete'], 10, 2);
	}

	/**
	 * @return array<int, callable|string>
	 */
	public function migrations(): array {
		return [
			1 => static function (): void {
				global $wpdb;

				$table          = Repository::tableName();
				$charsetCollate = $wpdb->get_charset_collate();

				$sql = "CREATE TABLE {$table} (
					id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
					ts DATETIME(3) NOT NULL,
					actor_id BIGINT(20) UNSIGNED NOT NULL,
					via_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
					client VARCHAR(191) NULL,
					conn VARCHAR(191) NULL,
					tool VARCHAR(191) NOT NULL,
					depth VARCHAR(16) NOT NULL,
					query TEXT NULL,
					scopes VARCHAR(255) NOT NULL DEFAULT '',
					items LONGTEXT NULL,
					returned INT(11) NOT NULL DEFAULT 0,
					PRIMARY KEY  (id),
					KEY ts (ts),
					KEY actor_ts (actor_id, ts)
				) {$charsetCollate};";

				if (! function_exists('dbDelta')) {
					require_once ABSPATH . 'wp-admin/includes/upgrade.php';
				}

				dbDelta($sql);
			},
		];
	}

	public function activate(): void {
		if (! get_option(Cron::OPTION_RETENTION_DAYS)) {
			add_option(Cron::OPTION_RETENTION_DAYS, Cron::DEFAULT_RETENTION_DAYS);
		}

		Cron::activate();
	}

	public function deactivate(): void {
		Cron::deactivate();
	}
}
