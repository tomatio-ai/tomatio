<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Memory\Routing;

use AgentBrain\Modules\Admin\SettingsHub;
use AgentBrain\Modules\Admin\Ui;

/**
 * Settings -> Privacy: "Memory routing" (#1365). The brain admin picks the
 * backend that suggests where each memory belongs, and says plainly where
 * each one sends the memory text.
 */
final class SettingsTab {

	public const ACTION = 'ab_save_memory_routing';
	public const EVENT  = 'memory_routing_changed';

	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, [ self::class, 'handleSave' ] );
	}

	/** @return array<string, string> backend => what it does, in plain words. */
	public static function choices(): array {
		return [
			Settings::RULES   => __( 'Rules, on this server (default)', 'tomatio' ),
			Settings::SERVICE => __( 'Classifier service', 'tomatio' ),
			Settings::JEV     => __( 'Jev (TypeSafe AI)', 'tomatio' ),
			Settings::OFF     => __( 'Off', 'tomatio' ),
		];
	}

	public static function renderBody(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only status flag.
		$saved = isset( $_GET['ab_routing_saved'] );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only status flag.
		$error = isset( $_GET['ab_routing_error'] ) ? sanitize_key( wp_unslash( (string) $_GET['ab_routing_error'] ) ) : '';

		echo '<h2 id="ab-memory-routing">' . esc_html__( 'Memory routing', 'tomatio' ) . '</h2>';
		if ( $saved ) {
			echo '<div class="notice notice-success inline" role="status"><p>' . esc_html__( 'Memory routing saved.', 'tomatio' ) . '</p></div>';
		}
		if ( $error !== '' ) {
			echo '<div class="notice notice-error inline" role="alert"><p>' . esc_html( self::errorText( $error ) ) . '</p></div>';
		}

		$all     = Settings::all();
		$backend = Settings::backend();
		$choices = self::choices();

		echo '<section class="ab-ui-card">';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( self::ACTION );
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';

		$select = '<select id="ab_routing_backend" name="backend">';
		foreach ( $choices as $value => $label ) {
			$select .= '<option value="' . esc_attr( $value ) . '"' . selected( $backend, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		$select .= '</select>';

		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui escapes what it emits.
		echo Ui::setting(
			__( 'Suggest where each memory belongs', 'tomatio' ),
			esc_html( $choices[ $backend ] ),
			$select,
			'ab_routing_backend',
			'<p>' . esc_html__( 'When an AI saves a memory, the brain asks which project it is about, whether it is sensitive (pay, contracts, health, family) and whether it is about the person\'s own life. It only suggests: a project left out is filled in only when the answer is confident, and the answer says so; sensitive text aimed at a shared scope is held for a curator and a private copy is kept; when unsure, the AI is told to ask.', 'tomatio' ) . '</p>'
			. '<ul class="ul-disc">'
			. '<li>' . esc_html__( 'Rules: word lists in English and Spanish and your project names. Runs on this server; nothing is sent anywhere.', 'tomatio' ) . '</li>'
			. '<li>' . esc_html__( 'Classifier service: sends the memory text and your project names and descriptions to the address below, over https. Run it yourself or use a managed one.', 'tomatio' ) . '</li>'
			. '<li>' . esc_html__( 'Jev (TypeSafe AI): sends the memory text and your project names and descriptions to TypeSafe AI\'s API in the United States, with your own key.', 'tomatio' ) . '</li>'
			. '<li>' . esc_html__( 'Off: no suggestions.', 'tomatio' ) . '</li>'
			. '</ul><p>' . esc_html__( 'If the service or Jev does not answer within 3 seconds, Rules answers instead and the audit log notes it.', 'tomatio' ) . '</p>'
		);

		foreach ( [ 'service' => __( 'Classifier service', 'tomatio' ), 'jev' => __( 'Jev (TypeSafe AI)', 'tomatio' ) ] as $which => $name ) {
			$keyNow = Settings::hasKey( $which ) ? __( 'A key is stored. Leave the field empty to keep it.', 'tomatio' ) : __( 'No key stored.', 'tomatio' );
			echo Ui::setting(
				/* translators: %s: backend name */
				sprintf( __( '%s address', 'tomatio' ), $name ),
				esc_html( $all[ $which . '_url' ] !== '' ? $all[ $which . '_url' ] : __( 'Not set', 'tomatio' ) ),
				'<input type="url" class="regular-text" id="ab_routing_' . esc_attr( $which ) . '_url" name="' . esc_attr( $which ) . '_url" value="' . esc_attr( $all[ $which . '_url' ] ) . '" placeholder="https://" />',
				'ab_routing_' . $which . '_url',
				$which === 'jev'
					? '<p>' . esc_html__( 'The API address from your TypeSafe AI account. Calls go to its /v1/classify path.', 'tomatio' ) . '</p>'
					: '<p>' . esc_html__( 'The service\'s base address. Calls go to its /v1/classify path.', 'tomatio' ) . '</p>'
			);
			echo Ui::setting(
				/* translators: %s: backend name */
				sprintf( __( '%s key', 'tomatio' ), $name ),
				esc_html( $keyNow ),
				'<input type="password" class="regular-text" autocomplete="off" id="ab_routing_' . esc_attr( $which ) . '_key" name="' . esc_attr( $which ) . '_key" value="" />'
				. ( Settings::hasKey( $which ) ? ' <label><input type="checkbox" name="clear_' . esc_attr( $which ) . '_key" value="1" /> ' . esc_html__( 'Remove the stored key', 'tomatio' ) . '</label>' : '' ),
				'ab_routing_' . $which . '_key',
				'<p>' . esc_html__( 'Stored encrypted and never shown again.', 'tomatio' ) . '</p>'
			);
		}
		$cutoffs = Settings::cutoffs();
		$labels  = [
			Router::Q_PROJECT   => [ __( 'Use a suggested project from', 'tomatio' ), __( 'A project left out is filled in only when the top answer is at least this likely and clearly ahead of the next. Below it, the AI asks.', 'tomatio' ) ],
			Router::Q_SENSITIVE => [ __( 'Hold sensitive text from', 'tomatio' ), __( 'Text at least this likely to be sensitive is held when aimed at a shared scope. A little below it, the AI is told to ask.', 'tomatio' ) ],
			Router::Q_PERSONAL  => [ __( 'Count as personal life from', 'tomatio' ), __( 'Text at least this likely to be about the person\'s own life counts as personal.', 'tomatio' ) ],
		];
		foreach ( $labels as $question => $text ) {
			$id = 'ab_routing_cut_' . $question;
			echo Ui::setting(
				$text[0],
				esc_html( number_format_i18n( $cutoffs[ $question ], 2 ) ),
				'<input type="number" class="small-text" min="' . esc_attr( (string) Settings::MIN_CUT ) . '" max="' . esc_attr( (string) Settings::MAX_CUT ) . '" step="0.05" id="' . esc_attr( $id ) . '" name="cut_' . esc_attr( $question ) . '" value="' . esc_attr( (string) $cutoffs[ $question ] ) . '" />',
				$id,
				'<p>' . esc_html( $text[1] ) . ' ' . esc_html__( 'A probability from 0.3 to 0.95; the default is 0.6. Backends rank well but differ in where they put the middle, so tune this to your own memories.', 'tomatio' ) . '</p>'
			);
		}
		echo Ui::saveBar( 'ab_routing_submit' );
		// phpcs:enable
		echo '</form></section>';
	}

	public static function errorText( string $code ): string {
		switch ( $code ) {
			case 'service_url':
			case 'jev_url':
				return __( 'The address must start with https:// and have no user name, query or fragment; nothing was saved.', 'tomatio' );
			case 'service_missing':
				return __( 'The classifier service needs an address and a key; nothing was saved.', 'tomatio' );
			case 'jev_missing':
				return __( 'Jev needs an address and a key; nothing was saved.', 'tomatio' );
			case 'cutoff':
				return __( 'Each cut-off must be a number from 0.3 to 0.95; nothing was saved.', 'tomatio' );
			default:
				return __( 'Choose one of the listed backends; nothing was saved.', 'tomatio' );
		}
	}

	public static function handleSave(): void {
		if ( ! current_user_can( SettingsHub::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage TomaTío settings.', 'tomatio' ), 403 );
		}
		check_admin_referer( self::ACTION );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above.
		$post  = wp_unslash( $_POST );
		$was   = Settings::backend();
		$error = Settings::save( [
			'backend'           => (string) ( $post['backend'] ?? '' ),
			'service_url'       => (string) ( $post['service_url'] ?? '' ),
			'service_key'       => (string) ( $post['service_key'] ?? '' ),
			'clear_service_key' => ! empty( $post['clear_service_key'] ),
			'jev_url'           => (string) ( $post['jev_url'] ?? '' ),
			'jev_key'           => (string) ( $post['jev_key'] ?? '' ),
			'clear_jev_key'     => ! empty( $post['clear_jev_key'] ),
			'cut_project'       => (string) ( $post['cut_project'] ?? '' ),
			'cut_sensitive'     => (string) ( $post['cut_sensitive'] ?? '' ),
			'cut_personal'      => (string) ( $post['cut_personal'] ?? '' ),
		] );
		if ( $error === '' ) {
			\AgentBrain\Core\Hooks::action( 'audit', [
				'actor_id'    => get_current_user_id(),
				'event'       => self::EVENT,
				'status'      => 'ok',
				'object_type' => 'option',
				'object_id'   => Settings::OPTION,
				'meta'        => [ 'from' => $was, 'to' => Settings::backend() ],
			] );
		}

		wp_safe_redirect( SettingsHub::url( SettingsHub::TAB_PRIVACY, $error !== '' ? [ 'ab_routing_error' => $error ] : [ 'ab_routing_saved' => '1' ] ) . '#ab-memory-routing' );
		exit;
	}
}
