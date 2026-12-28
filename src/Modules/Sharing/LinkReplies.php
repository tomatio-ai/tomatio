<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Sharing;

use AgentBrain\Modules\Artifacts\Cpts;
use AgentBrain\Modules\Artifacts\Design;
use AgentBrain\Modules\Comments\CommentService;

/**
 * #1447: GET|POST https://{share address}/share/{artifactId}/{token}/reply
 *
 * Someone holding only a public share link can read the page but had no
 * way to answer it: comments need an account on the brain or an email
 * invite (#1367). The person who makes a public link may now let it take
 * replies from signed-out visitors:
 *
 *  - off (default): nothing changes, the reply address is the uniform 404;
 *  - reply: a form with a name and a reply;
 *  - approve: the same, plus Approve or Ask for changes.
 *
 * A reply is stored as a comment on the artifact (CommentService::
 * addFromVisitor), with the name as typed and marked not verified, so the
 * lead and their agents read it with comment-list. Visitors see their own
 * confirmation only, never other people's replies.
 *
 * Limits: the share route's per-minute limit, then at most REPLIES_PER_HOUR
 * replies per visitor (IP hash) per link and REPLIES_PER_DAY per link; a
 * hidden honeypot field; a name of at most MAX_NAME and a reply of at most
 * MAX_BODY characters, plain text only. Turning replies off, or revoking
 * the link, stops them at once.
 *
 * The setting lives on the artifact (META, link id => mode), so no table
 * changes: a link's row is untouched.
 */
final class LinkReplies {

	public const PATH = 'reply';

	public const OFF     = 'off';
	public const REPLY   = 'reply';
	public const APPROVE = 'approve';

	public const MODES = [ self::OFF, self::REPLY, self::APPROVE ];

	/** Artifact post meta: array of link id => reply|approve. */
	public const META = '_ab_link_replies';

	public const MAX_BODY = 5000;
	public const MAX_NAME = 80;

	public const REPLIES_PER_HOUR = 5;
	public const REPLIES_PER_DAY  = 100;

	/** The honeypot field: people never see it, bots fill it in. */
	private const HONEYPOT = 'website';

	public const VERDICT_APPROVE = 'approve';
	public const VERDICT_CHANGES = 'changes';

	/**
	 * @return array{artifact_id:int,token:string}|null
	 */
	public static function parsePath( string $uri ): ?array {
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );

