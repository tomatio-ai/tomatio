<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Ledger;

use AgentBrain\Modules\Mcp\AbilityNames;
use AgentBrain\Modules\Mcp\Module as McpModule;
use AgentBrain\Modules\Sharing\ShareAbilities;
use WP_Error;

/**
 * #1443: outside apps record approved changes in the ledger.
 *
 * An app that changes things somewhere else for a team (a WordPress MCP
 * tool that edits a client's pages, say) sends each change a person
 * approved, rejected or reverted. It becomes one ledger entry:
 *
 *   kind "external", event "external.change_<status>",
 *   object_type "external:<system>", object_id "<site>#<object_id>"
 *
 * The actor is the calling agent, via the person behind its connection,
 * client the app. The entry is sealed, timestamped and provable like every
 * other (ledger-proof-get), shows in ledger-entry-list by object, and the
 * person can sign it off with a passkey. Only what the app sends is kept:
 * content hashes, never the content. A repeat with the same external_ref
 * from the same agent returns the first entry and writes nothing, however
 * much later it comes, so an app can queue and retry while the brain is
 * offline.
 *
 * Agreed with the first app that uses it (12 Dec 2026): the approver is a
 * display name plus a stable id the app makes (a salted hash, never an
 * email address); the app names its hash recipe in hash_recipe; rejected
 * and reverted changes are logged too; the answer carries a url to the
 * entry in the brain, so the app can link to it.
 */
final class OutsideChanges {

	public const KIND = 'external';

	public const EVENT = 'external.change_approved';

	public const EVENT_REJECTED = 'external.change_rejected';

	public const EVENT_REVERTED = 'external.change_reverted';

	/** @var array<string, string> status => event */
	public const EVENTS = [
		'approved' => self::EVENT,
		'rejected' => self::EVENT_REJECTED,
		'reverted' => self::EVENT_REVERTED,
	];

	public const OBJECT_PREFIX = 'external:';

	/** @var array<string, int> the longest each text field may be */
	private const LIMITS = [
		'site'            => 255,
		'object_type'     => 64,
		'object_id'       => 128,
		'object_url'      => 2048,
		'title'           => 300,
		'summary'         => 2000,
		'changed_by'      => 191,
		'approved_by'     => 191,
		'approved_by_id'  => 128,
		'revision_before' => 64,
		'revision_after'  => 64,
		'external_ref'    => 128,
		'reverts_ref'     => 128,
	];

