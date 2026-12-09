<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Sharing;

use AgentBrain\Modules\Artifacts\HtmlFiles;
use AgentBrain\Modules\Artifacts\Preview;

/**
 * #1413 (B335, phase 1): an artifact promoted to a permanent page at an
 * address the owner picks on the site itself, such as
 * https://brain.example.com/objective-vs-intention.
 *
 * A promoted page is a public, never-expiring named share link (B327,
 * ShareNames) that is also served at /{slug}. A request for /{slug}[/...]
 * becomes the same request on /share/{slug}[/...], so it runs every check
 * a share link gets: turned off, waiting for approval, sharing disabled,
 * artifact unpublished or trashed. It is rendered the same sandboxed way.
 * What differs: the page may be indexed (no noindex, a canonical Link
 * header, a sitemap entry), and /share/{slug} redirects to /{slug}.
 *
 * Renaming keeps the old address redirecting (301) for 30 days.
 * Unpublishing answers 410 Gone, or 301 to an address the owner gives,
 * for 30 days. The slug is held for that time, so no other page can take
 * an old address.
 *
 * State lives in one small autoloaded option: pages (slug => link) and
 * gone (old slugs that redirect or answer 410).
 */
final class PromotedPages {

	public const OPTION    = 'ab_promoted_pages';
	public const HOLD_DAYS = 30;

	/**
	 * Words a page slug may not be, on top of ShareNames::RESERVED: paths
	 * WordPress itself answers at the root of the site.
	 */
	public const RESERVED = [
		'attachment', 'author', 'blog', 'category', 'comments', 'favicon', 'page', 'robots', 'search',
		'sitemap', 'sitemaps', 'tag', 'trackback', 'type', 'wp-sitemap',
	];

	/**
	 * Set while a promoted page is being served, so ShareRoute serves it on
	 * the site's own host even when share links use a preview host.
	 */
	public static string $serving = '';

	/**
	 * @return array{pages: array<string, array{link:int, artifact:int, at:int, by:int}>, gone: array<string, array{artifact:int, until:int, location:string}>}
	 */
	private static function state(): array {
		$stored = get_option( self::OPTION, [] );
		$stored = is_array( $stored ) ? $stored : [];
		$pages  = [];
		foreach ( is_array( $stored['pages'] ?? null ) ? $stored['pages'] : [] as $slug => $page ) {
			if ( is_array( $page ) && (int) ( $page['link'] ?? 0 ) > 0 ) {
				$pages[ (string) $slug ] = [
					'link'     => (int) $page['link'],
					'artifact' => (int) ( $page['artifact'] ?? 0 ),
					'at'       => (int) ( $page['at'] ?? 0 ),
					'by'       => (int) ( $page['by'] ?? 0 ),
				];
			}
		}
		$gone = [];
		foreach ( is_array( $stored['gone'] ?? null ) ? $stored['gone'] : [] as $slug => $entry ) {
			if ( is_array( $entry ) ) {
				$gone[ (string) $slug ] = [
					'artifact' => (int) ( $entry['artifact'] ?? 0 ),
					'until'    => (int) ( $entry['until'] ?? 0 ),
					'location' => (string) ( $entry['location'] ?? '' ),
				];
			}
		}

		return [ 'pages' => $pages, 'gone' => $gone ];
	}

	/**
	 * @param array{pages: array<string, mixed>, gone: array<string, mixed>} $state
	 */
	private static function save( array $state, int $now ): void {
		$state['gone'] = array_filter( $state['gone'], static fn ( array $entry ): bool => $entry['until'] > $now );
		update_option( self::OPTION, $state, true );
	}

	/**
	 * Promoted pages: slug => link, artifact, when and by whom.
	 *
	 * @return array<string, array{link:int, artifact:int, at:int, by:int}>
	 */
	public static function pages(): array {
		return self::state()['pages'];
	}

	/**
	 * Old slugs still answering a redirect or 410.
	 *
	 * @return array<string, array{artifact:int, until:int, location:string}>
	 */
	public static function gone( int $now ): array {
		return array_filter( self::state()['gone'], static fn ( array $entry ): bool => $entry['until'] > $now );
	}

	/**
	 * The full address of a promoted page.
	 */
	public static function url( string $slug ): string {
		return untrailingslashit( home_url() ) . '/' . $slug;
	}

