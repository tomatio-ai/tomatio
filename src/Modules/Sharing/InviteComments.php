<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Sharing;

use AgentBrain\Modules\Artifacts\Design;
use AgentBrain\Modules\Comments\CommentService;

/**
 * #1367: GET|POST https://{share address}/share/{artifactId}/{token}/comments
 *
 * The comments of the one artifact an invitee with "view and comment" was
 * invited to: the open threads, and a form to add one. Reached from
 * ShareRoute only, after the link, the invitee session and the invite
 * itself were checked; anyone else (a member's viewer token, a "view"
 * invitee, no session) gets the uniform 404. The session cookie is
 * HttpOnly, SameSite=Lax and scoped to this link's path, so another site
 * cannot post here in the invitee's name.
 *
 * New comments are stored like every other comment (ART-28), with the
 * invitee's address as their author (CommentService::addFromInvitee), so
 * the owner and their agents read them with comment-list.
 */
final class InviteComments {

	public const PATH = 'comments';

	/** The ticket exchange's "where to go next" parameter. */
	public const NEXT_PARAM = 'ab_next';

	public const MAX_BODY = 5000;

	/**
	 * @return array{artifact_id:int,token:string}|null
	 */
	public static function parsePath( string $uri ): ?array {
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );

		return preg_match( '#^/share/(\d+)/([^/]+)/' . self::PATH . '/?$#', $path, $m ) === 1
			? [ 'artifact_id' => (int) $m[1], 'token' => rawurldecode( $m[2] ) ]
			: null;
	}

	/**
	 * @param array{artifact_id:int,token:string} $route
	 * @param array<string, mixed>                $invite The live invite row.
	 * @return array{status:int,headers:array<string,string>,body:string}
	 */
	public static function respond( array $route, array $invite, string $method, ?string $body ): array {
		$method = strtoupper( $method );
		if ( $invite['role'] !== ArtifactInvites::ROLE_COMMENT || ! in_array( $method, [ 'GET', 'HEAD', 'POST' ], true ) ) {
			return ShareRoute::notFound();
		}

		$artifactId = $route['artifact_id'];
		$self       = '/share/' . $artifactId . '/' . rawurlencode( $route['token'] ) . '/' . self::PATH;
		$error      = '';

		if ( $method === 'POST' ) {
			$fields = [];
			wp_parse_str( (string) ( $body ?? self::input() ), $fields );
			$text = isset( $fields['body'] ) && is_string( $fields['body'] ) ? trim( sanitize_textarea_field( $fields['body'] ) ) : '';
			if ( $text === '' ) {
				$error = __( 'Write a comment first.', 'tomatio' );
			} elseif ( mb_strlen( $text ) > self::MAX_BODY ) {
				/* translators: %d: the most characters a comment may have. */
				$error = sprintf( __( 'A comment can be at most %d characters.', 'tomatio' ), self::MAX_BODY );
			} else {
				$stored = ( new CommentService() )->addFromInvitee( $artifactId, (int) $invite['id'], (string) $invite['email'], $text );
				if ( ! is_wp_error( $stored ) ) {
					return [
						'status'  => 303,
						'headers' => [ 'Location' => $self ] + self::headers(),
						'body'    => '',
					];
				}
				$error = $stored->get_error_message();
			}
		}

		return [
			'status'  => $error !== '' ? 400 : 200,
			'headers' => self::headers(),
			'body'    => self::page( $artifactId, $route['token'], $self, $error ),
		];
	}

	private static function page( int $artifactId, string $token, string $self, string $error ): string {
		$threads = ( new CommentService() )->threadsForInvitee( $artifactId );
		$list    = '';
		foreach ( $threads as $thread ) {
			$list .= '<li class="ab-comment">' . self::entry( $thread );
			if ( $thread['replies'] !== [] ) {
				$list .= '<ul>';
				foreach ( $thread['replies'] as $reply ) {
					$list .= '<li class="ab-comment">' . self::entry( $reply ) . '</li>';
				}
				$list .= '</ul>';
			}
			$list .= '</li>';
		}

		$title = InviteMail::title( $artifactId );
		$back  = '/share/' . $artifactId . '/' . rawurlencode( $token ) . '/';

		return '<!doctype html><html lang="en"><head><meta charset="utf-8">'
			. '<meta name="robots" content="noindex, nofollow"><meta name="referrer" content="no-referrer">'
			. '<meta name="viewport" content="width=device-width, initial-scale=1">'
			/* translators: %s: the page's title. */
			. '<title>' . esc_html( sprintf( __( 'Comments: %s', 'tomatio' ), $title ) ) . '</title>'
			. Design::faviconTags() . Design::styleTag()
			. '</head><body><main class="ab-page">' . Design::brandLine()
			/* translators: %s: the page's title. */
			. '<h1>' . esc_html( sprintf( __( 'Comments: %s', 'tomatio' ), $title ) ) . '</h1>'
			. '<p><a href="' . esc_attr( $back ) . '">' . esc_html__( 'Back to the page', 'tomatio' ) . '</a></p>'
			. ( $list !== '' ? '<ul class="ab-comments">' . $list . '</ul>' : '<p>' . esc_html__( 'No comments yet.', 'tomatio' ) . '</p>' )
			. ( $error !== '' ? '<p class="ab-status ab-status--error" role="alert">' . esc_html( $error ) . '</p>' : '' )
			. '<form method="post" action="' . esc_attr( $self ) . '">'
			. '<p><label for="ab-invite-comment">' . esc_html__( 'Add a comment', 'tomatio' ) . '</label><br>'
			. '<textarea id="ab-invite-comment" name="body" rows="5" maxlength="' . self::MAX_BODY . '" required></textarea></p>'
			. '<p><button type="submit" class="ab-button">' . esc_html__( 'Post comment', 'tomatio' ) . '</button></p>'
			. '</form></main></body></html>';
	}

	/**
	 * @param array<string, mixed> $entry
	 */
	private static function entry( array $entry ): string {
		$at = strtotime( (string) $entry['created'] );

		return '<p class="ab-meta">' . esc_html( (string) $entry['author'] ) . ( $at ? ' · ' . esc_html( wp_date( 'j F Y H:i', $at ) ) : '' ) . '</p>'
			. '<p>' . nl2br( esc_html( (string) $entry['body'] ) ) . '</p>';
	}

	/**
	 * @return array<string, string>
	 */
	private static function headers(): array {
		return [
			'Content-Type'            => 'text/html; charset=utf-8',
			'X-Robots-Tag'            => 'noindex, nofollow',
			'Referrer-Policy'         => 'no-referrer',
			'Cache-Control'           => 'private, no-store',
			'Pragma'                  => 'no-cache',
			'X-Frame-Options'         => 'DENY',
			'X-Content-Type-Options'  => 'nosniff',
			'Content-Security-Policy' => \AgentBrain\Modules\Admin\DesignSystem::withFontHosts( "default-src 'none'; img-src data: https:; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'" ),
		];
	}

	private static function input(): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- php://input, read-only.
		$raw = file_get_contents( 'php://input' );

		return is_string( $raw ) ? $raw : '';
	}
}
