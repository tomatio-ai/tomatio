<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Projects;

use AgentBrain\Modules\DataStore\TioDayDefault;
use AgentBrain\Modules\Identity\Scopes;

/**
 * #1278: every scope is private (one person's) or shared.
 *
 * The brain already marks a person's own scope with the term meta
 * `ab_personal_scope` (TioDayDefault::SCOPE_META, the person's user id):
 * TíoDay, Share expertise and the voice profile read it. A scope kind is
 * that mark, so no data moves: a scope with an owner is private, every
 * other scope is shared, and existing scopes keep their access exactly.
 */
final class ScopeKind {

	public const PRIVATE = 'private';
	public const SHARED  = 'shared';

	public static function of(int $scopeId): string {
		return self::owner($scopeId) > 0 ? self::PRIVATE : self::SHARED;
	}

	/** The person a private scope belongs to; 0 for a shared scope. */
	public static function owner(int $scopeId): int {
		if ($scopeId <= 0 || ! function_exists('get_term_meta')) {
			return 0;
		}
		$owner = get_term_meta($scopeId, TioDayDefault::SCOPE_META, true);

		return is_scalar($owner) && ctype_digit((string) $owner) ? (int) $owner : 0;
	}

	/** Mark a scope as $ownerId's own. False when the scope does not exist. */
	public static function markPrivate(int $scopeId, int $ownerId): bool {
		if ($ownerId <= 0 || ! self::exists($scopeId)) {
			return false;
		}

		return update_term_meta($scopeId, TioDayDefault::SCOPE_META, (string) $ownerId) !== false || self::owner($scopeId) === $ownerId;
	}

	/** Mark a scope as shared. */
	public static function markShared(int $scopeId): bool {
		if (! self::exists($scopeId)) {
			return false;
		}
		delete_term_meta($scopeId, TioDayDefault::SCOPE_META);

		return true;
	}

	public static function exists(int $scopeId): bool {
		if ($scopeId <= 0 || ! function_exists('get_term')) {
			return false;
		}
		$term = get_term($scopeId, Scopes::TAXONOMY);

		return $term instanceof \WP_Term;
	}
}
