<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Ledger;

use AgentBrain\Core\AuthorizedBy;
use AgentBrain\Core\ClientContext;
use AgentBrain\Core\Hooks;

/**
 * #1262: turns writes into ledger entries. Three sources, so a write is
 * caught whichever way it was made:
 *
 *  - ability   every successful, non-read-only TomaTío ability call
 *              (`wp_after_execute_ability`): who, on whose behalf, which
 *              MCP client, which ability, and the arguments it was given
 *              (long strings as their hash, Canonical::reduce()).
 *  - content   every saved or deleted TomaTío post (sections, artifacts,
 *              knowledge, procedures, comments, hand-offs), however it was
 *              saved: an ability, wp-admin, a review page. Records the
 *              status and SHA-256 of the title and content, not the
 *              content itself; the revision holds that.
 *  - event     every `tomatio/audit` event other than ability calls (they
 *              are the first source) and reads: scope and grant changes,
 *              review settings, agent switches, backups.
 *
 * Recording is on unless the option `ab_ledger_enabled` is '0' or the
 * filter `tomatio/ledger_enabled` says false. It never blocks a write: a
 * failed insert goes to the PHP error log and the
 * `tomatio/ledger_write_failed` action.
 */
final class Recorder {

	public const OPTION_ENABLED = 'ab_ledger_enabled';

	public const POST_TYPES = ['ab_artifact', 'ab_artifact_section', 'ab_knowledge', 'ab_procedure', 'ab_comment', 'ab_handoff'];

	/** Audit events left out: ability calls come from their own hook; the rest are reads or noise. */
	public const SKIPPED_AUDIT_EVENTS = ['ability.invoked', 'agent_view.search', 'audit.malformed_event'];

	public static function register(): void {
		add_action('wp_after_execute_ability', [self::class, 'onAbility'], 20, 4);
		add_action('wp_after_insert_post', [self::class, 'onPostSaved'], 20, 4);
		add_action('deleted_post', [self::class, 'onPostDeleted'], 20, 2);
		add_action('tomatio/audit', [self::class, 'onAudit'], 20, 1);
	}

	public static function enabled(): bool {
		$option = function_exists('get_option') ? get_option(self::OPTION_ENABLED, '1') : '1';

		return (bool) Hooks::filter('ledger_enabled', (string) $option !== '0');
	}

	/**
	 * @param mixed $input
	 * @param mixed $result
	 * @param mixed $ability
	 */
	public static function onAbility(string $abilityName, $input, $result, $ability): void {
		if (! str_starts_with($abilityName, 'agent-brain/') && ! str_starts_with($abilityName, 'tomatio/')) {
			return;
		}
		if (self::isReadOnly($ability)) {
			return;
		}

		$canonical = str_starts_with($abilityName, 'tomatio/') ? 'agent-brain/' . substr($abilityName, strlen('tomatio/')) : $abilityName;

		// #1443: ledger-change-log writes its own entry; recording the call too would say it twice.
		if ($canonical === \AgentBrain\Modules\Mcp\AbilityNames::LEDGER_CHANGE_LOG) {
			return;
		}

		[$refType, $refId] = self::abilityRef($canonical, $input, $result);

		self::record('ability', $canonical, 'ok', 'ability', $canonical, [
			'ability' => $canonical,
			'input'   => self::redact(Canonical::reduce($input)),
		], null, $refType, $refId);
	}

