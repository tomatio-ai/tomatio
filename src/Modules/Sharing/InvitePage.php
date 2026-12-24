<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Sharing;

use AgentBrain\Modules\Artifacts\Design;
use AgentBrain\Modules\Artifacts\Preview;

/**
 * #1367: https://{site}/invite/{token}, the address in an invite email.
 *
 * On this site's own host only (never the preview host). Signed out, it
 * needs no login (ShareRoute::allowPrivateRequest lets it through a
 * private brain's gate): the invitee has no account.
 *
 *  - GET: what was shared, by whom, for which address (masked), and a
 *    button to email a code. The code is sent on POST only, so a mail
 *    scanner that follows the link sends nothing.
 *  - POST step=send: email a one-time code (rate-limited, CodeLimits).
 *  - POST step=verify: check it. A correct code sends the browser to the
 *    invite's own share link with a single-use ticket (ab_ticket), where
 *    ShareRoute sets the invitee session. ab_next=comments goes to the
 *    comments page instead of the page.
 *
 * Decision 1: an invite whose address belongs to a brain account asks
 * for no code. Signed in as that account, the open is counted and the
 * browser goes to the members address; signed out, to sign-in first.
 */
final class InvitePage {

	public const PATH_PREFIX = '/invite/';

	public static function url( string $token ): string {
		return home_url( self::PATH_PREFIX . rawurlencode( $token ) );
	}

	public static function parsePath( string $uri ): ?string {
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );

