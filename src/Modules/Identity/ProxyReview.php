<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Identity;

use AgentBrain\Core\AuthorizedBy;
use AgentBrain\Core\Db;
use AgentBrain\Core\Hooks;
use AgentBrain\Modules\AgentId\AgentMeta;
use AgentBrain\Modules\AgentRegistration\RegistrationStore;
use AgentBrain\Modules\OAuth\Bearer;
use AgentBrain\Modules\OAuth\RoleSwitching;
use AgentBrain\Modules\Review\CreatorStamp;
use AgentBrain\Modules\Review\HandoffCpt;
use AgentBrain\Modules\Review\HandoffQueue;
use AgentBrain\Modules\Review\ReviewAbilities;
use WP_Error;
use WP_Post;

/**
 * The proxy review path (#1188, slice 6): one decision, default refuse.
 *
 * A proxy agent at the curate tier may DISMISS an open handoff (review
 * request) that one of its own direct children sent. That is all. It never
 * approves anything, promotes nothing to shared or canonical knowledge,
 * approves or rejects no held memory, and decides no item it wrote itself,
 * no item of a non-child and no item whose lineage it cannot vouch for.
 *
 * This is a separate route on purpose. ReviewChat::reviewer() (a person who
 * may approve knowledge) and ReviewAbilities::isOwnItem (author-is-not-
 * reviewer, #1168) are untouched: isOwnItem returns false for an agent token
 * with no person behind it, so it must never be the gate for an agent. Every
 * refusal here is decided in this class, from the lineage the writes left on
 * the item (CreatorStamp::lineage), which sits beside the person stamp and
 * never replaces it.
 *
 * The refusals, in the order they are checked:
 *  - the setting, the proxy, its status and its tier (problem());
 *  - the item is a handoff, and the proxy did not write it or a memory behind it;
 *  - the author is a direct child of the proxy now, and every write on the
 *    item was made by one of the proxy's children while it was their parent
 *    (no lineage at all is refused: that cannot be told from a forgery);
 *  - the open state;
 *  - laundering: a child that joined with a registration key this proxy
 *    made, or an item written on the very connection now deciding it;
 *  - #1168: an item stamped to a person the proxy is acting for (act-as, a
 *    delegated token) or that issued the proxy.
 *
 * The limit, stated rather than hidden: if the proxy holds a child's
 * credential, no server rule can tell the proxy from the child. The key
 * check covers the one credential the server knows the proxy made. A child
 * whose credential reached it some other way is indistinguishable.
 */
final class ProxyReview {

	public const AUDIT_EVENT = 'handoff.proxy_dismiss';

	/**
	 * Why $proxyId may not use the review path now, or null when it may: the
	 * setting is off, it is not a proxy, it is suspended or revoked, or its
	 * tier is observe.
	 */
	public static function problem( int $proxyId ): ?WP_Error {
		$problem = ProxyMemory::problem( $proxyId, false );
		if ( $problem !== null ) {
			return $problem;
		}

		$policy = ProxyAgent::policyOf( $proxyId );
		if ( $policy === null || $policy['tier'] !== ProxyAgent::TIER_CURATE ) {
			return new WP_Error( 'ab_proxy_observe_only', __( 'This proxy agent is at the observe tier: it can read its agents\' memory but not close their review requests. A person raises the tier with proxy-agent-set.', 'tomatio' ), [ 'status' => 403 ] );
		}

		return null;
	}