	public static function register(): void {
		if (! function_exists('wp_register_ability')) {
			return;
		}

		ShareAbilities::registerOnce(
			AbilityNames::LEDGER_CHANGE_LOG,
			[
				'label'               => __('Record an approved change made in another app', 'tomatio'),
				'description'         => __('For apps that change things outside the brain for the team, such as a tool that edits a client\'s WordPress pages: record one change a person approved, rejected or reverted in the brain\'s tamper-evident ledger. Give the system (such as wordpress), the site, what changed (object_type, object_id, a title and a one-line summary), who made it (changed_by), who decided (approved_by, a display name, and approved_by_id, a stable id your app makes, such as a salted hash: never an email address), when (approved_at), and status (approved, rejected or reverted; default approved; a revert may name the original change in reverts_ref). Optionally add SHA-256 hashes of the content before and after, the name of your hash recipe (hash_recipe) and the revision ids. Send hashes, never the content itself, and no personal data beyond names. The entry is sealed and timestamped like every ledger entry: ledger-proof-get gives its proof, ledger-entry-list finds it (object_type external:<system>), the person behind your connection can sign it off, and url opens it in the brain for the people who may see it. Call once per change and pass external_ref (your app\'s id for the change): a retry, even days later, returns the first entry instead of recording it twice. Refused when the brain\'s ledger is off.', 'tomatio'),
				'category'            => McpModule::CATEGORY,
				'input_schema'        => [
					'type'       => 'object',
					'properties' => [
						'system'          => ['type' => 'string', 'pattern' => '^[a-z0-9][a-z0-9._-]{0,39}$', 'description' => 'Where the change was made, lower case: wordpress, shopify, ...'],
						'site'            => ['type' => 'string', 'maxLength' => self::LIMITS['site'], 'description' => 'The site or account, such as https://client.example.'],
						'object_type'     => ['type' => 'string', 'maxLength' => self::LIMITS['object_type'], 'description' => 'What kind of thing changed: page, post, product, setting, ...'],
						'object_id'       => ['type' => 'string', 'maxLength' => self::LIMITS['object_id'], 'description' => 'Its id in that system.'],
						'object_url'      => ['type' => 'string', 'maxLength' => self::LIMITS['object_url']],
						'title'           => ['type' => 'string', 'maxLength' => self::LIMITS['title']],
						'summary'         => ['type' => 'string', 'maxLength' => self::LIMITS['summary'], 'description' => 'What changed, in a line or two.'],
						'changed_by'      => ['type' => 'string', 'maxLength' => self::LIMITS['changed_by'], 'description' => 'Who made the change (a person or an agent), as the app names them.'],
						'approved_by'     => ['type' => 'string', 'maxLength' => self::LIMITS['approved_by'], 'description' => 'Who approved, rejected or reverted it: a display name.'],
						'approved_by_id'  => ['type' => 'string', 'maxLength' => self::LIMITS['approved_by_id'], 'description' => 'A stable id for that person that your app makes, the same across sites, such as a salted hash. Never an email address.'],
						'approved_at'     => ['type' => 'string', 'description' => 'When it was decided: a date-time (ISO 8601). Default: now.'],
						'status'          => ['type' => 'string', 'enum' => ['approved', 'rejected', 'reverted'], 'description' => 'approved (default), rejected or reverted.'],
						'reverts_ref'     => ['type' => 'string', 'maxLength' => self::LIMITS['reverts_ref'], 'description' => 'For a revert: the external_ref of the change it undoes.'],
						'hash_recipe'     => ['type' => 'string', 'pattern' => '^[a-z0-9][a-z0-9._-]{0,63}$', 'description' => 'The name of how your app computed the hashes, such as respira-v1, so they can be checked later.'],
						'before_sha256'   => ['type' => 'string', 'pattern' => '^[0-9a-fA-F]{64}$'],
						'after_sha256'    => ['type' => 'string', 'pattern' => '^[0-9a-fA-F]{64}$'],
						'revision_before' => ['type' => 'string', 'maxLength' => self::LIMITS['revision_before']],
						'revision_after'  => ['type' => 'string', 'maxLength' => self::LIMITS['revision_after']],
						'external_ref'    => ['type' => 'string', 'maxLength' => self::LIMITS['external_ref'], 'description' => 'Your app\'s id for this change; a repeat returns the first entry.'],
					],
					'required'   => ['system', 'site', 'object_type', 'object_id', 'summary', 'approved_by'],
				],
				'output_schema'       => [
					'type'       => 'object',
					'properties' => [
						'entry_id'    => ['type' => 'integer'],
						'replayed'    => ['type' => 'boolean'],
						'recorded_at' => ['type' => 'string'],
						'object_type' => ['type' => 'string'],
						'object_id'   => ['type' => 'string'],
						'status'      => ['type' => 'string'],
						'url'         => ['type' => 'string'],
						'next'        => ['type' => 'string'],
						'say'         => ['type' => 'string'],
					],
					'required'   => ['entry_id', 'replayed', 'object_type', 'object_id', 'status', 'url', 'say'],
				],
				'permission_callback' => static fn ($input): bool => ShareAbilities::canUseMcp(),
				'execute_callback'    => static function ($input) {
					return self::record(is_array($input) ? $input : []);
				},
			]
		);
	}

