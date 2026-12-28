<?php

declare(strict_types=1);

namespace AgentBrain\Modules\AgentRegistration;

use AgentBrain\Modules\Admin\AgentsPage;
use AgentBrain\Modules\AgentId\AgentIssuer;
use AgentBrain\Modules\AgentId\AgentMeta;
use AgentBrain\Modules\Identity\ApprovalGrants;
use AgentBrain\Modules\Identity\Capabilities;
use AgentBrain\Modules\Identity\MasterRole;
use AgentBrain\Modules\Identity\ProxyAgent;

/**
 * Per-agent lifecycle actions on the Agents page (issue #88): Suspend,
 * Reactivate, Revoke and "Revoke app passwords", plus the issue #252
 * Grant/Revoke approval toggle (the manager-agent approval grant). Each
 * needs ab_manage and a nonce bound to the agent and the operation; status
 * changes go through AgentIssuer::setStatus so the transitions and audit
 * stay in one place, approval-grant changes through Identity\ApprovalGrants.
 */
final class AgentActions {

	public const ACTION = 'ab_agent_action';

	public const OP_SUSPEND    = 'suspend';
	public const OP_REACTIVATE = 'reactivate';
	public const OP_REVOKE     = 'revoke';
	public const OP_PASSWORDS  = 'revoke_passwords';

	/**
	 * Issue #252: toggle the manager-agent approval grant
	 * (Identity\ApprovalGrants). Shown per row based on the agent's current
	 * grant state, never for a revoked agent, so it is rendered outside
	 * availableOps() below.
	 */
	public const OP_GRANT_APPROVAL  = 'grant_approval';
	public const OP_REVOKE_APPROVAL = 'revoke_approval';

	/** Issue #233: give an agent that has none its agent ID. */
	public const OP_ISSUE = 'issue_id';

	/**
	 * Issue #921: make an agent a master agent (Identity\MasterRole), or an
	 * ordinary one again. Only a person master; shown per row like the
	 * approval toggle.
	 */
	public const OP_MAKE_MASTER   = 'make_master';
	public const OP_UNMAKE_MASTER = 'unmake_master';

	/**
	 * #1188: the kill switch. Suspends a proxy agent and every live child of
	 * it, and revokes their tokens and application passwords. Offered per row
	 * by cascadeOffered(), outside availableOps().
	 */
	public const OP_SUSPEND_CASCADE = 'suspend_cascade';

	/**
	 * #1188: push a lapsing agent's expiry forward, or remove it. People
	 * only, on this page: there is no MCP route, so a proxy cannot extend its
	 * own agents past the policy a person set. Offered by lifetimeOps().
	 */
	public const OP_EXTEND_EXPIRY = 'extend_expiry';
	public const OP_CLEAR_EXPIRY  = 'clear_expiry';

	/** @var array<int, string> */
	public const OPS = [ self::OP_SUSPEND, self::OP_REACTIVATE, self::OP_REVOKE, self::OP_PASSWORDS, self::OP_GRANT_APPROVAL, self::OP_REVOKE_APPROVAL, self::OP_ISSUE, self::OP_MAKE_MASTER, self::OP_UNMAKE_MASTER, self::OP_SUSPEND_CASCADE, self::OP_EXTEND_EXPIRY, self::OP_CLEAR_EXPIRY ];

	public static function registerHooks(): void {
		if ( ! function_exists( 'add_action' ) ) {
			return;
		}

		add_action( 'admin_post_' . self::ACTION, [ self::class, 'handle' ] );
		add_action( 'admin_notices', [ self::class, 'notice' ] );
	}

	/**
	 * Pure: which operations apply to an agent in this status.
	 *
	 * @return array<int, string>
	 */
	public static function availableOps( string $status ): array {
		$ops = [];

		if ( AgentMeta::canTransition( $status, AgentMeta::STATUS_SUSPENDED ) ) {
			$ops[] = self::OP_SUSPEND;
		}
		if ( $status === AgentMeta::STATUS_SUSPENDED ) {
			$ops[] = self::OP_REACTIVATE;
		}
		if ( AgentMeta::canTransition( $status, AgentMeta::STATUS_REVOKED ) ) {
			$ops[] = self::OP_REVOKE;
		}
		if ( $status !== AgentMeta::STATUS_REVOKED ) {
			$ops[] = self::OP_PASSWORDS;
		}

		return $ops;
	}

