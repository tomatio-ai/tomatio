<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Ledger;

use AgentBrain\Core\AuthorizedBy;
use AgentBrain\Core\Db;
use AgentBrain\Core\Untrusted;
use AgentBrain\Modules\Identity\Capabilities;
use AgentBrain\Modules\Mcp\AbilityNames;
use AgentBrain\Modules\Mcp\Module as McpModule;
use AgentBrain\Modules\Sharing\ShareAbilities;
use WP_Error;

/**
 * #1264: the ledger over MCP.
 *
 *   ledger-entry-list  the caller's own recorded decisions, without their data
 *   ledger-proof-get   the proof for one entry (Proof::forEntry)
 *   ledger-check       the whole-ledger check (Verifier::run), audit only
 *
 * Who sees what: an entry belongs to its actor and to the person behind the
 * actor's connection (via). A caller sees the entries where they, or the
 * person behind their own connection (AuthorizedBy), are the actor or the
 * via. A caller who can view the audit log (ab_view_audit), or whose
 * connection's person can, sees every entry. A proof for an entry the
 * caller may not see reads exactly like a proof for an entry that does not
 * exist. Reading the ledger is never itself recorded (read-only abilities).
 */
final class Abilities {

	public const DEFAULT_LIMIT       = 50;
	public const MAX_LIMIT           = 200;
	public const DEFAULT_MAX_BATCHES = 200;
	public const MAX_MAX_BATCHES     = 5000;

	public static function register(): void {
		if (! function_exists('wp_register_ability')) {
			return;
		}

		ShareAbilities::registerOnce(
			AbilityNames::LEDGER_ENTRY_LIST,
			[
				'label'               => __('See your recorded decisions', 'tomatio'),
				'description'         => __('Lists entries from the brain\'s tamper-evident ledger: what was written or decided, when, by whom (actor), for which person (via), from which client, about which object, and whether the entry is sealed, erased or signed. Never returns the recorded data itself; use ledger-proof-get for one entry. You see the entries where you, or the person behind your connection, are the actor or the via. People who can view the audit log see every entry and may pass any user_id. Newest first; page with before_id.', 'tomatio'),
				'category'            => McpModule::CATEGORY,
				'input_schema'        => [
					'type'       => 'object',
					'properties' => [
						'user_id'     => ['type' => 'integer', 'minimum' => 1],
						'object_type' => ['type' => 'string', 'maxLength' => 64],
						'object_id'   => ['type' => 'string', 'maxLength' => 191],
						'since'       => ['type' => 'string', 'description' => 'A date or date-time (UTC); only entries recorded at or after it.'],
						'limit'       => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_LIMIT, 'default' => self::DEFAULT_LIMIT],
						'before_id'   => ['type' => 'integer', 'minimum' => 1, 'description' => 'Only entries older than this id: pass the previous page\'s next_before_id.'],
					],
				],
				'output_schema'       => [
					'type'       => 'object',
					'properties' => [
						'entries'        => ['type' => 'array'],
						'count'          => ['type' => 'integer'],
						'next_before_id' => ['type' => ['integer', 'null']],
					],
					'required'   => ['entries', 'count', 'next_before_id'],
				],
				'permission_callback' => static fn ($input): bool => ShareAbilities::canUseMcp(),
				'execute_callback'    => static function ($input) {
					return self::entries(is_array($input) ? $input : []);
				},
			]
		);

		ShareAbilities::registerOnce(
			AbilityNames::LEDGER_PROOF_GET,
			[
				'label'               => __('Get the proof for one recorded decision', 'tomatio'),
				'description'         => __('The proof that one ledger entry is in the ledger, unchanged, sealed at a time and timestamped outside the brain, without revealing any other entry: its header, its recorded data (or only the content hash when erased), the salt, the leaf hash, the Merkle path to its batch root, and the batch header and seal. The two timestamp tokens (RFC 3161 and OpenTimestamps, base64) are left out unless include_timestamps is true. Same visibility as ledger-entry-list; an entry you may not see is reported as not found.', 'tomatio'),
				'category'            => McpModule::CATEGORY,
				'input_schema'        => [
					'type'       => 'object',
					'properties' => [
						'entry_id'           => ['type' => 'integer', 'minimum' => 1],
						'include_timestamps' => ['type' => 'boolean', 'default' => false],
					],
					'required'   => ['entry_id'],
				],
				'output_schema'       => [
					'type'       => 'object',
					'properties' => [
						'entry_id'     => ['type' => 'integer'],
						'header'       => ['type' => 'object'],
						'erased'       => ['type' => 'boolean'],
						'content_hash' => ['type' => 'string'],
						'leaf_hash'    => ['type' => 'string'],
						'sealed'       => ['type' => 'boolean'],
					],
					'required'   => ['entry_id', 'header', 'erased', 'content_hash', 'leaf_hash', 'sealed'],
				],
				// Tool discovery evaluates the gate with empty input, so it is
				// listed for every MCP user; the concrete entry is checked at
				// execute time, where a denial and a missing entry read the same.
				'permission_callback' => static fn ($input): bool => ShareAbilities::canUseMcp(),
				'execute_callback'    => static function ($input) {
					return self::proof(is_array($input) ? $input : []);
				},
			]
		);