	/**
	 * @param mixed $post
	 * @param mixed $postBefore
	 */
	public static function onPostSaved(int $postId, $post, bool $update, $postBefore): void {
		if (! $post instanceof \WP_Post || ! in_array($post->post_type, self::postTypes(), true)) {
			return;
		}
		if ($post->post_status === 'auto-draft' || (function_exists('wp_is_post_autosave') && wp_is_post_autosave($postId))) {
			return;
		}

		$before = $postBefore instanceof \WP_Post ? $postBefore->post_status : null;
		$event  = ! $update ? 'post.created' : ($before !== null && $before !== $post->post_status ? 'post.status_changed' : 'post.updated');

		self::record('content', $event, 'ok', $post->post_type, (string) $postId, [
			'post_id'        => $postId,
			'post_type'      => $post->post_type,
			'status'         => $post->post_status,
			'status_before'  => $before,
			'author'         => (int) $post->post_author,
			'title_sha256'   => hash('sha256', (string) $post->post_title),
			'content_sha256' => hash('sha256', (string) $post->post_content),
			'modified_gmt'   => (string) $post->post_modified_gmt,
			'revision_id'    => self::latestRevision($postId),
		], null, 'post', $postId);
	}

	/**
	 * @param mixed $post
	 */
	public static function onPostDeleted(int $postId, $post): void {
		if (! $post instanceof \WP_Post || ! in_array($post->post_type, self::postTypes(), true)) {
			return;
		}

		self::record('content', 'post.deleted', 'ok', $post->post_type, (string) $postId, [
			'post_id'   => $postId,
			'post_type' => $post->post_type,
			'status'    => $post->post_status,
		]);
	}

	/**
	 * @param mixed $event
	 */
	public static function onAudit($event): void {
		if (! is_array($event) || ! is_string($event['event'] ?? null)) {
			return;
		}

		$name = $event['event'];
		if (in_array($name, self::skippedAuditEvents(), true)) {
			return;
		}

		self::record(
			'event',
			$name,
			is_string($event['status'] ?? null) ? $event['status'] : 'ok',
			is_string($event['object_type'] ?? null) ? $event['object_type'] : '',
			isset($event['object_id']) && is_scalar($event['object_id']) ? (string) $event['object_id'] : '',
			[
				'meta'      => Canonical::reduce($event['meta'] ?? null),
				'args_hash' => is_string($event['args_hash'] ?? null) ? $event['args_hash'] : null,
			],
			is_int($event['actor_id'] ?? null) ? $event['actor_id'] : null
		);
	}

	/**
	 * Appends one entry. Returns its id, or 0 when recording is off or the
	 * insert failed.
	 *
	 * @param mixed $data
	 */
	public static function record(string $kind, string $event, string $status, string $objectType, string $objectId, $data, ?int $actorId = null, ?string $refType = null, ?int $refId = null): int {
		if (! self::enabled()) {
			return 0;
		}

		[$iso, $db] = self::now();
		$client     = ClientContext::current();

		$actor  = $actorId ?? (function_exists('get_current_user_id') ? (int) get_current_user_id() : 0);
		$header = [
			'v'           => Hashing::VERSION,
			'ts'          => $iso,
			'ts_db'       => $db,
			'kind'        => $kind,
			'event'       => self::clip($event, 191),
			'status'      => self::clip($status, 16),
			'actor'       => $actor,
			'via'         => AuthorizedBy::id(),
			'client'      => $client !== null ? self::clip($client, 191) : null,
			'object_type' => self::clip($objectType, 64),
			'object_id'   => self::clip($objectId, 191),
		];

		// #1264: an agent's own address (QAID FQDN), so the entry names the
		// agent beyond this brain's user ids. Only when it has one.
		$fqdn = $actor > 0 && function_exists('get_user_meta') ? get_user_meta($actor, \AgentBrain\Modules\AgentId\AgentMeta::FQDN, true) : '';
		if (is_string($fqdn) && $fqdn !== '') {
			$header['actor_fqdn'] = self::clip($fqdn, 255);
		}

		$salt        = Hashing::newSalt();
		$dataJson    = Canonical::encode($data);
		$contentHash = Hashing::content($salt, $data);
		$leafHash    = Hashing::leaf(Repository::hashedHeader($header), $contentHash);

		$id = Repository::insertEntry($header, $salt, $dataJson, $contentHash, $leafHash, $refType, $refId);
		if ($id === 0) {
			global $wpdb;
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the ledger refused the write; this is the only place left to say so.
			error_log(sprintf('[tomatio] ledger entry not stored: %s (%s)', $event, (string) ($wpdb->last_error ?? '')));
			Hooks::action('ledger_write_failed', $kind, $event);
		}

		return $id;
	}

