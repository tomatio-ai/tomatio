<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Sharing;

use AgentBrain\Modules\Artifacts\Cpts;

/**
 * #1367: the "Access" panel on the artifact screen, under "Share links":
 * invite people by email (view, or view and comment, with an optional
 * expiry), and the list of who is invited, when they last opened it, with
 * Re-send, Remove and, for an invite held for the scope owner (decision
 * 2), Approve. Like the share-links panel it sits inside the post form,
 * so its buttons are plain buttons driving fetch() calls to admin-post.php
 * (assets/invite-panel.js). Each call answers with the list again.
 */
final class InvitesPanel {

	public const ACTION        = 'ab_artifact_invite';
	public const SCRIPT_HANDLE = 'tomatio-invite-panel';
	public const OPS           = [ 'invite', 'resend', 'remove', 'approve' ];

	public static function register(): void {
		add_action( 'admin_enqueue_scripts', [ self::class, 'enqueue' ] );
		add_action( 'admin_post_' . self::ACTION, [ self::class, 'handle' ] );
	}

	public static function renderPanel( \WP_Post $post ): void {
		$artifactId = (int) $post->ID;
		$actorId    = get_current_user_id();
		if ( ! ArtifactInvites::canManage( $actorId, $artifactId ) ) {
			return;
		}

		echo '<div class="postbox ab-invite-box"><div class="postbox-header"><h2 class="hndle">' . esc_html__( 'Access', 'tomatio' ) . '</h2></div><div class="inside">';
		echo '<div id="ab-invite-panel" data-artifact-id="' . esc_attr( (string) $artifactId ) . '">';
		echo '<p class="description">' . esc_html__( 'Invite people to this page only, by email. They get a link and open it with a one-time code sent to the same address: no password, no account, and nothing else in the brain. Someone who already has an account here signs in as usual.', 'tomatio' ) . '</p>';
		if ( ArtifactInvites::approverFor( $actorId, $artifactId ) > 0 ) {
			echo '<p class="description"><strong>' . esc_html__( 'This page is in a private scope: your invites wait until the scope\'s owner approves them.', 'tomatio' ) . '</strong></p>';
		}
		echo '<div id="ab-invite-list">' . self::listHtml( $artifactId, $actorId ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built and escaped in listHtml().
		echo '<div id="ab-invite-result" role="status" aria-live="polite" tabindex="-1"></div>';
		echo '<p><label for="ab-invite-emails">' . esc_html__( 'Email addresses (one per line, or separated by commas)', 'tomatio' ) . '</label><br />';
		echo '<textarea id="ab-invite-emails" rows="3" class="large-text"></textarea></p>';
		echo '<p><label for="ab-invite-role">' . esc_html__( 'They can', 'tomatio' ) . '</label> <select id="ab-invite-role">';
		echo '<option value="' . esc_attr( ArtifactInvites::ROLE_VIEW ) . '">' . esc_html__( 'View', 'tomatio' ) . '</option>';
		echo '<option value="' . esc_attr( ArtifactInvites::ROLE_COMMENT ) . '">' . esc_html__( 'View and comment', 'tomatio' ) . '</option>';
		echo '</select> <label for="ab-invite-expires">' . esc_html__( 'Until (optional)', 'tomatio' ) . '</label> <input type="date" id="ab-invite-expires" /> ';
		echo '<button type="button" class="button button-primary" id="ab-invite-send">' . esc_html__( 'Invite', 'tomatio' ) . '</button></p>';
		echo '</div></div></div>';
	}

	public static function enqueue( string $hook ): void {
		if ( ! in_array( $hook, [ 'post.php', 'post-new.php' ], true ) || ! defined( 'AGENT_BRAIN_PLUGIN_FILE' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$post   = get_post();
		if ( ! $screen || $screen->post_type !== Cpts::ARTIFACT_POST_TYPE || ! $post instanceof \WP_Post || ! ArtifactInvites::canManage( get_current_user_id(), (int) $post->ID ) ) {
			return;
		}

		wp_enqueue_script( self::SCRIPT_HANDLE, plugins_url( 'assets/invite-panel.js', AGENT_BRAIN_PLUGIN_FILE ), [], \AgentBrain\Core\AssetVersion::of( 'assets/invite-panel.js' ), true );
		wp_add_inline_script(
			self::SCRIPT_HANDLE,
			'window.tomatioInvites = ' . wp_json_encode(
				[
					'endpoint'   => admin_url( 'admin-post.php' ),
					'action'     => self::ACTION,
					'artifactId' => (int) $post->ID,
					'nonce'      => wp_create_nonce( self::ACTION . (int) $post->ID ),
					'failed'     => __( 'Request failed.', 'tomatio' ),
				]
			) . ';',
			'before'
		);
	}

	/**
	 * Escaped HTML of the Access list.
	 */
	public static function listHtml( int $artifactId, int $actorId ): string {
		$invites = ArtifactInvites::listFor( $actorId, $artifactId );
		if ( $invites instanceof \WP_Error ) {
			return '';
		}
		if ( $invites === [] ) {
			return '<p>' . esc_html__( 'Nobody is invited yet.', 'tomatio' ) . '</p>';
		}

		$html = '<table class="widefat striped"><caption class="screen-reader-text">' . esc_html__( 'People invited to this page', 'tomatio' ) . '</caption><thead><tr>'
			. '<th scope="col">' . esc_html__( 'Email', 'tomatio' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Can', 'tomatio' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Status', 'tomatio' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Last opened', 'tomatio' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Until', 'tomatio' ) . '</th>'
			. '<th scope="col"><span class="screen-reader-text">' . esc_html__( 'Actions', 'tomatio' ) . '</span></th>'
			. '</tr></thead><tbody>';
		foreach ( $invites as $invite ) {
			$id      = (int) $invite['id'];
			$email   = (string) $invite['email'];
			$status  = self::statusLabel( (string) $invite['status'] ) . ( $invite['account'] ? ' ' . __( '(has an account)', 'tomatio' ) : '' );
			$actions = [];
			if ( $invite['status'] === ArtifactInvites::STATUS_HELD ) {
				$actions[] = self::button( 'approve', $id, __( 'Approve and send', 'tomatio' ), $email );
			}
			if ( $invite['status'] === ArtifactInvites::STATUS_ACTIVE ) {
				$actions[] = self::button( 'resend', $id, __( 'Re-send', 'tomatio' ), $email );
			}
			$actions[] = self::button( 'remove', $id, __( 'Remove', 'tomatio' ), $email );

			$html .= '<tr><td>' . esc_html( $email ) . '</td>'
				. '<td>' . esc_html( $invite['role'] === ArtifactInvites::ROLE_COMMENT ? __( 'View and comment', 'tomatio' ) : __( 'View', 'tomatio' ) ) . '</td>'
				. '<td>' . esc_html( $status ) . '</td>'
				. '<td>' . esc_html( $invite['last_opened_at'] !== null ? $invite['last_opened_at'] . ' UTC' : __( 'Not yet', 'tomatio' ) ) . '</td>'
				. '<td>' . esc_html( $invite['expires_at'] !== null ? $invite['expires_at'] . ' UTC' : __( 'No end', 'tomatio' ) ) . '</td>'
				. '<td>' . implode( ' | ', $actions ) . '</td></tr>';
		}

		return $html . '</tbody></table>';
	}

	private static function statusLabel( string $status ): string {
		switch ( $status ) {
			case ArtifactInvites::STATUS_ACTIVE:
				return __( 'Invited', 'tomatio' );
			case ArtifactInvites::STATUS_HELD:
				return __( 'Waiting for the scope owner', 'tomatio' );
			case 'expired':
				return __( 'Ran out', 'tomatio' );
			default:
				return $status;
		}
	}

	private static function button( string $op, int $id, string $label, string $email ): string {
		/* translators: 1: an action (Remove, Re-send), 2: an email address. */
		$aria = sprintf( __( '%1$s: %2$s', 'tomatio' ), $label, $email );

		return '<button type="button" class="button-link ab-invite-op" data-op="' . esc_attr( $op ) . '" data-invite-id="' . esc_attr( (string) $id ) . '" aria-label="' . esc_attr( $aria ) . '">' . esc_html( $label ) . '</button>';
	}

	/**
	 * The response to one panel call, for tests and handle().
	 *
	 * @param array<string, string> $fields
	 * @return array{status:int, body:array<string, mixed>}
	 */
	public static function payload( int $artifactId, int $actorId, string $nonce, string $op, array $fields ): array {
		if ( ! ArtifactInvites::canManage( $actorId, $artifactId ) || ! wp_verify_nonce( $nonce, self::ACTION . $artifactId ) || ! in_array( $op, self::OPS, true ) ) {
			return [ 'status' => 403, 'body' => [ 'message' => __( 'You do not have permission to do this.', 'tomatio' ) ] ];
		}

		$inviteId = (int) ( $fields['invite_id'] ?? 0 );
		if ( $op !== 'invite' ) {
			$row = ArtifactInvites::find( $inviteId );
			if ( $row === null || (int) $row['artifact_id'] !== $artifactId ) {
				return [ 'status' => 404, 'body' => [ 'message' => __( 'That invite is not on this page.', 'tomatio' ) ] ];
			}
		}

		switch ( $op ) {
			case 'invite':
				$emails = preg_split( '/[\s,;]+/', (string) ( $fields['emails'] ?? '' ) ) ?: [];
				$result = ArtifactInvites::invite( $actorId, $artifactId, $emails, (string) ( $fields['role'] ?? ArtifactInvites::ROLE_VIEW ), (string) ( $fields['expires'] ?? '' ) );
				break;
			case 'resend':
				$result = ArtifactInvites::resend( $actorId, $inviteId );
				break;
			case 'approve':
				$result = ArtifactInvites::approve( $actorId, $inviteId );
				break;
			default:
				$result = ArtifactInvites::remove( $actorId, $inviteId );
		}

		if ( $result instanceof \WP_Error ) {
			$data = $result->get_error_data();

			return [ 'status' => is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 400, 'body' => [ 'message' => $result->get_error_message() ] ];
		}

		$message = __( 'Done.', 'tomatio' );
		if ( $op === 'invite' ) {
			$skipped = array_column( $result['skipped'], 'email' );
			/* translators: %d: how many people were invited. */
			$message = sprintf( _n( '%d person invited.', '%d people invited.', count( $result['invited'] ), 'tomatio' ), count( $result['invited'] ) );
			if ( $skipped !== [] ) {
				/* translators: %s: email addresses, comma separated. */
				$message .= ' ' . sprintf( __( 'Not invited (not an email address): %s', 'tomatio' ), implode( ', ', $skipped ) );
			}
		}

		return [ 'status' => 200, 'body' => [ 'message' => $message, 'html' => self::listHtml( $artifactId, $actorId ) ] ];
	}

	public static function handle(): void {
		$fields = [];
		foreach ( [ 'artifact_id', 'nonce', 'op', 'invite_id', 'role', 'expires' ] as $key ) {
			$fields[ $key ] = isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( (string) $_POST[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in payload().
		}
		$fields['emails'] = isset( $_POST['emails'] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST['emails'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in payload().

		$payload = self::payload( (int) $fields['artifact_id'], get_current_user_id(), $fields['nonce'], $fields['op'], $fields );
		nocache_headers();
		wp_send_json( $payload['body'], $payload['status'] );
	}
}