		return preg_match( '#^/invite/([A-Za-z0-9_-]{22})/?$#', $path, $m ) === 1 ? $m[1] : null;
	}

	/** template_redirect entry (Sharing module, priority 1). */
	public static function serve(): void {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( (string) $_SERVER['REQUEST_URI'] ) ) : '';
		if ( self::parsePath( $uri ) === null ) {
			return;
		}
		$host   = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_HOST'] ) ) : '';
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) : 'GET';
		$post   = [];
		foreach ( [ 'step', 'code', 'next' ] as $field ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- a signed-out invitee; the code itself is the credential, rate-limited.
			if ( isset( $_POST[ $field ] ) && is_string( $_POST[ $field ] ) ) {
				$post[ $field ] = sanitize_text_field( wp_unslash( $_POST[ $field ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- as above.
			}
		}

		$response = self::handle( $host, $uri, $method, get_current_user_id(), $post, CodeLimits::currentIpHash() );
		if ( $response === null ) {
			return;
		}
		status_header( $response['status'] );
		if ( ! headers_sent() ) {
			nocache_headers();
			foreach ( $response['headers'] as $name => $value ) {
				header( $name . ': ' . $value, true );
			}
		}
		if ( strtoupper( $method ) !== 'HEAD' ) {
			echo $response['body']; // phpcs:ignore WordPress.Security.EscapeOutput -- built and escaped below.
		}
		exit;
	}

	/**
	 * Pure-ish handler for tests: null when the request is not an invite page.
	 *
	 * @param array<string, string> $post Sanitised POST fields.
	 * @return array{status:int,headers:array<string,string>,body:string}|null
	 */
	public static function handle( string $host, string $uri, string $method, int $actorId, array $post, string $ipHash, ?int $now = null ): ?array {
		$token = self::parsePath( $uri );
		if ( $token === null ) {
			return null;
		}
		$now    = $now ?? time();
		$method = strtoupper( $method );
		if ( ( $host !== '' && ! Preview::isSiteHost( $host ) ) || ! in_array( $method, [ 'GET', 'HEAD', 'POST' ], true ) ) {
			return ShareRoute::notFound();
		}

		$row = ArtifactInvites::findByToken( $token );
		if ( $row === null ) {
			return self::page( 404, __( 'This invite link does not work', 'tomatio' ), '<p>' . esc_html__( 'Check that you copied the whole link, or ask the person who invited you to send it again. A link stops working when a new one is sent.', 'tomatio' ) . '</p>' );
		}
		if ( ! ArtifactInvites::isOpen( $row, $now ) ) {
			return self::page( 410, __( 'This invite no longer works', 'tomatio' ), '<p>' . esc_html__( 'It was removed or it ran out. Ask the person who invited you for a new one.', 'tomatio' ) . '</p>' );
		}

		$here  = self::url( $token );
		$title = InviteMail::title( (int) $row['artifact_id'] );

		// Decision 1: the address belongs to an account on this brain.
		if ( (int) $row['user_id'] > 0 ) {
			if ( $actorId <= 0 ) {
				return self::redirect( SignInNote::url( wp_login_url( $here ) ) );
			}
			if ( $actorId !== (int) $row['user_id'] ) {
				return self::page( 403, __( 'This invite is for another account', 'tomatio' ), '<p>' . esc_html( sprintf( /* translators: %s: a masked email address. */ __( 'Sign out, then sign in as %s to open it.', 'tomatio' ), self::mask( (string) $row['email'] ) ) ) . '</p>' );
			}
			ArtifactInvites::openAsAccount( $row, $actorId, $now );

			return self::redirect( MembersAddress::url( (int) $row['artifact_id'] ) );
		}

		$step     = $method === 'POST' ? ( $post['step'] ?? '' ) : '';
		$comments = $row['role'] === ArtifactInvites::ROLE_COMMENT;

		if ( $step === 'send' ) {
			$sent = ArtifactInvites::sendCode( $row, $ipHash, $now );
			if ( is_wp_error( $sent ) ) {
				return self::start( $row, $title, $here, $sent->get_error_message(), (int) ( $sent->get_error_data()['status'] ?? 400 ) );
			}

			return self::codeForm( $row, $title, $here, $comments, '' );
		}

		if ( $step === 'verify' ) {
			$result = ArtifactInvites::verifyCode( $row, (string) ( $post['code'] ?? '' ), $ipHash, $now );
			if ( is_wp_error( $result ) ) {
				return self::codeForm( $row, $title, $here, $comments, $result->get_error_message(), (int) ( $result->get_error_data()['status'] ?? 403 ) );
			}
			$args = [ ShareTicket::QUERY_PARAM => $result['ticket'] ];
			if ( $comments && ( $post['next'] ?? '' ) === 'comments' ) {
				$args[ InviteComments::NEXT_PARAM ] = 'comments';
			}

			return self::redirect( add_query_arg( $args, $result['url'] ) );
		}

		return self::start( $row, $title, $here, '' );
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array{status:int,headers:array<string,string>,body:string}
	 */
	private static function start( array $row, string $title, string $here, string $error, int $status = 200 ): array {
		$body = '<p>' . esc_html( sprintf( /* translators: 1: who invited, 2: the brain's name. */ __( '%1$s invited you to read this page on %2$s.', 'tomatio' ), InviteMail::name( (int) $row['invited_by'] ), InviteMail::brain() ) ) . '</p>'
			. self::error( $error )
			. '<p>' . esc_html( sprintf( /* translators: %s: a masked email address. */ __( 'To open it, we send a one-time code to %s.', 'tomatio' ), self::mask( (string) $row['email'] ) ) ) . '</p>'
			. '<form method="post" action="' . esc_url( $here ) . '">'
			. '<input type="hidden" name="step" value="send">'
			. '<p><button type="submit" class="ab-button">' . esc_html__( 'Email me a code', 'tomatio' ) . '</button></p>'
			. '</form>';

		return self::page( $status, $title, $body );
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array{status:int,headers:array<string,string>,body:string}
	 */
	private static function codeForm( array $row, string $title, string $here, bool $comments, string $error, int $status = 200 ): array {
		$body = '<p>' . esc_html( sprintf( /* translators: %s: a masked email address. */ __( 'We sent a code to %s. It works for 10 minutes.', 'tomatio' ), self::mask( (string) $row['email'] ) ) ) . '</p>'
			. self::error( $error )
			. '<form method="post" action="' . esc_url( $here ) . '">'
			. '<input type="hidden" name="step" value="verify">'
			. '<p><label for="ab-invite-code">' . esc_html__( 'Code', 'tomatio' ) . '</label><br>'
			. '<input id="ab-invite-code" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]*" maxlength="8" required></p>'
			. '<p><button type="submit" class="ab-button" name="next" value="page">' . esc_html__( 'Open the page', 'tomatio' ) . '</button>'
			. ( $comments ? ' <button type="submit" class="ab-button" name="next" value="comments">' . esc_html__( 'Open the comments', 'tomatio' ) . '</button>' : '' )
			. '</p></form>'
			. '<form method="post" action="' . esc_url( $here ) . '"><input type="hidden" name="step" value="send">'
			. '<p><button type="submit" class="ab-link-button">' . esc_html__( 'Send a new code', 'tomatio' ) . '</button></p></form>';

		return self::page( $status, $title, $body );
	}

	private static function error( string $message ): string {
		return $message !== '' ? '<p class="ab-status ab-status--error" role="alert">' . esc_html( $message ) . '</p>' : '';
	}

	/** a***@example.com: enough to recognise, not enough to harvest. */
	public static function mask( string $email ): string {
		$at = strrpos( $email, '@' );
		if ( $at === false || $at < 1 ) {
			return '***';
		}

		return substr( $email, 0, 1 ) . str_repeat( '*', max( 3, min( 8, $at - 1 ) ) ) . substr( $email, $at );
	}

	/**
	 * @return array{status:int,headers:array<string,string>,body:string}
	 */
	private static function redirect( string $location ): array {
		return [
			'status'  => 302,
			'headers' => [ 'Location' => $location ] + self::headers(),
			'body'    => '',
		];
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
			'X-Frame-Options'         => 'DENY',
			'X-Content-Type-Options'  => 'nosniff',
			'Content-Security-Policy' => \AgentBrain\Modules\Admin\DesignSystem::withFontHosts( "default-src 'none'; img-src data: https:; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'" ),
		];
	}

	/**
	 * @return array{status:int,headers:array<string,string>,body:string}
	 */
	private static function page( int $status, string $title, string $bodyHtml ): array {
		$html = '<!doctype html><html lang="en"><head><meta charset="utf-8">'
			. '<meta name="robots" content="noindex, nofollow">'
			. '<meta name="referrer" content="no-referrer">'
			. '<meta name="viewport" content="width=device-width, initial-scale=1">'
			. '<title>' . esc_html( $title ) . '</title>'
			. Design::faviconTags()
			. Design::styleTag()
			. '</head><body><main class="ab-page">'
			. Design::brandLine()
			. '<h1>' . esc_html( $title ) . '</h1>'
			. $bodyHtml . '</main></body></html>';

		return [ 'status' => $status, 'headers' => self::headers(), 'body' => $html ];
	}
}
