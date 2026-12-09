<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Projects;

use AgentBrain\Core\Db;
use AgentBrain\Modules\AgentId\AgentMeta;
use AgentBrain\Modules\DataStore\TioDayDefault;
use AgentBrain\Modules\Identity\Capabilities;
use AgentBrain\Modules\Identity\Scopes;

/**
 * #1278: every scope is private (one person's) or shared.
 *
 * The brain already marks a person's own scope with the term meta
 * `ab_personal_scope` (TioDayDefault::SCOPE_META, the person's user id):
 * TíoDay, Share expertise and the voice profile read it. A scope kind is
 * that mark, so no data moves: a scope with an owner is private, every
 * other scope is shared, and existing scopes keep their access exactly.
 *
 * #1305: the mark came in with 1.11.1, so a person's own scope made before
 * it, or by scope-create or the Scopes screen without saying so, carries
 * none. Nothing here guesses a scope's kind: an administrator marks it
 * (the projects upgrade's --private, repair-private's --scopes, the
 * Projects and Scopes screens). soleHolder() and nameHint() only point at
 * scopes worth checking: on a brain with one person every scope is held
 * by that person alone, team scopes included.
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

	/** A scope name that suggests it is someone's own: a hint for the screens and dry runs, never acted on. */
	public const PRIVATE_WORDS = '/(?<![\p{L}\p{N}])(private|personal|privad[oa]s?|priv[ée]e?s?|privat|pers[öo]nlich)(?![\p{L}\p{N}])/iu';

	public static function nameHint(string $name): bool {
		return preg_match(self::PRIVATE_WORDS, $name) === 1;
	}

	/**
	 * #1305: the one person who, with their own agents, is all that holds
	 * a scope (see soleOwner()); 0 when more people do or nobody does. A
	 * hint for an administrator to check, never a decision: the team scope
	 * of a brain with one person passes too.
	 *
	 * @param array{readers:array<int, int[]>, writers:array<int, int[]>, held:array<int, array{read:int[], write:int[]}>, people:array<int, true>, issuer:array<int, int>}|null $grants From grants(), to read them once for many scopes.
	 */
	public static function soleHolder(int $scopeId, ?array $grants = null): int {
		$grants ??= self::grants();

		return self::soleOwner($grants['readers'][ $scopeId ] ?? [], $grants['writers'][ $scopeId ] ?? [], $grants);
	}

	/**
	 * Pure core of soleHolder(), free of WordPress for unit tests: the one
	 * person among the scope's holders, who must read it. Every other
	 * holder must be an agent that person issued, or an agent with no
	 * living issuer that holds no scope the person does not (only that
	 * person could connect as it). 0 otherwise.
	 *
	 * @param int[] $readers
	 * @param int[] $writers
	 * @param array{held:array<int, array{read:int[], write:int[]}>, people:array<int, true>, issuer:array<int, int>} $brain
	 */
	public static function soleOwner(array $readers, array $writers, array $brain): int {
		$readers = array_values(array_unique(array_map('intval', $readers)));
		$writers = array_values(array_unique(array_map('intval', $writers)));
		$people  = $brain['people'];
		$holders = array_values(array_unique(array_merge($readers, $writers)));
		$persons = array_values(array_filter($holders, static fn (int $id): bool => isset($people[ $id ])));
		if (count($persons) !== 1 || ! in_array($persons[0], $readers, true)) {
			return 0;
		}
		$owner = $persons[0];
		$own   = $brain['held'][ $owner ] ?? [ 'read' => [], 'write' => [] ];
		foreach ($holders as $id) {
			if ($id === $owner) {
				continue;
			}
			$issuer = (int) ($brain['issuer'][ $id ] ?? 0);
			if ($issuer === $owner) {
				continue;
			}
			if ($issuer > 0 && $issuer !== $id && isset($people[ $issuer ])) {
				return 0; // Another person's agent.
			}
			$held = $brain['held'][ $id ] ?? [ 'read' => [], 'write' => [] ];
			if (array_diff($held['read'], $own['read']) !== [] || array_diff($held['write'], $own['write']) !== []) {
				return 0;
			}
		}

		return $owner;
	}

	/**
	 * Every grant on the brain, read once: each scope's readers and
	 * writers, the scopes each account holds, the people (every account
	 * that is not an agent) and who issued each agent.
	 *
	 * @return array{readers:array<int, int[]>, writers:array<int, int[]>, held:array<int, array{read:int[], write:int[]}>, people:array<int, true>, issuer:array<int, int>}
	 */
	public static function grants(): array {
		global $wpdb;
		$out = [ 'readers' => [], 'writers' => [], 'held' => [], 'people' => [], 'issuer' => [] ];
		if (! isset($wpdb->usermeta)) {
			return $out;
		}
		foreach ([ 'read' => Scopes::META_READ_SCOPES, 'write' => Scopes::META_WRITE_SCOPES ] as $list => $key) {
			foreach (Db::getResults("SELECT user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key = %s", [ $key ]) as $row) {
				$userId = (int) $row['user_id'];
				$value  = maybe_unserialize($row['meta_value']);
				foreach (is_array($value) ? $value : [] as $scopeId) {
					if (! is_int($scopeId) && ! (is_string($scopeId) && ctype_digit($scopeId))) {
						continue;
					}
					$out['held'][ $userId ][ $list ][]                          = (int) $scopeId;
					$out[ $list === 'read' ? 'readers' : 'writers' ][ (int) $scopeId ][] = $userId;
				}
			}
		}
		foreach ($out['held'] as $userId => $held) {
			$out['held'][ $userId ] = [ 'read' => $held['read'] ?? [], 'write' => $held['write'] ?? [] ];
		}
		foreach (Db::getResults("SELECT user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key = %s", [ AgentMeta::ISSUED_BY ]) as $row) {
			$out['issuer'][ (int) $row['user_id'] ] = (int) $row['meta_value'];
		}
		$agents = array_flip(array_map('intval', get_users([ 'role' => Capabilities::ROLE_AGENT, 'fields' => 'ID', 'number' => -1 ])));
		foreach (array_map('intval', get_users([ 'fields' => 'ID', 'number' => -1 ])) as $userId) {
			if (! isset($agents[ $userId ])) {
				$out['people'][ $userId ] = true;
			}
		}

		return $out;
	}

	public static function exists(int $scopeId): bool {
		if ($scopeId <= 0 || ! function_exists('get_term')) {
			return false;
		}
		$term = get_term($scopeId, Scopes::TAXONOMY);

		return $term instanceof \WP_Term;
	}
}
