<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Ledger;

use AgentBrain\Modules\Identity\Capabilities;

/**
 * #1264: downloads an evidence bundle from wp-admin
 * (admin-post.php?action=tomatio_ledger_export, nonce tomatio_ledger_export).
 *
 * A person may export what they did or what was done on their behalf
 * (user_id = themselves); anyone with the audit capability may export any
 * filter. The file is streamed and then deleted: no copy stays on the
 * server.
 */
final class EvidenceDownload {

	public const ACTION = 'tomatio_ledger_export';

	public static function register(): void {
		add_action('admin_post_' . self::ACTION, [self::class, 'handle']);
	}

	/**
	 * Pure: may $userId export $filter?
	 *
	 * @param array<string, mixed> $filter
	 */
	public static function allowed(int $userId, bool $canViewAudit, array $filter): bool {
		if ($userId <= 0) {
			return false;
		}
		if ($canViewAudit) {
			return true;
		}

		return (int) ($filter['user_id'] ?? 0) === $userId;
	}

	public static function handle(): void {
		check_admin_referer(self::ACTION);

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- checked by check_admin_referer() above.
		$filter = [
			'user_id'   => isset($_REQUEST['user_id']) ? absint(wp_unslash($_REQUEST['user_id'])) : 0,
			'post_id'   => isset($_REQUEST['post_id']) ? absint(wp_unslash($_REQUEST['post_id'])) : 0,
			'memory_id' => isset($_REQUEST['memory_id']) ? absint(wp_unslash($_REQUEST['memory_id'])) : 0,
			'from'      => isset($_REQUEST['from']) ? sanitize_text_field(wp_unslash($_REQUEST['from'])) : null,
			'to'        => isset($_REQUEST['to']) ? sanitize_text_field(wp_unslash($_REQUEST['to'])) : null,
		];
		// phpcs:enable

		$userId = get_current_user_id();
		if (! self::allowed($userId, current_user_can(Capabilities::CAP_VIEW_AUDIT), $filter)) {
			wp_die(esc_html__('You may export only what you did or what was done on your behalf.', 'tomatio'), '', ['response' => 403]);
		}

		try {
			$bundle = Evidence::build($filter);
		} catch (\Throwable $e) {
			wp_die(esc_html__('The evidence bundle could not be built.', 'tomatio'), '', ['response' => 500]);
		}

		nocache_headers();
		header('Content-Type: ' . (str_ends_with($bundle['name'], '.zip') ? 'application/zip' : 'application/x-tar'));
		header('Content-Disposition: attachment; filename="' . $bundle['name'] . '"');
		header('Content-Length: ' . (string) filesize($bundle['path']));
		readfile($bundle['path']); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streaming the bundle we just built.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- the temp bundle; no copy stays on the server.
		unlink($bundle['path']);
		exit;
	}
}
