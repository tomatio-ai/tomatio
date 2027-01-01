<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Extensions;

use AgentBrain\Modules\Admin\HomeOverview;
use AgentBrain\Modules\Admin\HomeWorkspace;
use AgentBrain\Modules\DataStore\TioDayDefault;
use AgentBrain\Modules\Identity\DefaultScope;
use AgentBrain\Modules\Identity\Scopes;
use AgentBrain\Modules\Identity\Capabilities;
use AgentBrain\Modules\Sharing\MembersAddress;

/**
 * Home views: an extension can draw the brain's home page its own way.
 *
 * An extension whose manifest says `binding: {per: "brain", home: true}`
 * offers a home view. Its page, once a manager made it, is shown at the top
 * of the signed-in home page (HomeWorkspace) in its sandboxed frame, to the
 * people who get the overview there; they can switch between the home views
 * the brain has and the built-in cards.
 *
 * Such a page reads the `overview` feed (tomatio.store.list('overview')):
 * the numbers of HomeOverview for whoever is looking, never anyone else's.
 * No other page gets the feed, and it is empty for someone who would not
 * see the overview on the home page either. HomeOverview::docs() describes
 * the documents.
 *
 * Two come with the plugin (BUNDLED): the memory warehouse, shown first,
 * and the memory palace. Their pages are made the first time someone who
 * manages the brain, and has an agent to lead them, opens the home page
 * (ensure). Each is made once: a page a person deleted stays deleted. A
 * manager takes one off the home page by turning its extension off. Their
 * pages follow the plugin's files on every update (maybeRefresh).
 *
 * Installing another is a manager's decision, like any other extension
 * (Installer); the install screen says it reads the overview.
 */
final class HomeViews {

	/** The feed a home view reads. */
	public const FEED = 'overview';

	/** Optional: the artifact id of the home view shown first. Without it, the bundled ones in their order, then the oldest. */
	public const OPTION = 'ab_home_view';

	/** The home views that come with the plugin (extensions/ folders), the default first. */
	public const BUNDLED = [ 'warehouse', 'palace' ];

	/** The bundled home views whose page was made on this brain, by extension id: each is made once. */
	public const MADE = 'ab_home_views_made';

	/** The bundled manifests the pages were last refreshed for. */
	private const REFRESHED = 'ab_home_views_fingerprint';

	private const LOCK     = 'ab_home_views_lock';
	private const LOCK_TTL = 300;

	public static function register(): void {
		add_filter( 'tomatio/store_feed', [ self::class, 'feed' ], 10, 4 );
		add_action( 'tomatio/home_view', [ self::class, 'ensure' ] );
		add_action( 'init', [ self::class, 'maybeRefresh' ], 30 );
	}

	/**
	 * tomatio/home_view: make the bundled home views' pages, before the home
	 * page reads its list. Only for someone who gets the overview and has an
	 * agent that can lead a page; until then the home page shows the cards.
	 */
	public static function ensure( int $userId ): void {
		if ( ! self::maySee( $userId ) ) {
			return;
		}
		$made = array_map( 'strval', (array) get_option( self::MADE, [] ) );
		$todo = [];
		foreach ( self::BUNDLED as $folder ) {
			$package = Package::bundled( $folder );
			if ( $package instanceof Package && ! in_array( $package->id(), $made, true ) && ! TurnedOff::isOff( $package->id() ) ) {
				$todo[] = $package;
			}
		}
		if ( $todo === [] ) {
			return;
		}

		$lead = TioDayDefault::lead( $userId );
		if ( $lead <= 0 ) {
			return;
		}
		$scopes  = new Scopes();
		$default = (int) DefaultScope::id();
		$scopeId = $default > 0 && $scopes->canWrite( $lead, $default ) ? $default : (int) ( $scopes->writeScopeIds( $lead )[0] ?? 0 );
		if ( $scopeId <= 0 || ! self::lock() ) {
			return;
		}

		try {
			foreach ( $todo as $package ) {
				// A page someone made or installed before the view was bundled counts.
				$page = Installer::pages( $package->id() ) !== [] ? true : PageMaker::make( $package, $package->name(), $lead, $scopeId );
				if ( $page instanceof \WP_Error ) {
					continue;
				}
				$made[] = $package->id();
				if ( is_int( $page ) ) {
					\AgentBrain\Core\Hooks::action(
						'audit',
						[
							'actor_id'    => $userId,
							'event'       => 'home_view.page_made',
							'status'      => 'ok',
							'object_type' => 'extension',
							'object_id'   => $package->id(),
							'meta'        => [ 'artifact' => $page, 'lead' => $lead, 'scope' => $scopeId ],
						]
					);
				}
			}
			update_option( self::MADE, array_values( array_unique( $made ) ), false );
		} finally {
			delete_option( self::LOCK );
		}
	}

