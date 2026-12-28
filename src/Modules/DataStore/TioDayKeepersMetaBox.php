<?php

declare(strict_types=1);

namespace AgentBrain\Modules\DataStore;

use AgentBrain\Modules\Artifacts\Cpts;

/**
 * #1209: "Agents that keep this TíoDay" on a TíoDay's artifact screen, the
 * box for the setting tioday_keepers (TioDayKeepers). Shown to whoever may
 * change it there: a curator or a manager (the person changes it on their
 * own profile, under TíoDay).
 */
final class TioDayKeepersMetaBox {

	public const NONCE_ACTION = 'ab_tioday_keepers_save';
	public const NONCE_FIELD  = 'ab_tioday_keepers_nonce';
	public const FIELD        = 'ab_tioday_keepers';

	public static function register(): void {
		add_action( 'add_meta_boxes_' . Cpts::ARTIFACT_POST_TYPE, [ self::class, 'addMetaBox' ] );
		add_action( 'save_post_' . Cpts::ARTIFACT_POST_TYPE, [ self::class, 'save' ], 10, 1 );
	}

	public static function addMetaBox( \WP_Post $post ): void {
		if ( ! TioDayKeepers::canChange( (int) get_current_user_id(), (int) $post->ID ) ) {
			return;
		}

		add_meta_box( 'ab_artifact_tioday_keepers', \AgentBrain\Modules\Sharing\ArtifactSettings::label( \AgentBrain\Modules\Sharing\ArtifactSettings::TIODAY_KEEPERS ), [ self::class, 'render' ], Cpts::ARTIFACT_POST_TYPE, 'side', 'low' );
	}

	public static function render( \WP_Post $post ): void {
		echo self::html( (int) $post->ID ); // phpcs:ignore WordPress.Security.EscapeOutput -- built with esc_* in html().
	}

	public static function html( int $artifactId ): string {
		return wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD, true, false ) . TioDayKeepers::fieldsHtml( $artifactId );
	}

	public static function save( int $postId ): void {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		$nonce = isset( $_POST[ self::NONCE_FIELD ] ) ? sanitize_text_field( wp_unslash( (string) $_POST[ self::NONCE_FIELD ] ) ) : '';
		if ( $nonce === '' || ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) || ! isset( $_POST[ TioDayKeepers::FORM_SHOWN ] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- read as integers in saveForm().
		$posted = isset( $_POST[ self::FIELD ] ) ? (array) wp_unslash( $_POST[ self::FIELD ] ) : [];
		TioDayKeepers::saveForm( $postId, $posted, (int) get_current_user_id() );
	}
}
