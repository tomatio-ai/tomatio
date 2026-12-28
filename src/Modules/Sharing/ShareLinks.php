<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Sharing;

use AgentBrain\Core\Db;
use AgentBrain\Modules\Artifacts\Cpts;
use AgentBrain\Modules\Artifacts\ObjectAccess;
use AgentBrain\Modules\Artifacts\Preview;
use AgentBrain\Modules\Artifacts\ReviewLock;
use AgentBrain\Modules\Identity\Capabilities;
use AgentBrain\Modules\OAuth\DelegatedAuthority;

/**
 * Share-link service: mint / revoke / list / validate. A sha256 of the
 * token is the only lookup key; the raw token is returned exactly once by
 * mint(). #645: a public link (kind link) also keeps its token sealed under
 * the site's key material (PublicLinks, column token_box) so the home page
 * can show it; nothing else stores token material. Audit events reference
 * the link by row id and never carry token material.
 */
final class ShareLinks {

	public const STATUS_OK          = 'ok';
	public const STATUS_INVALID     = 'invalid';
	public const STATUS_EXPIRED     = 'expired';
	public const STATUS_REVOKED     = 'revoked';
	public const STATUS_UNAPPROVED  = 'unapproved';
	public const STATUS_IP_MISMATCH = 'ip_mismatch';
	public const STATUS_DISABLED    = 'disabled';

	/**
	 * ART-24 (#164): who a link admits as a named viewer. Every link is
	 * anonymous by default; only a link minted for named members may yield a
	 * signed viewer token (and only on an artifact with viewer identity on).
	 */
	public const VIEWER_ANONYMOUS = 'anonymous';
	public const VIEWER_MEMBERS   = 'members';

	public const VIEWER_MODES = [ self::VIEWER_ANONYMOUS, self::VIEWER_MEMBERS ];

	/**
	 * #286: who a link serves, decided by the operator (new links are PRIVATE
	 * by default). A public link serves anyone holding it (the pre-#286
	 * behaviour). A private link serves only a named viewer: the request must
	 * carry a valid ViewerToken for this link, so the viewer identity flow
	 * (viewer.json code exchange, ART-24) must happen before the page renders;
	 * an anonymous request is the uniform 404. A private link is always a
	 * members link (viewer_mode is forced), and only works on an artifact
	 * with viewer identity enabled — until it is, nobody can open it.
	 */
	public const PRIVACY_PRIVATE = 'private';
	public const PRIVACY_PUBLIC  = 'public';

	public const PRIVACY_MODES = [ self::PRIVACY_PRIVATE, self::PRIVACY_PUBLIC ];

	public static function table(): string {
		return Db::table( 'share_links' );
	}