	/**
	 * The registration key $agentId joined with, if any: its id, who issued it
	 * and its parent. Null for an agent made some other way (a spawn, an
	 * approved proposal, a person).
	 *
	 * @return array{id:int, issued_by:int, parent_id:int}|null
	 */
	public static function registrationOf( int $agentId ): ?array {
		if ( $agentId <= 0 ) {
			return null;
		}

		$table = RegistrationStore::table();
		$rows  = Db::getResults( "SELECT id, issued_by, parent_id FROM {$table} WHERE agent_user_id = %d ORDER BY id DESC LIMIT 1", [ $agentId ] ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Db::table(), value prepared.
		if ( $rows === [] ) {
			return null;
		}

		return [ 'id' => (int) $rows[0]['id'], 'issued_by' => (int) $rows[0]['issued_by'], 'parent_id' => (int) $rows[0]['parent_id'] ];
	}

	/**
	 * Answer for the Review module's lineage seam (CreatorStamp::CONTEXT_FILTER,
	 * #1189): the OAuth connection the write came in on, and the registration
	 * key the writer joined with and who issued it. Hooked by the Identity module.
	 *
	 * @param mixed $context
	 * @return array{family:string, key:int, key_issuer:int}
	 */
	public static function lineageContext( $context, int $writerId = 0 ): array {
		$key = self::registrationOf( $writerId );

		return [
			'family'     => (string) Bearer::currentConnectionKey(),
			'key'        => $key === null ? 0 : $key['id'],
			'key_issuer' => $key === null ? 0 : $key['issued_by'],
		];
	}

	/**
	 * Dismiss one open handoff a direct child of $proxyId sent.
	 *
	 * @return array{handoff_id:int, status:string, child_id:int}|WP_Error
	 */
	public static function dismissHandoff( int $proxyId, int $handoffId, string $note = '' ) {
		$problem = self::problem( $proxyId );
		if ( $problem !== null ) {
			return $problem;
		}

		$handoff = $handoffId > 0 ? get_post( $handoffId ) : null;
		if ( ! $handoff instanceof WP_Post || $handoff->post_type !== HandoffCpt::POST_TYPE ) {
			return new WP_Error( 'ab_not_found', __( 'No such review request.', 'tomatio' ), [ 'status' => 404 ] );
		}

		$author = (int) $handoff->post_author;
		if ( $author === $proxyId || in_array( $proxyId, ReviewAbilities::handoffSourceAuthors( $handoffId ), true ) ) {
			return new WP_Error( 'ab_proxy_own_item', __( 'A proxy agent does not decide an item it wrote, or one built on a memory it wrote.', 'tomatio' ), [ 'status' => 403 ] );
		}

		// to_agent_id is a routing hint that only checks the agent exists: it is never read here.
		$children = ProxyMemory::children( $proxyId );
		if ( ! in_array( $author, $children, true ) ) {
			return new WP_Error( 'ab_proxy_not_child', __( 'That review request was not sent by one of this proxy agent\'s own agents. Being named as the recipient gives no right to close it.', 'tomatio' ), [ 'status' => 403 ] );
		}

		$lineage = CreatorStamp::lineage( $handoffId );
		if ( $lineage === [] ) {
			return new WP_Error( 'ab_proxy_no_lineage', __( 'That review request has no record of which agent wrote it and under which parent, so a proxy agent does not close it. A person decides it.', 'tomatio' ), [ 'status' => 403 ] );
		}

		$wrote = false;
		foreach ( $lineage as $row ) {
			if ( $row['parent'] !== $proxyId || ! in_array( $row['agent'], $children, true ) ) {
				return new WP_Error( 'ab_proxy_not_child', __( 'That review request was not written by this proxy agent\'s own agents while they were its agents. A child given to another parent is not decidable by either.', 'tomatio' ), [ 'status' => 403 ] );
			}
			$wrote = $wrote || $row['agent'] === $author;
		}
		if ( ! $wrote ) {
			return new WP_Error( 'ab_proxy_no_lineage', __( 'That review request has no record that its author wrote it, so a proxy agent does not close it. A person decides it.', 'tomatio' ), [ 'status' => 403 ] );
		}

		if ( HandoffQueue::status( $handoffId ) !== null ) {
			return new WP_Error( 'ab_not_open', __( 'That review request is already closed.', 'tomatio' ), [ 'status' => 409 ] );
		}

		$laundered = self::laundering( $proxyId, $author, $lineage );
		if ( $laundered !== null ) {
			return $laundered;
		}

		if ( array_intersect( self::actingFor( $proxyId ), ReviewAbilities::handoffVias( $handoffId ) ) !== [] ) {
			return new WP_Error( 'ab_proxy_person_item', __( 'A person this proxy agent acts for, or who issued it, is stamped on that item: they connected the agent that wrote it, so they cannot decide it, whatever agent they act as now (author-is-not-reviewer). Another person must close it.', 'tomatio' ), [ 'status' => 403 ] );
		}

		// The same meta HandoffQueue::dismiss writes, added only if the handoff is still open.
		// HandoffQueue::dismiss itself asks a person's edit capability, which an agent does not hold.
		if ( ! add_post_meta( $handoffId, HandoffQueue::META_STATUS, HandoffQueue::STATUS_DISMISSED, true ) ) {
			return new WP_Error( 'ab_not_open', __( 'That review request is already closed.', 'tomatio' ), [ 'status' => 409 ] );
		}
		if ( trim( $note ) !== '' ) {
			update_post_meta( $handoffId, HandoffQueue::META_NOTE, $note );
		}

		// Identifiers only, never the title, the note or the text.
		Hooks::action( 'audit', [
			'actor_id'    => $proxyId,
			'event'       => self::AUDIT_EVENT,
			'status'      => 'ok',
			'object_type' => HandoffCpt::POST_TYPE,
			'object_id'   => (string) $handoffId,
			'meta'        => [
				'proxy_id'             => $proxyId,
				'child_id'             => $author,
				'on_behalf_of_lineage' => array_values( array_unique( array_column( $lineage, 'agent' ) ) ),
			],
		] );

		return [ 'handoff_id' => $handoffId, 'status' => HandoffQueue::STATUS_DISMISSED, 'child_id' => $author ];
	}

	/**
	 * Null when nothing ties the item to a credential the proxy made or to
	 * the connection now deciding it; else the refusal.
	 *
	 * @param array<int, array{agent:int, parent:int, family:string, key:int, key_issuer:int}> $lineage
	 */
	private static function laundering( int $proxyId, int $author, array $lineage ): ?WP_Error {
		$agents = array_values( array_unique( array_merge( [ $author ], array_column( $lineage, 'agent' ) ) ) );
		$minted = false;
		foreach ( $agents as $agent ) {
			$key    = self::registrationOf( $agent );
			$minted = $minted || ( $key !== null && $key['issued_by'] === $proxyId );
		}
		foreach ( $lineage as $row ) {
			$minted = $minted || $row['key_issuer'] === $proxyId;
		}
		if ( $minted ) {
			return new WP_Error( 'ab_proxy_minted_key', __( 'That agent joined with a registration key this proxy agent made. The server cannot tell the proxy from the agent when the proxy handled the key, so a proxy does not close its review requests. A person decides it.', 'tomatio' ), [ 'status' => 403 ] );
		}

		$here = (string) Bearer::currentConnectionKey();
		foreach ( $lineage as $row ) {
			if ( $here !== '' && $row['family'] === $here ) {
				return new WP_Error( 'ab_proxy_same_connection', __( 'That item was written on the connection now deciding it, so it cannot be closed here, whatever agent it acts as (author-is-not-reviewer). Another connection or person must close it.', 'tomatio' ), [ 'status' => 403 ] );
			}
		}

		return null;
	}

	/**
	 * The people this call may be: the person behind an act-as connection, the
	 * person whose writes it routes, the person who connected it as the proxy
	 * (delegated token), and the person who issued the proxy.
	 *
	 * @return int[]
	 */
	private static function actingFor( int $proxyId ): array {
		$people = [ RoleSwitching::person(), RoleSwitching::writer(), AuthorizedBy::id(), (int) get_user_meta( $proxyId, AgentMeta::ISSUED_BY, true ) ];

		return array_values( array_unique( array_filter( $people, static fn ( int $id ): bool => $id > 0 ) ) );
	}
}
