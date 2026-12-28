<?php

declare(strict_types=1);

namespace AgentBrain\Modules\AgentRegistration;

use AgentBrain\Modules\Admin\AgentsPage;
use AgentBrain\Modules\Admin\Menu;
use AgentBrain\Modules\Admin\ConnectPage;
use AgentBrain\Modules\Admin\Ui;
use AgentBrain\Modules\AgentId\AgentIssuer;
use AgentBrain\Modules\AgentId\AgentMeta;
use AgentBrain\Modules\AgentId\Fqdn;
use AgentBrain\Modules\Identity\Capabilities;
use AgentBrain\Modules\Identity\Scopes;

/**
 * "Add an agent" on the Agents page (RFC section 6, step 1; #751): the
 * registration form, the one-time instructions block, and the list of
 * registrations with Revoke. Every action needs ab_manage and a nonce. A key
 * can be for one agent or for several bots (#807), each of which registers
 * itself as its own agent with the same key.
 */
final class AdminUi {

	public const ACTION_CREATE = 'ab_create_registration';
	public const ACTION_REVOKE = 'ab_revoke_registration';

	private const SHOWN_TTL    = 120;
	private const SHOWN_COOKIE = 'ab_reg_shown_secret';

	public static function registerHooks(): void {
		if ( ! function_exists( 'add_action' ) ) {
			return;
		}

		add_action( 'admin_post_' . self::ACTION_CREATE, [ self::class, 'handleCreate' ] );
		add_action( 'admin_post_' . self::ACTION_REVOKE, [ self::class, 'handleRevoke' ] );
		add_action( 'admin_enqueue_scripts', [ self::class, 'enqueue' ] );
		add_action( 'tomatio/agents_page_registrations', [ self::class, 'render' ] );
	}

	/**
	 * Create a registration for a person. The ceiling can never exceed what the
	 * person may grant: scopes need ab_grant_scopes, an observer gets no write
	 * scopes, and every scope id must be a real ab_scope term.
	 *
	 * $maxUses above 1 makes a key for several bots, valid $sharedDays days
	 * (default 7, at most 30).
	 *
	 * $parentId (#1188) is a proxy agent: the agent this key makes becomes its
	 * child. It must be an active proxy while proxy agents are on, the key is
	 * for one agent, and the class and scopes must be inside the proxy's
	 * ceiling now (they are checked again when the key is used).
	 *
	 * @param int[] $readIds
	 * @param int[] $writeIds
	 * @return array{key:string, id:int, expires:string, max_uses:int}|\WP_Error
	 */
	public static function create( int $actingId, string $class, array $readIds, array $writeIds, string $name, int $maxUses = 1, int $sharedDays = 0, int $parentId = 0 ) {
		if ( $actingId <= 0 || ! user_can( $actingId, Capabilities::CAP_MANAGE ) ) {
			return new \WP_Error( 'ab_forbidden', 'You may not create agent registrations.', [ 'status' => 403 ] );
		}

		if ( $class === AgentMeta::CLASS_OBSERVER ) {
			$writeIds = [];
		}

		$readIds  = array_values( array_unique( array_map( 'intval', $readIds ) ) );
		$writeIds = array_values( array_unique( array_map( 'intval', $writeIds ) ) );

		if ( ( $readIds !== [] || $writeIds !== [] ) && ! user_can( $actingId, Capabilities::CAP_GRANT_SCOPES ) ) {
			return new \WP_Error( 'ab_forbidden', 'Choosing scopes needs the grant-scopes capability.', [ 'status' => 403 ] );
		}

		foreach ( array_merge( $readIds, $writeIds ) as $scopeId ) {
			$term = get_term( $scopeId, Scopes::TAXONOMY );
			if ( ! $term instanceof \WP_Term ) {
				return new \WP_Error( 'ab_invalid_scope', 'Unknown scope.', [ 'status' => 422 ] );
			}
		}

		if ( $parentId > 0 ) {
			if ( $maxUses !== 1 ) {
				return new \WP_Error( 'ab_proxy_key_one_agent', 'A key for a proxy agent makes one agent, not several bots.', [ 'status' => 422 ] );
			}

			$allowed = ProxyKeys::assess( $parentId, $class, $readIds, $writeIds );
			if ( $allowed instanceof \WP_Error ) {
				return $allowed;
			}
		}

		$created = RegistrationStore::create( $class, $readIds, $writeIds, $name === '' ? null : $name, $actingId, $maxUses, $sharedDays, $parentId );
		if ( $created instanceof \WP_Error ) {
			return $created;
		}

		\AgentBrain\Core\Hooks::action( 'audit', [
			'actor_id'    => $actingId,
			'event'       => 'agent.registration_create',
			'status'      => 'ok',
			'object_type' => 'registration',
			'object_id'   => (string) $created['id'],
			'meta'        => [ 'class' => $class, 'read' => $readIds, 'write' => $writeIds, 'max_uses' => $maxUses ] + ( $parentId > 0 ? [ 'parent' => $parentId ] : [] ),
		] );

		return $created;
	}