	/**
	 * Pure: the lifetime operations for an agent with this status and expiry
	 * (0 = none). Kept apart from availableOps(), which is about status.
	 *
	 * @return array<int, string>
	 */
	public static function lifetimeOps( string $status, int $expiresAt ): array {
		if ( $expiresAt <= 0 || $status === AgentMeta::STATUS_REVOKED ) {
			return [];
		}

		return [ self::OP_EXTEND_EXPIRY, self::OP_CLEAR_EXPIRY ];
	}

	/**
	 * Apply one operation. Returns true or a WP_Error.
	 *
	 * @return true|\WP_Error
	 */
	public static function apply( int $actingId, int $userId, string $op ) {
		if ( $actingId <= 0 || ! user_can( $actingId, Capabilities::CAP_MANAGE ) ) {
			return new \WP_Error( 'ab_forbidden', 'You may not manage agents.', [ 'status' => 403 ] );
		}

		$user = get_userdata( $userId );
		if ( ! $user instanceof \WP_User || ! in_array( Capabilities::ROLE_AGENT, (array) $user->roles, true ) ) {
			return new \WP_Error( 'ab_not_an_agent', 'Not an agent.', [ 'status' => 422 ] );
		}

		$issuer = new AgentIssuer();

		switch ( $op ) {
			case self::OP_SUSPEND:
				return $issuer->setStatus( $userId, AgentMeta::STATUS_SUSPENDED, $actingId, 'admin' );
			case self::OP_REACTIVATE:
				return $issuer->setStatus( $userId, AgentMeta::STATUS_ACTIVE, $actingId, 'admin' );
			case self::OP_REVOKE:
				return $issuer->setStatus( $userId, AgentMeta::STATUS_REVOKED, $actingId, 'admin' );
			case self::OP_EXTEND_EXPIRY:
				return $issuer->extendExpiry( $userId, $actingId );
			case self::OP_CLEAR_EXPIRY:
				return $issuer->clearExpiry( $userId, $actingId );
			case self::OP_SUSPEND_CASCADE:
				if ( ProxyAgent::cascadeTargets( $userId ) === [] ) {
					return new \WP_Error( 'ab_no_children', 'This agent is not a proxy with live agents of its own.', [ 'status' => 422 ] );
				}
				$cascade = ProxyAgent::cascade( $actingId, $userId, AgentMeta::STATUS_SUSPENDED );

				return $cascade instanceof \WP_Error ? $cascade : true;
			case self::OP_PASSWORDS:
				if ( ! class_exists( '\WP_Application_Passwords' ) ) {
					return new \WP_Error( 'ab_unavailable', 'Application passwords are not available.', [ 'status' => 500 ] );
				}
				\WP_Application_Passwords::delete_all_application_passwords( $userId );
				\AgentBrain\Core\Hooks::action( 'audit', [
					'actor_id'    => $actingId,
					'event'       => 'agent.revoke_app_passwords',
					'status'      => 'ok',
					'object_type' => 'user',
					'object_id'   => (string) $userId,
					'meta'        => [ 'fqdn' => AgentIssuer::fqdnFor( $userId ) ],
				] );

				return true;
			case self::OP_GRANT_APPROVAL:
				// ApprovalGrants re-checks ab_manage_artifacts itself; the
				// ab_manage gate above is the Agents-page surface check.
				return ( new ApprovalGrants() )->grant( $actingId, $userId )
					? true
					: new \WP_Error( 'ab_grant_failed', 'Could not grant approval rights.', [ 'status' => 500 ] );
			case self::OP_REVOKE_APPROVAL:
				return ( new ApprovalGrants() )->revoke( $actingId, $userId )
					? true
					: new \WP_Error( 'ab_grant_failed', 'Could not revoke approval rights.', [ 'status' => 500 ] );
			case self::OP_MAKE_MASTER:
			case self::OP_UNMAKE_MASTER:
				// MasterRole re-checks that the actor is a person master and
				// the target a pure agent, and audits the change.
				return MasterRole::set( $actingId, $userId, $op === self::OP_MAKE_MASTER );
			case self::OP_ISSUE:
				if ( AgentIssuer::fqdnFor( $userId ) !== null ) {
					return new \WP_Error( 'ab_already_issued', 'This agent already has an ID.', [ 'status' => 409 ] );
				}

				return $issuer->issueFromUser( $userId, $actingId ) !== null
					? true
					: new \WP_Error( 'ab_issue_failed', 'Could not issue an agent ID.', [ 'status' => 422 ] );
			default:
				return new \WP_Error( 'ab_invalid_action', 'Unknown action.', [ 'status' => 422 ] );
		}
	}