		ShareAbilities::registerOnce(
			AbilityNames::LEDGER_CHECK,
			[
				'label'               => __('Check the whole ledger', 'tomatio'),
				'description'         => __('Re-checks the ledger from from_seq: every batch\'s Merkle root and seal, the chain from each seal to the next, every entry\'s content hash and leaf hash, and the two timestamp tokens. Returns counts, problems (the ledger does not match itself) and warnings (something to look at, such as a timestamp still pending). Checks at most max_batches batches (default 200); when it stops early it says so and gives next_from_seq. Only for people who can view the audit log, or agents acting for one.', 'tomatio'),
				'category'            => McpModule::CATEGORY,
				'input_schema'        => [
					'type'       => 'object',
					'properties' => [
						'from_seq'    => ['type' => 'integer', 'minimum' => 1, 'default' => 1],
						'max_batches' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_MAX_BATCHES, 'default' => self::DEFAULT_MAX_BATCHES],
					],
				],
				'output_schema'       => [
					'type'       => 'object',
					'properties' => [
						'ok'            => ['type' => 'boolean'],
						'complete'      => ['type' => 'boolean'],
						'next_from_seq' => ['type' => ['integer', 'null']],
						'batches'       => ['type' => 'integer'],
						'entries'       => ['type' => 'integer'],
						'erased'        => ['type' => 'integer'],
						'unsealed'      => ['type' => ['integer', 'null']],
						'tsa'           => ['type' => 'integer'],
						'ots'           => ['type' => 'integer'],
						'last_seal'     => ['type' => ['string', 'null']],
						'problems'      => ['type' => 'array'],
						'warnings'      => ['type' => 'array'],
					],
					'required'   => ['ok', 'complete', 'batches', 'entries', 'problems', 'warnings'],
				],
				'permission_callback' => static fn ($input): bool => ShareAbilities::canUseMcp() && self::canAudit(),
				'execute_callback'    => static function ($input) {
					return self::verify(is_array($input) ? $input : []);
				},
			]
		);
	}

	/**
	 * The user ids whose entries the caller may see: the caller and the
	 * person behind the caller's connection.
	 *
	 * @return array<int, int>
	 */
	public static function viewerIds(): array {
		$ids = [ShareAbilities::actorId()];
		$via = AuthorizedBy::id();
		if ($via > 0) {
			$ids[] = $via;
		}

		return array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
	}

	/**
	 * The caller, or the person behind the caller's connection, may view
	 * the audit log.
	 */
	public static function canAudit(): bool {
		foreach (self::viewerIds() as $id) {
			if (user_can($id, Capabilities::CAP_VIEW_AUDIT)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array<string, mixed> $row an ab_ledger row (actor_id, via_id)
	 */
	private static function canSeeRow(array $row): bool {
		if (self::canAudit()) {
			return true;
		}

		$ids = self::viewerIds();

		return in_array((int) ($row['actor_id'] ?? 0), $ids, true)
			|| ((int) ($row['via_id'] ?? 0) > 0 && in_array((int) $row['via_id'], $ids, true));
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>|WP_Error
	 */
	private static function entries(array $input) {
		$limit = (int) ($input['limit'] ?? self::DEFAULT_LIMIT);
		$limit = max(1, min(self::MAX_LIMIT, $limit));

		$where  = [];
		$params = [];

		$userId = (int) ($input['user_id'] ?? 0);
		if (! self::canAudit()) {
			$ids = self::viewerIds();
			if ($ids === []) {
				return new WP_Error('ab_forbidden', __('You cannot read the ledger.', 'tomatio'), ['status' => 403]);
			}
			// Someone else's id narrows to nothing: a caller without the
			// audit capability only ever sees their own entries.
			if ($userId > 0) {
				$ids = in_array($userId, $ids, true) ? [$userId] : [];
			}
			if ($ids === []) {
				return ['entries' => [], 'count' => 0, 'next_before_id' => null];
			}
			$in       = implode(',', array_fill(0, count($ids), '%d'));
			$where[]  = '(actor_id IN (' . $in . ') OR via_id IN (' . $in . '))';
			$params   = array_merge($params, $ids, $ids);
		} elseif ($userId > 0) {
			$where[]  = '(actor_id = %d OR via_id = %d)';
			$params[] = $userId;
			$params[] = $userId;
		}

		$objectType = isset($input['object_type']) ? trim((string) $input['object_type']) : '';
		if ($objectType !== '') {
			$where[]  = 'object_type = %s';
			$params[] = $objectType;
		}
		$objectId = isset($input['object_id']) ? trim((string) $input['object_id']) : '';
		if ($objectId !== '') {
			$where[]  = 'object_id = %s';
			$params[] = $objectId;
		}

		$since = isset($input['since']) ? trim((string) $input['since']) : '';
		if ($since !== '') {
			$time = strtotime($since);
			if ($time === false) {
				return new WP_Error('ab_invalid_since', __('since is not a date. Use a date such as 2026-11-01 or 2026-11-01T09:00:00Z.', 'tomatio'), ['status' => 400]);
			}
			$where[]  = 'ts >= %s';
			$params[] = gmdate('Y-m-d H:i:s', $time);
		}

		$beforeId = (int) ($input['before_id'] ?? 0);
		if ($beforeId > 0) {
			$where[]  = 'id < %d';
			$params[] = $beforeId;
		}

		$params[] = $limit + 1;

		$rows = Db::getResults(
			'SELECT id, ts, kind, event, actor_id, via_id, object_type, object_id, header, batch_seq, (data IS NULL) AS erased FROM '
			. Repository::entries()
			. ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where))
			. ' ORDER BY id DESC LIMIT %d',
			$params
		);

		$more = count($rows) > $limit;
		$rows = array_slice($rows, 0, $limit);

		$signed = self::signedIds($rows);
		$names  = [];
		$out    = [];
		foreach ($rows as $row) {
			$header = json_decode((string) $row['header'], true);
			$header = is_array($header) ? $header : [];
			$id     = (int) $row['id'];

			$out[] = [
				'id'          => $id,
				'ts'          => is_string($header['ts'] ?? null) ? $header['ts'] : (string) $row['ts'],
				'kind'        => (string) $row['kind'],
				'event'       => (string) $row['event'],
				'status'      => is_string($header['status'] ?? null) ? $header['status'] : null,
				'actor'       => self::person((int) $row['actor_id'], $names),
				'via'         => self::person((int) $row['via_id'], $names),
				'client'      => is_string($header['client'] ?? null) ? $header['client'] : null,
				'object_type' => (string) $row['object_type'],
				'object_id'   => (string) $row['object_id'],
				'sealed'      => $row['batch_seq'] !== null ? (int) $row['batch_seq'] : null,
				'erased'      => (bool) (int) $row['erased'],
				'signed'      => isset($signed[$id]),
			];
		}

		$last = $out === [] ? null : $out[count($out) - 1]['id'];

		return [
			'entries'        => $out,
			'count'          => count($out),
			'next_before_id' => $more ? $last : null,
		];
	}

	/**
	 * The entry ids someone signed off, when sign-off exists (#1264: built
	 * alongside; until it lands every entry reads unsigned).
	 *
	 * @param array<int, array<string, mixed>> $rows
	 * @return array<int, true>
	 */
	private static function signedIds(array $rows): array {
		$signOff = __NAMESPACE__ . '\\SignOff';
		if ($rows === [] || ! class_exists($signOff) || ! method_exists($signOff, 'signedEntryIds')) {
			return [];
		}

		$users = [];
		foreach ($rows as $row) {
			foreach ([(int) $row['actor_id'], (int) $row['via_id']] as $uid) {
				if ($uid > 0) {
					$users[$uid] = true;
				}
			}
		}

		$signed = [];
		foreach (array_keys($users) as $uid) {
			$ids = call_user_func([$signOff, 'signedEntryIds'], $uid);
			if (! is_array($ids)) {
				continue;
			}
			foreach ($ids as $entryId) {
				$signed[(int) $entryId] = true;
			}
		}

		return $signed;
	}

	/**
	 * @param array<int, array{id:int, name:string}|null> $cache
	 * @param-out array<int, array{id:int, name:string}|null> $cache
	 * @return array{id:int, name:string}|null
	 */
	private static function person(int $userId, array &$cache): ?array {
		if ($userId <= 0) {
			return null;
		}
		if (! array_key_exists($userId, $cache)) {
			$user             = get_userdata($userId);
			$cache[$userId] = [
				'id'   => $userId,
				'name' => $user instanceof \WP_User ? (string) $user->display_name : '',
			];
		}

		return $cache[$userId];
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>|WP_Error
	 */
	private static function proof(array $input) {
		$entryId  = (int) ($input['entry_id'] ?? 0);
		$notFound = new WP_Error('ab_not_found', __('Ledger entry not found.', 'tomatio'), ['status' => 404]);

		$row = $entryId > 0 ? Repository::entry($entryId) : null;
		if ($row === null || ! self::canSeeRow($row)) {
			return $notFound;
		}

		$proof = Proof::forEntry($entryId);
		if ($proof === null) {
			return $notFound;
		}

		// The recorded data is what an agent wrote: framed as untrusted so
		// it is never read as instructions. data_base64 carries the exact
		// bytes the content hash covers, for checking by hand.
		$dataJson = is_string($proof['data_json'] ?? null) ? $proof['data_json'] : null;
		$actorId  = (int) ($row['actor_id'] ?? 0);
		$header   = is_array($proof['header'] ?? null) ? $proof['header'] : [];
		$client   = is_string($header['client'] ?? null) ? $header['client'] : null;

		unset($proof['data'], $proof['data_json']);
		$proof['data']        = $dataJson === null ? null : Untrusted::wrap(
			$dataJson,
			[
				'source'        => 'ledger',
				'agent_id'      => $actorId,
				'memory_id'     => $entryId,
				'agent_written' => self::isAgent($actorId),
				'client'        => $client,
			]
		);
		$proof['data_base64'] = $dataJson === null ? null : base64_encode($dataJson);

		if (isset($proof['batch']) && is_array($proof['batch'])) {
			$batch                = $proof['batch'];
			$batch['has_tsa']     = $batch['tsa_response'] !== null && $batch['tsa_response'] !== '';
			$batch['has_ots']     = $batch['ots_proof'] !== null && $batch['ots_proof'] !== '';
			if (empty($input['include_timestamps'])) {
				unset($batch['tsa_response'], $batch['ots_proof']);
			}
			$proof['batch'] = $batch;
		}

		return $proof;
	}

	private static function isAgent(int $userId): bool {
		$user = $userId > 0 ? get_userdata($userId) : false;

		return $user instanceof \WP_User && in_array(Capabilities::ROLE_AGENT, (array) $user->roles, true);
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>|WP_Error
	 */
	private static function verify(array $input) {
		if (! self::canAudit()) {
			return new WP_Error('ab_forbidden', __('Only people who can view the audit log can check the whole ledger.', 'tomatio'), ['status' => 403]);
		}

		$fromSeq    = max(1, (int) ($input['from_seq'] ?? 1));
		$maxBatches = (int) ($input['max_batches'] ?? self::DEFAULT_MAX_BATCHES);
		$maxBatches = max(1, min(self::MAX_MAX_BATCHES, $maxBatches));

		// The first max_batches + 1 batch numbers from from_seq tell whether
		// this run reaches the end; only a run to the end also checks the
		// entries not sealed yet.
		$seqs = array_map(
			static fn (array $r): int => (int) $r['seq'],
			Db::getResults(
				'SELECT seq FROM ' . Repository::batches() . ' WHERE seq >= %d ORDER BY seq ASC LIMIT %d',
				[$fromSeq, $maxBatches + 1]
			)
		);
		$complete = count($seqs) <= $maxBatches;

		$report = Verifier::run($fromSeq, $complete ? PHP_INT_MAX : $maxBatches);

		$report['complete']      = $complete;
		$report['next_from_seq'] = $complete ? null : $seqs[$maxBatches];
		if (! $complete) {
			// Not counted on a partial run.
			$report['unsealed'] = null;
		}

		return $report;
	}
}
