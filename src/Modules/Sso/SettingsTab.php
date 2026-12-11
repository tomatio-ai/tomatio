<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Sso;

use AgentBrain\Modules\Admin\SettingsHub;
use AgentBrain\Modules\Admin\Ui;
use AgentBrain\Modules\Identity\Scopes;
use WP_User;

/**
 * Settings > Sign-in (#1296): the identity provider, accounts, the group
 * mapping table, offboarding and password sign-in. Only administrators
 * change it: a group can be mapped to any role, administrator included.
 * Curators see the tab and that it is not theirs to change.
 */
final class SettingsTab {

	public const ACTION        = 'ab_save_sso';
	public const ACTION_CHECK  = 'ab_check_sso';
	public const ACTION_LETIN  = 'ab_sso_let_in';
	public const CAPABILITY    = 'manage_options';

	/** Blank mapping rows offered under the saved ones. */
	private const BLANK_ROWS = 3;

	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, [ self::class, 'handleSave' ] );
		add_action( 'admin_post_' . self::ACTION_CHECK, [ self::class, 'handleCheck' ] );
		add_action( 'admin_post_' . self::ACTION_LETIN, [ self::class, 'handleLetIn' ] );
	}

	public static function renderBody(): void {
		self::notice();
		if ( ! current_user_can( self::CAPABILITY ) ) {
			echo '<p>' . esc_html__( 'Only an administrator can change how people sign in.', 'tomatio' ) . '</p>';

			return;
		}

		self::healthWarning();

		$s       = Settings::get();
		$scopes  = self::scopes();
		$roles   = Settings::roles();
		$secret  = (string) $s['client_secret'] !== '';
		$status  = Settings::active()
			? __( 'On. People can sign in with the button on the sign-in page.', 'tomatio' )
			: __( 'Off.', 'tomatio' );

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="ab-ui-form">';
		wp_nonce_field( self::ACTION );
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';

		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui escapes what it emits; the rest is escaped inline.
		// 1. The provider.
		$provider  = Ui::setting( __( 'Single sign-on', 'tomatio' ), esc_html( $status ), Ui::toggle( 'sso[enabled]', 'ab-sso-enabled', ! empty( $s['enabled'] ) ), 'ab-sso-enabled' );
		$provider .= Ui::setting(
			__( 'Issuer', 'tomatio' ),
			esc_html__( 'The provider\'s OpenID Connect issuer, such as https://oauth.id.jumpcloud.com/ or https://login.microsoftonline.com/<tenant>/v2.0.', 'tomatio' ),
			'<input type="url" class="regular-text" id="ab-sso-issuer" name="sso[issuer]" value="' . esc_attr( (string) $s['issuer'] ) . '" autocomplete="off" />',
			'ab-sso-issuer'
		);
		$provider .= Ui::setting(
			__( 'Client ID', 'tomatio' ),
			'',
			'<input type="text" class="regular-text" id="ab-sso-client" name="sso[client_id]" value="' . esc_attr( (string) $s['client_id'] ) . '" autocomplete="off" />',
			'ab-sso-client'
		);
		$provider .= Ui::setting(
			__( 'Client secret', 'tomatio' ),
			esc_html( $secret ? __( 'A secret is stored, encrypted. It is never shown again; paste a new one to replace it.', 'tomatio' ) : __( 'Stored encrypted and never shown again.', 'tomatio' ) ),
			'<input type="password" class="regular-text" id="ab-sso-secret" name="sso[client_secret]" value="" autocomplete="new-password" />',
			'ab-sso-secret'
		);
		$provider .= Ui::setting(
			__( 'Redirect URI', 'tomatio' ),
			esc_html__( 'Register this address with the provider, exactly as written.', 'tomatio' ),
			'<code id="ab-sso-redirect">' . esc_html( Login::redirectUri() ) . '</code>'
		);
		$provider .= Ui::setting(
			__( 'Button text', 'tomatio' ),
			esc_html__( 'Shown as "Sign in with …" on the sign-in page, such as JumpCloud or Okta.', 'tomatio' ),
			'<input type="text" class="regular-text" id="ab-sso-label" name="sso[label]" value="' . esc_attr( (string) $s['label'] ) . '" />',
			'ab-sso-label'
		);
		$provider .= Ui::setting(
			__( 'Extra scopes', 'tomatio' ),
			esc_html__( 'Asked for besides openid email profile, such as groups for Okta. Leave empty for most providers.', 'tomatio' ),
			'<input type="text" class="regular-text" id="ab-sso-scopes" name="sso[scopes]" value="' . esc_attr( (string) $s['scopes'] ) . '" />',
			'ab-sso-scopes'
		);
		echo Ui::card( __( 'Identity provider', 'tomatio' ), $provider, '', 3 );

		// 2. Accounts.
		$accounts  = Ui::setting( __( 'Make accounts at first sign-in', 'tomatio' ), esc_html__( 'Someone with no account here gets one. Off: only people who already have an account (matched by email) can sign in.', 'tomatio' ), Ui::toggle( 'sso[create_accounts]', 'ab-sso-create', ! empty( $s['create_accounts'] ) ), 'ab-sso-create' );
		$accounts .= Ui::setting( __( 'Trust emails without email_verified', 'tomatio' ), esc_html__( 'Microsoft Entra ID sends no email_verified claim. Turn on only for a provider whose emails your administrators set; an existing account is matched by its email.', 'tomatio' ), Ui::toggle( 'sso[trust_email]', 'ab-sso-trust', ! empty( $s['trust_email'] ) ), 'ab-sso-trust' );
		$accounts .= Ui::setting(
			__( 'Allowed email domains', 'tomatio' ),
			esc_html__( 'Only these domains may sign in, such as example.com. Empty: any domain the provider signs in.', 'tomatio' ),
			'<input type="text" class="regular-text" id="ab-sso-domains" name="sso[domains]" value="' . esc_attr( implode( ', ', (array) $s['domains'] ) ) . '" />',
			'ab-sso-domains'
		);
		echo Ui::card( __( 'Accounts', 'tomatio' ), $accounts, '', 3 );

		// 3. Groups.
		$groups  = Ui::setting( __( 'Require a mapped group', 'tomatio' ), esc_html__( 'Someone in no group below cannot sign in, and loses their access if they had it. Off: they sign in with the default role and no scopes.', 'tomatio' ), Ui::toggle( 'sso[require_group]', 'ab-sso-require', ! empty( $s['require_group'] ) ), 'ab-sso-require' );
		$groups .= Ui::setting(
			__( 'Groups claim', 'tomatio' ),
			esc_html__( 'The ID token claim that lists someone\'s groups, usually groups. Entra ID app roles: roles.', 'tomatio' ),
			'<input type="text" class="regular-text" id="ab-sso-claim" name="sso[groups_claim]" value="' . esc_attr( (string) $s['groups_claim'] ) . '" />',
			'ab-sso-claim'
		);
		$groups .= Ui::setting(
			__( 'Default role', 'tomatio' ),
			esc_html__( 'For a new account when no group gives a role.', 'tomatio' ),
			self::roleSelect( 'sso[default_role]', 'ab-sso-default-role', (string) $s['default_role'], $roles, __( 'WordPress default', 'tomatio' ) ),
			'ab-sso-default-role'
		);
		echo Ui::card( __( 'Groups', 'tomatio' ), $groups, '', 3 );
		// phpcs:enable

		self::mappingTable( (array) $s['mappings'], $scopes, $roles );

		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui escapes what it emits.
		// 4. Offboarding.
		$off  = Ui::setting( __( 'Daily check with the provider', 'tomatio' ), esc_html__( 'Asks for a refresh token at sign-in and uses it once a day. When the provider refuses it (the person was removed or disabled) or no mapped group is left, TomaTío revokes their scopes, AI connections, application passwords and sessions, and suspends their agents.', 'tomatio' ), Ui::toggle( 'sso[offline]', 'ab-sso-offline', ! empty( $s['offline'] ) ), 'ab-sso-offline' );
		$off .= Ui::setting(
			__( 'Remove access after days without news', 'tomatio' ),
			esc_html__( 'For providers that give no refresh token: someone not signed in for this many days loses access the same way. 0 is off.', 'tomatio' ),
			'<input type="number" class="small-text" min="0" max="365" id="ab-sso-stale" name="sso[stale_days]" value="' . esc_attr( (string) (int) $s['stale_days'] ) . '" />',
			'ab-sso-stale'
		);
		echo Ui::card( __( 'Offboarding', 'tomatio' ), $off, '', 3 );

		// 5. Password sign-in.
		$pw  = Ui::setting( __( 'Password sign-in off', 'tomatio' ), esc_html__( 'People sign in only through the provider. The emergency administrators below keep their password. Agents are not affected.', 'tomatio' ), Ui::toggle( 'sso[password_off]', 'ab-sso-password-off', ! empty( $s['password_off'] ) ), 'ab-sso-password-off' );
		$pw .= Ui::setting( __( 'Emergency administrators', 'tomatio' ), esc_html__( 'They sign in with a password, never through the provider, so the brain stays reachable when the provider is down. Required when password sign-in is off. TOMATIO_SSO_ALLOW_PASSWORDS in wp-config.php turns passwords back on for everyone.', 'tomatio' ), self::breakGlassBoxes( Settings::breakGlass() ) );
		echo Ui::card( __( 'Password sign-in', 'tomatio' ), $pw, '', 3 );

		echo Ui::saveBar( 'save', __( 'Save sign-in settings', 'tomatio' ) );
		// phpcs:enable
		echo '</form>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( self::ACTION_CHECK );
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION_CHECK ) . '" />';
		echo '<p><button type="submit" class="button">' . esc_html__( 'Check the provider', 'tomatio' ) . '</button></p>';
		echo '</form>';

		self::linkMine();
		self::removedPeople();
	}

	/**
	 * @param array<int, mixed>                $mappings
	 * @param array<int, string>               $scopes scope id => name
	 * @param array<string, string>            $roles
	 */
	private static function mappingTable( array $mappings, array $scopes, array $roles ): void {
		echo '<section class="ab-ui-card"><h3>' . esc_html__( 'Group mapping', 'tomatio' ) . '</h3>';
		echo '<p>' . esc_html__( 'Each group gives a role and scopes, at every sign-in. Someone in several groups gets the highest role and all their scopes. * matches everyone the provider signs in. To remove a row, empty its group.', 'tomatio' ) . '</p>';
		if ( $scopes === [] ) {
			echo '<p>' . esc_html__( 'There are no scopes yet. Make one under Scopes to give scopes through groups.', 'tomatio' ) . '</p>';
		}
		echo '<table class="widefat striped ab-sso-map"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Group', 'tomatio' ) . '</th><th scope="col">' . esc_html__( 'Role', 'tomatio' ) . '</th>';
		foreach ( $scopes as $name ) {
			echo '<th scope="col">' . esc_html( $name ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		$rows = array_values( array_filter( $mappings, 'is_array' ) );
		for ( $i = 0; $i < self::BLANK_ROWS; $i++ ) {
			$rows[] = [ 'group' => '', 'role' => '', 'read' => [], 'write' => [] ];
		}
		foreach ( $rows as $i => $row ) {
			$read  = array_map( 'intval', (array) ( $row['read'] ?? [] ) );
			$write = array_map( 'intval', (array) ( $row['write'] ?? [] ) );
			echo '<tr><td><input type="text" class="regular-text" name="sso[mappings][' . (int) $i . '][group]" value="' . esc_attr( (string) ( $row['group'] ?? '' ) ) . '" aria-label="' . esc_attr( sprintf( /* translators: %d: row number. */ __( 'Group, row %d', 'tomatio' ), $i + 1 ) ) . '" /></td>';
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- roleSelect escapes.
			echo '<td>' . self::roleSelect( 'sso[mappings][' . (int) $i . '][role]', '', (string) ( $row['role'] ?? '' ), $roles, __( 'No role', 'tomatio' ), sprintf( /* translators: %d: row number. */ __( 'Role, row %d', 'tomatio' ), $i + 1 ) ) . '</td>';
			foreach ( $scopes as $scopeId => $name ) {
				$level = in_array( $scopeId, $write, true ) ? 'write' : ( in_array( $scopeId, $read, true ) ? 'read' : '' );
				echo '<td><select name="sso[mappings][' . (int) $i . '][scopes][' . (int) $scopeId . ']" aria-label="' . esc_attr( sprintf( /* translators: 1: scope name, 2: row number. */ __( '%1$s, row %2$d', 'tomatio' ), $name, $i + 1 ) ) . '">';
				foreach ( [ '' => '—', 'read' => __( 'Read', 'tomatio' ), 'write' => __( 'Read and write', 'tomatio' ) ] as $value => $label ) {
					echo '<option value="' . esc_attr( $value ) . '"' . selected( $level, $value, false ) . '>' . esc_html( $label ) . '</option>';
				}
				echo '</select></td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table></section>';
	}

	/** @param array<string, string> $roles */
	private static function roleSelect( string $name, string $id, string $current, array $roles, string $none, string $ariaLabel = '' ): string {
		$out = '<select name="' . esc_attr( $name ) . '"' . ( $id !== '' ? ' id="' . esc_attr( $id ) . '"' : '' ) . ( $ariaLabel !== '' ? ' aria-label="' . esc_attr( $ariaLabel ) . '"' : '' ) . '>';
		$out .= '<option value="">' . esc_html( $none ) . '</option>';
		foreach ( $roles as $role => $label ) {
			$out .= '<option value="' . esc_attr( $role ) . '"' . selected( $current, $role, false ) . '>' . esc_html( $label ) . '</option>';
		}

		return $out . '</select>';
	}

	/** @param array<int, int> $chosen */
	private static function breakGlassBoxes( array $chosen ): string {
		$out = '';
		foreach ( get_users( [ 'role' => 'administrator', 'number' => 50, 'orderby' => 'display_name' ] ) as $user ) {
			if ( ! $user instanceof WP_User ) {
				continue;
			}
			$id   = 'ab-sso-bg-' . (int) $user->ID;
			$out .= '<label for="' . esc_attr( $id ) . '" style="display:block"><input type="checkbox" id="' . esc_attr( $id ) . '" name="sso[break_glass][]" value="' . (int) $user->ID . '"' . checked( in_array( (int) $user->ID, $chosen, true ), true, false ) . ' /> '
				. esc_html( $user->display_name . ' (' . $user->user_login . ')' ) . '</label>';
		}

		return $out;
	}

	/**
	 * Administrators and curators are never linked by email (someone who
	 * controls that address at the provider would get the brain), so they
	 * link their own account here, signed in.
	 */
	private static function linkMine(): void {
		if ( ! Settings::active() ) {
			return;
		}
		$me = get_current_user_id();
		echo '<section class="ab-ui-card"><h3>' . esc_html__( 'Your account', 'tomatio' ) . '</h3>';
		if ( Settings::isBreakGlass( $me ) ) {
			echo '<p>' . esc_html__( 'You are an emergency administrator: you sign in with your password, never through the provider.', 'tomatio' ) . '</p></section>';

			return;
		}
		$linked = (string) get_user_meta( $me, Login::META_SUBJECT, true ) !== '';
		echo '<p>' . esc_html( $linked
			? __( 'Your account is linked to single sign-on. Link it again to switch to another account at the provider.', 'tomatio' )
			: __( 'Accounts that can manage the brain are not matched by email at the first sign-in. To sign in through the provider, link your account: you sign in there and come back here.', 'tomatio' ) ) . '</p>';
		echo '<p><a class="button" href="' . esc_url( Login::linkUrl( SettingsHub::url( SettingsHub::TAB_SIGN_IN ) ) ) . '">' . esc_html__( 'Link single sign-on to my account', 'tomatio' ) . '</a></p></section>';
	}

	private static function healthWarning(): void {
		$warning = DailyCheck::warning();
		if ( $warning === '' ) {
			return;
		}
		$text = $warning === 'halted'
			? __( 'The last daily check stopped without removing anyone: the provider refused the refresh tokens of more than half the people it checked. That usually means the client changed or refresh tokens expire too soon (Google in Testing mode). Fix the client; if those people really left, remove them under When someone leaves.', 'tomatio' )
			: __( 'The daily check could not reach the provider on its last runs, so nobody removed there has lost access here. Click Check the provider below.', 'tomatio' );
		echo '<div class="notice notice-warning inline" role="alert"><p>' . esc_html( $text ) . '</p></div>';
	}

	/** People single sign-on took access from, with a way to let them back in. */
	private static function removedPeople(): void {
		$people = get_users( [ 'meta_key' => Offboard::META_AT, 'number' => 100 ] ); // phpcs:ignore WordPress.DB.SlowDBQuery -- admin screen.
		if ( $people === [] ) {
			return;
		}
		echo '<section class="ab-ui-card"><h3>' . esc_html__( 'Access removed by single sign-on', 'tomatio' ) . '</h3>';
		echo '<p>' . esc_html__( 'They sign in again through the provider when it lets them in. Let someone back in only to sign in with a password again; give them a role yourself.', 'tomatio' ) . '</p>';
		echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Person', 'tomatio' ) . '</th><th scope="col">' . esc_html__( 'When', 'tomatio' ) . '</th><th scope="col">' . esc_html__( 'Why', 'tomatio' ) . '</th><th scope="col"><span class="screen-reader-text">' . esc_html__( 'Action', 'tomatio' ) . '</span></th></tr></thead><tbody>';
		foreach ( $people as $user ) {
			if ( ! $user instanceof WP_User ) {
				continue;
			}
			$at = (int) get_user_meta( (int) $user->ID, Offboard::META_AT, true );
			echo '<tr><td>' . esc_html( $user->display_name ) . '</td><td>' . esc_html( (string) wp_date( 'Y-m-d H:i', $at ) ) . '</td><td>' . esc_html( self::reasonLabel( (string) get_user_meta( (int) $user->ID, Offboard::META_REASON, true ) ) ) . '</td><td>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( self::ACTION_LETIN . '_' . (int) $user->ID );
			echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION_LETIN ) . '" /><input type="hidden" name="user" value="' . (int) $user->ID . '" />';
			echo '<button type="submit" class="button">' . esc_html__( 'Let back in', 'tomatio' ) . '</button></form></td></tr>';
		}
		echo '</tbody></table></section>';
	}

	private static function reasonLabel( string $reason ): string {
		$labels = [
			'not_in_group'     => __( 'In no mapped group', 'tomatio' ),
			'provider_refused' => __( 'The provider refused them (removed or disabled)', 'tomatio' ),
			'stale'            => __( 'No sign-in for too long', 'tomatio' ),
			'domain'           => __( 'Email domain not allowed', 'tomatio' ),
		];

		return $labels[ $reason ] ?? $reason;
	}

	/** @return array<int, string> scope id => name */
	private static function scopes(): array {
		$terms = get_terms( [ 'taxonomy' => Scopes::TAXONOMY, 'hide_empty' => false, 'number' => 60, 'orderby' => 'name' ] );
		$out   = [];
		foreach ( is_array( $terms ) ? $terms : [] as $term ) {
			if ( $term instanceof \WP_Term ) {
				$out[ (int) $term->term_id ] = (string) $term->name;
			}
		}

		return $out;
	}

	public static function handleSave(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Only an administrator can change how people sign in.', 'tomatio' ), '', [ 'response' => 403 ] );
		}
		check_admin_referer( self::ACTION );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verified above; Settings::sanitize() cleans every field.
		$input   = isset( $_POST['sso'] ) && is_array( $_POST['sso'] ) ? wp_unslash( $_POST['sso'] ) : [];
		$current = Settings::get();
		$clean   = Settings::sanitize( (array) $input, $current );
		if ( is_string( $clean ) ) {
			self::back( [ 'ab_sso_error' => $clean ] );
		}
		Settings::save( $clean );
		Provider::forget( (string) $current['issuer'] );
		Provider::forget( (string) $clean['issuer'] );
		$cleared = self::afterSave( $current, $clean );
		\AgentBrain\Core\Hooks::action( 'audit', [
			'actor_id'    => get_current_user_id(),
			'event'       => 'sso.settings_saved',
			'status'      => 'ok',
			'object_type' => 'sso',
			'object_id'   => '',
			'meta'        => [
				'enabled'        => (bool) $clean['enabled'],
				'issuer'         => (string) $clean['issuer'],
				'mappings'       => count( (array) $clean['mappings'] ),
				'password_off'   => (bool) $clean['password_off'],
				'break_glass'    => (array) $clean['break_glass'],
				'secret_change'  => (string) $clean['client_secret'] !== (string) $current['client_secret'],
				'tokens_cleared' => $cleared,
			],
		] );
		self::back( [ 'ab_sso_saved' => '1' ] );
	}

	/**
	 * After saving: a new issuer or client makes every stored refresh
	 * token useless. The new client would see them refused (invalid_grant)
	 * and the daily check would remove everyone, so drop them; people
	 * get new ones at their next sign-in. Returns how many were dropped.
	 *
	 * @param array<string, mixed> $before
	 * @param array<string, mixed> $after
	 */
	public static function afterSave( array $before, array $after ): int {
		if ( (string) ( $before['issuer'] ?? '' ) === (string) $after['issuer'] && (string) ( $before['client_id'] ?? '' ) === (string) $after['client_id'] ) {
			return 0;
		}

		return self::forgetRefreshTokens();
	}

	/** Drop every stored refresh token; returns how many. */
	public static function forgetRefreshTokens(): int {
		$ids = get_users( [ 'meta_key' => Login::META_REFRESH, 'fields' => 'ID', 'number' => -1 ] ); // phpcs:ignore WordPress.DB.SlowDBQuery -- only when the client changes.
		foreach ( $ids as $id ) {
			delete_user_meta( (int) $id, Login::META_REFRESH );
		}
		delete_option( DailyCheck::HEALTH );

		return count( $ids );
	}

	public static function handleCheck(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Only an administrator can change how people sign in.', 'tomatio' ), '', [ 'response' => 403 ] );
		}
		check_admin_referer( self::ACTION_CHECK );
		try {
			Provider::discovery( true );
			$keys = Provider::jwks( true );
			self::back( [ 'ab_sso_checked' => (string) count( (array) $keys['keys'] ) ] );
		} catch ( SsoException $e ) {
			self::back( [ 'ab_sso_error' => 'check_' . $e->getMessage() ] );
		}
	}

	public static function handleLetIn(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Only an administrator can change how people sign in.', 'tomatio' ), '', [ 'response' => 403 ] );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked on the next line, per person.
		$userId = isset( $_POST['user'] ) ? (int) $_POST['user'] : 0;
		check_admin_referer( self::ACTION_LETIN . '_' . $userId );
		if ( Offboard::isOffboarded( $userId ) ) {
			delete_user_meta( $userId, Offboard::META_AT );
			delete_user_meta( $userId, Offboard::META_REASON );
			\AgentBrain\Core\Hooks::action( 'audit', [
				'actor_id'    => get_current_user_id(),
				'event'       => 'sso.let_back_in',
				'status'      => 'ok',
				'object_type' => 'user',
				'object_id'   => (string) $userId,
				'meta'        => [],
			] );
		}
		self::back( [ 'ab_sso_saved' => '1' ] );
	}

	/** @param array<string, string> $args */
	private static function back( array $args ): never {
		wp_safe_redirect( add_query_arg( $args, SettingsHub::url( SettingsHub::TAB_SIGN_IN ) ) );
		exit;
	}

	private static function notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only status flags set by our own redirect.
		if ( isset( $_GET['ab_sso_saved'] ) ) {
			echo '<div class="notice notice-success inline" role="status"><p>' . esc_html__( 'Sign-in settings saved.', 'tomatio' ) . '</p></div>';
		}
		if ( isset( $_GET['ab_sso_checked'] ) ) {
			$n = (int) $_GET['ab_sso_checked'];
			echo '<div class="notice notice-success inline" role="status"><p>' . esc_html( sprintf(
				/* translators: %d: number of signing keys. */
				_n( 'The provider answered and has %d signing key.', 'The provider answered and has %d signing keys.', $n, 'tomatio' ),
				$n
			) ) . '</p></div>';
		}
		$error = isset( $_GET['ab_sso_error'] ) ? sanitize_key( wp_unslash( (string) $_GET['ab_sso_error'] ) ) : '';
		// phpcs:enable
		if ( $error === '' ) {
			return;
		}
		$messages = [
			'issuer'            => __( 'The issuer must be an https address with no query string, such as https://oauth.id.jumpcloud.com/.', 'tomatio' ),
			'secret'            => __( 'That client secret is too long.', 'tomatio' ),
			'domains'           => __( 'Allowed domains must be domain names such as example.com, separated by commas or spaces.', 'tomatio' ),
			'role'              => __( 'Pick a role from the list.', 'tomatio' ),
			'group'             => __( 'A group name is at most 200 characters.', 'tomatio' ),
			'scope'             => __( 'A scope in the mapping no longer exists. Reload the page and try again.', 'tomatio' ),
			'mappings'          => __( 'At most 100 group rows.', 'tomatio' ),
			'break_glass'       => __( 'Choose at least one emergency administrator before turning password sign-in off, or nobody could get in when the provider is down.', 'tomatio' ),
			'break_glass_admin' => __( 'Emergency accounts must be administrators.', 'tomatio' ),
			'incomplete'        => __( 'To turn single sign-on on, fill in the issuer, the client ID and the client secret.', 'tomatio' ),
		];
		$text = $messages[ $error ] ?? ( str_starts_with( $error, 'check_' )
			? __( 'The provider did not answer as expected. Check the issuer address, and that this server can reach it over https.', 'tomatio' ) . ' (' . substr( $error, 6 ) . ')'
			: __( 'Invalid value.', 'tomatio' ) );
		echo '<div class="notice notice-error inline" role="alert"><p>' . esc_html( $text ) . '</p></div>';
	}
}
