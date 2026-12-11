<?php

declare(strict_types=1);

namespace AgentBrain\Modules\AgentInbox;

use AgentBrain\Core\Db;
use AgentBrain\Modules\AgentId\TaskTakers;
use AgentBrain\Modules\Audit\Repository;
use AgentBrain\Modules\DataStore\TioDayIds;

/**
 * B58 (vision task A5): what TíoDay may say about an agent that takes
 * tasks, from recorded facts only.
 *
 * A read-only feed, `agents`, for the TíoDay page (tomatio/store_feed,
 * like DayTimeline and DayNow). Per agent: when it last did anything on
 * this brain (the newest audit entry it is the actor of), whether it has
 * a notice address, when a notice was last accepted, and whether the
 * address is failing. The page turns that into "last checked in 2 h ago"
 * and flags a task given to an agent that has not been seen for
 * QUIET_DAYS. It never says "online" or "watching": the brain cannot see
 * that, only when the agent last came by.
 *
 * Nothing is stored and nothing secret is read: Wake::summary() and
 * Wake::state() never open the address's key. A viewer who is not signed
 * in gets nothing, so a public share link shows none of it.
 */
final class DayAgents {

	public const COLLECTION = 'agents';

	/** Days without a sign of life after which a task given to the agent is flagged. */
	public const QUIET_DAYS = 3;

	public static function register(): void {
		add_filter( 'tomatio/store_feed', [ self::class, 'feed' ], 10, 4 );
	}

	/**
	 * tomatio/store_feed: a TíoDay's `agents`.
	 *
	 * @param mixed $docs
	 * @return mixed
	 */
	public static function feed( $docs, int $artifactId, string $collection, int $viewerId ) {
		if ( $collection !== self::COLLECTION || ! TioDayIds::isTioDay( $artifactId ) ) {
			return $docs;
		}

		return self::docs( $viewerId );
	}

	/**
	 * One document per agent that takes tasks. Its value: {name (the page
	 * matches it to the agents it already lists), seen (ISO, '' when never), quiet_days (whole days since, -1 when never),
	 * quiet (not seen for QUIET_DAYS, or never), notice: none|ok|failing|
	 * unsent, notice_at (ISO of the last notice it accepted, '' when none)}.
	 *
	 * @return list<array{key: string, value: array<string, mixed>}>
	 */
	public static function docs( int $viewerId, ?int $now = null ): array {
		if ( $viewerId <= 0 ) {
			return [];
		}
		$agents = TaskTakers::all();
		if ( $agents === [] ) {
			return [];
		}
		$now  = $now ?? time();
		$ids  = array_map( static fn ( \WP_User $user ): int => (int) $user->ID, $agents );
		$seen = self::lastSeen( $ids );
		$iso  = static fn ( int $at ): string => $at > 0 ? gmdate( 'Y-m-d\TH:i:s\Z', $at ) : '';

		$docs = [];
		foreach ( $ids as $id ) {
			$at    = $seen[ $id ] ?? 0;
			$days  = $at > 0 ? (int) floor( max( 0, $now - $at ) / DAY_IN_SECONDS ) : -1;
			$state = Wake::state( $id );
			if ( Wake::summary( $id ) === null ) {
				$notice = 'none';
			} elseif ( $state['last_at'] === 0 ) {
				$notice = 'unsent';
			} else {
				$notice = $state['failures'] > 0 ? 'failing' : 'ok';
			}

			$docs[] = [
				'key'   => 'a' . $id,
				'value' => [
					'name'       => TaskTakers::nameOf( $id ),
					'seen'       => $iso( $at ),
					'quiet_days' => $days,
					'quiet'      => $days < 0 || $days >= self::QUIET_DAYS,
					'notice'     => $notice,
					'notice_at'  => $iso( $state['last_ok'] ),
				],
			];
		}

		return $docs;
	}

	/**
	 * When each agent last did anything: the newest audit entry it is the
	 * actor of, as Unix time.
	 *
	 * @param int[] $agentIds
	 * @return array<int, int>
	 */
	public static function lastSeen( array $agentIds ): array {
		if ( $agentIds === [] ) {
			return [];
		}
		$in   = implode( ',', array_fill( 0, count( $agentIds ), '%d' ) );
		$rows = Db::getResults( 'SELECT actor_id, MAX(ts) AS last_ts FROM ' . Repository::tableName() . " WHERE actor_id IN ({$in}) GROUP BY actor_id", $agentIds );

		$map = [];
		foreach ( $rows as $row ) {
			$at = strtotime( (string) $row['last_ts'] . ' UTC' );
			if ( $at !== false ) {
				$map[ (int) $row['actor_id'] ] = $at;
			}
		}

		return $map;
	}
}
