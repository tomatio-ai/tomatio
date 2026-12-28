<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Review;

use AgentBrain\Core\AuthorizedBy;
use AgentBrain\Core\Hooks;
use AgentBrain\Modules\AgentId\AgentMeta;
use AgentBrain\Modules\OAuth\RoleSwitching;

/**
 * #1168: who stood behind an item waiting for review when it was created.
 * A memory row carries "via" (the person whose connection wrote it); a
 * handoff or review-item post has no such column, so the same person is
 * stamped on the post as meta at creation. Author-is-not-reviewer
 * (ReviewAbilities) reads it, so an item created on a connection cannot be
 * decided on that connection after it switches agents, even when the item
 * has no source memories.
 */
final class CreatorStamp {

	public const META = 'ab_created_via';

	/**
	 * Append-only list of every person ever stamped on the item (#1189).
	 * META names the latest author for display and routing; this keeps the
	 * earlier ones, so a re-assemble by someone else cannot free the first
	 * person to decide text they started. One meta row per person.
	 */
	public const HISTORY = 'ab_created_via_history';

	/**
	 * Append-only agent lineage (#1188): one row per write by an agent that
	 * has a parent (a proxy agent's child), added next to the person stamp
	 * and never in place of it. Each row is the writing agent, its parent at
	 * that moment, the OAuth connection (an opaque hash of user, client and
	 * token family, empty on a key or application-password write) and, for an
	 * agent that joined with a registration key, that key's id and who issued
	 * it. The proxy review path reads it; the person rules (META, HISTORY,
	 * #1168) never do.
	 *
	 * The connection and key columns are not read here: this module asks the
	 * `tomatio/created_lineage_context` filter (CONTEXT_FILTER), which the
	 * Identity module answers, so Review holds no import of Identity or of the
	 * OAuth bearer for the lineage (#1189).
	 */
	public const LINEAGE = 'ab_created_lineage';

	/**
	 * Filter name (under the `tomatio/` prefix) that fills the lineage row's
	 * connection and key: `(array{family:string, key:int, key_issuer:int} $context, int $writerId, int $parentId, int $postId)`.
	 * Only those three fields are read back; the agent and its parent are
	 * always the stamp's own. With nothing hooked they stay empty.
	 */
	public const CONTEXT_FILTER = 'created_lineage_context';

	/**
	 * Keeps the stamp out of reach of the custom-fields box and REST meta
	 * (#1168): author-is-not-reviewer trusts it, so a person who can edit the
	 * post must not be able to move it. update_post_meta() in stamp() checks
	 * no capability, so the stamp still writes.
	 */
	public static function register(): void {
		add_filter('is_protected_meta', [self::class, 'protect'], 10, 2);
		add_action('init', [self::class, 'registerMeta'], 21);
	}

	/**
	 * @param bool   $protected Whether the key is already protected.
	 * @param string $key       The meta key.
	 */
	public static function protect($protected, $key): bool {
		return $key === self::META || $key === self::HISTORY || $key === self::LINEAGE ? true : (bool) $protected;
	}

	/** Registered for every post type, never in REST, never writable through map_meta_cap. */
	public static function registerMeta(): void {
		register_meta('post', self::META, [
			'type'          => 'integer',
			'single'        => true,
			'show_in_rest'  => false,
			'auth_callback' => static fn (): bool => false,
		]);
		register_meta('post', self::HISTORY, [
			'type'          => 'integer',
			'single'        => false,
			'show_in_rest'  => false,
			'auth_callback' => static fn (): bool => false,
		]);
		register_meta('post', self::LINEAGE, [
			'type'          => 'object',
			'single'        => false,
			'show_in_rest'  => false,
			'auth_callback' => static fn (): bool => false,
		]);
	}

	/**
	 * The person behind the current connection: the role-switching person,
	 * else the person whose writes are routed, else the person an agent token
	 * is authorized by. 0 when the request is nobody's connection (an agent's
	 * own token, a cron job).
	 */
	public static function currentPerson(): int {
		if (RoleSwitching::person() > 0) {
			return RoleSwitching::person();
		}

		return RoleSwitching::writer() > 0 ? RoleSwitching::writer() : AuthorizedBy::id();
	}

	/**
	 * Stamps the current person on $postId, replacing an earlier stamp: a
	 * later assemble by someone else rewrites the text, so the stamp follows
	 * the new author. A no-op when there is no person (an agent's own token,
	 * cron), which keeps the existing stamp: a request with nobody behind it
	 * never clears one.
	 */
	public static function stamp(int $postId): void {
		// Separate from the person stamp: it runs when nobody is behind the
		// request too (a child on its own token), and never touches META or HISTORY.
		self::recordLineage($postId);

		$person = self::currentPerson();
		if ($postId > 0 && $person > 0) {
			update_post_meta($postId, self::META, $person);
			if (! in_array($person, array_map('intval', (array) get_post_meta($postId, self::HISTORY, false)), true)) {
				add_post_meta($postId, self::HISTORY, $person);
			}
		}
	}

	/**
	 * Everyone ever stamped on $postId, the latest included. An item
	 * stamped before the history existed reports its single stamp.
	 *
	 * @return int[]
	 */
	public static function history(int $postId): array {
		$people = array_map('intval', (array) get_post_meta($postId, self::HISTORY, false));
		$latest = self::of($postId);
		if ($latest > 0) {
			$people[] = $latest;
		}

		return array_values(array_unique(array_filter($people, static fn (int $id): bool => $id > 0)));
	}

	/**
	 * Appends a lineage row for the agent writing now, when it has a parent.
	 * The writer is the account the request runs as (the agent a tool runs as,
	 * also under act-as). Nothing is written for a person, an agent with no
	 * parent or a cron request, and the same row is never added twice.
	 */
	private static function recordLineage(int $postId): void {
		$writer = (int) get_current_user_id();
		$parent = AgentMeta::parentOf($writer);
		if ($postId <= 0 || $writer <= 0 || $parent <= 0) {
			return;
		}

		$context = Hooks::filter(self::CONTEXT_FILTER, ['family' => '', 'key' => 0, 'key_issuer' => 0], $writer, $parent, $postId);
		$context = is_array($context) ? $context : [];
		$row     = [
			'agent'      => $writer,
			'parent'     => $parent,
			'family'     => (string) ($context['family'] ?? ''),
			'key'        => (int) ($context['key'] ?? 0),
			'key_issuer' => (int) ($context['key_issuer'] ?? 0),
		];

		foreach (self::lineage($postId) as $existing) {
			if ($existing === $row) {
				return;
			}
		}

		add_post_meta($postId, self::LINEAGE, $row);
	}

	/**
	 * Every agent write recorded on $postId, oldest first. Empty for an item
	 * no agent with a parent wrote, and for one made before lineage existed.
	 *
	 * @return array<int, array{agent:int, parent:int, family:string, key:int, key_issuer:int}>
	 */
	public static function lineage(int $postId): array {
		$rows = [];
		foreach ((array) get_post_meta($postId, self::LINEAGE, false) as $row) {
			if (! is_array($row) || (int) ($row['agent'] ?? 0) <= 0) {
				continue;
			}
			$rows[] = [
				'agent'      => (int) $row['agent'],
				'parent'     => (int) ($row['parent'] ?? 0),
				'family'     => (string) ($row['family'] ?? ''),
				'key'        => (int) ($row['key'] ?? 0),
				'key_issuer' => (int) ($row['key_issuer'] ?? 0),
			];
		}

		return $rows;
	}

	/** The person stamped on $postId, or 0. */
	public static function of(int $postId): int {
		return (int) get_post_meta($postId, self::META, true);
	}
}
