<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Extensions;

use AgentBrain\Modules\Admin\HomeOverview;
use AgentBrain\Modules\Admin\HomeWorkspace;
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
 * Installing such an extension is a manager's decision, like any other
 * (Installer); the install screen says it reads the overview.
 */
final class HomeViews {

	/** The feed a home view reads. */
	public const FEED = 'overview';

	/** Optional: the artifact id of the home view shown first. Without it, the oldest. */
	public const OPTION = 'ab_home_view';

	public static function register(): void {
		add_filter( 'tomatio/store_feed', [ self::class, 'feed' ], 10, 4 );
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
	 * The home views among $posts (the pages a person may read), the
	 * brain's chosen one first, then the oldest.
	 *
	 * @param array<int, \WP_Post> $posts
	 * @return list<array{id:int, title:string, url:string, sandbox:string}>
	 */
	public static function among( array $posts ): array {
		$views = [];
		foreach ( $posts as $post ) {
			$id = (int) $post->ID;
			if ( ! self::is( $id ) ) {
				continue;
			}
			$views[] = [
				'id'      => $id,
				'title'   => html_entity_decode( (string) $post->post_title, ENT_QUOTES, 'UTF-8' ),
				'url'     => MembersAddress::url( $id ),
				'sandbox' => Sandbox::attribute( $id ),
			];
		}
		$first = (int) get_option( self::OPTION, 0 );
		usort( $views, static fn ( array $a, array $b ): int => [ $a['id'] !== $first, $a['id'] ] <=> [ $b['id'] !== $first, $b['id'] ] );

		return $views;
	}
}
