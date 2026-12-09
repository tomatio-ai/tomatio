<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Sharing;

use AgentBrain\Modules\Artifacts\HtmlFiles;
use AgentBrain\Modules\Extensions\Package;
use AgentBrain\Modules\Extensions\Switches;
use AgentBrain\Modules\Guests\Gate;
use AgentBrain\Modules\Identity\Capabilities;
use AgentBrain\Modules\Projects\TeamAccess;

/**
 * #1381 (B331): the Team page, /a/team on the members address, the third
 * page of the shared top bar (TíoDay | Magic Backlog | Team).
 *
 * It is not an artifact. Every member sees a different page (only the
 * projects and scopes they read), so nothing is stored: the page is the
 * bundled extension's files (extensions/team), and the access model
 * (Projects\TeamAccess) is computed for the signed-in member on every view
 * and handed to the page in a meta tag, as the top bar's links already
 * are (MembersRoute::extensionsMeta). It runs in the same sandboxed frame
 * as any members page, with the share-link policy.
 *
 * Never on a share link: this address exists only on the main site, signed
 * in. A guest, someone handed over or a signed-in account with no role
 * gets the uniform 404, and so does everyone while the switch is off
 * (Settings > Extensions). An artifact that already holds the slug "team"
 * keeps its address; the Team page then stays off the top bar.
 */
final class TeamPage {

	public const SLUG = 'team';

	/** The bundled package folder. */
	public const PACKAGE = 'team';

	/** The meta tag the page reads its model from. */
	public const META = 'tomatio-team';

	/** Whether the address is free (no artifact holds the slug). */
	public static function free(): bool {
		return MembersAddress::resolve( self::SLUG )['artifact_id'] === 0;
	}

	public static function url(): string {
		return home_url( '/a/' . self::SLUG );
	}

	/** Whether $uri is this page's address (any query). */
	public static function matches( string $uri ): bool {
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );

		return rtrim( $path, '/' ) === '/a/' . self::SLUG;
	}

	/**
	 * Who may open the page: a signed-in account on the brain. Not a guest,
	 * not someone handed over, not an account with no role here. What they
	 * see is still only what they read (TeamAccess).
	 */
	public static function maySee( int $actorId ): bool {
		if ( $actorId <= 0 || ! Switches::teamOn() || Gate::isGuest( $actorId ) ) {
			return false;
		}
		if ( (int) get_user_meta( $actorId, \AgentBrain\Modules\Projects\Visibility::META_LEFT, true ) > 0 ) {
			return false;
		}

		return user_can( $actorId, 'read' ) || user_can( $actorId, Capabilities::CAP_USE_MCP );
	}

	/**
	 * The document for the frame: the package's index.html with the top
	 * bar's links and this member's model in its head. Null when the
	 * package cannot be read.
	 */
	public static function document( int $actorId, string $extensionsMeta ): ?string {
		$package = Package::bundled( self::PACKAGE );
		if ( ! $package instanceof Package ) {
			return null;
		}
		$files = [];
		foreach ( $package->files() as $path => $bytes ) {
			$files[ $path ] = [
				'type' => str_ends_with( $path, '.html' ) ? 'text/html; charset=utf-8' : ( str_ends_with( $path, '.png' ) ? 'image/png' : 'application/octet-stream' ),
				'enc'  => 'base64',
				'data' => base64_encode( $bytes ),
				'size' => strlen( $bytes ),
			];
		}
		if ( ! isset( $files[ HtmlFiles::ENTRY ] ) ) {
			return null;
		}

		return HtmlSite::previewDocument( $files, '', '', $extensionsMeta . self::modelMeta( $actorId ) );
	}

	/** The member's model as a meta tag. */
	public static function modelMeta( int $actorId ): string {
		$json = wp_json_encode( TeamAccess::forViewer( $actorId ) );

		return is_string( $json ) ? '<meta name="' . self::META . '" content="' . esc_attr( $json ) . '">' : '';
	}
}