	public static function revoke( int $actingId, int $registrationId ): bool {
		if ( $actingId <= 0 || ! user_can( $actingId, Capabilities::CAP_MANAGE ) ) {
			return false;
		}

		$ok = RegistrationStore::revoke( $registrationId );

		\AgentBrain\Core\Hooks::action( 'audit', [
			'actor_id'    => $actingId,
			'event'       => 'agent.registration_revoke',
			'status'      => $ok ? 'ok' : 'error',
			'object_type' => 'registration',
			'object_id'   => (string) $registrationId,
			'meta'        => [],
		] );

		return $ok;
	}

	public static function handleCreate(): void {
		if ( ! current_user_can( Capabilities::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'tomatio' ), 403 );
		}
		check_admin_referer( self::ACTION_CREATE );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above.
		$class = isset( $_POST['ab_reg_class'] ) ? sanitize_key( wp_unslash( (string) $_POST['ab_reg_class'] ) ) : '';
		$name  = isset( $_POST['ab_reg_name'] ) ? strtolower( trim( sanitize_text_field( wp_unslash( (string) $_POST['ab_reg_name'] ) ) ) ) : '';
		$read  = self::postedIds( 'ab_reg_read' );
		$write = self::postedIds( 'ab_reg_write' );
		$mode  = isset( $_POST['ab_reg_mode'] ) ? sanitize_key( wp_unslash( (string) $_POST['ab_reg_mode'] ) ) : 'one';
		$uses  = isset( $_POST['ab_reg_uses'] ) ? absint( wp_unslash( (string) $_POST['ab_reg_uses'] ) ) : RegistrationStore::DEFAULT_SHARED_USES;
		$days  = isset( $_POST['ab_reg_days'] ) ? absint( wp_unslash( (string) $_POST['ab_reg_days'] ) ) : RegistrationStore::DEFAULT_SHARED_DAYS;
		$parent = isset( $_POST['ab_reg_parent'] ) ? absint( wp_unslash( (string) $_POST['ab_reg_parent'] ) ) : 0;
		// phpcs:enable

		// Several bots with a limit of 1 is still a key for several bots in
		// the person's mind; a limit below 2 there is a mistake, not one key.
		$maxUses = $mode === 'shared' ? max( 2, $uses ) : 1;

		$result = self::create( get_current_user_id(), $class, $read, $write, $name, $maxUses, $mode === 'shared' ? $days : 0, $parent );
		if ( $result instanceof \WP_Error ) {
			self::redirect( 'error', $result->get_error_code() );
		}

