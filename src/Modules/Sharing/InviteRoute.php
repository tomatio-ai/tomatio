<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Sharing;

use AgentBrain\Modules\Artifacts\HtmlFiles;

/**
 * #1367: every request on an invite's own share link (kind
 * ArtifactInvites::KIND), after ShareRoute checked the link's token,
 * expiry and revocation. This is the whole surface an invitee reaches:
 *
 *  - the page path with ?ab_ticket= (from InvitePage): the ticket is
 *    taken once, the session starts (an HttpOnly cookie scoped to this
 *    link's path) and the browser goes to the page, or to its comments;
 *  - with a live session (checked against the invite on every request):
 *    the page, the files of an HTML page (pages get the B40 asset
 *    capability, as on any private link) and, for "view and comment",
 *    the comments page (InviteComments);
 *  - everything else, with or without a session, is the uniform 404:
 *    the data store, uploads, brain reads, ask, seats, the viewer
 *    exchange, the app manifest and update signal. No viewer token is
 *    issued here, so nothing an invitee holds works on any other route.
 *
 * Signed in or not makes no difference: the WordPress session is never
 * read here.
 */
final class InviteRoute {

	/**
	 * @param array{artifact_id:int,token:string}                        $route
	 * @param array{artifact_id:int,token:string,path:string,slash:bool} $site
	 * @param array<string, mixed>                                       $link    The validated share link row.
	 * @param array<string, mixed>|null                                  $cookies $_COOKIE-shaped; null reads $_COOKIE.
	 * @return array{status:int,headers:array<string,string>,body:string}
	 */
	public static function respond( array $route, array $site, array $link, string $method, string $uri, ?string $body, ?array $cookies, string $host, string $ip, int $now ): array {
		$method     = strtoupper( $method );
		$artifactId = $route['artifact_id'];
		$base       = '/share/' . $artifactId . '/' . rawurlencode( $route['token'] ) . '/';

		// Paths an invitee never reaches, whatever they hold.
		if ( self::isClosedPath( $uri ) ) {
			return ShareRoute::notFound();
		}

		$isPage   = ShareRoute::parsePath( $uri ) !== null;
		$comments = InviteComments::parsePath( $uri );

		$query = [];
		wp_parse_str( (string) wp_parse_url( $uri, PHP_URL_QUERY ), $query );
		$ticket = isset( $query[ ShareTicket::QUERY_PARAM ] ) && is_string( $query[ ShareTicket::QUERY_PARAM ] ) ? $query[ ShareTicket::QUERY_PARAM ] : '';
		if ( $ticket !== '' ) {
			if ( ! $isPage || $method !== 'GET' ) {
				return ShareRoute::notFound();
			}
			$row = ArtifactInvites::consumeTicket( $ticket, $link, $now );
			if ( $row === null ) {
				return ShareRoute::notFound();
			}
			$session = ArtifactInvites::startSession( $row, $now );
			$next    = ( $query[ InviteComments::NEXT_PARAM ] ?? '' ) === 'comments' && $row['role'] === ArtifactInvites::ROLE_COMMENT ? InviteComments::PATH : '';

			$cookie = ArtifactInvites::COOKIE . '=' . rawurlencode( $session['secret'] )
				. '; Path=' . $base . '; Max-Age=' . $session['ttl'] . '; HttpOnly; SameSite=Lax';
			if ( wp_parse_url( ShareLinks::baseUrl(), PHP_URL_SCHEME ) === 'https' ) {
				$cookie .= '; Secure';
			}
			$headers               = ShareRoute::securityHeaders();
			$headers['Location']   = $base . $next;
			$headers['Set-Cookie'] = $cookie;

			return [ 'status' => 302, 'headers' => $headers, 'body' => '' ];
		}

		$secret = self::cookie( $cookies );
		$invite = $secret !== '' ? ArtifactInvites::sessionInvite( $link, $secret, $now ) : null;
		if ( $invite === null ) {
			return $isPage && in_array( $method, [ 'GET', 'HEAD' ], true ) ? self::sessionEnded() : ShareRoute::notFound();
		}

		if ( $comments !== null ) {
			return InviteComments::respond( $comments, $invite, $method, $body );
		}

		if ( ! in_array( $method, [ 'GET', 'HEAD' ], true ) ) {
			return ShareRoute::notFound();
		}

		if ( HtmlFiles::isHtml( $artifactId ) ) {
			$capability = null;
			if ( HtmlSite::isPagePath( $site['path'] ) ) {
				$version = HtmlFiles::servedVersion( $artifactId );
				if ( $version === null ) {
					return ShareRoute::notFound();
				}
				$linkExpiry = strtotime( (string) $link['expires_at'] . ' UTC' );
				$capability = AssetCapability::mint( (int) $link['id'], $artifactId, (int) $version['version'], min( $now + ViewerToken::TTL, $linkExpiry > 0 ? $linkExpiry : PHP_INT_MAX ) );
			}

			return HtmlSite::respond( $site, $link, $method, $host, $uri, $capability );
		}

		if ( ! $isPage ) {
			return ShareRoute::notFound();
		}

		$interactive = Interactive::isActive( $artifactId );
		$html        = ShareRoute::renderArtifact( $artifactId, $interactive );
		if ( $html === null ) {
			return ShareRoute::notFound();
		}
		if ( $invite['role'] === ArtifactInvites::ROLE_COMMENT ) {
			$note      = '<p class="ab-invite-comments"><a href="' . esc_attr( $base . InviteComments::PATH ) . '" target="_top">' . esc_html__( 'Comments', 'tomatio' ) . '</a></p>';
			$at        = strripos( $html, '</main>' );
			$html      = $at !== false ? substr( $html, 0, $at ) . $note . substr( $html, $at ) : $html . $note;
		}

		ShareLinks::recordOpen( (int) $link['id'] );
		ViewAnalytics::record( $artifactId, (int) $link['id'], 0, ViewAnalytics::viewerHashFor( $ip ) );

		return [
			'status'  => 200,
			'headers' => ShareRoute::securityHeaders( $interactive ),
			'body'    => $html,
		];
	}

