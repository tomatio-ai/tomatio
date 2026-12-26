<?php

declare(strict_types=1);

namespace AgentBrain\Modules\OAuth;

/**
 * Thin emitter for `tomatio/audit` events (grant/token/revoke). Never
 * includes a raw token/code value - only client_id, user_id and outcome.
 */
final class Audit {

	/** audit.object_id is VARCHAR(191); longer values would drop the whole row. */
	private const MAX_ID_LENGTH = 191;

	/**
	 * Return an identifier unchanged when it fits the audit column, else a
	 * fixed-length sha256 digest of it, so a hostile or oversized identifier
	 * can never make an audit row disappear.
	 */
	public static function boundId(string $id): string {
		return strlen($id) <= self::MAX_ID_LENGTH ? $id : 'sha256:' . hash('sha256', $id);
	}

	/**
	 * @param array<string, mixed> $meta
	 */
	public static function emit(int $actorId, string $event, string $status, array $meta = []): void {
		if (! function_exists('do_action')) {
			return;
		}

		\AgentBrain\Core\Hooks::action('audit', [
			'actor_id'    => $actorId,
			'event'       => $event,
			'status'      => $status,
			'object_type' => 'oauth_client',
			'object_id'   => isset($meta['client_id']) ? self::boundId((string) $meta['client_id']) : null,
			'meta'        => $meta,
		]);
	}
}