	public static function createTableSql(): string {
		global $wpdb;

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		return "CREATE TABLE {$table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			artifact_id BIGINT(20) UNSIGNED NOT NULL,
			token_hash CHAR(64) NOT NULL,
			created_by BIGINT(20) UNSIGNED NOT NULL,
			created_at DATETIME NOT NULL,
			expires_at DATETIME NOT NULL,
			revoked_at DATETIME NULL,
			approved_at DATETIME NULL,
			ip_mode VARCHAR(16) NOT NULL DEFAULT 'off',
			kind VARCHAR(8) NOT NULL DEFAULT 'link',
			viewer_mode VARCHAR(16) NOT NULL DEFAULT 'anonymous',
			privacy VARCHAR(8) NOT NULL DEFAULT 'private',
			bound_ip_hash CHAR(64) NULL,
			first_open_at DATETIME NULL,
			last_open_at DATETIME NULL,
			open_count INT(10) UNSIGNED NOT NULL DEFAULT 0,
			token_box VARCHAR(255) NULL,
			name VARCHAR(64) NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY token_hash (token_hash),
			KEY artifact_id (artifact_id),
			KEY name (name)
		) {$charset};";
	}

	/**
	 * Lead of the artifact, a curator, or an ab_manage person. Agents never
	 * need ab_publish (which no agent can hold).
	 */
	public static function canManage( int $actorId, int $artifactId ): bool {
		if ( $actorId <= 0 || ! self::isArtifact( $artifactId ) ) {
			return false;
		}

		// B372: a person's rights, used by an agent, stop at the agent's scopes.
		return ObjectAccess::lentRightsReach( $actorId, $artifactId )
			&& ( ObjectAccess::userIsLead( $actorId, $artifactId ) || self::mayApprove( $actorId ) );
	}

	/**
	 * #1441: the account whose rights count for $actorId. An agent acting
	 * for a person (delegated authority, on unless the person limited the
	 * connection) counts as that person; any other agent, and any person,
	 * as itself.
	 */
	public static function authorityOf( int $actorId ): int {
		if ( ! self::isAgent( $actorId ) ) {
			return $actorId;
		}
		$person = DelegatedAuthority::personFor( $actorId );

		return $person > 0 ? $person : $actorId;
	}

	/**
	 * #1441: whether $actorId may approve share links and pages, as a
	 * curator or a manager, or as an AI acting for one.
	 */
	public static function mayApprove( int $actorId ): bool {
		foreach ( array_unique( [ $actorId, self::authorityOf( $actorId ) ] ) as $userId ) {
			if ( $userId > 0 && ( ObjectAccess::userIsCurator( $userId ) || user_can( $userId, Capabilities::CAP_MANAGE ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * B342: an artifact locked as "Review required" keeps every AI's link
	 * and page waiting, even an AI acting for a curator: a person approves.
	 */
	public static function lockedForAi( int $actorId, int $artifactId ): bool {
		return self::isAgent( $actorId ) && ReviewLock::isLocked( $artifactId );
	}

	/** B342: why an AI cannot approve a link of a locked artifact. */
	public static function reviewRequired( int $artifactId ): \WP_Error {
		return new \WP_Error(
			'ab_review_required',
			sprintf(
				/* translators: %s: address of the Share links panel. */
				__( 'This artifact is locked as "Review required": an AI cannot make its share links or page live, even when the person asks. A person approves it in the Share links panel at %s.', 'tomatio' ),
				self::approveUrl( $artifactId )
			),
			[ 'status' => 403 ]
		);
	}

	/** #1441: true when $actorId is an agent acting with a person's rights. */
	public static function actsForPerson( int $actorId ): bool {
		return self::authorityOf( $actorId ) !== $actorId;
	}

	/**
	 * #1441: where a person approves a waiting link or page: the share
	 * links panel on the artifact's own screen.
	 */
	public static function approveUrl( int $artifactId ): string {
		return function_exists( 'get_edit_post_link' ) ? (string) get_edit_post_link( $artifactId, 'raw' ) . '#ab-share-links' : '';
	}

	/**
	 * Discovery-time approximation: may this user manage share links of ANY artifact?
	 */
	public static function canManageAny( int $actorId ): bool {
		if ( $actorId <= 0 ) {
			return false;
		}

		if ( ObjectAccess::userIsCurator( $actorId ) || user_can( $actorId, Capabilities::CAP_MANAGE ) ) {
			return true;
		}

		$led = get_posts(
			[
				'post_type'      => Cpts::ARTIFACT_POST_TYPE,
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_key'       => Cpts::META_LEAD_AGENT, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => (string) $actorId, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			]
		);

		return $led !== [];
	}

	/**
	 * #1375: $neverExpires makes a link with no expiry (Policy::NEVER;
	 * expires_at reads null). $name gives a public link a friendly address
	 * (ShareNames). Either one, made by an agent, waits for approval.
	 *
	 * @return array{id:int,token:string,url:string,expires_at:?string,ip_mode:string,pending_approval:bool,kind:string,viewer_mode:string,privacy:string,name:?string}|\WP_Error
	 */
	public static function mint( int $artifactId, int $actorId, ?int $ttlSeconds = null, ?string $ipMode = null, ?string $clientIp = null, string $kind = EmbedPolicy::KIND_LINK, string $viewerMode = self::VIEWER_ANONYMOUS, string $privacy = self::PRIVACY_PRIVATE, bool $neverExpires = false, string $name = '' ) {
		global $wpdb;

		if ( Config::disabled() ) {
			return new \WP_Error( 'ab_sharing_disabled', __( 'Sharing is disabled on this site.', 'tomatio' ), [ 'status' => 403 ] );
		}

		if ( ! self::canManage( $actorId, $artifactId ) ) {
			return new \WP_Error( 'ab_forbidden', __( 'You do not have permission to do this.', 'tomatio' ), [ 'status' => 403 ] );
		}

		// #286: without a preview host the share address IS this site, so
		// there is nothing to prove. The old "previews are disabled" refusal
		// is gone: same-address mode works with no settings at all.
		$reachability = null;
		if ( Preview::configuredHost() !== '' ) {
			// #285: never mint a link the preview host cannot serve. The check is
			// cached (HostReachability) so this does no live HTTP per mint. A
			// check that could not run at all (outbound HTTP blocked) stays
			// allowed, flagged below — a finished check that did not verify is
			// proof of a dead link and refuses.
			$reachability = HostReachability::check();
			if ( ! HostReachability::allowsMint( $reachability ) ) {
				return new \WP_Error(
					'ab_preview_host_unreachable',
					sprintf(
						/* translators: 1: preview host, 2: outcome of the last reachability check. */
						__( 'This preview host does not reach this site: point its DNS or proxy at this site. Last check of %1$s: %2$s', 'tomatio' ),
						$reachability['host'],
						PreviewCheck::message( $reachability['result'] )
					),
					[ 'status' => 409, 'settings_url' => \AgentBrain\Modules\Admin\SettingsHub::url( 'sharing' ) ]
				);
			}
		}

		if ( self::mintedInLastHour( $actorId ) >= Config::mintRatePerHour() ) {
			return new \WP_Error( 'ab_share_rate_limited', __( 'Too many share links minted recently. Try again later.', 'tomatio' ), [ 'status' => 429 ] );
		}

		// ip_bind not given: fall back to the site default (ab_share_default_ip_mode).
		$mode  = Policy::effectiveIpMode( $ipMode ?? Config::defaultIpMode(), Config::enforceIpBinding() );
		$bound = null;
		if ( $mode === Policy::IP_FIXED ) {
			$ip    = $clientIp ?? Config::clientIp();
			$bound = $ip !== '' ? Config::ipHash( $ip ) : '';
			if ( $bound === '' ) {
				return new \WP_Error( 'ab_share_no_ip', __( 'Cannot bind to the minting client IP: it could not be determined.', 'tomatio' ), [ 'status' => 422 ] );
			}
		}

		$kind     = EmbedPolicy::normalizeKind( $kind );
		$privacy  = self::normalizePrivacy( $privacy );
		$name     = ShareNames::normalize( $name );
		if ( $name !== '' ) {
			// #1375: a name can be guessed, so only a public plain link gets one.
			if ( $privacy !== self::PRIVACY_PUBLIC || $kind !== EmbedPolicy::KIND_LINK ) {
				return new \WP_Error( 'ab_share_name_public_only', __( 'A link name works only on a public link (privacy public, kind link). Private links keep their random address.', 'tomatio' ), [ 'status' => 422 ] );
			}
			$free = ShareNames::check( $name, $artifactId, time() );
			if ( $free instanceof \WP_Error ) {
				return $free;
			}
		}
		// A private link only serves named viewers, so it is always a members
		// link: the viewer code exchange must be able to name them.
		$viewer   = $privacy === self::PRIVACY_PRIVATE ? self::VIEWER_MEMBERS : self::normalizeViewerMode( $viewerMode );
		$now      = time();
		$expires  = $now + EmbedPolicy::ttlFor( $kind, $ttlSeconds );
		$token    = Token::generate();
		// #230: a pure agent identity (no person acting via it) may only
		// propose a link — it is created pending_approval whatever the global
		// ab_share_require_approval default, and a person approves it live.
		// #1441: an agent acting for a person (delegated authority, on unless
		// the person limited the connection) has that person's rights: what
		// they could make live themselves, it makes live.
		$asPerson = self::actsForPerson( $actorId );
		$pending  = ( Config::requireApproval() && ! self::mayApprove( $actorId ) )
			|| ( Capabilities::isPureAgent( $actorId ) && ! $asPerson )
			// #1375: a link that never expires, or has a name, waits for a
			// curator when an agent makes it on its own or on a limited connection.
			|| ( ( $neverExpires || $name !== '' ) && self::isAgent( $actorId ) && ! $asPerson )
			// B342: "Review required" wins over a person's rights.
			|| self::lockedForAi( $actorId, $artifactId );
		$expiresAt = $neverExpires ? Policy::NEVER : gmdate( 'Y-m-d H:i:s', $expires );
		$inserted  = $wpdb->insert(
			self::table(),
			[
				'artifact_id'   => $artifactId,
				'token_hash'    => Token::hash( $token ),
				'created_by'    => $actorId,
				'created_at'    => gmdate( 'Y-m-d H:i:s', $now ),
				'expires_at'    => $expiresAt,
				'approved_at'   => $pending ? null : gmdate( 'Y-m-d H:i:s', $now ),
				'ip_mode'       => $mode,
				'bound_ip_hash' => $bound,
				'kind'          => $kind,
				'viewer_mode'   => $viewer,
				'privacy'       => $privacy,
				'name'          => $name !== '' ? $name : null,
			],
			[ '%d', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' ]
		);

		if ( ! $inserted ) {
			return new \WP_Error( 'ab_share_failed', __( 'Could not create the share link.', 'tomatio' ), [ 'status' => 500 ] );
		}

		$id = (int) $wpdb->insert_id;
		// #645: a public link keeps its token, sealed, for the home page.
		// A separate write, so a failure to seal never fails the mint.
		if ( PublicLinks::qualifies( $privacy, $kind ) && ! PublicLinks::store( $id, $token ) && $name !== '' ) {
			// A name is served from the sealed token: without it the name could never open.
			$wpdb->delete( self::table(), [ 'id' => $id ], [ '%d' ] );

			return new \WP_Error( 'ab_share_seal', __( 'A named link needs the site\'s key material (AUTH_KEY and AUTH_SALT in wp-config.php), and it could not be used. Nothing was created.', 'tomatio' ), [ 'status' => 500 ] );
		}
		if ( $name !== '' ) {
			ShareNames::forgetMove( $name, $now );
		}
		if ( $asPerson && ! $pending ) {
			DelegatedAuthority::record( $actorId, self::authorityOf( $actorId ), 'share_link_live', 'share_link', (string) $id, [ 'artifact_id' => $artifactId, 'name' => $name !== '' ? $name : null ] );
		}
		self::audit( $actorId, 'share_link_minted', 'ok', $id, [ 'artifact_id' => $artifactId, 'ip_mode' => $mode, 'pending_approval' => $pending, 'kind' => $kind, 'viewer_mode' => $viewer, 'privacy' => $privacy, 'never_expires' => $neverExpires, 'name' => $name !== '' ? $name : null ] );

		$result = [
			'id'               => $id,
			'token'            => $token,
			'url'              => $name !== '' ? ShareNames::url( $name ) : self::url( $artifactId, $token ),
			'expires_at'       => $neverExpires ? null : gmdate( 'c', $expires ),
			'ip_mode'          => $mode,
			'pending_approval' => $pending,
			'kind'             => $kind,
			'viewer_mode'      => $viewer,
			'privacy'          => $privacy,
			'name'             => $name !== '' ? $name : null,
		];
		if ( $pending ) {
			$result['approve_at'] = self::approveUrl( $artifactId );
			$result['next']       = self::waitingNote( $artifactId );
		}

		// The host was saved but the reachability check cannot run on this
		// server (outbound HTTP blocked): allowed, visibly unverified.
		if ( $reachability !== null && $reachability['result'] === PreviewCheck::UNKNOWN ) {
			$result['preview_host_check'] = 'unverified';
		}

		return $result;
	}

	/**
	 * #286: the address share links are served from. A configured preview
	 * host wins (https, its own certificate); otherwise the site's own
	 * address (same-address mode), keeping home_url()'s scheme and port so
	 * plain-http local installs produce working links too.
	 */
	public static function baseUrl(): string {
		if ( Preview::configuredHost() !== '' ) {
			return 'https://' . Preview::configuredHost();
		}

		return untrailingslashit( home_url() );
	}

	public static function url( int $artifactId, string $token ): string {
		return sprintf( '%s/share/%d/%s', self::baseUrl(), $artifactId, $token );
	}

	/**
	 * #645: the full URL of the artifact's newest live public link (not
	 * revoked, not expired, approved, kind link), or null. Null too when
	 * its stored token does not open (for example after the site keys
	 * changed); never throws.
	 */
	public static function publicUrlFor( int $artifactId ): ?string {
		if ( ! self::isServable( $artifactId > 0 ? get_post( $artifactId ) : null ) ) {
			return null;
		}

		return PublicLinks::urlsFor( [ $artifactId ] )[ $artifactId ] ?? null;
	}

	/**
	 * publicUrlFor() for many artifacts in one query.
	 *
	 * @param array<int, int> $artifactIds
	 * @return array<int, string> artifact id => URL, only those with a live public link.
	 */
	public static function publicUrlsFor( array $artifactIds ): array {
		return PublicLinks::urlsFor( $artifactIds );
	}

	/**
	 * Every stored value predating ART-24 (#164) reads as anonymous.
	 */
	public static function normalizeViewerMode( string $mode ): string {
		return $mode === self::VIEWER_MEMBERS ? self::VIEWER_MEMBERS : self::VIEWER_ANONYMOUS;
	}

	/**
	 * #286: values predating the privacy column read as public, matching how
	 * they behaved when they were minted.
	 */
	public static function normalizePrivacy( string $privacy ): string {
		return $privacy === self::PRIVACY_PUBLIC ? self::PRIVACY_PUBLIC : self::PRIVACY_PRIVATE;
	}

	/**
	 * @return true|\WP_Error
	 */
	public static function revoke( int $linkId, int $actorId ) {
		global $wpdb;

		$row = self::find( $linkId );
		if ( ! $row || ! self::canManage( $actorId, (int) $row['artifact_id'] ) ) {
			return new \WP_Error( 'ab_forbidden', __( 'You do not have permission to do this.', 'tomatio' ), [ 'status' => 403 ] );
		}

		if ( $row['revoked_at'] === null ) {
			$wpdb->update( self::table(), [ 'revoked_at' => gmdate( 'Y-m-d H:i:s' ) ], [ 'id' => $linkId ], [ '%s' ], [ '%d' ] );
			self::audit( $actorId, 'share_link_revoked', 'ok', $linkId, [ 'artifact_id' => (int) $row['artifact_id'], 'name' => self::nameOf( $row ) ] );
		}
		PublicLinks::forget( $linkId );

		return true;
	}

	/**
	 * @return true|\WP_Error
	 */
	public static function approve( int $linkId, int $actorId ) {
		global $wpdb;

		$row = self::find( $linkId );
		if ( ! $row || ! self::mayApprove( $actorId ) || ! ObjectAccess::lentRightsReach( $actorId, (int) $row['artifact_id'] ) ) {
			return new \WP_Error( 'ab_forbidden', __( 'You do not have permission to do this.', 'tomatio' ), [ 'status' => 403 ] );
		}

		if ( $row['approved_at'] === null && self::lockedForAi( $actorId, (int) $row['artifact_id'] ) ) {
			return self::reviewRequired( (int) $row['artifact_id'] );
		}

		if ( $row['approved_at'] === null ) {
			$wpdb->update( self::table(), [ 'approved_at' => gmdate( 'Y-m-d H:i:s' ) ], [ 'id' => $linkId ], [ '%s' ], [ '%d' ] );
			self::audit( $actorId, 'share_link_approved', 'ok', $linkId, [ 'artifact_id' => (int) $row['artifact_id'] ] );
			if ( self::actsForPerson( $actorId ) ) {
				DelegatedAuthority::record( $actorId, self::authorityOf( $actorId ), 'share_link_approve', 'share_link', (string) $linkId, [ 'artifact_id' => (int) $row['artifact_id'] ] );
			}
		}

		return true;
	}

	/**
	 * #1441: approve one waiting link of an artifact ($linkId), or all of
	 * them (0), its promoted page included.
	 *
	 * @return array{artifact_id:int, approved:array<int, int>, say:string}|\WP_Error
	 */
	public static function approveWaiting( int $artifactId, int $actorId, int $linkId = 0 ) {
		global $wpdb;

		if ( ! self::canManage( $actorId, $artifactId ) || ! self::mayApprove( $actorId ) ) {
			return new \WP_Error( 'ab_forbidden', __( 'Only a curator or a manager, or an AI acting for one on a connection they did not limit, can approve a share link.', 'tomatio' ), [ 'status' => 403 ] );
		}
		if ( self::lockedForAi( $actorId, $artifactId ) ) {
			return self::reviewRequired( $artifactId );
		}

		$table = self::table();
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point.
		$ids = $wpdb->get_col(
			Db::prepare(
				"SELECT id FROM {$table} WHERE artifact_id = %d AND approved_at IS NULL AND revoked_at IS NULL" . ( $linkId > 0 ? ' AND id = %d' : '' ),
				$linkId > 0 ? [ $artifactId, $linkId ] : [ $artifactId ]
			)
		);
		// phpcs:enable

		$approved = [];
		foreach ( is_array( $ids ) ? $ids : [] as $id ) {
			if ( self::approve( (int) $id, $actorId ) === true ) {
				$approved[] = (int) $id;
			}
		}

		if ( $approved === [] ) {
			return new \WP_Error( 'ab_share_nothing_waiting', $linkId > 0 ? __( 'That link is not waiting for approval: it is already live, turned off, or not a link of this artifact.', 'tomatio' ) : __( 'No link of this artifact is waiting for approval.', 'tomatio' ), [ 'status' => 404 ] );
		}

		$page = PromotedPages::forArtifact( $artifactId );

		return [
			'artifact_id' => $artifactId,
			'approved'    => $approved,
			'say'         => $page !== null && in_array( (int) $page['link_id'], $approved, true )
				/* translators: %s: page address. */
				? sprintf( __( 'Live: %s', 'tomatio' ), (string) $page['url'] )
				/* translators: %d: number of links. */
				: sprintf( _n( '%d share link is live.', '%d share links are live.', count( $approved ), 'tomatio' ), count( $approved ) ),
		];
	}

	/**
	 * Links of an artifact (never includes token material or the IP hash).
	 * #1367: an invite's own link is not listed; the invite is (Access list).
	 *
	 * @return array<int, array<string, mixed>>|\WP_Error
	 */
	public static function listForArtifact( int $artifactId, int $actorId ) {
		if ( ! self::canManage( $actorId, $artifactId ) ) {
			return new \WP_Error( 'ab_forbidden', __( 'You do not have permission to do this.', 'tomatio' ), [ 'status' => 403 ] );
		}

		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table name from Db::table().
		$rows = Db::getResults( "SELECT id, artifact_id, created_by, created_at, expires_at, revoked_at, approved_at, ip_mode, kind, viewer_mode, privacy, bound_ip_hash, first_open_at, last_open_at, open_count, name FROM {$table} WHERE artifact_id = %d AND kind <> %s ORDER BY id DESC", [ $artifactId, ArtifactInvites::KIND ] );
		$now   = time();
		$out   = [];

		foreach ( $rows as $row ) {
			$out[] = [
				'id'            => (int) $row['id'],
				'artifact_id'   => (int) $row['artifact_id'],
				'created_by'    => (int) $row['created_by'],
				'created_at'    => (string) $row['created_at'],
				// #1375: null for a link that never expires.
				'expires_at'    => Policy::isNever( (string) $row['expires_at'] ) ? null : (string) $row['expires_at'],
				'name'          => self::nameOf( $row ),
				'url'           => self::nameOf( $row ) !== null ? ShareNames::url( (string) self::nameOf( $row ) ) : null,
				'revoked_at'    => $row['revoked_at'],
				'ip_mode'       => (string) $row['ip_mode'],
				'kind'          => EmbedPolicy::normalizeKind( (string) ( $row['kind'] ?? '' ) ),
				'viewer_mode'   => self::normalizeViewerMode( (string) ( $row['viewer_mode'] ?? '' ) ),
				'privacy'       => self::normalizePrivacy( (string) ( $row['privacy'] ?? '' ) ),
				'ip_bound'      => ! empty( $row['bound_ip_hash'] ),
				'first_open_at' => $row['first_open_at'],
				'last_open_at'  => $row['last_open_at'],
				'open_count'    => (int) $row['open_count'],
				'status'        => self::displayStatus( $row, $now ),
			];
		}

		return $out;
	}

	/**
	 * Links that still open, across every document $actorId may manage,
	 * newest first (#751: the Grants page lists what is public).
	 *
	 * @return array<int, array{id:int, artifact_id:int, created_by:int, created_at:string, expires_at:?string, name:?string, kind:string, viewer_mode:string, privacy:string, open_count:int, last_open_at:?string, approved:bool}>
	 */
	public static function live( int $actorId, int $limit = 200 ): array {
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table name from Db::table().
		$rows = Db::getResults( "SELECT id, artifact_id, created_by, created_at, expires_at, approved_at, kind, viewer_mode, privacy, last_open_at, open_count, name FROM {$table} WHERE revoked_at IS NULL AND kind <> %s ORDER BY id DESC LIMIT %d", [ ArtifactInvites::KIND, max( 1, $limit ) ] );
		$now  = time();
		$out  = [];

		foreach ( $rows as $row ) {
			$artifactId = (int) $row['artifact_id'];
			if ( Policy::isExpired( (string) $row['expires_at'], $now ) || ! self::canManage( $actorId, $artifactId ) ) {
				continue;
			}
			$out[] = [
				'id'           => (int) $row['id'],
				'artifact_id'  => $artifactId,
				'created_by'   => (int) $row['created_by'],
				'created_at'   => (string) $row['created_at'],
				'expires_at'   => Policy::isNever( (string) $row['expires_at'] ) ? null : (string) $row['expires_at'],
				'name'         => self::nameOf( $row ),
				'kind'         => EmbedPolicy::normalizeKind( (string) ( $row['kind'] ?? '' ) ),
				'viewer_mode'  => self::normalizeViewerMode( (string) ( $row['viewer_mode'] ?? '' ) ),
				'privacy'      => self::normalizePrivacy( (string) ( $row['privacy'] ?? '' ) ),
				'open_count'   => (int) $row['open_count'],
				'last_open_at' => $row['last_open_at'] !== null ? (string) $row['last_open_at'] : null,
				'approved'     => $row['approved_at'] !== null,
			];
		}

		return $out;
	}

	/**
	 * #1375: gives a public link a friendly name, or a new one. The old
	 * name redirects to the new one for 30 days (and is held that long).
	 * The token address keeps working. A rename by an agent puts the link
	 * back to waiting for approval.
	 *
	 * @return array{id:int, name:string, url:string, pending_approval:bool}|\WP_Error
	 */
	public static function rename( int $linkId, int $actorId, string $name ) {
		global $wpdb;

		if ( Config::disabled() ) {
			return new \WP_Error( 'ab_sharing_disabled', __( 'Sharing is disabled on this site.', 'tomatio' ), [ 'status' => 403 ] );
		}

		$row = self::find( $linkId );
		if ( ! $row || ! self::canManage( $actorId, (int) $row['artifact_id'] ) || $row['revoked_at'] !== null ) {
			return new \WP_Error( 'ab_forbidden', __( 'You do not have permission to do this.', 'tomatio' ), [ 'status' => 403 ] );
		}

		if ( ! PublicLinks::qualifies( (string) $row['privacy'], (string) $row['kind'] ) ) {
			return new \WP_Error( 'ab_share_name_public_only', __( 'A link name works only on a public link (privacy public, kind link). Private links keep their random address.', 'tomatio' ), [ 'status' => 422 ] );
		}

		if ( PublicLinks::open( $row ) === null ) {
			return new \WP_Error( 'ab_share_name_no_token', __( 'This link\'s address is not stored on the brain, so a name cannot point at it. Make a new public link with the name instead.', 'tomatio' ), [ 'status' => 409 ] );
		}

		$now        = time();
		$name       = ShareNames::normalize( $name );
		$old        = (string) ( self::nameOf( $row ) ?? '' );
		$artifactId = (int) $row['artifact_id'];
		// #1441: an agent acting for a person renames as that person would.
		$pending    = $row['approved_at'] === null || ( self::isAgent( $actorId ) && ! self::actsForPerson( $actorId ) ) || self::lockedForAi( $actorId, $artifactId );

		if ( $name !== $old ) {
			$free = ShareNames::check( $name, $artifactId, $now, $linkId );
			if ( $free instanceof \WP_Error ) {
				return $free;
			}

			$fields = [ 'name' => $name ];
			if ( $pending ) {
				$fields['approved_at'] = null;
			}
			$wpdb->update( self::table(), $fields, [ 'id' => $linkId ], array_fill( 0, count( $fields ), '%s' ), [ '%d' ] );
			ShareNames::recordMove( $old, $name, $linkId, $artifactId, $now );
			self::audit( $actorId, 'share_link_renamed', 'ok', $linkId, [ 'artifact_id' => $artifactId, 'from' => $old !== '' ? $old : null, 'to' => $name, 'pending_approval' => $pending ] );
		}

		return [
			'id'               => $linkId,
			'name'             => $name,
			'url'              => ShareNames::url( $name ),
			'pending_approval' => $pending,
		];
	}

	/**
	 * #1441: what a waiting link or page needs, in one line, with where.
	 */
	public static function waitingNote( int $artifactId ): string {
		return sprintf(
			/* translators: %s: the artifact's admin screen address. */
			__( 'Waiting for a curator. A curator approves it in the Share links panel at %s, or their AI does with artifact-share-approve. An AI connected as a curator that is not limited makes it live at once.', 'tomatio' ),
			self::approveUrl( $artifactId )
		);
	}

	/**
	 * The friendly name of a link row, or null.
	 *
	 * @param array<string, mixed> $row
	 */
	public static function nameOf( array $row ): ?string {
		$name = isset( $row['name'] ) ? (string) $row['name'] : '';

		return $name !== '' ? $name : null;
	}

	/**
	 * #1375: any agent identity, also one a person acts through.
	 */
	private static function isAgent( int $userId ): bool {
		$user = $userId > 0 ? get_userdata( $userId ) : false;

		return $user instanceof \WP_User && in_array( Capabilities::ROLE_AGENT, (array) $user->roles, true );
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private static function displayStatus( array $row, int $now ): string {
		if ( $row['revoked_at'] !== null ) {
			return 'revoked';
		}
		if ( Policy::isExpired( (string) $row['expires_at'], $now ) ) {
			return 'expired';
		}

		return $row['approved_at'] === null ? 'pending_approval' : 'active';
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function find( int $linkId ): ?array {
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table name from Db::table().
		$rows = Db::getResults( "SELECT * FROM {$table} WHERE id = %d", [ $linkId ] );

		return $rows[0] ?? null;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function findByToken( string $token ): ?array {
		if ( ! Token::isWellFormed( $token ) ) {
			return null;
		}

		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table name from Db::table().
		$rows = Db::getResults( "SELECT * FROM {$table} WHERE token_hash = %s", [ Token::hash( $token ) ] );

		return $rows[0] ?? null;
	}

	/**
	 * Validates a presented token for an artifact. Revocation, expiry and IP
	 * binding are evaluated on every call (no caching). Any non-ok status must
	 * be rendered as the same 404.
	 *
	 * @return array{status:string,link:array<string,mixed>|null}
	 */
	public static function validate( string $token, int $artifactId, string $clientIpHash, ?int $now = null ): array {
		if ( Config::disabled() ) {
			return [ 'status' => self::STATUS_DISABLED, 'link' => null ];
		}

		$link = self::findByToken( $token );
		if ( $link === null || (int) $link['artifact_id'] !== $artifactId || ! self::isServable( $artifactId > 0 ? get_post( $artifactId ) : null ) ) {
			return [ 'status' => self::STATUS_INVALID, 'link' => null ];
		}

		return self::evaluate( $link, $clientIpHash, $now ?? time() );
	}

	/**
	 * Revocation, expiry, approval and IP binding of an already-found link
	 * (shared by token validation and the embed cookie re-check).
	 *
	 * @param array<string, mixed> $link
	 * @return array{status:string,link:array<string,mixed>|null}
	 */
	public static function evaluate( array $link, string $clientIpHash, int $now ): array {
		global $wpdb;

		$id = (int) $link['id'];

		if ( $link['revoked_at'] !== null ) {
			self::audit( 0, 'share_link_revoked_access_attempt', 'denied', $id, [] );

			return [ 'status' => self::STATUS_REVOKED, 'link' => $link ];
		}

		if ( Policy::isExpired( (string) $link['expires_at'], $now ) ) {
			self::audit( 0, 'share_link_expired_access_attempt', 'denied', $id, [] );

			return [ 'status' => self::STATUS_EXPIRED, 'link' => $link ];
		}

		if ( $link['approved_at'] === null ) {
			return [ 'status' => self::STATUS_UNAPPROVED, 'link' => $link ];
		}

		$mode = Policy::effectiveIpMode( (string) $link['ip_mode'], Config::enforceIpBinding() );
		if ( $mode !== Policy::IP_OFF ) {
			$bound = $link['bound_ip_hash'] !== null ? (string) $link['bound_ip_hash'] : null;

			if ( $bound === null && $mode === Policy::IP_FIRST_OPEN && $clientIpHash !== '' ) {
				$table = self::table();
				// Atomic bind: only the first opener wins the NULL -> hash update.
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table name from Db::table().
				$wpdb->query( Db::prepare( "UPDATE {$table} SET bound_ip_hash = %s WHERE id = %d AND bound_ip_hash IS NULL", [ $clientIpHash, $id ] ) );
				$fresh = self::find( $id );
				$bound = $fresh !== null && $fresh['bound_ip_hash'] !== null ? (string) $fresh['bound_ip_hash'] : null;
			}

			if ( ! Policy::ipMatches( $mode, $bound, $clientIpHash ) || $bound === null ) {
				self::audit( 0, 'share_link_ip_mismatch', 'denied', $id, [ 'ip_mode' => $mode ] );

				return [ 'status' => self::STATUS_IP_MISMATCH, 'link' => $link ];
			}
		}

		return [ 'status' => self::STATUS_OK, 'link' => $link ];
	}

	public static function recordOpen( int $linkId ): void {
		global $wpdb;

		$table = self::table();
		$now   = gmdate( 'Y-m-d H:i:s' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table name from Db::table().
		$wpdb->query( Db::prepare( "UPDATE {$table} SET open_count = open_count + 1, last_open_at = %s, first_open_at = COALESCE(first_open_at, %s) WHERE id = %d", [ $now, $now, $linkId ] ) );
		self::audit( 0, 'share_link_viewed', 'ok', $linkId, [] );
	}

	private static function mintedInLastHour( int $actorId ): int {
		global $wpdb;

		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table name from Db::table().
		return (int) $wpdb->get_var( Db::prepare( "SELECT COUNT(*) FROM {$table} WHERE created_by = %d AND created_at >= %s", [ $actorId, gmdate( 'Y-m-d H:i:s', time() - 3600 ) ] ) );
	}

	private static function isArtifact( int $artifactId ): bool {
		$post = $artifactId > 0 ? get_post( $artifactId ) : null;

		return $post !== null && $post->post_type === Cpts::ARTIFACT_POST_TYPE;
	}

	/**
	 * An artifact may be served through a share link only while it exists and
	 * has not been trashed (or is an unsaved auto-draft).
	 *
	 * @param \WP_Post|null|false $post
	 */
	public static function isServable( $post ): bool {
		return $post instanceof \WP_Post
			&& $post->post_type === Cpts::ARTIFACT_POST_TYPE
			&& ! in_array( $post->post_status, [ 'trash', 'auto-draft' ], true )
			// #994: a page whose extension is turned off is the uniform 404, like a missing one.
			&& ! \AgentBrain\Modules\Extensions\TurnedOff::pageOff( (int) $post->ID );
	}

	/**
	 * Revokes every still-live link of an artifact (system action, no actor
	 * permission check): used on unpublish / trash / delete.
	 *
	 * @return int Number of links revoked.
	 */
	public static function revokeAllForArtifact( int $artifactId, string $reason = '' ): int {
		global $wpdb;

		if ( $artifactId <= 0 ) {
			return 0;
		}

		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table name from Db::table().
		$rows = Db::getResults( "SELECT id, name FROM {$table} WHERE artifact_id = %d AND revoked_at IS NULL", [ $artifactId ] );
		$now  = gmdate( 'Y-m-d H:i:s' );

		foreach ( $rows as $row ) {
			$id = (int) $row['id'];
			$wpdb->update( self::table(), [ 'revoked_at' => $now ], [ 'id' => $id ], [ '%s' ], [ '%d' ] );
			self::audit( 0, 'share_link_revoked', 'ok', $id, [ 'artifact_id' => $artifactId, 'reason' => $reason, 'name' => self::nameOf( $row ) ] );
			PublicLinks::forget( $id );
		}

		return count( $rows );
	}

	/**
	 * @param array<string, mixed> $meta Never token material.
	 */
	public static function audit( int $actorId, string $event, string $status, int $linkId, array $meta ): void {
		\AgentBrain\Core\Hooks::action(
			'audit',
			[
				'actor_id'    => $actorId,
				'event'       => $event,
				'status'      => $status,
				'object_type' => 'share_link',
				'object_id'   => (string) $linkId,
				'meta'        => $meta,
			]
		);
	}
}