	/**
	 * The API paths below a share link. None of them is open to an invitee.
	 */
	private static function isClosedPath( string $uri ): bool {
		return \AgentBrain\Modules\DataStore\StoreRoute::parsePath( $uri ) !== null
			|| \AgentBrain\Modules\DataStore\SeatRoute::parsePath( $uri ) !== null
			|| \AgentBrain\Modules\DataStore\StoreClient::parsePath( $uri ) !== null
			|| \AgentBrain\Modules\Uploads\UploadsRoute::parsePath( $uri ) !== null
			|| \AgentBrain\Modules\BrainRead\Route::parsePath( $uri ) !== null
			|| \AgentBrain\Modules\AskBrain\Route::parsePath( $uri ) !== null
			|| ViewerRoute::parsePath( $uri ) !== null
			|| ShareApp::parsePath( $uri ) !== null;
	}

	/**
	 * @param array<string, mixed>|null $cookies
	 */
	private static function cookie( ?array $cookies ): string {
		if ( $cookies === null ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a passive session presentation, checked against its stored hash.
			$cookies = isset( $_COOKIE[ ArtifactInvites::COOKIE ] ) && is_string( $_COOKIE[ ArtifactInvites::COOKIE ] ) ? [ ArtifactInvites::COOKIE => sanitize_text_field( wp_unslash( $_COOKIE[ ArtifactInvites::COOKIE ] ) ) ] : [];
		}
		$value = $cookies[ ArtifactInvites::COOKIE ] ?? '';

		return is_string( $value ) ? rawurldecode( $value ) : '';
	}

	/**
	 * The page without a session: no hint of what is behind it, only how
	 * to get back in.
	 *
	 * @return array{status:int,headers:array<string,string>,body:string}
	 */
	private static function sessionEnded(): array {
		$response         = ShareRoute::notFound();
		$response['body'] = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="robots" content="noindex, nofollow"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . esc_html__( 'Open your invite again', 'tomatio' ) . '</title></head><body><main>'
			. '<h1>' . esc_html__( 'Open your invite again', 'tomatio' ) . '</h1>'
			. '<p>' . esc_html__( 'Your session on this page has ended. Open the link in your invite email again; it sends you a new code.', 'tomatio' ) . '</p>'
			. '</main></body></html>';

		return $response;
	}
}
