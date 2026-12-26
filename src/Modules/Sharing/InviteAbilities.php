<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Sharing;

use AgentBrain\Modules\Mcp\AbilityNames;
use AgentBrain\Modules\Mcp\Module as McpModule;
use WP_Error;

/**
 * #1367: invite people to one artifact by email over MCP, so an AI can do
 * it for the owner when the owner asks: artifact-invite-create (invite or
 * send again), artifact-invite-list (the Access list), artifact-invite-
 * remove. Same rules as the Access panel (ArtifactInvites::canManage);
 * on a role-switching connection the person behind it counts too.
 */
final class InviteAbilities {

	public static function register(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		$invite = [
			'type'       => 'object',
			'properties' => [
				'id'             => [ 'type' => 'integer' ],
				'email'          => [ 'type' => 'string' ],
				'role'           => [ 'type' => 'string' ],
				'status'         => [ 'type' => 'string' ],
				'account'        => [ 'type' => 'boolean' ],
				'expires_at'     => [ 'type' => [ 'string', 'null' ] ],
				'last_opened_at' => [ 'type' => [ 'string', 'null' ] ],
				'open_count'     => [ 'type' => 'integer' ],
			],
		];

		AbilityNames::registerOnce(
			AbilityNames::ARTIFACT_INVITE_CREATE,
			[
				'label'               => __( 'Invite people to an artifact by email', 'tomatio' ),
				'description'         => __( 'Invite people to ONE artifact (a section document or an HTML page) by email, for the owner, only when the owner asked you to: it sends real email. Each address gets a link; they open it with a one-time code sent to the same address (no account, no password) and reach this artifact only, nothing else in the brain. role: view (default) or comment (view and comment). expires: optional date (YYYY-MM-DD, UTC). An address that already has an account on the brain gets access through that account and signs in as usual. An address already invited gets its role and expiry updated and the email again, with a new link. On an artifact in a private scope, only the scope\'s owner (or their agents) sends invites at once; anyone else\'s wait for the owner\'s approval (status held). For the artifact\'s lead, the person behind it, curators and managers.', 'tomatio' ),
				'category'            => McpModule::CATEGORY,
				'input_schema'        => [
					'type'       => 'object',
					'properties' => [
						'artifact_id' => [ 'type' => 'integer', 'minimum' => 1 ],
						'emails'      => [
							'type'        => [ 'array', 'string' ],
							'items'       => [ 'type' => 'string' ],
							'description' => sprintf( /* translators: %d: the most addresses per call. */ __( 'The addresses to invite, at most %d.', 'tomatio' ), ArtifactInvites::MAX_BATCH ),
						],
						'role'        => [ 'type' => 'string', 'enum' => ArtifactInvites::ROLES, 'default' => ArtifactInvites::ROLE_VIEW ],
						'expires'     => [ 'type' => 'string', 'description' => 'Optional last day, YYYY-MM-DD (UTC). Empty for no end.' ],
					],
					'required'   => [ 'artifact_id', 'emails' ],
				],
				'output_schema'       => [
					'type'       => 'object',
					'properties' => [
						'invited' => [ 'type' => 'array', 'items' => $invite ],
						'skipped' => [ 'type' => 'array' ],
					],
					'required'   => [ 'invited', 'skipped' ],
				],
				'permission_callback' => static fn ( $input ): bool => self::can( $input ),
				'execute_callback'    => static function ( $input ) {
					$input  = is_array( $input ) ? $input : [];
					$emails = $input['emails'] ?? [];
					$emails = is_string( $emails ) ? ( preg_split( '/[\s,;]+/', $emails ) ?: [] ) : ( is_array( $emails ) ? array_map( 'strval', $emails ) : [] );

					return ShareAbilities::withLimiter(
						static fn () => ArtifactInvites::invite(
							self::actor( (int) ( $input['artifact_id'] ?? 0 ) ),
							(int) ( $input['artifact_id'] ?? 0 ),
							$emails,
							(string) ( $input['role'] ?? ArtifactInvites::ROLE_VIEW ),
							isset( $input['expires'] ) ? (string) $input['expires'] : null
						)
					);
				},
			]
		);

		AbilityNames::registerOnce(
			AbilityNames::ARTIFACT_INVITE_LIST,
			[
				'label'               => __( 'List who is invited to an artifact', 'tomatio' ),
				'description'         => __( 'The Access list of one artifact: everyone invited by email, with role (view or comment), status (active, held for the scope owner, expired; removed with include_removed), whether the address has an account on the brain, when they last opened it and the expiry. Never a link or a code. For the artifact\'s lead, the person behind it, curators and managers.', 'tomatio' ),
				'category'            => McpModule::CATEGORY,
				'input_schema'        => [
					'type'       => 'object',
					'properties' => [
						'artifact_id'     => [ 'type' => 'integer', 'minimum' => 1 ],
						'include_removed' => [ 'type' => 'boolean', 'default' => false ],
					],
					'required'   => [ 'artifact_id' ],
				],
				'output_schema'       => [
					'type'       => 'object',
					'properties' => [
						'artifact_id' => [ 'type' => 'integer' ],
						'invites'     => [ 'type' => 'array', 'items' => $invite ],
					],
					'required'   => [ 'artifact_id', 'invites' ],
				],
				'permission_callback' => static fn ( $input ): bool => self::can( $input ),
				'execute_callback'    => static function ( $input ) {
					$input      = is_array( $input ) ? $input : [];
					$artifactId = (int) ( $input['artifact_id'] ?? 0 );
					$list       = ArtifactInvites::listFor( self::actor( $artifactId ), $artifactId, ! empty( $input['include_removed'] ) );

					return $list instanceof WP_Error ? $list : [ 'artifact_id' => $artifactId, 'invites' => $list ];
				},
			]
		);

		AbilityNames::registerOnce(
			AbilityNames::ARTIFACT_INVITE_REVOKE,
			[
				'label'               => __( 'Remove someone\'s invite to an artifact', 'tomatio' ),
				'description'         => __( 'Remove an invite (its id from artifact-invite-list): the person loses access at once, also in a page they have open. To invite them again, use artifact-invite-create. For the artifact\'s lead, the person behind it, curators and managers.', 'tomatio' ),
				'category'            => McpModule::CATEGORY,
				'input_schema'        => [
					'type'       => 'object',
					'properties' => [
						'artifact_id' => [ 'type' => 'integer', 'minimum' => 1 ],
						'invite_id'   => [ 'type' => 'integer', 'minimum' => 1 ],
					],
					'required'   => [ 'artifact_id', 'invite_id' ],
				],
				'output_schema'       => $invite,
				'permission_callback' => static fn ( $input ): bool => self::can( $input ),
				'execute_callback'    => static function ( $input ) {
					$input      = is_array( $input ) ? $input : [];
					$artifactId = (int) ( $input['artifact_id'] ?? 0 );
					$row        = ArtifactInvites::find( (int) ( $input['invite_id'] ?? 0 ) );
					if ( $row === null || (int) $row['artifact_id'] !== $artifactId ) {
						return new WP_Error( 'ab_not_found', __( 'That invite is not on this artifact.', 'tomatio' ), [ 'status' => 404 ] );
					}

					return ShareAbilities::withLimiter( static fn () => ArtifactInvites::remove( self::actor( $artifactId ), (int) $row['id'] ) );
				},
			]
		);
	}

	/**
	 * The connection's own user, or the person behind a role-switching
	 * connection (ArtifactSettings::decider()), whichever may manage the
	 * artifact; the connection's user otherwise (and then it is refused).
	 */
	private static function actor( int $artifactId ): int {
		foreach ( array_unique( [ ShareAbilities::actorId(), ArtifactSettings::decider() ] ) as $userId ) {
			if ( $userId > 0 && ArtifactInvites::canManage( $userId, $artifactId ) ) {
				return $userId;
			}
		}

		return ShareAbilities::actorId();
	}

	/**
	 * @param mixed $input
	 */
	private static function can( $input ): bool {
		if ( ! ShareAbilities::canUseMcp() ) {
			return false;
		}
		$artifactId = is_array( $input ) ? (int) ( $input['artifact_id'] ?? 0 ) : 0;
		if ( $artifactId <= 0 ) {
			// Discovery passes no artifact_id.
			foreach ( array_unique( [ ShareAbilities::actorId(), ArtifactSettings::decider() ] ) as $userId ) {
				if ( $userId > 0 && ShareLinks::canManageAny( $userId ) ) {
					return true;
				}
			}

			return false;
		}

		return ArtifactInvites::canManage( self::actor( $artifactId ), $artifactId );
	}
}
