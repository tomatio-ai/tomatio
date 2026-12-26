<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Identity;

use AgentBrain\Core\AuthorizedBy;
use AgentBrain\Modules\Projects\Visibility;

/**
 * #1451: a scope an agent creates while working for a person goes to that
 * person too, read and write.
 *
 * An AI connected as a person writes as one of their agents, and the
 * person may switch only into an agent whose scopes they hold all of
 * (#1022). When an agent made a scope and only the agent got it, the
 * person's AI could no longer save anything: every agent of theirs now
 * held a scope they lacked. The person asked for that scope through their
 * AI, so it is theirs as well.
 *
 * Only for a scope the agent CREATES. A curator granting an existing scope
 * to an agent is not copied to its person: that keeps the #1022 guard on
 * what a person may read through their agent.
 *
 * The persons: the one behind this request (AuthorizedBy, a person, not
 * an agent) and the person the agent works for (it was issued by them).
 */
final class CreatedScopes {

	/** Audit event for each person given a scope this way. */
	public const EVENT = 'scope.shared_with_person';

	/**
	 * Give $scopeId (read and write) to the persons behind $agentId.
	 * Nothing for a person creating a scope themselves.
	 *
	 * @return int[] The persons who got it.
	 */
	public static function shareWithPerson( int $agentId, int $scopeId ): array {
		if ( $agentId <= 0 || $scopeId <= 0 || ! self::isAgent( $agentId ) ) {
			return [];
		}

		$persons = [];
		foreach ( [ AuthorizedBy::id(), Visibility::personBehind( $agentId ) ] as $candidate ) {
			$candidate = (int) $candidate;
			if ( $candidate > 0 && $candidate !== $agentId && ! self::isAgent( $candidate ) && get_userdata( $candidate ) instanceof \WP_User ) {
				$persons[ $candidate ] = true;
			}
		}

		$scopes = new Scopes();
		$given  = [];
		foreach ( array_keys( $persons ) as $person ) {
			$read  = $scopes->canRead( $person, $scopeId ) || $scopes->grantBySystem( $person, 'read', $scopeId );
			$write = $scopes->canWrite( $person, $scopeId ) || $scopes->grantBySystem( $person, 'write', $scopeId );
			if ( $read && $write ) {
				$given[] = $person;
				\AgentBrain\Core\Hooks::action(
					'audit',
					[
						'actor_id'    => $agentId,
						'event'       => self::EVENT,
						'status'      => 'ok',
						'object_type' => Scopes::TAXONOMY,
						'object_id'   => (string) $scopeId,
						'meta'        => [ 'person' => $person ],
					]
				);
			}
		}

		return $given;
	}

	private static function isAgent( int $userId ): bool {
		$user = get_userdata( $userId );

		return $user instanceof \WP_User && in_array( Capabilities::ROLE_AGENT, (array) $user->roles, true );
	}
}