	/**
	 * The promoted page of an artifact, or null.
	 *
	 * @return array{slug:string, url:string, link_id:int, status:string, promoted_at:string, share_url:string}|null
	 */
	public static function forArtifact( int $artifactId ): ?array {
		foreach ( self::pages() as $slug => $page ) {
			if ( $page['artifact'] === $artifactId ) {
				return [
					'slug'        => $slug,
					'url'         => self::url( $slug ),
					'link_id'     => $page['link'],
					'status'      => self::status( $page['link'] ),
					'promoted_at' => gmdate( 'c', $page['at'] ),
					'share_url'   => ShareNames::url( $slug ),
				];
			}
		}

		return null;
	}

	/**
	 * live, pending_approval, or off (its link was turned off or the artifact cannot be served).
	 */
	public static function status( int $linkId ): string {
		$row = ShareLinks::find( $linkId );
		if ( $row === null || $row['revoked_at'] !== null || Policy::isExpired( (string) $row['expires_at'], time() ) ) {
			return 'off';
		}
		if ( Config::disabled() || ! ShareLinks::isServable( get_post( (int) $row['artifact_id'] ) ) ) {
			return 'off';
		}

		return $row['approved_at'] === null ? 'pending_approval' : 'live';
	}

	/**
	 * Whether a slug clashes with something WordPress already serves at the
	 * root: a page, a post, an attachment, or any address url_to_postid()
	 * resolves.
	 */
	public static function siteClash( string $slug ): bool {
		$types = array_values( array_diff( get_post_types( [ 'public' => true ] ), [ 'attachment' ] ) );
		if ( get_page_by_path( $slug, OBJECT, $types !== [] ? $types : [ 'page', 'post' ] ) !== null ) {
			return true;
		}

		$posts = get_posts(
			[
				'name'           => $slug,
				'post_type'      => 'any',
				'post_status'    => [ 'publish', 'private', 'draft', 'pending', 'future', 'inherit' ],
				'posts_per_page' => 1,
				'fields'         => 'ids',
			]
		);
		if ( $posts !== [] ) {
			return true;
		}

		return url_to_postid( home_url( '/' . $slug . '/' ) ) > 0;
	}

	/**
	 * Why $slug cannot be the address of $artifactId's page, or true.
	 *
	 * @param int $ownLinkId The artifact's own link, whose use of the name does not count.
	 * @return true|\WP_Error
	 */
	public static function check( string $slug, int $artifactId, int $now, int $ownLinkId = 0 ) {
		$problem = ShareNames::formatProblem( $slug );
		if ( $problem === 'reserved' || in_array( $slug, self::RESERVED, true ) ) {
			/* translators: %s: the page address. */
			return new \WP_Error( 'ab_page_slug_reserved', sprintf( __( 'The address "%s" is reserved. Choose another.', 'tomatio' ), $slug ), [ 'status' => 422 ] );
		}
		if ( $problem !== '' ) {
			return new \WP_Error( 'ab_page_slug_format', __( 'A page address is 3 to 64 lowercase letters, digits and hyphens, starts and ends with a letter or digit, and is not only digits.', 'tomatio' ), [ 'status' => 422 ] );
		}

		$state = self::state();
		$page  = $state['pages'][ $slug ] ?? null;
		if ( $page !== null && $page['artifact'] !== $artifactId ) {
			/* translators: %s: the page address. */
			return new \WP_Error( 'ab_page_slug_taken', sprintf( __( 'The address "%s" is already a page on this site. Choose another.', 'tomatio' ), $slug ), [ 'status' => 409 ] );
		}

		$gone = $state['gone'][ $slug ] ?? null;
		if ( $gone !== null && $gone['until'] > $now && $gone['artifact'] !== $artifactId ) {
			/* translators: 1: the page address, 2: number of days. */
			return new \WP_Error( 'ab_page_slug_held', sprintf( __( 'The address "%1$s" was another page in the last %2$d days and is held so old links do not open a different page. Choose another.', 'tomatio' ), $slug, self::HOLD_DAYS ), [ 'status' => 409 ] );
		}

		if ( self::siteClash( $slug ) ) {
			/* translators: %s: the page address. */
			return new \WP_Error( 'ab_page_slug_site', sprintf( __( 'The address "%s" is already used by a page or post on this site. Choose another.', 'tomatio' ), $slug ), [ 'status' => 409 ] );
		}

		return ShareNames::check( $slug, $artifactId, $now, $ownLinkId );
	}

