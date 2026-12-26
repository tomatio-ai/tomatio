<?php

declare(strict_types=1);

namespace AgentBrain\Modules\ReadLog;

/**
 * Puts what a read returned on the call's own Audit Log entry (#1532), so
 * a PCP export and `audit_list` say which items and partitions a read
 * touched (Portability\AuditMapper maps `returned` to counts.returned and
 * `read` to object_ids and partitions). Ids and scope ids only: the search
 * text stays in the read log, because a PCP audit entry never holds a
 * query (SPEC §7.5).
 */
final class AuditFacts {

	/** Item ids one entry carries at most (the PCP schema's limit). */
	public const IDS_MAX = 100;

	public static function register(): void {
		add_filter('tomatio/audit_ability_meta', [self::class, 'add'], 10, 3);
	}

	/**
	 * @param mixed $meta
	 * @return mixed
	 */
	public static function add($meta, string $ability, string $status) {
		if (! is_array($meta) || $status !== 'ok') {
			return $meta;
		}

		$read = Recorder::lastFor($ability);
		if ($read === null) {
			return $meta;
		}

		$meta['returned'] = $read['returned'];
		if ($read['items'] !== [] || $read['scopes'] !== []) {
			$meta['read'] = ['ids' => array_slice($read['items'], 0, self::IDS_MAX), 'scopes' => $read['scopes']];
		}

		return $meta;
	}
}