	/** After a plugin update: the bundled home views' pages get the new files (PageRefresh's rules). */
	public static function maybeRefresh(): void {
		$print = self::fingerprint();
		if ( $print === '' || get_option( self::REFRESHED ) === $print ) {
			return;
		}
		if ( ! self::lock() ) {
			return;
		}

		try {
			foreach ( self::BUNDLED as $folder ) {
				$package = Package::bundled( $folder );
				if ( $package instanceof Package ) {
					PageRefresh::run( $package, 'home_view' );
				}
			}
			update_option( self::REFRESHED, $print, true );
		} finally {
			delete_option( self::LOCK );
		}
	}

	/** The bundled manifests' SHA-256s, or '' when one cannot be read. */
	private static function fingerprint(): string {
		$print = '';
		foreach ( self::BUNDLED as $folder ) {
			$path = Package::bundledDir( $folder ) . '/' . Package::MANIFEST;
			if ( ! is_readable( $path ) ) {
				return '';
			}
			$print .= (string) hash_file( 'sha256', $path );
		}

		return hash( 'sha256', $print );
	}

	/** One request at a time makes or refreshes the pages; a stale lock is taken over. */
	private static function lock(): bool {
		if ( add_option( self::LOCK, (string) time(), '', false ) ) {
			return true;
		}
		if ( time() - (int) get_option( self::LOCK ) < self::LOCK_TTL ) {
			return false;
		}
		update_option( self::LOCK, (string) time(), false );

		return true;
	}

	/** Whether $package offers a home view. */
	public static function offers( Package $package ): bool {
		$binding = $package->binding();

		return ( $binding['per'] ?? '' ) === 'brain' && ( $binding['home'] ?? false ) === true;
	}

	/** Whether the page is a home view: bound to an extension that offers one and is on. */
	public static function is( int $artifactId ): bool {
		$id = Binding::extensionId( $artifactId );
		if ( $id === '' || TurnedOff::isOff( $id ) ) {
			return false;
		}
		$package = Sandbox::package( $id );

		return $package instanceof Package && self::offers( $package );
	}

	/** Who gets the overview, on the home page and in a home view. */
	public static function maySee( int $userId ): bool {
		return $userId > 0 && user_can( $userId, Capabilities::CAP_MANAGE );
	}

	/**
	 * tomatio/store_feed: a home view's `overview`.
	 *
	 * @param mixed $docs
	 * @return mixed
	 */
	public static function feed( $docs, int $artifactId, string $collection, int $viewerId ) {
		if ( $collection !== self::FEED || ! self::is( $artifactId ) ) {
			return $docs;
		}
		if ( ! self::maySee( $viewerId ) ) {
			return [];
		}

		return HomeOverview::docs( HomeWorkspace::overview( $viewerId ), html_entity_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ) );
	}

	/**
	 * The home views among $posts (the pages a person may read): the
	 * brain's chosen one first, then the bundled ones in their order, then
	 * the oldest.
	 *
	 * @param array<int, \WP_Post> $posts
	 * @return list<array{id:int, title:string, url:string, sandbox:string}>
	 */
	public static function among( array $posts ): array {
		$order = [];
		foreach ( self::BUNDLED as $rank => $folder ) {
			$package = Package::bundled( $folder );
			if ( $package instanceof Package ) {
				$order[ $package->id() ] = $rank;
			}
		}

		$views = [];
		foreach ( $posts as $post ) {
			$id = (int) $post->ID;
			if ( ! self::is( $id ) ) {
				continue;
			}
			$views[] = [
				'id'      => $id,
				'rank'    => $order[ Binding::extensionId( $id ) ] ?? count( $order ),
				'title'   => html_entity_decode( (string) $post->post_title, ENT_QUOTES, 'UTF-8' ),
				'url'     => MembersAddress::url( $id ),
				'sandbox' => Sandbox::attribute( $id ),
			];
		}
		$first = (int) get_option( self::OPTION, 0 );
		usort( $views, static fn ( array $a, array $b ): int => [ $a['id'] !== $first, $a['rank'], $a['id'] ] <=> [ $b['id'] !== $first, $b['rank'], $b['id'] ] );

		return array_map( static fn ( array $view ): array => array_diff_key( $view, [ 'rank' => 0 ] ), $views );
	}
}