	/**
	 * Promotes an artifact to a page at /{slug}.
	 *
	 * Reuses the artifact's own public, never-expiring link of that name
	 * when there is one (it keeps working at /share/{slug}, which now
	 * redirects); otherwise makes one. Made by an agent with no person
	 * behind it, or on a limited connection, the link waits for a curator,
	 * as named links do (#1441: an AI acting for a person does not wait).
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function publish( int $artifactId, int $actorId, string $slug ) {
		if ( Config::disabled() ) {
			return new \WP_Error( 'ab_sharing_disabled', __( 'Sharing is disabled on this site.', 'tomatio' ), [ 'status' => 403 ] );
		}
		if ( ! ShareLinks::canManage( $actorId, $artifactId ) ) {
			return new \WP_Error( 'ab_forbidden', __( 'You do not have permission to do this.', 'tomatio' ), [ 'status' => 403 ] );
		}
		if ( ! ShareLinks::isServable( get_post( $artifactId ) ) ) {
			return new \WP_Error( 'ab_page_not_servable', __( 'This artifact cannot be shown on a page (it is unpublished, archived or in the trash).', 'tomatio' ), [ 'status' => 409 ] );
		}

		$existing = self::forArtifact( $artifactId );
		if ( $existing !== null ) {
			/* translators: %s: the page address. */
			return new \WP_Error( 'ab_page_exists', sprintf( __( 'This artifact is already a page at %s. Use artifact-page-update to change its address.', 'tomatio' ), $existing['url'] ), [ 'status' => 409 ] );
		}

		$now  = time();
		$slug = ShareNames::normalize( $slug );
		$own  = self::ownLink( $slug, $artifactId, $now );
		if ( $own instanceof \WP_Error ) {
			return $own;
		}

		$free = self::check( $slug, $artifactId, $now, $own !== null ? (int) $own['id'] : 0 );
		if ( $free instanceof \WP_Error ) {
			return $free;
		}

		if ( $own !== null ) {
			$linkId  = (int) $own['id'];
			$pending = $own['approved_at'] === null;
			// #1441: a curator, or an AI acting for one, makes it live now.
			if ( $pending && ShareLinks::mayApprove( $actorId ) && ShareLinks::approve( $linkId, $actorId ) === true ) {
				$pending = false;
			}
		} else {
			$minted = ShareLinks::mint( $artifactId, $actorId, null, Policy::IP_OFF, null, EmbedPolicy::KIND_LINK, ShareLinks::VIEWER_ANONYMOUS, ShareLinks::PRIVACY_PUBLIC, true, $slug );
			if ( $minted instanceof \WP_Error ) {
				return $minted;
			}
			if ( $minted['ip_mode'] !== Policy::IP_OFF ) {
				// This site forces IP binding: a page bound to one network is no page.
				ShareLinks::revoke( (int) $minted['id'], $actorId );

				return new \WP_Error( 'ab_page_ip_bound', __( 'This site binds every share link to one network (Settings > Sharing), so a public page cannot be made. Nothing was created.', 'tomatio' ), [ 'status' => 409 ] );
			}
			$linkId  = (int) $minted['id'];
			$pending = (bool) $minted['pending_approval'];
		}

		$state                   = self::state();
		$state['pages'][ $slug ] = [ 'link' => $linkId, 'artifact' => $artifactId, 'at' => $now, 'by' => $actorId ];
		unset( $state['gone'][ $slug ] );
		self::save( $state, $now );
		ShareLinks::audit( $actorId, 'artifact_page_published', 'ok', $linkId, [ 'artifact_id' => $artifactId, 'slug' => $slug, 'pending_approval' => $pending ] );

		return [
			'artifact_id'      => $artifactId,
			'slug'             => $slug,
			'url'              => self::url( $slug ),
			'link_id'          => $linkId,
			'pending_approval' => $pending,
		] + ( $pending ? [ 'approve_at' => ShareLinks::approveUrl( $artifactId ), 'next' => ShareLinks::waitingNote( $artifactId ) ] : [] );
	}

	/**
	 * The artifact's own live link named $slug, when it can serve the page
	 * (public, never expiring, not bound to an IP), or null when there is
	 * none. A WP_Error when there is one that cannot.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	private static function ownLink( string $slug, int $artifactId, int $now ) {
		$row = ShareNames::findLink( $slug );
		if ( $row === null || (int) $row['artifact_id'] !== $artifactId || $row['revoked_at'] !== null || Policy::isExpired( (string) $row['expires_at'], $now ) ) {
			return null;
		}

		if ( (string) $row['expires_at'] !== Policy::NEVER || (string) $row['ip_mode'] !== Policy::IP_OFF || ! PublicLinks::qualifies( (string) $row['privacy'], (string) $row['kind'] ) ) {
			/* translators: %s: the link name. */
			return new \WP_Error( 'ab_page_link_expires', sprintf( __( 'This artifact already has a share link named "%s" that expires or is bound to a network. Turn that link off or rename it, then promote again.', 'tomatio' ), $slug ), [ 'status' => 409 ] );
		}

		return $row;
	}

	/**
	 * Moves a promoted page to a new address. The old one redirects (301)
	 * for 30 days and stays held.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update( int $artifactId, int $actorId, string $slug ) {
		$page = self::forArtifact( $artifactId );
		if ( $page === null ) {
			return new \WP_Error( 'ab_page_none', __( 'This artifact is not a page. Use artifact-page-publish first.', 'tomatio' ), [ 'status' => 404 ] );
		}
		if ( ! ShareLinks::canManage( $actorId, $artifactId ) ) {
			return new \WP_Error( 'ab_forbidden', __( 'You do not have permission to do this.', 'tomatio' ), [ 'status' => 403 ] );
		}

		$now  = time();
		$slug = ShareNames::normalize( $slug );
		$old  = $page['slug'];
		if ( $slug === $old ) {
			return [ 'artifact_id' => $artifactId, 'slug' => $slug, 'url' => self::url( $slug ), 'link_id' => $page['link_id'], 'pending_approval' => $page['status'] === 'pending_approval', 'redirects_from' => null ];
		}

		$free = self::check( $slug, $artifactId, $now, $page['link_id'] );
		if ( $free instanceof \WP_Error ) {
			return $free;
		}

		$renamed = ShareLinks::rename( $page['link_id'], $actorId, $slug );
		if ( $renamed instanceof \WP_Error ) {
			return $renamed;
		}

		$state                   = self::state();
		$entry                   = $state['pages'][ $old ];
		unset( $state['pages'][ $old ], $state['gone'][ $slug ] );
		$state['pages'][ $slug ] = $entry;
		$state['gone'][ $old ]   = [ 'artifact' => $artifactId, 'until' => $now + self::HOLD_DAYS * DAY_IN_SECONDS, 'location' => self::url( $slug ) ];
		self::save( $state, $now );
		ShareLinks::audit( $actorId, 'artifact_page_moved', 'ok', $page['link_id'], [ 'artifact_id' => $artifactId, 'from' => $old, 'to' => $slug, 'pending_approval' => (bool) $renamed['pending_approval'] ] );

		return [
			'artifact_id'      => $artifactId,
			'slug'             => $slug,
			'url'              => self::url( $slug ),
			'link_id'          => $page['link_id'],
			'pending_approval' => (bool) $renamed['pending_approval'],
			'redirects_from'   => self::url( $old ),
		];
	}

	/**
	 * Takes a page down. Its address answers 410 Gone, or redirects (301)
	 * to $redirectTo, for 30 days. The link is turned off unless $keepLink,
	 * in which case the page goes back to its share address
	 * /share/{slug}, and the old address redirects there by default.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function unpublish( int $artifactId, int $actorId, string $redirectTo = '', bool $keepLink = false ) {
		$page = self::forArtifact( $artifactId );
		if ( $page === null ) {
			return new \WP_Error( 'ab_page_none', __( 'This artifact is not a page.', 'tomatio' ), [ 'status' => 404 ] );
		}
		if ( ! ShareLinks::canManage( $actorId, $artifactId ) ) {
			return new \WP_Error( 'ab_forbidden', __( 'You do not have permission to do this.', 'tomatio' ), [ 'status' => 403 ] );
		}

		$redirectTo = trim( $redirectTo );
		if ( $redirectTo !== '' && ( wp_http_validate_url( $redirectTo ) === false || strtolower( (string) wp_parse_url( $redirectTo, PHP_URL_SCHEME ) ) !== 'https' ) ) {
			return new \WP_Error( 'ab_page_redirect_url', __( 'redirect_to must be a full https address.', 'tomatio' ), [ 'status' => 422 ] );
		}

		if ( ! $keepLink ) {
			$revoked = ShareLinks::revoke( $page['link_id'], $actorId );
			if ( $revoked instanceof \WP_Error ) {
				return $revoked;
			}
		}

		$now      = time();
		$location = $redirectTo !== '' ? $redirectTo : ( $keepLink ? $page['share_url'] : '' );
		$state    = self::state();
		unset( $state['pages'][ $page['slug'] ] );
		$state['gone'][ $page['slug'] ] = [ 'artifact' => $artifactId, 'until' => $now + self::HOLD_DAYS * DAY_IN_SECONDS, 'location' => $location ];
		self::save( $state, $now );
		ShareLinks::audit( $actorId, 'artifact_page_unpublished', 'ok', $page['link_id'], [ 'artifact_id' => $artifactId, 'slug' => $page['slug'], 'redirect_to' => $location !== '' ? $location : null, 'kept_link' => $keepLink ] );

		return [
			'artifact_id' => $artifactId,
			'slug'        => $page['slug'],
			'answers'     => $location !== '' ? 'redirect' : 'gone',
			'redirect_to' => $location !== '' ? $location : null,
			'until'       => gmdate( 'c', $now + self::HOLD_DAYS * DAY_IN_SECONDS ),
			'link_kept'   => $keepLink,
		];
	}

	/**
	 * The slug and the rest of a root path that could be a page, or null.
	 *
	 * @return array{0:string, 1:string}|null
	 */
	public static function parsePath( string $path ): ?array {
		if ( preg_match( '#^/([a-z0-9][a-z0-9-]{1,62}[a-z0-9])(/.*)?$#', $path, $m ) !== 1 ) {
			return null;
		}

		return [ $m[1], $m[2] ?? '' ];
	}

	/**
	 * Whether a request for $path on $host is a promoted page (or an old
	 * address of one), which needs no sign-in on a private brain.
	 */
	public static function servesPath( string $host, string $path ): bool {
		if ( ! Preview::isSiteHost( $host ) ) {
			return false;
		}
		$parsed = self::parsePath( $path );
		if ( $parsed === null ) {
			return false;
		}

		return isset( self::pages()[ $parsed[0] ] ) || isset( self::gone( time() )[ $parsed[0] ] );
	}

	/**
	 * Pure request handler: the response for a promoted page (or an old
	 * address of one) on the site's own host, or null for any other request.
	 *
	 * @param array<string, mixed> $server $_SERVER-shaped.
	 * @return array{status:int,headers:array<string,string>,body:string}|null
	 */
	public static function handle( string $host, string $uri, string $method, array $server ): ?array {
		if ( ! Preview::isSiteHost( $host ) ) {
			return null;
		}

		$path   = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$parsed = self::parsePath( $path );
		if ( $parsed === null ) {
			return null;
		}

		[ $slug, $rest ] = $parsed;
		$now             = time();
		$query           = (string) wp_parse_url( $uri, PHP_URL_QUERY );
		$query           = $query !== '' ? '?' . $query : '';

		if ( isset( self::pages()[ $slug ] ) ) {
			$named = ShareNames::resolve( '/share/' . $slug . $rest . $query, $now, '/' . $slug . '/' );
			if ( $named === null ) {
				return ShareRoute::notFound();
			}

			$response = ShareRoute::servePromoted( $named, $host, $method, $server );

			return self::indexable( $response, $rest === '' || $rest === '/' ? untrailingslashit( home_url() ) . $path : '' );
		}

		$gone = self::gone( $now )[ $slug ] ?? null;
		if ( $gone === null ) {
			return null;
		}

		if ( $gone['location'] !== '' ) {
			$response            = ShareRoute::notFound();
			$response['status']  = 301;
			$response['body']    = '';
			// A page that moved keeps the rest of the path (its files); any other target is taken as given.
			$moved               = str_starts_with( $gone['location'], untrailingslashit( home_url() ) . '/' ) && isset( self::pages()[ substr( $gone['location'], strlen( untrailingslashit( home_url() ) ) + 1 ) ] );
			$response['headers'] = [ 'Location' => $gone['location'] . ( $moved ? $rest . $query : '' ) ] + $response['headers'];

			return $response;
		}

		$response           = ShareRoute::notFound();
		$response['status'] = 410;

		return $response;
	}

	/**
	 * A share response made fit for a public page: no noindex, and the
	 * page's own address as its canonical one.
	 *
	 * @param array{status:int,headers:array<string,string>,body:string} $response
	 * @return array{status:int,headers:array<string,string>,body:string}
	 */
	public static function indexable( array $response, string $canonical ): array {
		if ( $response['status'] !== 200 ) {
			return $response;
		}

		unset( $response['headers']['X-Robots-Tag'] );
		if ( $canonical !== '' ) {
			$response['headers']['Link'] = '<' . esc_url_raw( $canonical ) . '>; rel="canonical"';
			$response['body']            = str_replace( '<meta name="robots" content="noindex, nofollow">', '<link rel="canonical" href="' . esc_url( $canonical ) . '">', $response['body'] );
		}

		return $response;
	}

	/**
	 * template_redirect entry (via Preview::maybeServe), on the site's own
	 * host. Serves and exits, or returns.
	 */
	public static function maybeServe( string $host ): void {
		if ( self::pages() === [] && self::state()['gone'] === [] ) {
			return;
		}

		$uri    = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( (string) $_SERVER['REQUEST_URI'] ) ) : '';
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) : 'GET';

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- consumed only by ClientIp, which validates IPs.
		$response = self::handle( $host, $uri, $method, $_SERVER );
		if ( $response === null ) {
			return;
		}

		// A page is the same for everyone: treat it as signed out.
		wp_set_current_user( 0 );
		status_header( $response['status'] );
		if ( ! headers_sent() ) {
			foreach ( $response['headers'] as $name => $value ) {
				header( $name . ': ' . $value, true );
			}
		}

		if ( strtoupper( $method ) !== 'HEAD' ) {
			echo $response['body']; // phpcs:ignore WordPress.Security.EscapeOutput -- built and escaped by ShareRoute.
		}

		exit;
	}

	/**
	 * Live promoted pages for the sitemap: url and last change.
	 *
	 * @return array<int, array{loc:string, lastmod:string}>
	 */
	public static function sitemapEntries(): array {
		$out = [];
		foreach ( self::pages() as $slug => $page ) {
			if ( self::status( $page['link'] ) !== 'live' ) {
				continue;
			}
			$post  = get_post( $page['artifact'] );
			$out[] = [
				'loc'     => self::url( $slug ) . ( HtmlFiles::isHtml( $page['artifact'] ) ? '/' : '' ),
				'lastmod' => $post instanceof \WP_Post ? (string) get_post_modified_time( 'c', true, $post ) : gmdate( 'c', $page['at'] ),
			];
		}

		return $out;
	}

	/**
	 * init: adds the promoted pages to the WordPress sitemap
	 * (/wp-sitemap-tomatiopages-1.xml), when sitemaps are on.
	 */
	public static function registerSitemap(): void {
		if ( ! function_exists( 'wp_register_sitemap_provider' ) || ! class_exists( '\WP_Sitemaps_Provider' ) ) {
			return;
		}

		wp_register_sitemap_provider(
			'tomatiopages',
			new class() extends \WP_Sitemaps_Provider {
				public function __construct() {
					$this->name        = 'tomatiopages';
					$this->object_type = 'tomatiopages';
				}

				/**
				 * @param int    $page_num       Page of results.
				 * @param string $object_subtype Unused.
				 * @return array<int, array<string, string>>
				 */
				public function get_url_list( $page_num, $object_subtype = '' ) {
					return (int) $page_num === 1 ? PromotedPages::sitemapEntries() : [];
				}

				/**
				 * @param string $object_subtype Unused.
				 */
				public function get_max_num_pages( $object_subtype = '' ) {
					return PromotedPages::sitemapEntries() === [] ? 0 : 1;
				}
			}
		);
	}
}