		self::stash( $result['key'], $result['expires'], $result['max_uses'] );
		self::redirect( 'created', '' );
	}

	public static function handleRevoke(): void {
		if ( ! current_user_can( Capabilities::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'tomatio' ), 403 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified below with a per-registration action.
		$id = isset( $_POST['registration_id'] ) ? absint( wp_unslash( (string) $_POST['registration_id'] ) ) : 0;
		check_admin_referer( self::ACTION_REVOKE . '_' . $id );

		self::redirect( self::revoke( get_current_user_id(), $id ) ? 'revoked' : 'error', '' );
	}

	/**
	 * @return int[]
	 */
	private static function postedIds( string $field ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- nonce checked by the caller; values are cast to int.
		$raw = isset( $_POST[ $field ] ) && is_array( $_POST[ $field ] ) ? wp_unslash( $_POST[ $field ] ) : [];

		return array_values( array_filter( array_map( 'absint', $raw ) ) );
	}

	/**
	 * Hand the key to the next page load without ever persisting the plaintext.
	 * The transient holds only a secretbox ciphertext; the decryption secret
	 * exists solely in this admin's browser cookie, so a database dump or backup
	 * taken in the window cannot reveal a live key.
	 */
	public static function stash( string $key, string $expires, int $maxUses = 1 ): void {
		$secret = random_bytes( SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
		$nonce  = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$box    = sodium_crypto_secretbox( (string) wp_json_encode( [ 'key' => $key, 'expires' => $expires, 'max_uses' => $maxUses ] ), $nonce, $secret );
		set_transient( self::shownKey(), base64_encode( $nonce . $box ), self::SHOWN_TTL );

		$value = rtrim( strtr( base64_encode( $secret ), '+/', '-_' ), '=' );
		if ( ! headers_sent() ) {
			setcookie( self::SHOWN_COOKIE, $value, [
				'expires'  => time() + self::SHOWN_TTL,
				'path'     => (string) wp_parse_url( admin_url(), PHP_URL_PATH ),
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Strict',
			] );
		}
		$_COOKIE[ self::SHOWN_COOKIE ] = $value;
	}

	/**
	 * Single read: the stored ciphertext is deleted whether or not it decrypts.
	 *
	 * @return array{key:string, expires:string, max_uses:int}|null
	 */
	public static function take(): ?array {
		$packed = get_transient( self::shownKey() );
		delete_transient( self::shownKey() );
		$cookie = isset( $_COOKIE[ self::SHOWN_COOKIE ] ) ? (string) $_COOKIE[ self::SHOWN_COOKIE ] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- decryption secret, never output.
		unset( $_COOKIE[ self::SHOWN_COOKIE ] );
		if ( ! headers_sent() ) {
			setcookie( self::SHOWN_COOKIE, '', [ 'expires' => time() - 3600, 'path' => (string) wp_parse_url( admin_url(), PHP_URL_PATH ) ] );
		}

		$secret = base64_decode( strtr( $cookie, '-_', '+/' ), true );
		$raw    = is_string( $packed ) ? base64_decode( $packed, true ) : false;
		if ( $secret === false || strlen( $secret ) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES || $raw === false || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return null;
		}

		$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $secret );
		$data  = $plain === false ? null : json_decode( $plain, true );

		return is_array( $data ) && isset( $data['key'], $data['expires'] )
			? [ 'key' => (string) $data['key'], 'expires' => (string) $data['expires'], 'max_uses' => max( 1, (int) ( $data['max_uses'] ?? 1 ) ) ]
			: null;
	}

	private static function shownKey(): string {
		return 'ab_reg_shown_' . get_current_user_id();
	}

	private static function redirect( string $notice, string $code ): void {
		wp_safe_redirect( add_query_arg(
			[ 'page' => AgentsPage::SLUG, 'ab_reg' => $notice, 'ab_code' => $code ],
			admin_url( 'admin.php' )
		) );
		exit;
	}

	public static function enqueue( string $hook ): void {
		if ( ! Menu::isPageHook( $hook, AgentsPage::SLUG ) ) {
			return;
		}

		wp_register_script( 'agent-brain-agents', false, [], '1', true );
		wp_enqueue_script( 'agent-brain-agents' );
		wp_add_inline_script(
			'agent-brain-agents',
			'document.querySelectorAll("[data-ab-copy]").forEach(function(b){b.addEventListener("click",function(){navigator.clipboard.writeText(b.dataset.abCopy).then(function(){var t=b.textContent;b.textContent='
			. wp_json_encode( __( 'Copied', 'tomatio' ) )
			. ';setTimeout(function(){b.textContent=t;},1500);});});});'
			. 'var shown=document.getElementById("ab-registration-instructions");if(shown){shown.focus();shown.select();}'
		);
	}

	/** Renders the section above the agents table. */
	public static function render(): void {
		if ( ! current_user_can( Capabilities::CAP_MANAGE ) ) {
			return;
		}

		self::renderNotice();
		self::renderShownBlock();

		// #751: the page head's "Add an agent" opens this panel (#ab-agent-new);
		// it opens by itself after a failed attempt, so the reason shows.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice selector.
		$failed  = isset( $_GET['ab_reg'] ) && sanitize_key( wp_unslash( (string) $_GET['ab_reg'] ) ) === 'error';
		$pending = count( array_filter( RegistrationStore::recent(), static fn ( array $row ): bool => RegistrationStore::displayStatus( $row ) === RegistrationStore::STATUS_PENDING ) );
		if ( $pending > 0 ) {
			$callout = Ui::callout(
				'info',
				/* translators: %s: number of registration keys */
				sprintf( _n( '%s registration key is not used yet.', '%s registration keys are not used yet.', $pending, 'tomatio' ), number_format_i18n( $pending ) ),
				'<a href="#ab-agent-new">' . esc_html__( 'See the keys', 'tomatio' ) . '</a>'
			);
			echo $callout; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui escapes what it emits.
		}

		echo '<details id="ab-agent-new" class="ab-ui-card ab-ui-new ab-registrations"' . ( $failed ? ' open' : '' ) . '><summary>' . esc_html__( 'Add an agent', 'tomatio' ) . '</summary>';
		echo '<p class="ab-ui-new-intro">' . esc_html__( 'Pick what the agent may read and write. You get instructions with a key to paste into the AI: it registers itself as a new agent within those limits. For a team of bots, make one key for several bots and paste the same instructions into each: every bot becomes its own agent.', 'tomatio' ) . '</p>';
		self::renderCreateForm();
		self::renderList();
		echo '</details>';
	}

	private static function renderNotice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only notice selector.
		$notice = isset( $_GET['ab_reg'] ) ? sanitize_key( wp_unslash( (string) $_GET['ab_reg'] ) ) : '';
		$code   = isset( $_GET['ab_code'] ) ? sanitize_key( wp_unslash( (string) $_GET['ab_code'] ) ) : '';
		// phpcs:enable

		if ( $notice === 'revoked' ) {
			echo '<div class="notice notice-success inline" role="status"><p>' . esc_html__( 'Registration key revoked.', 'tomatio' ) . '</p></div>';
		} elseif ( $notice === 'error' ) {
			$known = [
				'ab_agent_name_taken'     => __( 'That name is already used by an agent or an unused key. Pick another.', 'tomatio' ),
				'ab_registration_busy'    => __( 'Another agent with this name is being added right now. Try again in a moment.', 'tomatio' ),
				'ab_invalid_agent_name'   => __( 'That is not a valid agent name. Use 3 to 32 lowercase letters, digits and single hyphens, starting with a letter.', 'tomatio' ),
			];
			$text  = $known[ $code ] ?? ( $code !== '' ? sprintf( /* translators: %s: error code */ __( 'Could not complete that action (%s).', 'tomatio' ), $code ) : __( 'Could not complete that action.', 'tomatio' ) );
			echo '<div class="notice notice-error inline" role="alert"><p>' . esc_html( $text ) . '</p></div>';
		}
	}

	private static function renderShownBlock(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display flag.
		if ( ( isset( $_GET['ab_reg'] ) ? sanitize_key( wp_unslash( (string) $_GET['ab_reg'] ) ) : '' ) !== 'created' ) {
			return;
		}

		$shown = self::take();

		if ( $shown === null ) {
			echo '<div class="notice notice-warning inline" role="status"><p>' . esc_html__( 'The registration key was already shown once and cannot be shown again. Revoke it and create a new one.', 'tomatio' ) . '</p></div>';

			return;
		}

		$text = Instructions::build(
			(string) get_bloginfo( 'name' ),
			ConnectPage::mcpUrl(),
			(string) $shown['key'],
			(string) $shown['expires'] . ' UTC',
			$shown['max_uses']
		);

		$message = $shown['max_uses'] > 1
			/* translators: %s: how many agents the key can make */
			? sprintf( __( 'Key for several bots created. Copy these instructions now: the key is shown only once. Paste the same text into every bot; it can make up to %s agents.', 'tomatio' ), number_format_i18n( $shown['max_uses'] ) )
			: __( 'Registration created. Copy these instructions now: the key is shown only once.', 'tomatio' );
		echo '<div class="notice notice-success inline" role="status"><p><strong>' . esc_html( $message ) . '</strong></p></div>';
		echo '<div class="ab-copy-row"><label class="screen-reader-text" for="ab-registration-instructions">' . esc_html__( 'Registration instructions for the agent', 'tomatio' ) . '</label><textarea readonly rows="12" class="large-text code" id="ab-registration-instructions">' . esc_textarea( $text ) . '</textarea>';
		echo '<button type="button" class="button button-small button-primary" aria-live="polite" aria-controls="ab-registration-instructions" data-ab-copy="' . esc_attr( $text ) . '">' . esc_html__( 'Copy', 'tomatio' ) . '</button></div>';
	}

	private static function renderCreateForm(): void {
		$terms = get_terms( [ 'taxonomy' => Scopes::TAXONOMY, 'hide_empty' => false ] );
		$terms = is_array( $terms ) ? $terms : [];

		echo '<form method="post" class="ab-registration-form" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION_CREATE ) . '" />';
		wp_nonce_field( self::ACTION_CREATE, '_wpnonce', false );

		echo '<table class="form-table"><tr><th scope="row"><label for="ab_reg_class">' . esc_html__( 'Class', 'tomatio' ) . '</label></th><td><select name="ab_reg_class" id="ab_reg_class">';
		foreach ( AgentMeta::CLASSES as $class ) {
			echo '<option value="' . esc_attr( $class ) . '"' . selected( $class, AgentMeta::CLASS_EXECUTOR, false ) . '>' . esc_html( $class ) . '</option>';
		}
		echo '</select> <span class="description">' . esc_html__( 'An observer can read only.', 'tomatio' ) . '</span></td></tr>';

		foreach ( [ 'ab_reg_read' => __( 'Read scopes', 'tomatio' ), 'ab_reg_write' => __( 'Write scopes', 'tomatio' ) ] as $field => $label ) {
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>';
			if ( $terms === [] ) {
				echo esc_html__( 'No scopes defined yet.', 'tomatio' );
			}
			foreach ( $terms as $term ) {
				if ( $term instanceof \WP_Term ) {
					echo '<label style="display:block;"><input type="checkbox" name="' . esc_attr( $field ) . '[]" value="' . esc_attr( (string) $term->term_id ) . '" /> ' . esc_html( $term->name ) . '</label>';
				}
			}
			echo '</td></tr>';
		}

		echo '<tr><th scope="row">' . esc_html__( 'For', 'tomatio' ) . '</th><td><fieldset><legend class="screen-reader-text">' . esc_html__( 'For one agent or several bots', 'tomatio' ) . '</legend>'
			. '<label style="display:block;"><input type="radio" name="ab_reg_mode" value="one" checked="checked" /> ' . esc_html__( 'One agent: the key works once, for 24 hours', 'tomatio' ) . '</label>'
			. '<label style="display:block;"><input type="radio" name="ab_reg_mode" value="shared" /> ' . esc_html__( 'Several bots: one shared key, and each bot becomes its own agent', 'tomatio' ) . '</label>'
			. '</fieldset></td></tr>';

		echo '<tr><th scope="row"><label for="ab_reg_uses">' . esc_html__( 'Most agents', 'tomatio' ) . '</label></th><td>'
			. '<input type="number" name="ab_reg_uses" id="ab_reg_uses" min="2" max="' . esc_attr( (string) RegistrationStore::MAX_USES ) . '" value="' . esc_attr( (string) RegistrationStore::DEFAULT_SHARED_USES ) . '" class="small-text" />'
			. ' <span class="description">' . esc_html__( 'Several bots only: the key stops after this many agents. Keep it close to the number of bots, since anyone with the key can register until then.', 'tomatio' ) . '</span></td></tr>';

		echo '<tr><th scope="row"><label for="ab_reg_days">' . esc_html__( 'Valid for (days)', 'tomatio' ) . '</label></th><td>'
			. '<input type="number" name="ab_reg_days" id="ab_reg_days" min="1" max="' . esc_attr( (string) RegistrationStore::MAX_SHARED_DAYS ) . '" value="' . esc_attr( (string) RegistrationStore::DEFAULT_SHARED_DAYS ) . '" class="small-text" />'
			. ' <span class="description">' . esc_html__( 'Several bots only: 7 days by default, at most 30.', 'tomatio' ) . '</span></td></tr>';

		self::renderParentRow();

		echo '<tr><th scope="row"><label for="ab_reg_name">' . esc_html__( 'Agent name (optional)', 'tomatio' ) . '</label></th><td>'
			. '<input type="text" name="ab_reg_name" id="ab_reg_name" maxlength="' . esc_attr( (string) Fqdn::NAME_MAX ) . '" class="regular-text" />'
			. ' <span class="description">' . esc_html__( 'One agent only. Leave empty to let the agent choose; with several bots each one chooses its own.', 'tomatio' ) . '</span></td></tr></table>';
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Create registration key', 'tomatio' ) . '</button></p>';
		echo '</form>';
	}

	/** #1188: "Parent: this proxy", only while proxy agents are on and one exists. */
	private static function renderParentRow(): void {
		$proxies = ProxyKeys::proxies();
		if ( $proxies === [] ) {
			return;
		}

		echo '<tr><th scope="row"><label for="ab_reg_parent">' . esc_html__( 'Parent: this proxy', 'tomatio' ) . '</label></th><td><select name="ab_reg_parent" id="ab_reg_parent"><option value="0">' . esc_html__( 'None', 'tomatio' ) . '</option>';
		foreach ( $proxies as $proxy ) {
			echo '<option value="' . esc_attr( (string) $proxy['id'] ) . '">' . esc_html( $proxy['label'] ) . '</option>';
		}
		echo '</select> <span class="description">' . esc_html__( 'One agent only. The agent this key makes becomes that proxy\'s agent, and must stay inside the proxy\'s limits (classes, scopes, most agents). The proxy never gets the agent\'s credential.', 'tomatio' ) . '</span></td></tr>';
	}

	private static function renderList(): void {
		$rows = RegistrationStore::recent();
		if ( $rows === [] ) {
			return;
		}

		$dash = '-';

		echo '<h2 class="ab-ui-kicker">' . esc_html__( 'Recent registration keys', 'tomatio' ) . '</h2>';
		echo '<div class="ab-table-wrap"><table class="widefat striped"><thead><tr>'
			. '<th scope="col">' . esc_html__( 'Status', 'tomatio' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Class', 'tomatio' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Name', 'tomatio' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Read scopes', 'tomatio' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Write scopes', 'tomatio' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Created by', 'tomatio' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Expires / spent', 'tomatio' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Action', 'tomatio' ) . '</th></tr></thead><tbody>';

		foreach ( $rows as $row ) {
			$status = RegistrationStore::displayStatus( $row );
			$shared = RegistrationStore::isShared( $row );
			$by     = get_userdata( (int) $row['issued_by'] );
			$fqdn   = ! $shared && $status === RegistrationStore::STATUS_SPENT && $row['agent_user_id'] > 0 ? AgentIssuer::fqdnFor( (int) $row['agent_user_id'] ) : null;
			$read   = Registrar::scopeNames( $row['read_ids'] );
			$write  = Registrar::scopeNames( $row['write_ids'] );

			echo '<tr><td>' . esc_html( $status );
			if ( $shared ) {
				/* translators: 1: agents made so far, 2: the key's limit */
				echo '<br /><span class="description">' . esc_html( sprintf( __( 'several bots: %1$s of %2$s used', 'tomatio' ), number_format_i18n( (int) $row['uses'] ), number_format_i18n( (int) $row['max_uses'] ) ) ) . '</span>';
			}
			echo '</td>';
			echo '<td>' . esc_html( (string) $row['agent_class'] ) . '</td>';
			echo '<td>';
			if ( $shared ) {
				$made = array_values( array_filter( array_map( static fn ( int $userId ): ?string => AgentIssuer::fqdnFor( $userId ), RegistrationStore::agentsMadeBy( (int) $row['id'] ) ) ) );
				if ( $made === [] ) {
					echo esc_html__( 'each bot chooses its own', 'tomatio' );
				}
				foreach ( $made as $agentFqdn ) {
					echo '<code style="display:block;">' . esc_html( $agentFqdn ) . '</code>';
				}
			} elseif ( $fqdn !== null ) {
				echo '<code>' . esc_html( $fqdn ) . '</code>';
			} else {
				echo esc_html( $row['agent_name'] === null || $row['agent_name'] === '' ? __( 'chosen by the agent', 'tomatio' ) : (string) $row['agent_name'] );
			}
			echo '</td>';
			echo '<td>' . esc_html( $read === [] ? $dash : implode( ', ', $read ) ) . '</td>';
			echo '<td>' . esc_html( $write === [] ? $dash : implode( ', ', $write ) ) . '</td>';
			echo '<td>' . esc_html( $by instanceof \WP_User ? $by->display_name : $dash ) . '</td>';

			if ( $status === RegistrationStore::STATUS_SPENT ) {
				$spent = isset( $row['spent_at'] ) && $row['spent_at'] !== null && $row['spent_at'] !== '' ? (string) $row['spent_at'] . ' UTC' : $dash;
				$label = $shared
					/* translators: %s: date and time */
					? __( 'all used %s', 'tomatio' )
					/* translators: %s: date and time */
					: __( 'spent %s', 'tomatio' );
				echo '<td>' . esc_html( sprintf( $label, $spent ) ) . '</td><td>' . esc_html( $dash ) . '</td></tr>';
				continue;
			}

			echo '<td>' . esc_html( (string) $row['expires'] ) . ' UTC</td><td>';

			if ( $status === RegistrationStore::STATUS_PENDING ) {
				$confirm = \AgentBrain\Modules\Admin\Confirm::attr( \AgentBrain\Modules\Admin\Confirm::message(
					$shared ? __( 'Revoke this shared key: no more bots can register with it. The agents it already made stay', 'tomatio' ) : __( 'Revoke this registration key: it can no longer be used to register an agent', 'tomatio' ),
					__( 'Create a new registration key if you need one again', 'tomatio' )
				) );
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"' . $confirm . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Confirm::attr() escapes.
				echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION_REVOKE ) . '" />';
				echo '<input type="hidden" name="registration_id" value="' . esc_attr( (string) $row['id'] ) . '" />';
				wp_nonce_field( self::ACTION_REVOKE . '_' . $row['id'], '_wpnonce', false );
				echo '<button type="submit" class="button button-small">' . esc_html__( 'Revoke', 'tomatio' ) . '</button></form>';
			} else {
				echo esc_html( $dash );
			}

			echo '</td></tr>';
		}

		echo '</tbody></table></div>';
	}
}
