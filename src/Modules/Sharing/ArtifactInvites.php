<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Sharing;

use AgentBrain\Core\AuthorizedBy;
use AgentBrain\Core\Db;
use AgentBrain\Modules\Artifacts\Cpts;
use AgentBrain\Modules\Artifacts\ObjectAccess;
use AgentBrain\Modules\Identity\Capabilities;
use AgentBrain\Modules\Projects\ScopeKind;
use AgentBrain\Modules\Provenance\ScopeGuard;
use WP_Error;

/**
 * #1367 (B321): invite people to one artifact by email.
 *
 * The owner of an artifact (its lead, the person behind the lead agent, a
 * curator or a manager: the people who may manage its share links) enters
 * email addresses and picks "view" or "view and comment". Each invitee
 * gets an email with a link to the invite page (InvitePage, /invite/{token}
 * on this site). There they ask for a one-time code, sent to the same
 * address, and type it in. No password, no brain account.
 *
 * What a correct code opens: the invite's own private share link (one per
 * invite, kind KIND, never listed with the other share links). The invite
 * page hands a single-use 60 second ticket to the share address, which
 * swaps it for a session: a random secret in an HttpOnly cookie scoped to
 * that link's path, kept here only as a hash (session_hash), for at most
 * SESSION_TTL and never past the invite's expiry. ShareRoute sends every
 * request on an invite link to InviteRoute, which checks that session and
 * the invite on each request (Remove and expiry act at once) and serves
 * only the page, its files and, for "view and comment", the comments page
 * (InviteComments). The data store, uploads, brain reads, ask, the viewer
 * exchange and every other path answer the uniform 404, and no viewer
 * token is ever issued on an invite link, so no other route of the brain
 * accepts anything an invitee holds. Each correct code also changes the
 * link's token and the session, so an older address or session stops.
 *
 * Two decisions (defaults of the issue, to confirm before merge):
 *  1. An address that belongs to a person with an account on this brain
 *     gives that account read access to this one artifact (userHasAccess(),
 *     read through ObjectAccess and ScopeVisibility); they sign in as usual
 *     and the invite page sends them to the members address. No code.
 *  2. On an artifact in a private scope (ScopeKind::PRIVATE), only the
 *     scope's owner (or one of their agents) sends invites at once. Anyone
 *     else's invite is held (STATUS_HELD, nothing sent) until the scope
 *     owner approves it: the same "held for the person who owns it" path
 *     the restricted-source guard (ScopeGuard) uses.
 *
 * Stored hashed: the invite link token (token_hash), the code (code_hash,
 * an HMAC bound to the invite) and the ticket (ticket_hash). Codes are
 * rate-limited per address and per IP (CodeLimits). Every invite, open,
 * removal and failed code goes to the audit log.
 */
final class ArtifactInvites {

	/** The share-link kind of an invite's own link (share_links.kind). */
	public const KIND = 'invite';

	public const ROLE_VIEW    = 'view';
	public const ROLE_COMMENT = 'comment';
	public const ROLES        = [ self::ROLE_VIEW, self::ROLE_COMMENT ];

	public const STATUS_ACTIVE  = 'active';
	public const STATUS_HELD    = 'held';
	public const STATUS_REMOVED = 'removed';

	/** A code works this long, for this many tries. */
	public const CODE_TTL      = 600;
	public const CODE_ATTEMPTS = 5;

	/** A ticket from the invite page to the share address works this long, once. */
	public const TICKET_TTL = 60;

	/** An invitee session lasts at most this long (then a new code). */
	public const SESSION_TTL = 7 * DAY_IN_SECONDS;

	/** The invitee session cookie (path-scoped to the invite's link). */
	public const COOKIE = 'ab_invite_session';

	/** At most this many addresses in one call. */
	public const MAX_BATCH = 50;

	/** Link expiry when the invite has none (the share-link ceiling). */
	private const OPEN_ENDED = Policy::MAX_TTL;

	/** @var array<string, array<string, mixed>|null> per-request cache of accountInvite(). */
	private static array $access = [];

	public static function table(): string {
		return Db::table( 'artifact_invites' );
	}