		return preg_match( '#^/share/(\d+)/([^/]+)/' . self::PATH . '/?$#', $path, $m ) === 1
			? [ 'artifact_id' => (int) $m[1], 'token' => rawurldecode( $m[2] ) ]
			: null;
	}

	public static function normalize( string $mode ): string {
		return in_array( $mode, self::MODES, true ) ? $mode : self::OFF;
	}

	/** The mode of one link: off unless it was turned on. */
	public static function modeFor( int $artifactId, int $linkId ): string {
		if ( $artifactId <= 0 || $linkId <= 0 ) {
			return self::OFF;
		}
		$all = get_post_meta( $artifactId, self::META, true );

		return is_array( $all ) && isset( $all[ $linkId ] ) ? self::normalize( (string) $all[ $linkId ] ) : self::OFF;
	}

	/**
	 * Whether $link may take replies at all: a live public link of kind
	 * link (not an embed, an invite or a private link).
	 *
	 * @param array<string, mixed> $link
	 */
	public static function eligible( array $link ): bool {
		return (string) ( $link['kind'] ?? '' ) === EmbedPolicy::KIND_LINK
			&& (string) ( $link['privacy'] ?? '' ) === ShareLinks::PRIVACY_PUBLIC
			&& empty( $link['revoked_at'] );
	}

	/**
	 * Set one link's mode. Only someone who may manage the artifact's links;
	 * only on an eligible link (anything but off).
	 *
	 * @return string|\WP_Error The mode now in force.
	 */
	public static function set( int $linkId, int $actorId, string $mode ) {
		$link = ShareLinks::find( $linkId );
		if ( $link === null || ! ShareLinks::canManage( $actorId, (int) $link['artifact_id'] ) ) {
			return new \WP_Error( 'ab_share_link_not_found', __( 'No such share link, or you may not change it.', 'tomatio' ), [ 'status' => 404 ] );
		}

		$mode = self::normalize( $mode );
		if ( $mode !== self::OFF && ! self::eligible( $link ) ) {
			return new \WP_Error( 'ab_share_replies_public_only', __( 'Only a live public link takes replies from visitors. Private links already need a sign-in, and an invite has its own comments page.', 'tomatio' ), [ 'status' => 422 ] );
		}

		$artifactId = (int) $link['artifact_id'];
		$all        = get_post_meta( $artifactId, self::META, true );
		$all        = is_array( $all ) ? $all : [];
		if ( $mode === self::OFF ) {
			unset( $all[ $linkId ] );
		} else {
			$all[ $linkId ] = $mode;
		}
		if ( $all === [] ) {
			delete_post_meta( $artifactId, self::META );
		} else {
			update_post_meta( $artifactId, self::META, $all );
		}

		ShareLinks::audit( $actorId, 'share_link_replies_changed', 'ok', $linkId, [ 'artifact_id' => $artifactId, 'mode' => $mode ] );

		return $mode;
	}

	/** The reply address of a link, for the person who made it. */
	public static function url( string $linkUrl ): string {
		return rtrim( $linkUrl, '/' ) . '/' . self::PATH;
	}

	/**
	 * The share page's line under the content, when the link takes replies.
	 * Empty otherwise.
	 *
	 * @param array<string, mixed> $link
	 */
	public static function pageLine( int $artifactId, string $token, array $link ): string {
		$mode = self::eligible( $link ) ? self::modeFor( $artifactId, (int) ( $link['id'] ?? 0 ) ) : self::OFF;
		if ( $mode === self::OFF ) {
			return '';
		}

		$href  = '/share/' . $artifactId . '/' . rawurlencode( $token ) . '/' . self::PATH;
		$label = $mode === self::APPROVE ? __( 'Reply or approve', 'tomatio' ) : __( 'Reply', 'tomatio' );

		return '<p class="ab-share-reply"><a class="ab-button" href="' . esc_attr( $href ) . '">' . esc_html( $label ) . '</a></p>';
	}

	/**
	 * @param array{artifact_id:int,token:string} $route
	 * @param array<string, mixed>                $link   The validated link row.
	 * @return array{status:int,headers:array<string,string>,body:string}
	 */
	public static function respond( array $route, array $link, string $method, ?string $body, string $clientIpHash ): array {
		$method     = strtoupper( $method );
		$artifactId = $route['artifact_id'];
		$linkId     = (int) ( $link['id'] ?? 0 );
		$mode       = self::eligible( $link ) ? self::modeFor( $artifactId, $linkId ) : self::OFF;
		if ( $mode === self::OFF || ! in_array( $method, [ 'GET', 'HEAD', 'POST' ], true ) ) {
			return ShareRoute::notFound();
		}

		$self   = '/share/' . $artifactId . '/' . rawurlencode( $route['token'] ) . '/' . self::PATH;
		$back   = '/share/' . $artifactId . '/' . rawurlencode( $route['token'] ) . '/';
		$error  = '';
		$fields = [];

		if ( $method === 'POST' ) {
			wp_parse_str( (string) ( $body ?? self::input() ), $fields );
			$result = self::accept( $artifactId, $linkId, $mode, $fields, $clientIpHash );
			if ( $result === true ) {
				return [
					'status'  => 200,
					'headers' => self::headers(),
					'body'    => self::thanks( $artifactId, $back ),
				];
			}
			if ( $result === 'limited' ) {
				return [
					'status'  => 429,
					'headers' => [ 'Retry-After' => '3600' ] + self::headers(),
					'body'    => self::form( $artifactId, $mode, $self, $back, __( 'Too many replies from here for now. Try again later.', 'tomatio' ), $fields ),
				];
			}
			$error = $result;
		}

		return [
			'status'  => $error !== '' ? 400 : 200,
			'headers' => self::headers(),
			'body'    => self::form( $artifactId, $mode, $self, $back, $error, $fields ),
		];
	}

	/**
	 * Check and store one reply.
	 *
	 * @param array<string, mixed> $fields
	 * @return true|string True when stored, 'limited' when over a limit, else the message to show.
	 */
	private static function accept( int $artifactId, int $linkId, string $mode, array $fields, string $clientIpHash ) {
		// A filled honeypot gets the same thanks page, and nothing is stored.
		if ( isset( $fields[ self::HONEYPOT ] ) && is_string( $fields[ self::HONEYPOT ] ) && trim( $fields[ self::HONEYPOT ] ) !== '' ) {
			return true;
		}

		$name    = isset( $fields['name'] ) && is_string( $fields['name'] ) ? trim( sanitize_text_field( $fields['name'] ) ) : '';
		$text    = isset( $fields['body'] ) && is_string( $fields['body'] ) ? trim( sanitize_textarea_field( $fields['body'] ) ) : '';
		$verdict = isset( $fields['verdict'] ) && is_string( $fields['verdict'] ) ? $fields['verdict'] : '';

		if ( $name === '' ) {
			return __( 'Say who you are, so they know who replied.', 'tomatio' );
		}
		if ( mb_strlen( $name ) > self::MAX_NAME ) {
			/* translators: %d: the most characters a name may have. */
			return sprintf( __( 'A name can be at most %d characters.', 'tomatio' ), self::MAX_NAME );
		}
		if ( $mode === self::APPROVE ) {
			if ( ! in_array( $verdict, [ self::VERDICT_APPROVE, self::VERDICT_CHANGES ], true ) ) {
				return __( 'Choose Approve or Ask for changes.', 'tomatio' );
			}
			if ( $verdict === self::VERDICT_CHANGES && $text === '' ) {
				return __( 'Say what should change.', 'tomatio' );
			}
		} else {
			$verdict = '';
			if ( $text === '' ) {
				return __( 'Write a reply first.', 'tomatio' );
			}
		}
		if ( mb_strlen( $text ) > self::MAX_BODY ) {
			/* translators: %d: the most characters a reply may have. */
			return sprintf( __( 'A reply can be at most %d characters.', 'tomatio' ), self::MAX_BODY );
		}

		if ( ! self::withinLimits( $linkId, $clientIpHash ) ) {
			return 'limited';
		}

		$stored = ( new CommentService() )->addFromVisitor(
			$artifactId,
			$linkId,
			$name,
			$text !== '' ? $text : __( 'Approved.', 'tomatio' ),
			$verdict
		);

		return is_wp_error( $stored ) ? $stored->get_error_message() : true;
	}

	/** Counts this reply against the per-visitor and per-link limits; false when over one. */
	private static function withinLimits( int $linkId, string $clientIpHash ): bool {
		$visitorKey = 'ab_lr_v_' . substr( hash( 'sha256', $linkId . '|' . $clientIpHash ), 0, 32 );
		$linkKey    = 'ab_lr_l_' . $linkId . '_' . gmdate( 'Ymd' );

		$visitor = (int) get_transient( $visitorKey );
		$perLink = (int) get_transient( $linkKey );
		if ( $visitor >= self::REPLIES_PER_HOUR || $perLink >= self::REPLIES_PER_DAY ) {
			return false;
		}

		set_transient( $visitorKey, $visitor + 1, HOUR_IN_SECONDS );
		set_transient( $linkKey, $perLink + 1, DAY_IN_SECONDS );

		return true;
	}

	/**
	 * @param array<string, mixed> $fields What the visitor sent, to keep it on an error.
	 */
	private static function form( int $artifactId, string $mode, string $self, string $back, string $error, array $fields ): string {
		$title   = self::title( $artifactId );
		$name    = isset( $fields['name'] ) && is_string( $fields['name'] ) ? $fields['name'] : '';
		$text    = isset( $fields['body'] ) && is_string( $fields['body'] ) ? $fields['body'] : '';
		$verdict = isset( $fields['verdict'] ) && is_string( $fields['verdict'] ) ? $fields['verdict'] : '';
		$heading = $mode === self::APPROVE
			/* translators: %s: the page's title. */
			? sprintf( __( 'Reply or approve: %s', 'tomatio' ), $title )
			/* translators: %s: the page's title. */
			: sprintf( __( 'Reply: %s', 'tomatio' ), $title );

		$choice = '';
		if ( $mode === self::APPROVE ) {
			$choice = '<fieldset><legend>' . esc_html__( 'Your answer', 'tomatio' ) . '</legend>'
				. '<p><label><input type="radio" name="verdict" value="' . self::VERDICT_APPROVE . '"' . checked( $verdict, self::VERDICT_APPROVE, false ) . ' required> ' . esc_html__( 'Approve', 'tomatio' ) . '</label></p>'
				. '<p><label><input type="radio" name="verdict" value="' . self::VERDICT_CHANGES . '"' . checked( $verdict, self::VERDICT_CHANGES, false ) . '> ' . esc_html__( 'Ask for changes', 'tomatio' ) . '</label></p>'
				. '</fieldset>';
		}

		return self::document(
			$heading,
			'<p>' . esc_html__( 'Your reply goes to the people who shared this page. Only they see it.', 'tomatio' ) . '</p>'
			. ( $error !== '' ? '<p class="ab-status ab-status--error" role="alert">' . esc_html( $error ) . '</p>' : '' )
			. '<form method="post" action="' . esc_attr( $self ) . '">'
			. '<p><label for="ab-reply-name">' . esc_html__( 'Your name', 'tomatio' ) . '</label><br>'
			. '<input id="ab-reply-name" name="name" type="text" maxlength="' . self::MAX_NAME . '" required autocomplete="name" value="' . esc_attr( $name ) . '"></p>'
			. $choice
			. '<p><label for="ab-reply-body">' . esc_html( $mode === self::APPROVE ? __( 'Comments (needed when you ask for changes)', 'tomatio' ) : __( 'Your reply', 'tomatio' ) ) . '</label><br>'
			. '<textarea id="ab-reply-body" name="body" rows="6" maxlength="' . self::MAX_BODY . '"' . ( $mode === self::APPROVE ? '' : ' required' ) . '>' . esc_textarea( $text ) . '</textarea></p>'
			. '<p class="ab-hp" aria-hidden="true" style="position:absolute;left:-9999px"><label>' . esc_html__( 'Leave this empty', 'tomatio' ) . ' <input name="' . self::HONEYPOT . '" type="text" tabindex="-1" autocomplete="off"></label></p>'
			. '<p><button type="submit" class="ab-button">' . esc_html__( 'Send', 'tomatio' ) . '</button> <a href="' . esc_attr( $back ) . '">' . esc_html__( 'Back to the page', 'tomatio' ) . '</a></p>'
			. '<p class="ab-meta">' . esc_html__( 'Your name is shown as you type it; it is not checked.', 'tomatio' ) . '</p>'
			. '</form>'
		);
	}

	private static function thanks( int $artifactId, string $back ): string {
		return self::document(
			/* translators: %s: the page's title. */
			sprintf( __( 'Thank you: %s', 'tomatio' ), self::title( $artifactId ) ),
			'<p role="status">' . esc_html__( 'Your reply was sent to the people who shared this page.', 'tomatio' ) . '</p>'
			. '<p><a href="' . esc_attr( $back ) . '">' . esc_html__( 'Back to the page', 'tomatio' ) . '</a></p>'
		);
	}

	private static function document( string $heading, string $inner ): string {
		return '<!doctype html><html lang="en"><head><meta charset="utf-8">'
			. '<meta name="robots" content="noindex, nofollow"><meta name="referrer" content="no-referrer">'
			. '<meta name="viewport" content="width=device-width, initial-scale=1">'
			. '<title>' . esc_html( $heading ) . '</title>'
			. Design::faviconTags() . Design::styleTag()
			. '</head><body><main class="ab-page">' . Design::brandLine()
			. '<h1>' . esc_html( $heading ) . '</h1>'
			. $inner
			. '</main></body></html>';
	}

	private static function title( int $artifactId ): string {
		$post = get_post( $artifactId );

		return $post instanceof \WP_Post && $post->post_type === Cpts::ARTIFACT_POST_TYPE ? wp_strip_all_tags( (string) $post->post_title ) : '';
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