	/**
	 * Records one approved change; see the class comment.
	 *
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>|WP_Error
	 */
	public static function record(array $input) {
		$actorId = ShareAbilities::actorId();
		if ($actorId <= 0) {
			return new WP_Error('ab_forbidden', __('You cannot write to the ledger.', 'tomatio'), ['status' => 403]);
		}

		$data = self::validate($input);
		if ($data instanceof WP_Error) {
			return $data;
		}

		if (! Recorder::enabled()) {
			return new WP_Error('ab_ledger_off', __('The brain\'s ledger is turned off, so nothing was recorded. An administrator can turn it on under Settings > Ledger.', 'tomatio'), ['status' => 409]);
		}

		$objectType = self::OBJECT_PREFIX . $data['system'];
		$objectId   = self::clip($data['site'] . '#' . $data['object_id'], 191);

		$ref = $data['external_ref'] ?? null;
		if (is_string($ref)) {
			$existing = self::findByRef($actorId, $ref);
			if ($existing !== null) {
				return self::answer($existing, true);
			}
		}

		if (isset($data['reverts_ref'])) {
			$original = self::findByRef($actorId, (string) $data['reverts_ref']);
			if ($original !== null) {
				$data['reverts_entry'] = (int) $original['id'];
				ksort($data);
			}
		}

		$id = Recorder::record(self::KIND, self::EVENTS[ (string) $data['status'] ], 'ok', $objectType, $objectId, $data, $actorId);
		if ($id <= 0) {
			return new WP_Error('ab_ledger_write_failed', __('The ledger did not store the entry; nothing was recorded. Try again.', 'tomatio'), ['status' => 500]);
		}

		$row = Repository::entry($id);

		return self::answer($row ?? ['id' => $id, 'object_type' => $objectType, 'object_id' => $objectId], false, $data);
	}

	/**
	 * The checked, trimmed fields to keep, or why the input is refused.
	 *
	 * @param array<string, mixed> $input
	 * @return array<string, string|int>|WP_Error
	 */
	public static function validate(array $input) {
		$out = [];

		$system = isset($input['system']) && is_string($input['system']) ? strtolower(trim($input['system'])) : '';
		if (preg_match('/^[a-z0-9][a-z0-9._-]{0,39}$/', $system) !== 1) {
			return self::invalid(__('system must be a short lower-case name such as wordpress.', 'tomatio'));
		}
		$out['system'] = $system;

		foreach (self::LIMITS as $key => $max) {
			if (! isset($input[$key]) || $input[$key] === '') {
				continue;
			}
			if (! is_string($input[$key]) && ! is_int($input[$key])) {
				/* translators: %s: an input field name */
				return self::invalid(sprintf(__('%s must be text.', 'tomatio'), $key));
			}
			$value = trim((string) $input[$key]);
			if ($value === '') {
				continue;
			}
			if (mb_strlen($value) > $max) {
				/* translators: 1: an input field name, 2: its longest length */
				return self::invalid(sprintf(__('%1$s is longer than %2$d characters.', 'tomatio'), $key, $max));
			}
			$out[$key] = $value;
		}

		foreach (['site', 'object_type', 'object_id', 'summary', 'approved_by'] as $required) {
			if (! isset($out[$required])) {
				/* translators: %s: an input field name */
				return self::invalid(sprintf(__('%s is required.', 'tomatio'), $required));
			}
		}

		if (isset($out['approved_by_id']) && str_contains($out['approved_by_id'], '@')) {
			return self::invalid(__('approved_by_id must not be an email address. Send a stable id your app makes, such as a salted hash of it.', 'tomatio'));
		}

		$status = isset($input['status']) && is_string($input['status']) && trim($input['status']) !== '' ? strtolower(trim($input['status'])) : 'approved';
		if (! isset(self::EVENTS[ $status ])) {
			return self::invalid(__('status must be approved, rejected or reverted.', 'tomatio'));
		}
		$out['status'] = $status;
		if (isset($out['reverts_ref']) && $status !== 'reverted') {
			return self::invalid(__('reverts_ref is only for a change with status reverted.', 'tomatio'));
		}

		if (isset($input['hash_recipe']) && $input['hash_recipe'] !== '') {
			$recipe = is_string($input['hash_recipe']) ? strtolower(trim($input['hash_recipe'])) : '';
			if (preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/', $recipe) !== 1) {
				return self::invalid(__('hash_recipe must be a short lower-case name such as respira-v1.', 'tomatio'));
			}
			$out['hash_recipe'] = $recipe;
		}

		foreach (['before_sha256', 'after_sha256'] as $key) {
			if (! isset($input[$key]) || $input[$key] === '') {
				continue;
			}
			$hash = is_string($input[$key]) ? strtolower(trim($input[$key])) : '';
			if (preg_match('/^[0-9a-f]{64}$/', $hash) !== 1) {
				/* translators: %s: an input field name */
				return self::invalid(sprintf(__('%s must be a SHA-256 hash: 64 hexadecimal characters.', 'tomatio'), $key));
			}
			$out[$key] = $hash;
		}

		$approvedAt = isset($input['approved_at']) && is_string($input['approved_at']) ? trim($input['approved_at']) : '';
		if ($approvedAt !== '') {
			$time = strtotime($approvedAt);
			if ($time === false) {
				return self::invalid(__('approved_at must be a date-time, such as 2026-12-07T10:30:00Z.', 'tomatio'));
			}
			$out['approved_at'] = gmdate('Y-m-d\TH:i:s\Z', $time);
		} else {
			$out['approved_at'] = gmdate('Y-m-d\TH:i:s\Z');
		}

		ksort($out);

		return $out;
	}