	/**
	 * @return array{0:string, 1:string} ISO 8601 with milliseconds, and the DATETIME(3) form
	 */
	public static function now(?float $microtime = null): array {
		$t       = $microtime ?? microtime(true);
		$seconds = (int) floor($t);
		$millis  = (int) floor(($t - $seconds) * 1000);

		return [
			gmdate('Y-m-d\TH:i:s', $seconds) . sprintf('.%03dZ', $millis),
			gmdate('Y-m-d H:i:s', $seconds) . sprintf('.%03d', $millis),
		];
	}

	/**
	 * What an ability call was about, so Forget can erase its arguments
	 * once that memory row or post is erased: the row memory-write made,
	 * else the section, artifact or knowledge entry its input names.
	 *
	 * @param mixed $input
	 * @param mixed $result
	 * @return array{0:?string, 1:?int}
	 */
	public static function abilityRef(string $ability, $input, $result): array {
		if ($ability === 'agent-brain/memory-write' && is_array($result) && is_int($result['id'] ?? null)) {
			return ['memory', $result['id']];
		}

		if (is_array($input)) {
			foreach (['section_id', 'artifact_id', 'knowledge_id', 'post_id'] as $key) {
				if (is_int($input[$key] ?? null) && $input[$key] > 0) {
					return ['post', $input[$key]];
				}
			}
		}

		return [null, null];
	}

	/**
	 * @param mixed $ability
	 */
	private static function isReadOnly($ability): bool {
		if (! is_object($ability) || ! method_exists($ability, 'get_meta')) {
			return false;
		}

		$meta        = $ability->get_meta();
		$annotations = is_array($meta['annotations'] ?? null) ? $meta['annotations'] : [];

		return ($annotations['readonly'] ?? false) === true;
	}

	private static function latestRevision(int $postId): ?int {
		if (! function_exists('wp_get_post_revisions')) {
			return null;
		}

		$revisions = wp_get_post_revisions($postId, ['posts_per_page' => 1]);
		$first     = reset($revisions);

		return $first instanceof \WP_Post ? (int) $first->ID : null;
	}

	/**
	 * @return array<int, string>
	 */
	private static function postTypes(): array {
		$types = Hooks::filter('ledger_post_types', self::POST_TYPES);

		return is_array($types) ? array_values(array_filter($types, 'is_string')) : self::POST_TYPES;
	}

	/**
	 * @return array<int, string>
	 */
	private static function skippedAuditEvents(): array {
		$skip = Hooks::filter('ledger_skipped_audit_events', self::SKIPPED_AUDIT_EVENTS);

		return is_array($skip) ? array_values(array_filter($skip, 'is_string')) : self::SKIPPED_AUDIT_EVENTS;
	}

	/**
	 * Secrets never go into the ledger, not even salted: a value under a
	 * key that names one (password, secret, token, api_key) is replaced by
	 * its SHA-256, like a long string.
	 *
	 * @param mixed $value
	 * @return mixed
	 */
	public static function redact($value) {
		if (! is_array($value)) {
			return $value;
		}

		foreach ($value as $key => $item) {
			if (is_string($key) && preg_match('/(^|_)(pass(word)?|secret|token|api_?key)$/i', $key) === 1 && is_scalar($item)) {
				$value[$key] = [Canonical::DIGEST_KEY => ['sha256' => hash('sha256', (string) $item), 'bytes' => strlen((string) $item)]];
				continue;
			}
			$value[$key] = self::redact($item);
		}

		return $value;
	}

	private static function clip(string $value, int $max): string {
		return function_exists('mb_substr') ? mb_substr($value, 0, $max) : substr($value, 0, $max);
	}
}
