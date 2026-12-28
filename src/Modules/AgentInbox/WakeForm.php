<?php

declare(strict_types=1);

namespace AgentBrain\Modules\AgentInbox;

use AgentBrain\Modules\Admin\AgentsPage;
use AgentBrain\Modules\Admin\DateFormat;
use AgentBrain\Modules\Identity\Capabilities;
use WP_Error;

/**
 * B57: a curator sets an agent's notice address on the Agents screen.
 *
 * The same address Wake calls when an event lands in the agent's inbox
 * (the agent can also set it itself with inbox-wake). Here a person can
 * add the receiver's own key, for a receiver that wants one: a routine's
 * API trigger in Claude Code, or a bot's webhook. The key is typed here
 * and nowhere else, sealed, and never shown again (rule 9). The signing
 * secret the brain makes is shown once, on the next page load, from a
 * transient and never in a URL.
 *
 * The panel also says how the address is doing: when it last answered,
 * or that it is failing and with which answer (rule 19 asks for that on
 * a screen a curator sees).
 */
final class WakeForm {

	public const ACTION = 'ab_agent_notice_address';

	/** Query argument that carries the outcome back to the Agents screen. */
	public const ARG = 'ab_agent_notice';

	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, [ self::class, 'handle' ] );
		add_action( 'admin_notices', [ self::class, 'notice' ] );
	}

	public static function handle(): void {
		if ( ! current_user_can( Capabilities::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'tomatio' ), 403 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() below, bound to the agent.
		$agentId = isset( $_POST['user_id'] ) ? absint( wp_unslash( (string) $_POST['user_id'] ) ) : 0;
		check_admin_referer( self::ACTION . '_' . $agentId );

		$remove = isset( $_POST['remove'] );
		$url    = $remove || ! isset( $_POST['notice_url'] ) ? '' : sanitize_text_field( wp_unslash( (string) $_POST['notice_url'] ) );
		// The key is a secret, not text to tidy: only trimmed, and Wake::set() checks its shape.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$key     = $remove || ! isset( $_POST['notice_key'] ) ? '' : trim( (string) wp_unslash( $_POST['notice_key'] ) );
		$curator = (int) get_current_user_id();

		$result = self::save( $curator, $agentId, $url, $key );
		if ( is_array( $result ) && isset( $result['secret'] ) ) {
			set_transient( self::shownKey( $curator ), [ 'agent' => $agentId, 'secret' => (string) $result['secret'] ], 5 * MINUTE_IN_SECONDS );
		}

		wp_safe_redirect(
			add_query_arg(
				[
					'page'    => AgentsPage::SLUG,
					'item'    => (string) $agentId,
					self::ARG => $result instanceof WP_Error ? $result->get_error_code() : ( $remove || $url === '' ? 'removed' : 'ok' ),
				],
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * What the form does, apart from the redirect. An empty key on an
	 * address that has not changed keeps the key that is stored: the
	 * field is never filled in, so a person saving again must not lose it.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public static function save( int $curatorId, int $agentId, string $url, string $key ) {
		$url = trim( $url );
		if ( $url !== '' && $key === '' ) {
			$now = Wake::get( $agentId );
			if ( $now !== null && $now['key'] !== '' && $now['url'] === Wake::validate( $url ) ) {
				$key = $now['key'];
			}
		}

		return Wake::set( $curatorId, $agentId, $url, $key );
	}

	public static function notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only notice selector.
		if ( ! isset( $_GET['page'], $_GET[ self::ARG ] ) || $_GET['page'] !== AgentsPage::SLUG ) {
			return;
		}
		$code = sanitize_key( wp_unslash( (string) $_GET[ self::ARG ] ) );
		// phpcs:enable

		if ( $code === 'removed' ) {
			echo '<div class="notice notice-success" role="status"><p>' . esc_html__( 'Notice address removed. The agent learns of new events at its next check-in.', 'tomatio' ) . '</p></div>';

			return;
		}
		if ( $code !== 'ok' ) {
			$texts = [
				'ab_inbox_wake_url'       => __( 'That address cannot be used: it must be a public https address, without a user name, password or #fragment.', 'tomatio' ),
				'ab_inbox_wake_key'       => __( 'The key must be at most 500 characters, without spaces.', 'tomatio' ),
				'ab_agent_takes_no_tasks' => __( 'Only an agent that takes tasks gets notices.', 'tomatio' ),
			];
			/* translators: %s: error code. */
			$text = $texts[ $code ] ?? sprintf( __( 'Could not save the notice address (%s).', 'tomatio' ), $code );
			echo '<div class="notice notice-error" role="alert"><p>' . esc_html( $text ) . '</p></div>';

			return;
		}

		$key   = self::shownKey( (int) get_current_user_id() );
		$shown = get_transient( $key );
		delete_transient( $key );
		if ( ! is_array( $shown ) || ! is_string( $shown['secret'] ?? null ) ) {
			echo '<div class="notice notice-success" role="status"><p>' . esc_html__( 'Notice address saved.', 'tomatio' ) . '</p></div>';

			return;
		}

		echo '<div class="notice notice-success" role="status"><p>'
			. esc_html__( 'Notice address saved. Each notice is signed with the secret below (header X-TomaTio-Signature), so a receiver of your own can check that it came from this brain. Copy it now if you need it: it is shown only once. A routine\'s trigger does not need it.', 'tomatio' )
			. '</p><p><input type="text" class="large-text code" readonly onfocus="this.select()" value="' . esc_attr( $shown['secret'] ) . '" aria-label="' . esc_attr__( 'Signing secret', 'tomatio' ) . '"></p></div>';
	}

	/** The Agents page form: set, change or remove the address, and how it is doing. */
	public static function form( int $agentId ): string {
		$summary = Wake::summary( $agentId );
		$has     = $summary !== null;
		$idUrl   = 'ab-notice-url-' . $agentId;
		$idKey   = 'ab-notice-key-' . $agentId;

		$intro = $has
			? __( 'The brain sends this address one short notice when something new waits for the agent: how many events, never what they say.', 'tomatio' )
			: __( 'Give the agent an address and the brain sends it one short notice when something new waits for it (a comment, a task, a review), so it answers in minutes instead of at its next check-in. The notice says how many events wait, never what they say.', 'tomatio' );

		$out = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="ab-agent-notice-address">'
			. '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">'
			. '<input type="hidden" name="user_id" value="' . esc_attr( (string) $agentId ) . '">'
			. wp_nonce_field( self::ACTION . '_' . $agentId, '_wpnonce', false, false )
			. '<p><strong>' . esc_html__( 'Notice address', 'tomatio' ) . '</strong> ' . esc_html( $intro ) . '</p>';
		if ( $has ) {
			$out .= '<p class="ab-muted">' . esc_html( self::status( $agentId ) ) . '</p>';
		}
		$out .= '<p><label for="' . esc_attr( $idUrl ) . '">' . esc_html__( 'Address (https)', 'tomatio' ) . '</label><br>'
			. '<input type="url" class="large-text code" id="' . esc_attr( $idUrl ) . '" name="notice_url" value="' . esc_attr( $has ? $summary['url'] : '' ) . '" placeholder="https://" autocomplete="off"></p>'
			. '<p><label for="' . esc_attr( $idKey ) . '">' . esc_html__( 'Key (only if the receiver gave you one)', 'tomatio' ) . '</label><br>'
			. '<input type="password" class="regular-text code" id="' . esc_attr( $idKey ) . '" name="notice_key" value="" autocomplete="new-password" placeholder="'
			. esc_attr( $has && $summary['has_key'] ? __( 'A key is stored. Leave empty to keep it.', 'tomatio' ) : '' ) . '"><br>'
			. '<span class="description">' . esc_html__( 'For a routine in Claude Code: add an API trigger to the routine, then paste its address here and its token as the key. The key is stored sealed, sent only to this address, and never shown again.', 'tomatio' ) . '</span></p>'
			. '<p><button type="submit" class="button">' . esc_html( $has ? __( 'Save the address', 'tomatio' ) : __( 'Set the address', 'tomatio' ) ) . '</button>';
		if ( $has ) {
			$out .= ' <button type="submit" name="remove" value="1" class="button button-link-delete">' . esc_html__( 'Remove', 'tomatio' ) . '</button>';
		}

		return $out . '</p></form>';
	}

	/** One line on how the address is doing. */
	public static function status( int $agentId, ?int $now = null ): string {
		$now   = $now ?? time();
		$state = Wake::state( $agentId );
		$ago   = static fn ( int $at ): string => wp_strip_all_tags( DateFormat::ago( gmdate( 'Y-m-d H:i:s', $at ) ) );

		if ( $state['last_at'] === 0 ) {
			return __( 'No notice sent yet.', 'tomatio' );
		}
		if ( $state['failures'] === 0 ) {
			/* translators: 1: how long ago, 2: HTTP status code. */
			return sprintf( __( 'Last notice %1$s: accepted (answer %2$d).', 'tomatio' ), $ago( $state['last_at'] ), $state['last_code'] );
		}

		$answer = $state['last_code'] > 0
			/* translators: %d: HTTP status code. */
			? sprintf( __( 'the address answered %d', 'tomatio' ), $state['last_code'] )
			: __( 'the address did not answer, or the brain may not call it', 'tomatio' );
		if ( $state['retry_at'] > $now ) {
			/* translators: 1: how long ago, 2: what went wrong, 3: number of tries. */
			return sprintf( __( 'Failing: last tried %1$s, %2$s (%3$d in a row). The brain tries again shortly.', 'tomatio' ), $ago( $state['last_at'] ), $answer, $state['failures'] );
		}
		if ( $state['last_code'] === 401 || $state['last_code'] === 403 ) {
			/* translators: 1: how long ago, 2: what went wrong. */
			return sprintf( __( 'Failing: last tried %1$s, %2$s. The key is probably wrong or was replaced: paste the current one.', 'tomatio' ), $ago( $state['last_at'] ), $answer );
		}

		/* translators: 1: how long ago, 2: what went wrong, 3: number of tries. */
		return sprintf( __( 'Failing: last tried %1$s, %2$s (%3$d in a row). The brain tries again at the next event. Check the address.', 'tomatio' ), $ago( $state['last_at'] ), $answer, $state['failures'] );
	}

	private static function shownKey( int $curatorId ): string {
		return 'ab_agent_notice_shown_' . $curatorId;
	}
}