	/**
	 * The entry this agent recorded with this external_ref, if any.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function findByRef(int $actorId, string $ref): ?array {
		global $wpdb;

		$encoded = json_encode($ref, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		if (! is_string($encoded)) {
			return null;
		}

		$table = Repository::entries();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the ledger's own table; values are prepared.
		$id = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE event IN (%s, %s, %s) AND actor_id = %d AND data LIKE %s ORDER BY id ASC LIMIT 1", self::EVENT, self::EVENT_REJECTED, self::EVENT_REVERTED, $actorId, '%' . $wpdb->esc_like('"external_ref":' . $encoded) . '%'));

		return $id === null ? null : Repository::entry((int) $id);
	}

	/**
	 * @param array<string, mixed>       $row  an ab_ledger row
	 * @param array<string, string|int>|null $data what was recorded, for the say line
	 * @return array<string, mixed>
	 */
	private static function answer(array $row, bool $replayed, ?array $data = null): array {
		$id       = (int) ($row['id'] ?? 0);
		$objectId = (string) ($row['object_id'] ?? '');
		$what     = $data !== null ? sprintf('%s %s', $data['object_type'], $data['object_id']) : $objectId;
		$status   = $data !== null ? (string) $data['status'] : self::statusOf((string) ($row['event'] ?? ''));
		$verbs    = [
			'approved' => __('approved by', 'tomatio'),
			'rejected' => __('rejected by', 'tomatio'),
			'reverted' => __('reverted by', 'tomatio'),
		];

		$say = $replayed
			/* translators: 1: ledger entry id, 2: what changed */
			? sprintf(__('Ledger: already recorded as entry %1$d (%2$s); nothing new written.', 'tomatio'), $id, $what)
			/* translators: 1: ledger entry id, 2: what changed, 3: "approved by", "rejected by" or "reverted by", 4: who decided */
			: sprintf(__('Ledger: entry %1$d records %2$s, %3$s %4$s. It is sealed and timestamped within minutes.', 'tomatio'), $id, $what, $verbs[ $status ] ?? $verbs['approved'], (string) ($data['approved_by'] ?? ''));

		return [
			'entry_id'    => $id,
			'replayed'    => $replayed,
			'recorded_at' => isset($row['ts']) ? (string) $row['ts'] : '',
			'object_type' => (string) ($row['object_type'] ?? ''),
			'object_id'   => $objectId,
			'status'      => $status,
			'url'         => self::entryUrl($id),
			/* translators: %d: ledger entry id */
			'next'        => sprintf(__('ledger-proof-get with entry_id %d gives the proof once it is sealed.', 'tomatio'), $id),
			'say'         => $say,
		];
	}

	/** The status an external event records. */
	public static function statusOf(string $event): string {
		$status = array_search($event, self::EVENTS, true);

		return is_string($status) ? $status : 'approved';
	}

	/**
	 * Where a person opens the entry in the brain: My ledger, on that entry.
	 * It shows the entry to the people it is by or for and to those who may
	 * read the brain's audit records; anyone else sees that it is not theirs.
	 */
	public static function entryUrl(int $id): string {
		return add_query_arg(['page' => Screen::SLUG, 'entry' => $id], admin_url('admin.php'));
	}

	private static function invalid(string $message): WP_Error {
		return new WP_Error('ab_invalid_input', $message, ['status' => 422]);
	}

	private static function clip(string $value, int $max): string {
		return mb_strlen($value) > $max ? mb_substr($value, 0, $max) : $value;
	}
}
