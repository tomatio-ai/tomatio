<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Sharing;

/**
 * #1367: the two emails of an artifact invite, plain text, sent with
 * wp_mail() so they go through the brain's mail relay (#902) like every
 * other mail the brain sends. Neither carries a code and a link together:
 * the invite has the link, the code comes only when asked for.
 */
final class InviteMail {

	/**
	 * The invite itself.
	 *
	 * @param array<string, mixed> $row
	 */
	public static function invite( array $row, string $url, int $actorId ): bool {
		$title   = self::title( (int) $row['artifact_id'] );
		$inviter = self::name( $actorId > 0 ? $actorId : (int) $row['invited_by'] );
		$brain   = self::brain();

		/* translators: 1: who invited, 2: the page's title. */
		$subject = sprintf( __( '%1$s shared "%2$s" with you', 'tomatio' ), $inviter, $title );

		$lines   = [];
		/* translators: 1: who invited, 2: the page's title, 3: the brain's name. */
		$lines[] = sprintf( __( '%1$s invited you to "%2$s" on %3$s.', 'tomatio' ), $inviter, $title, $brain );
		$lines[] = $row['role'] === ArtifactInvites::ROLE_COMMENT
			? __( 'You can read it and leave comments.', 'tomatio' )
			: __( 'You can read it.', 'tomatio' );
		$lines[] = '';
		$lines[] = __( 'Open it here:', 'tomatio' );
		$lines[] = $url;
		$lines[] = '';
		$lines[] = (int) $row['user_id'] > 0
			? __( 'You already have an account on this brain: sign in as usual.', 'tomatio' )
			: __( 'No password needed: the page sends a one-time code to this address.', 'tomatio' );
		if ( $row['expires_at'] !== null ) {
			$at = strtotime( (string) $row['expires_at'] . ' UTC' );
			/* translators: %s: a date. */
			$lines[] = sprintf( __( 'The invite works until %s.', 'tomatio' ), $at ? wp_date( 'j F Y', $at ) : (string) $row['expires_at'] );
		}
		$lines[] = '';
		$lines[] = __( 'The invite is for you only. If you did not expect it, you can ignore this email.', 'tomatio' );

		return (bool) wp_mail( (string) $row['email'], $subject, implode( "\n", $lines ) );
	}

	/**
	 * A one-time code.
	 *
	 * @param array<string, mixed> $row
	 */
	public static function code( array $row, string $code ): bool {
		$title = self::title( (int) $row['artifact_id'] );
		/* translators: %s: the one-time code. */
		$subject = sprintf( __( 'Your code: %s', 'tomatio' ), $code );
		$minutes = (int) ( ArtifactInvites::CODE_TTL / 60 );
		$lines   = [
			/* translators: 1: the one-time code, 2: the page's title. */
			sprintf( __( 'Your code to open "%2$s" is %1$s.', 'tomatio' ), $code, $title ),
			/* translators: %d: minutes. */
			sprintf( __( 'It works once, for %d minutes.', 'tomatio' ), $minutes ),
			'',
			__( 'If you did not ask for it, you can ignore this email. Never give the code to anyone.', 'tomatio' ),
		];

		return (bool) wp_mail( (string) $row['email'], $subject, implode( "\n", $lines ) );
	}

	public static function title( int $artifactId ): string {
		$post  = get_post( $artifactId );
		$title = $post instanceof \WP_Post ? trim( wp_strip_all_tags( (string) $post->post_title, true ) ) : '';

		return $title !== '' ? $title : __( 'a page', 'tomatio' );
	}

	public static function name( int $userId ): string {
		$user = $userId > 0 ? get_userdata( $userId ) : false;

		return $user instanceof \WP_User && $user->display_name !== '' ? (string) $user->display_name : __( 'Someone', 'tomatio' );
	}

	public static function brain(): string {
		$name = trim( wp_strip_all_tags( (string) get_bloginfo( 'name' ) ) );

		return $name !== '' ? $name : (string) wp_parse_url( home_url(), PHP_URL_HOST );
	}
}
