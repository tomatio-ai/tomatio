<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Review;

use AgentBrain\Core\AuthorizedBy;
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
		return $key === self::META || $key === self::HISTORY ? true : (bool) $protected;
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

	/** The person stamped on $postId, or 0. */
	public static function of(int $postId): int {
		return (int) get_post_meta($postId, self::META, true);
	}
}