	public static function createTableSql(): string {
		global $wpdb;

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		return "CREATE TABLE {$table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			artifact_id BIGINT(20) UNSIGNED NOT NULL,
			email VARCHAR(191) NOT NULL,
			role VARCHAR(16) NOT NULL DEFAULT 'view',
			status VARCHAR(16) NOT NULL DEFAULT 'active',
			user_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			link_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			token_hash CHAR(64) NOT NULL,
			invited_by BIGINT(20) UNSIGNED NOT NULL,
			created_at DATETIME NOT NULL,
			expires_at DATETIME NULL,
			last_sent_at DATETIME NULL,
			last_opened_at DATETIME NULL,
			open_count INT(10) UNSIGNED NOT NULL DEFAULT 0,
			removed_at DATETIME NULL,
			code_hash CHAR(64) NULL,
			code_expires INT(10) UNSIGNED NOT NULL DEFAULT 0,
			code_attempts INT(10) UNSIGNED NOT NULL DEFAULT 0,
			ticket_hash CHAR(64) NULL,
			ticket_expires INT(10) UNSIGNED NOT NULL DEFAULT 0,
			session_hash CHAR(64) NULL,
			session_expires INT(10) UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY token_hash (token_hash),
			KEY artifact_email (artifact_id, email),
			KEY user_id (user_id)
		) {$charset};";
	}

	/* ------------------------------------------------------------------ */
	/* Who may do what                                                     */
	/* ------------------------------------------------------------------ */

	/**
	 * Who may invite to, and see the Access list of, an artifact: the
	 * people who may manage its share links, and the person behind its
	 * lead agent.
	 */
	public static function canManage( int $actorId, int $artifactId ): bool {
		if ( $actorId <= 0 || ! self::isArtifact( $artifactId ) || self::isGuestAccount( $actorId ) ) {
			return false;
		}

		return ShareLinks::canManage( $actorId, $artifactId )
			|| ( ObjectAccess::userIsBehindLead( $actorId, $artifactId ) && ObjectAccess::lentRightsReach( $actorId, $artifactId ) );
	}

	/**
	 * Decision 2: the person whose approval an invite needs before it is
	 * sent, or 0 when it goes out at once. Only an artifact in a private
	 * scope needs one, and never when the scope's owner (or one of their
	 * agents, or an agent acting for them) is the one inviting.
	 */
	public static function approverFor( int $actorId, int $artifactId ): int {
		$scopeId = (int) get_post_meta( $artifactId, Cpts::META_SCOPE_ID, true );
		if ( $scopeId <= 0 || ScopeKind::of( $scopeId ) !== ScopeKind::PRIVATE ) {
			return 0;
		}
		$owner = ScopeKind::owner( $scopeId );
		if ( $owner <= 0 ) {
			return 0;
		}

		return self::actsFor( $actorId, $owner ) ? 0 : $owner;
	}

	/** $actorId is $personId, one of their agents, or acting for them. */
	private static function actsFor( int $actorId, int $personId ): bool {
		return $actorId === $personId
			|| AuthorizedBy::id() === $personId
			|| in_array( $actorId, ScopeGuard::ownAgents( $personId ), true );
	}

	/* ------------------------------------------------------------------ */
	/* Owner actions                                                       */
	/* ------------------------------------------------------------------ */

	/**
	 * Invite addresses to an artifact. An address already invited (and not
	 * removed) gets its role and expiry updated and the email sent again.
	 *
	 * @param string[]    $emails
	 * @param string|null $expiresAt "Y-m-d" or "Y-m-d H:i:s" (UTC), or null for no expiry.
	 * @return array{invited:array<int, array<string, mixed>>, skipped:array<int, array{email:string, reason:string}>}|WP_Error
	 */
	public static function invite( int $actorId, int $artifactId, array $emails, string $role = self::ROLE_VIEW, ?string $expiresAt = null ) {
		if ( Config::disabled() ) {
			return new WP_Error( 'ab_sharing_disabled', __( 'Sharing is disabled on this site.', 'tomatio' ), [ 'status' => 403 ] );
		}
		if ( ! self::canManage( $actorId, $artifactId ) ) {
			return self::denied();
		}
		if ( ! in_array( $role, self::ROLES, true ) ) {
			return new WP_Error( 'ab_invite_role', __( 'The role is view or comment.', 'tomatio' ), [ 'status' => 400 ] );
		}
		$expires = self::parseExpiry( $expiresAt );
		if ( $expires instanceof WP_Error ) {
			return $expires;
		}
		$emails = array_values( array_unique( array_filter( array_map( [ self::class, 'normalizeEmail' ], $emails ), static fn ( string $e ): bool => $e !== '' ) ) );
		if ( $emails === [] ) {
			return new WP_Error( 'ab_invite_email', __( 'Give at least one email address.', 'tomatio' ), [ 'status' => 400 ] );
		}
		if ( count( $emails ) > self::MAX_BATCH ) {
			return new WP_Error( 'ab_invite_too_many', sprintf( /* translators: %d: the most addresses per call. */ __( 'Invite at most %d addresses at a time.', 'tomatio' ), self::MAX_BATCH ), [ 'status' => 400 ] );
		}

		$approver = self::approverFor( $actorId, $artifactId );
		$invited  = [];
		$skipped  = [];
		foreach ( $emails as $email ) {
			if ( ! is_email( $email ) || strlen( $email ) > 191 ) {
				$skipped[] = [ 'email' => $email, 'reason' => 'not_an_email' ];
				continue;
			}
			$row = self::upsert( $actorId, $artifactId, $email, $role, $expires, $approver > 0 );
			if ( $row === null ) {
				$skipped[] = [ 'email' => $email, 'reason' => 'not_saved' ];
				continue;
			}
			if ( $row['status'] === self::STATUS_HELD ) {
				self::audit( $actorId, 'artifact_invite_held', 'ok', $row, [ 'approver_id' => $approver ] );
			} else {
				self::send( $row, $actorId, 'artifact_invite_sent' );
				$row = self::find( (int) $row['id'] ) ?? $row;
			}
			$invited[] = self::present( $row );
		}

		return [ 'invited' => $invited, 'skipped' => $skipped ];
	}

	/**
	 * Send the invite email again, with a new link (the old one stops working).
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public static function resend( int $actorId, int $inviteId ) {
		$row = self::find( $inviteId );
		if ( $row === null || ! self::canManage( $actorId, (int) $row['artifact_id'] ) ) {
			return self::denied();
		}
		if ( $row['status'] !== self::STATUS_ACTIVE ) {
			return new WP_Error( 'ab_invite_not_active', __( 'Only an invite that is sent and not removed can be sent again.', 'tomatio' ), [ 'status' => 409 ] );
		}

		self::send( $row, $actorId, 'artifact_invite_resent' );

		return self::present( self::find( $inviteId ) ?? $row );
	}

	/**
	 * Decision 2: the scope owner approves a held invite, which sends it.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public static function approve( int $actorId, int $inviteId ) {
		$row = self::find( $inviteId );
		if ( $row === null || $row['status'] !== self::STATUS_HELD ) {
			return new WP_Error( 'ab_invite_not_held', __( 'This invite is not waiting for approval.', 'tomatio' ), [ 'status' => 409 ] );
		}
		$artifactId = (int) $row['artifact_id'];
		$owner      = self::approverFor( (int) $row['invited_by'], $artifactId );
		if ( $owner > 0 ? ! self::actsFor( $actorId, $owner ) : ! self::canManage( $actorId, $artifactId ) ) {
			return self::denied();
		}

		self::update( $inviteId, [ 'status' => self::STATUS_ACTIVE ] );
		$row = self::find( $inviteId ) ?? $row;
		self::audit( $actorId, 'artifact_invite_approved', 'ok', $row, [] );
		self::send( $row, $actorId, 'artifact_invite_sent' );

		return self::present( self::find( $inviteId ) ?? $row );
	}

	/**
	 * Remove an invite: its link is revoked at once, and the next request
	 * of an open session gets the uniform 404.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public static function remove( int $actorId, int $inviteId ) {
		$row = self::find( $inviteId );
		if ( $row === null || ! self::canManage( $actorId, (int) $row['artifact_id'] ) ) {
			return self::denied();
		}
		if ( $row['status'] !== self::STATUS_REMOVED ) {
			self::update(
				$inviteId,
				[
					'status'      => self::STATUS_REMOVED,
					'removed_at'  => gmdate( 'Y-m-d H:i:s' ),
					'code_hash'    => null,
					'ticket_hash'  => null,
					'session_hash' => null,
				]
			);
			self::revokeLink( (int) $row['link_id'] );
			self::flush();
			self::audit( $actorId, 'artifact_invite_removed', 'ok', $row, [] );
		}

		return self::present( self::find( $inviteId ) ?? $row );
	}

	/**
	 * The Access list of an artifact: everyone invited, newest first.
	 *
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	public static function listFor( int $actorId, int $artifactId, bool $includeRemoved = false ) {
		if ( ! self::canManage( $actorId, $artifactId ) ) {
			return self::denied();
		}

		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table name from Db::table().
		$rows = Db::getResults( "SELECT * FROM {$table} WHERE artifact_id = %d ORDER BY id DESC", [ $artifactId ] );
		$out  = [];
		foreach ( $rows as $row ) {
			if ( ! $includeRemoved && $row['status'] === self::STATUS_REMOVED ) {
				continue;
			}
			$out[] = self::present( $row );
		}

		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* The invitee's side (InvitePage, ShareRoute)                         */
	/* ------------------------------------------------------------------ */

	/**
	 * The invite behind an email link, whatever its state, or null.
	 *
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
	 * An invite that opens right now: sent, not removed, not expired, its
	 * artifact still servable and sharing on.
	 *
	 * @param array<string, mixed> $row
	 */
	public static function isOpen( array $row, ?int $now = null ): bool {
		$now = $now ?? time();

		return $row['status'] === self::STATUS_ACTIVE
			&& ! Config::disabled()
			&& ( $row['expires_at'] === null || ! Policy::isExpired( (string) $row['expires_at'], $now ) )
			&& ShareLinks::isServable( get_post( (int) $row['artifact_id'] ) );
	}

	/**
	 * InviteRoute: start the invitee session after a ticket was taken.
	 * Returns the secret for the cookie and how long it lasts.
	 *
	 * @param array<string, mixed> $row
	 * @return array{secret:string, ttl:int}
	 */
	public static function startSession( array $row, int $now ): array {
		$secret  = Token::generate();
		$expires = $now + self::SESSION_TTL;
		if ( $row['expires_at'] !== null ) {
			$at      = strtotime( (string) $row['expires_at'] . ' UTC' );
			$expires = $at !== false ? min( $expires, $at ) : $expires;
		}
		self::update(
			(int) $row['id'],
			[
				'session_hash'    => Token::hash( $secret ),
				'session_expires' => $expires,
			]
		);

		return [ 'secret' => $secret, 'ttl' => max( 1, $expires - $now ) ];
	}

	/**
	 * InviteRoute: the open invite whose session this cookie is, on this
	 * link, or null.
	 *
	 * @param array<string, mixed> $link The validated share link row (kind KIND).
	 * @return array<string, mixed>|null
	 */
	public static function sessionInvite( array $link, string $secret, int $now ): ?array {
		if ( ! Token::isWellFormed( $secret ) || (string) ( $link['kind'] ?? '' ) !== self::KIND ) {
			return null;
		}
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table name from Db::table().
		$rows = Db::getResults( "SELECT * FROM {$table} WHERE session_hash = %s AND link_id = %d", [ Token::hash( $secret ), (int) $link['id'] ] );
		$row  = $rows[0] ?? null;
		if ( $row === null
			|| (int) $row['session_expires'] < $now
			|| (int) $row['artifact_id'] !== (int) $link['artifact_id']
			|| ! self::isOpen( $row, $now )
		) {
			return null;
		}

		return $row;
	}

	/**
	 * Send a one-time code to the invite's address, within the limits.
	 *
	 * @param array<string, mixed> $row
	 * @return true|WP_Error
	 */
	public static function sendCode( array $row, string $ipHash, ?int $now = null ) {
		$now = $now ?? time();
		if ( ! self::isOpen( $row, $now ) ) {
			return self::gone();
		}
		$limited = CodeLimits::takeSend( (string) $row['email'], $ipHash );
		if ( $limited !== null ) {
			self::audit( 0, 'artifact_invite_code_limited', 'denied', $row, [ 'limit' => $limited ] );

			return new WP_Error( 'ab_invite_code_limited', __( 'Too many codes asked for. Wait an hour and try again.', 'tomatio' ), [ 'status' => 429 ] );
		}

		$code = str_pad( (string) random_int( 0, 999999 ), 6, '0', STR_PAD_LEFT );
		self::update(
			(int) $row['id'],
			[
				'code_hash'     => self::codeHash( (int) $row['id'], $code ),
				'code_expires'  => $now + self::CODE_TTL,
				'code_attempts' => 0,
			]
		);

		InviteMail::code( $row, $code );
		self::audit( 0, 'artifact_invite_code_sent', 'ok', $row, [] );

		return true;
	}

	/**
	 * Check a code. A correct one opens the invite: it counts the open,
	 * gives the invite's link a new token and returns a single-use ticket
	 * and the address to take it to.
	 *
	 * @param array<string, mixed> $row
	 * @return array{url:string, ticket:string}|WP_Error
	 */
	public static function verifyCode( array $row, string $code, string $ipHash, ?int $now = null ) {
		$now = $now ?? time();
		if ( ! self::isOpen( $row, $now ) ) {
			return self::gone();
		}
		$limited = CodeLimits::checkFailures( $ipHash );
		if ( $limited !== null ) {
			self::audit( 0, 'artifact_invite_code_limited', 'denied', $row, [ 'limit' => $limited ] );

			return new WP_Error( 'ab_invite_code_limited', __( 'Too many wrong codes. Wait an hour and try again.', 'tomatio' ), [ 'status' => 429 ] );
		}

		$code  = preg_replace( '/\D/', '', $code ) ?? '';
		$hash  = (string) ( $row['code_hash'] ?? '' );
		$fresh = $hash !== '' && (int) $row['code_expires'] >= $now && (int) $row['code_attempts'] < self::CODE_ATTEMPTS;
		if ( ! $fresh || strlen( $code ) !== 6 || ! hash_equals( $hash, self::codeHash( (int) $row['id'], $code ) ) ) {
			if ( $hash !== '' ) {
				self::bumpAttempts( (int) $row['id'] );
			}
			CodeLimits::recordFailure( $ipHash );
			self::audit( 0, 'artifact_invite_code_failed', 'denied', $row, [ 'reason' => $fresh ? 'wrong' : 'expired_or_used_up' ] );

			return new WP_Error( 'ab_invite_code_wrong', __( 'That code is wrong or no longer works. Ask for a new one.', 'tomatio' ), [ 'status' => 403 ] );
		}

		// Use the code up first: of two requests with the same code only one gets past this.
		if ( ! self::takeCode( (int) $row['id'], $hash ) ) {
			return new WP_Error( 'ab_invite_code_wrong', __( 'That code is wrong or no longer works. Ask for a new one.', 'tomatio' ), [ 'status' => 403 ] );
		}

		$token = self::rotateLink( $row, $now );
		if ( $token === null ) {
			return self::gone();
		}
		$row = self::find( (int) $row['id'] ) ?? $row;

		$ticket = Token::generate();
		self::update(
			(int) $row['id'],
			[
				'ticket_hash'    => Token::hash( $ticket ),
				'ticket_expires' => $now + self::TICKET_TTL,
			]
		);
		self::markOpened( $row, $now );

		return [
			'url'    => ShareLinks::url( (int) $row['artifact_id'], $token ),
			'ticket' => $ticket,
		];
	}

	/**
	 * Decision 1: the invite of a person with an account, opened while
	 * signed in as that person. Counts the open; the caller sends them on
	 * to the members address.
	 *
	 * @param array<string, mixed> $row
	 */
	public static function openAsAccount( array $row, int $userId, ?int $now = null ): bool {
		if ( $userId <= 0 || (int) $row['user_id'] !== $userId || ! self::isOpen( $row, $now ) ) {
			return false;
		}
		self::markOpened( $row, $now ?? time() );

		return true;
	}

	/**
	 * ShareRoute: swap a ticket for the invitee viewer token. Single use.
	 *
	 * @param array<string, mixed> $link The validated share link row (kind KIND).
	 * @return array<string, mixed>|null The invite row.
	 */
	public static function consumeTicket( string $ticket, array $link, ?int $now = null ): ?array {
		global $wpdb;

		$now = $now ?? time();
		if ( ! Token::isWellFormed( $ticket ) || (string) ( $link['kind'] ?? '' ) !== self::KIND ) {
			return null;
		}
		$table = self::table();
		$hash  = Token::hash( $ticket );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table name from Db::table().
		$rows = Db::getResults( "SELECT * FROM {$table} WHERE ticket_hash = %s AND link_id = %d", [ $hash, (int) $link['id'] ] );
		if ( $rows === [] ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- table name from Db::table(); the atomic single-use step.
		$taken = $wpdb->query( Db::prepare( "UPDATE {$table} SET ticket_hash = NULL WHERE id = %d AND ticket_hash = %s", [ (int) $rows[0]['id'], $hash ] ) );
		$row   = $rows[0];
		if ( $taken !== 1 || (int) $row['ticket_expires'] < $now || ! self::isOpen( $row, $now ) || (int) $row['artifact_id'] !== (int) $link['artifact_id'] ) {
			return null;
		}

		return $row;
	}

	/**
	 * Decision 1: does $userId read $artifactId through an open invite?
	 * Read inside map_meta_cap (ObjectAccess, ScopeVisibility): no user_can.
	 */
	public static function userHasAccess( int $userId, int $artifactId ): bool {
		return ! self::$suspended && self::accountInvite( $userId, $artifactId ) !== null;
	}

	/** While true, userHasAccess() is false: readsWithoutInvite() asks the plain read check. */
	private static bool $suspended = false;

	/** Would $userId read the artifact without any invite? */
	public static function readsWithoutInvite( int $userId, int $artifactId ): bool {
		$was             = self::$suspended;
		self::$suspended = true;
		try {
			return (bool) user_can( $userId, 'read_post', $artifactId );
		} finally {
			self::$suspended = $was;
		}
	}

	/**
	 * Decision 1: the open invite that gives $userId this artifact, or null.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function accountInvite( int $userId, int $artifactId ): ?array {
		if ( $userId <= 0 || $artifactId <= 0 || ! function_exists( 'get_post' ) ) {
			return null;
		}
		$key = $userId . ':' . $artifactId;
		if ( ! array_key_exists( $key, self::$access ) ) {
			$table = self::table();
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table name from Db::table().
			$rows = Db::getResults( "SELECT * FROM {$table} WHERE user_id = %d AND artifact_id = %d AND status = %s ORDER BY id DESC LIMIT 1", [ $userId, $artifactId, self::STATUS_ACTIVE ] );
			$row  = $rows[0] ?? null;
			$open = $row !== null && ! Config::disabled() && ( $row['expires_at'] === null || ! Policy::isExpired( (string) $row['expires_at'], time() ) );

			self::$access[ $key ] = $open ? $row : null;
		}

		return self::$access[ $key ];
	}

	/** Forget the per-request cache (tests, and after a change). */
	public static function flush(): void {
		self::$access = [];
	}

	/* ------------------------------------------------------------------ */
	/* Storage                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * @return array<string, mixed>|null
	 */
	public static function find( int $id ): ?array {
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table name from Db::table().
		$rows = Db::getResults( "SELECT * FROM {$table} WHERE id = %d", [ $id ] );

		return $rows[0] ?? null;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private static function upsert( int $actorId, int $artifactId, string $email, string $role, ?string $expires, bool $held ): ?array {
		global $wpdb;

		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table name from Db::table().
		$rows     = Db::getResults( "SELECT * FROM {$table} WHERE artifact_id = %d AND email = %s AND status <> %s ORDER BY id DESC LIMIT 1", [ $artifactId, $email, self::STATUS_REMOVED ] );
		$existing = $rows[0] ?? null;
		$userId   = self::accountFor( $email );

		if ( $existing !== null ) {
			$changes = [ 'role' => $role, 'expires_at' => $expires, 'user_id' => $userId ];
			if ( $existing['status'] === self::STATUS_HELD && ! $held ) {
				$changes['status'] = self::STATUS_ACTIVE;
			}
			self::update( (int) $existing['id'], $changes );
			self::syncLinkExpiry( self::find( (int) $existing['id'] ) ?? $existing );
			self::flush();

			return self::find( (int) $existing['id'] );
		}

		$inserted = $wpdb->insert(
			$table,
			[
				'artifact_id' => $artifactId,
				'email'       => $email,
				'role'        => $role,
				'status'      => $held ? self::STATUS_HELD : self::STATUS_ACTIVE,
				'user_id'     => $userId,
				'token_hash'  => Token::hash( Token::generate() ),
				'invited_by'  => $actorId,
				'created_at'  => gmdate( 'Y-m-d H:i:s' ),
				'expires_at'  => $expires,
			],
			[ '%d', '%s', '%s', '%s', '%d', '%s', '%d', '%s', '%s' ]
		);
		self::flush();

		return $inserted ? self::find( (int) $wpdb->insert_id ) : null;
	}

	/**
	 * @param array<string, mixed> $changes
	 */
	private static function update( int $id, array $changes ): void {
		global $wpdb;

		$wpdb->update( self::table(), $changes, [ 'id' => $id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
	}

	private static function bumpAttempts( int $id ): void {
		global $wpdb;

		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- table name from Db::table().
		$wpdb->query( Db::prepare( "UPDATE {$table} SET code_attempts = code_attempts + 1 WHERE id = %d", [ $id ] ) );
	}

	private static function takeCode( int $id, string $hash ): bool {
		global $wpdb;

		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- table name from Db::table(); the atomic single-use step.
		return $wpdb->query( Db::prepare( "UPDATE {$table} SET code_hash = NULL, code_attempts = 0 WHERE id = %d AND code_hash = %s", [ $id, $hash ] ) ) === 1;
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private static function markOpened( array $row, int $now ): void {
		global $wpdb;

		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- table name from Db::table().
		$wpdb->query( Db::prepare( "UPDATE {$table} SET open_count = open_count + 1, last_opened_at = %s WHERE id = %d", [ gmdate( 'Y-m-d H:i:s', $now ), (int) $row['id'] ] ) );
		self::audit( 0, 'artifact_invite_opened', 'ok', $row, [ 'via' => (int) $row['user_id'] > 0 ? 'account' : 'code' ] );
	}

	/**
	 * Send the invite email with a fresh link token.
	 *
	 * @param array<string, mixed> $row
	 */
	private static function send( array $row, int $actorId, string $event ): void {
		$token = Token::generate();
		self::update(
			(int) $row['id'],
			[
				'token_hash'   => Token::hash( $token ),
				'last_sent_at' => gmdate( 'Y-m-d H:i:s' ),
			]
		);
		$sent = InviteMail::invite( $row, InvitePage::url( $token ), $actorId );
		self::audit( $actorId, $event, $sent ? 'ok' : 'error', $row, $sent ? [] : [ 'mail' => 'not_sent' ] );
	}

	/**
	 * The invite's own private link, made on first open, with a new token
	 * every time. Returns the new token, or null when the link cannot be
	 * made (sharing off).
	 *
	 * @param array<string, mixed> $row
	 */
	private static function rotateLink( array $row, int $now ): ?string {
		global $wpdb;

		$token   = Token::generate();
		$expires = self::linkExpiry( $row, $now );
		$linkId  = (int) $row['link_id'];
		$link    = $linkId > 0 ? ShareLinks::find( $linkId ) : null;

		if ( $link !== null && $link['revoked_at'] === null ) {
			$wpdb->update( ShareLinks::table(), [ 'token_hash' => Token::hash( $token ), 'expires_at' => $expires ], [ 'id' => $linkId ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.

			return $token;
		}

		$inserted = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
			ShareLinks::table(),
			[
				'artifact_id' => (int) $row['artifact_id'],
				'token_hash'  => Token::hash( $token ),
				'created_by'  => (int) $row['invited_by'],
				'created_at'  => gmdate( 'Y-m-d H:i:s', $now ),
				'expires_at'  => $expires,
				'approved_at' => gmdate( 'Y-m-d H:i:s', $now ),
				'ip_mode'     => Policy::IP_OFF,
				'kind'        => self::KIND,
				'viewer_mode' => ShareLinks::VIEWER_MEMBERS,
				'privacy'     => ShareLinks::PRIVACY_PRIVATE,
			],
			[ '%d', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s' ]
		);
		if ( ! $inserted ) {
			return null;
		}
		self::update( (int) $row['id'], [ 'link_id' => (int) $wpdb->insert_id ] );

		return $token;
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private static function syncLinkExpiry( array $row ): void {
		global $wpdb;

		if ( (int) $row['link_id'] > 0 ) {
			$wpdb->update( ShareLinks::table(), [ 'expires_at' => self::linkExpiry( $row, time() ) ], [ 'id' => (int) $row['link_id'] ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		}
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private static function linkExpiry( array $row, int $now ): string {
		return $row['expires_at'] !== null ? (string) $row['expires_at'] : gmdate( 'Y-m-d H:i:s', $now + self::OPEN_ENDED );
	}

	private static function revokeLink( int $linkId ): void {
		global $wpdb;

		if ( $linkId > 0 ) {
			$wpdb->update( ShareLinks::table(), [ 'revoked_at' => gmdate( 'Y-m-d H:i:s' ) ], [ 'id' => $linkId ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		}
	}

	/* ------------------------------------------------------------------ */
	/* Helpers                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * What callers see of an invite: never a hash.
	 *
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	public static function present( array $row ): array {
		$expired = $row['expires_at'] !== null && Policy::isExpired( (string) $row['expires_at'], time() );

		return [
			'id'             => (int) $row['id'],
			'artifact_id'    => (int) $row['artifact_id'],
			'email'          => (string) $row['email'],
			'role'           => (string) $row['role'],
			'status'         => $row['status'] === self::STATUS_ACTIVE && $expired ? 'expired' : (string) $row['status'],
			'account'        => (int) $row['user_id'] > 0,
			'invited_by'     => (int) $row['invited_by'],
			'created_at'     => (string) $row['created_at'],
			'expires_at'     => $row['expires_at'] !== null ? (string) $row['expires_at'] : null,
			'last_sent_at'   => $row['last_sent_at'] !== null ? (string) $row['last_sent_at'] : null,
			'last_opened_at' => $row['last_opened_at'] !== null ? (string) $row['last_opened_at'] : null,
			'open_count'     => (int) $row['open_count'],
		];
	}

	/** Lower case, trimmed; is_email() decides whether it is one. */
	public static function normalizeEmail( string $email ): string {
		return strtolower( trim( wp_strip_all_tags( $email ) ) );
	}

	/**
	 * Decision 1: the brain account an address belongs to: a person (not
	 * an agent, not a Share expertise guest), or 0.
	 */
	public static function accountFor( string $email ): int {
		$user = get_user_by( 'email', $email );
		if ( ! $user instanceof \WP_User ) {
			return 0;
		}
		$roles = (array) $user->roles;
		if ( in_array( Capabilities::ROLE_AGENT, $roles, true ) || self::isGuestAccount( (int) $user->ID ) ) {
			return 0;
		}

		return (int) $user->ID;
	}

	private static function isGuestAccount( int $userId ): bool {
		return class_exists( \AgentBrain\Modules\Guests\Gate::class ) && \AgentBrain\Modules\Guests\Gate::isGuest( $userId );
	}

	/**
	 * @return string|null|WP_Error
	 */
	private static function parseExpiry( ?string $expiresAt ) {
		$expiresAt = $expiresAt !== null ? trim( $expiresAt ) : '';
		if ( $expiresAt === '' ) {
			return null;
		}
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $expiresAt ) === 1 ) {
			$expiresAt .= ' 23:59:59';
		}
		$at = strtotime( $expiresAt . ' UTC' );
		if ( $at === false || $at <= time() ) {
			return new WP_Error( 'ab_invite_expiry', __( 'The expiry must be a date in the future (YYYY-MM-DD).', 'tomatio' ), [ 'status' => 400 ] );
		}

		return gmdate( 'Y-m-d H:i:s', min( $at, time() + self::OPEN_ENDED ) );
	}

	private static function codeHash( int $inviteId, string $code ): string {
		return hash_hmac( 'sha256', 'tomatio-invite-code|' . $inviteId . '|' . $code, wp_salt( 'auth' ) );
	}

	private static function isArtifact( int $artifactId ): bool {
		$post = $artifactId > 0 ? get_post( $artifactId ) : null;

		return $post instanceof \WP_Post && $post->post_type === Cpts::ARTIFACT_POST_TYPE;
	}

	private static function denied(): WP_Error {
		return new WP_Error( 'ab_forbidden', __( 'You do not have permission to do this.', 'tomatio' ), [ 'status' => 403 ] );
	}

	private static function gone(): WP_Error {
		return new WP_Error( 'ab_invite_closed', __( 'This invite no longer works. Ask the person who invited you for a new one.', 'tomatio' ), [ 'status' => 410 ] );
	}

	/**
	 * Every invite, open, removal and failed code. The address is in the
	 * meta: the owner needs to know who. Never a token, code or hash.
	 *
	 * @param array<string, mixed> $row
	 * @param array<string, mixed> $meta
	 */
	private static function audit( int $actorId, string $event, string $status, array $row, array $meta ): void {
		\AgentBrain\Core\Hooks::action(
			'audit',
			[
				'actor_id'    => max( 0, $actorId ),
				'event'       => $event,
				'status'      => $status,
				'object_type' => 'artifact',
				'object_id'   => (string) (int) $row['artifact_id'],
				'meta'        => $meta + [
					'invite_id' => (int) $row['id'],
					'email'     => (string) $row['email'],
					'role'      => (string) $row['role'],
					'ip_hash'   => $actorId > 0 ? null : CodeLimits::currentIpHash(),
				],
			]
		);
	}
}
