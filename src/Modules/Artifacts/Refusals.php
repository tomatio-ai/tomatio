<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Artifacts;

use AgentBrain\Modules\Identity\UserRef;

/**
 * Refusals that say who may act and who the caller is (#302). A bare "You
 * do not have permission to do this." left an agent guessing; these name the
 * lead or owner, the caller, and the way forward. Same code and status as
 * before (ab_forbidden, 403), so callers that branch on them are unchanged.
 */
final class Refusals {

	/**
	 * Only the artifact's lead or a curator may change its outline or sections.
	 *
	 * #1249: the lead is named only to a caller who may read the artifact.
	 * For anyone else, and for an id that is no artifact, the refusal is the
	 * same words and the same data, so it neither confirms that an artifact
	 * exists nor names its lead.
	 */
	public static function notLead( int $actorId, int $artifactId ): \WP_Error {
		if ( ! self::mayLearnLead( $actorId, $artifactId ) ) {
			return new \WP_Error(
				'ab_forbidden',
				sprintf(
					/* translators: 1: artifact id, 2: the caller. */
					__( 'You cannot do this to artifact %1$d: it does not exist, or you cannot read it. You are %2$s. Ask a curator.', 'tomatio' ),
					$artifactId,
					UserRef::describe( $actorId )
				),
				[
					'status'      => 403,
					'artifact_id' => $artifactId,
					'actor_id'    => $actorId,
				]
			);
		}

		$leadId = (int) get_post_meta( $artifactId, Cpts::META_LEAD_AGENT, true );

		return new \WP_Error(
			'ab_forbidden',
			sprintf(
				/* translators: 1: artifact id, 2: the lead, 3: the caller. */
				__( 'Only artifact %1$d\'s lead or a curator can do this. Its lead is %2$s; you are %3$s. Act as the lead, or ask a curator.', 'tomatio' ),
				$artifactId,
				UserRef::describe( $leadId ),
				UserRef::describe( $actorId )
			),
			[
				'status'      => 403,
				'artifact_id' => $artifactId,
				'lead_id'     => $leadId,
				'actor_id'    => $actorId,
			]
		);
	}

	/** Whether the caller may read an artifact that exists (the same audience as artifact-status). */
	private static function mayLearnLead( int $actorId, int $artifactId ): bool {
		if ( $actorId <= 0 || $artifactId <= 0 ) {
			return false;
		}

		$post = get_post( $artifactId );

		return $post instanceof \WP_Post && $post->post_type === Cpts::ARTIFACT_POST_TYPE && user_can( $actorId, 'read_post', $artifactId );
	}

	/** Only the section's owner (or a curator) may claim, edit or submit it. */
	public static function notOwner( int $actorId, int $sectionId ): \WP_Error {
		$ownerId = (int) get_post_meta( $sectionId, Cpts::META_SECTION_OWNER, true );

		return new \WP_Error(
			'ab_forbidden',
			sprintf(
				/* translators: 1: section id, 2: the owner, 3: the caller. */
				__( 'Only the owner of section %1$d or a curator can do this. Its owner is %2$s; you are %3$s. Act as the owner, or ask the artifact\'s lead to reassign it (section-assign).', 'tomatio' ),
				$sectionId,
				UserRef::describe( $ownerId ),
				UserRef::describe( $actorId )
			),
			[
				'status'     => 403,
				'section_id' => $sectionId,
				'owner_id'   => $ownerId,
				'actor_id'   => $actorId,
			]
		);
	}

	/** With agent creation on, an agent may only create an artifact it leads itself. */
	public static function notSelfLead( int $actorId, int $leadId ): \WP_Error {
		return new \WP_Error(
			'ab_forbidden',
			sprintf(
				/* translators: 1: the requested lead, 2: the caller. */
				__( 'An agent can only create an artifact with itself as lead. You asked for %1$s; you are %2$s. Use your own login as lead_agent_id, or ask a curator.', 'tomatio' ),
				UserRef::describe( $leadId ),
				UserRef::describe( $actorId )
			),
			[
				'status'   => 403,
				'lead_id'  => $leadId,
				'actor_id' => $actorId,
			]
		);
	}
}