	public static function handle(): void {
		if ( ! current_user_can( Capabilities::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'tomatio' ), 403 );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() below, bound to the agent and operation.
		$userId = isset( $_POST['user_id'] ) ? absint( wp_unslash( (string) $_POST['user_id'] ) ) : 0;
		$op     = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( (string) $_POST['op'] ) ) : '';
		// phpcs:enable
		check_admin_referer( self::nonceAction( $op, $userId ) );

		$result = self::apply( get_current_user_id(), $userId, $op );

		wp_safe_redirect( add_query_arg(
			[
				'page'        => AgentsPage::SLUG,
				'item'        => (string) $userId,
				'ab_agent_op' => $result instanceof \WP_Error ? 'error' : $op,
				'ab_code'     => $result instanceof \WP_Error ? $result->get_error_code() : '',
			],
			admin_url( 'admin.php' )
		) );
		exit;
	}

	public static function nonceAction( string $op, int $userId ): string {
		return self::ACTION . '_' . $op . '_' . $userId;
	}

	public static function notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only notice selector.
		if ( ! isset( $_GET['page'], $_GET['ab_agent_op'] ) || $_GET['page'] !== AgentsPage::SLUG ) {
			return;
		}
		$op   = sanitize_key( wp_unslash( (string) $_GET['ab_agent_op'] ) );
		$code = isset( $_GET['ab_code'] ) ? sanitize_key( wp_unslash( (string) $_GET['ab_code'] ) ) : '';
		// phpcs:enable

		if ( $op === 'error' ) {
			echo '<div class="notice notice-error" role="alert"><p>' . esc_html( sprintf( /* translators: %s: error code */ __( 'Could not complete that action (%s).', 'tomatio' ), $code ) ) . '</p></div>';
		} elseif ( in_array( $op, self::OPS, true ) ) {
			echo '<div class="notice notice-success is-dismissible" role="status"><p>' . esc_html__( 'Agent updated.', 'tomatio' ) . '</p></div>';
		}
	}

	/**
	 * The action buttons in one row; echoes escaped markup. An agent without
	 * an ID (#233) gets "Issue ID" plus the status actions: it cannot sign
	 * in, but it can still be suspended or revoked. $expiresAt (Unix time, 0 =
	 * none) adds the lifetime buttons (#1188).
	 */
	public static function renderRowActions( int $userId, string $status, bool $issued = true, int $expiresAt = 0 ): void {
		if ( ! current_user_can( Capabilities::CAP_MANAGE ) ) {
			return;
		}

		$style = 'display:inline-block;margin:0 4px 4px 0;';
		if ( ! $issued && $status !== AgentMeta::STATUS_REVOKED ) {
			echo self::buttonForm( $userId, self::OP_ISSUE, 'button button-small button-primary', $style ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- buttonForm() escapes.
		}
		foreach ( self::availableOps( $status ) as $op ) {
			echo self::buttonForm( $userId, $op, 'button button-small' . ( $op === self::OP_REVOKE ? ' button-link-delete' : '' ), $style ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- buttonForm() escapes.
		}
		foreach ( self::lifetimeOps( $status, $expiresAt ) as $op ) {
			echo self::buttonForm( $userId, $op, 'button button-small', $style ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- buttonForm() escapes.
		}
		if ( self::cascadeOffered( $userId, $status ) ) {
			echo self::buttonForm( $userId, self::OP_SUSPEND_CASCADE, 'button button-small', $style ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- buttonForm() escapes.
		}
		// Issue #252: the manager-agent approval grant toggle, driven by the
		// agent's grant state rather than its status. Not offered for revoked
		// agents: they cannot sign in or call tools, so a grant would mean
		// nothing.
		if ( $status !== AgentMeta::STATUS_REVOKED ) {
			$approvalOp = self::approvalOp( $userId );
			echo self::buttonForm( $userId, $approvalOp, 'button button-small' . ( $approvalOp === self::OP_REVOKE_APPROVAL ? ' button-link-delete' : '' ), $style ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- buttonForm() escapes.
		}
	}

	/**
	 * Whether the suspend-with-its-agents action applies to this agent now:
	 * it is a proxy (a master agent with a stored policy, whatever the
	 * setting says) with at least one child that is not revoked, and it is
	 * not revoked itself.
	 */
	public static function cascadeOffered( int $userId, string $status ): bool {
		return $status !== AgentMeta::STATUS_REVOKED && ProxyAgent::cascadeTargets( $userId ) !== [];
	}

	/**
	 * Make or unmake a master agent, whichever applies to this agent now (#921).
	 */
	public static function masterOp( int $userId ): string {
		return MasterRole::isMasterAgent( $userId ) ? self::OP_UNMAKE_MASTER : self::OP_MAKE_MASTER;
	}

	/**
	 * Grant or revoke approval, whichever applies to this agent now.
	 */
	public static function approvalOp( int $userId ): string {
		return ( new ApprovalGrants() )->hasGrant( $userId ) ? self::OP_REVOKE_APPROVAL : self::OP_GRANT_APPROVAL;
	}

	/**
	 * One operation as a small form with its button, for the Agents page
	 * (#751) and renderRowActions(). Operations that are hard to take back
	 * ask first, through Confirm.
	 */
	public static function buttonForm( int $userId, string $op, string $buttonClass = 'button', string $style = '' ): string {
		$labels = [
			self::OP_ISSUE           => __( 'Issue ID', 'tomatio' ),
			self::OP_SUSPEND         => __( 'Suspend', 'tomatio' ),
			self::OP_REACTIVATE      => __( 'Reactivate', 'tomatio' ),
			self::OP_REVOKE          => __( 'Revoke', 'tomatio' ),
			self::OP_PASSWORDS       => __( 'Revoke app passwords', 'tomatio' ),
			self::OP_GRANT_APPROVAL  => __( 'Grant approval', 'tomatio' ),
			self::OP_REVOKE_APPROVAL => __( 'Revoke approval', 'tomatio' ),
			self::OP_MAKE_MASTER     => __( 'Make master agent', 'tomatio' ),
			self::OP_UNMAKE_MASTER   => __( 'Stop being master', 'tomatio' ),
			self::OP_SUSPEND_CASCADE => __( 'Suspend with its agents', 'tomatio' ),
			self::OP_EXTEND_EXPIRY   => __( 'Extend lifetime', 'tomatio' ),
			self::OP_CLEAR_EXPIRY    => __( 'Remove expiry', 'tomatio' ),
		];
		$confirm = [
			self::OP_SUSPEND         => \AgentBrain\Modules\Admin\Confirm::message( __( 'Suspend this agent: it can no longer sign in or call tools until you reactivate it', 'tomatio' ), __( 'You can reactivate it at any time', 'tomatio' ) ),
			self::OP_SUSPEND_CASCADE => \AgentBrain\Modules\Admin\Confirm::message( __( 'Suspend this proxy agent and every agent it created: none of them can sign in or call tools, and every token and application password they hold is revoked', 'tomatio' ), __( 'Reactivating the proxy does not reactivate its agents, and the revoked tokens do not come back: reconnect each one', 'tomatio' ) ),
			self::OP_REVOKE          => \AgentBrain\Modules\Admin\Confirm::message( __( 'Revoke this agent: its credentials and scopes are removed and it can no longer sign in', 'tomatio' ) ),
			self::OP_PASSWORDS       => \AgentBrain\Modules\Admin\Confirm::message( __( 'Revoke all application passwords for this agent: every client using one stops working', 'tomatio' ), __( 'Create new application passwords to reconnect', 'tomatio' ) ),
			self::OP_REVOKE_APPROVAL => \AgentBrain\Modules\Admin\Confirm::message( __( 'Revoke this agent\'s approval grant: it can no longer review artifact sections or trigger assembly', 'tomatio' ), __( 'Grant it again at any time', 'tomatio' ) ),
			self::OP_CLEAR_EXPIRY    => \AgentBrain\Modules\Admin\Confirm::message( __( 'Remove this agent\'s expiry: it never lapses until you set one again', 'tomatio' ), __( 'Extend lifetime keeps an expiry and moves it forward instead', 'tomatio' ) ),
			self::OP_MAKE_MASTER     => \AgentBrain\Modules\Admin\Confirm::message( __( 'Make this a master agent: over MCP it can propose new agents, add scopes, and give or take away the scopes it holds on agents that are not masters', 'tomatio' ), __( 'Its new agents still wait for you in the Review Queue', 'tomatio' ) ),
		];
		if ( ! isset( $labels[ $op ] ) ) {
			return '';
		}

		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"'
			. ( $style !== '' ? ' style="' . esc_attr( $style ) . '"' : '' )
			. ( isset( $confirm[ $op ] ) ? \AgentBrain\Modules\Admin\Confirm::attr( $confirm[ $op ] ) : '' )
			. '><input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />'
			. '<input type="hidden" name="user_id" value="' . esc_attr( (string) $userId ) . '" />'
			. '<input type="hidden" name="op" value="' . esc_attr( $op ) . '" />'
			. wp_nonce_field( self::nonceAction( $op, $userId ), '_wpnonce', false, false )
			. '<button type="submit" class="' . esc_attr( $buttonClass ) . '">' . esc_html( $labels[ $op ] ) . '</button></form>';
	}
}
