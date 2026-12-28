<?php

declare(strict_types=1);

namespace AgentBrain\Modules\AgentRegistration;

use AgentBrain\Modules\Admin\ConnectPage;
use AgentBrain\Modules\AgentId\AgentIssuer;
use AgentBrain\Modules\AgentId\Fqdn;
use AgentBrain\Core\Db;
use AgentBrain\Core\SqliteRuntime;
use AgentBrain\Modules\Identity\AgentProposals;
use AgentBrain\Modules\Identity\Capabilities;
use AgentBrain\Modules\Identity\DefaultScope;
use AgentBrain\Modules\Identity\ProxyAgent;
use AgentBrain\Modules\Identity\Scopes;
use AgentBrain\Modules\OAuth\NewAgent;
use AgentBrain\Modules\Portability\Principals;

/**
 * Turns a valid registration key into an agent (RFC section 6.3). The key's
 * ceiling is the only source of class and scopes; the caller supplies at most
 * a name. The single-use gate is one atomic claim of the record; claim, agent
 * creation and the spent mark run in ONE database transaction (#236), so any
 * failure rolls back everything — including the `agent.issue` audit row the
 * issuer writes mid-registration — and the key is not burned (bad-name errors
 * never claim at all, but count toward the lockout). The old compensating
 * undo survives only as outer safety for side effects a rollback cannot
 * reach; after a rollback it has nothing left to delete.
 *
 * A key for several bots (#807) takes one use per registration instead of
 * the single claim, in the same transaction: the agent gets an ID of its
 * own (not the key's), its name must be free, and a bad or taken name is
 * refused without using the key or counting toward the lockout.
 *
 * A single-use key that leaves the name to the caller gets the same name
 * checks and lock as a shared key (#1189); a key that fixes its own name
 * skips them, because its own row holds the name.
 */
final class Registrar {

	/**
	 * Pure: the agent_name to use. A name fixed by the person always wins;
	 * otherwise the caller's, trimmed. Null when none. Case is NOT folded: a
	 * name with uppercase letters is rejected by Fqdn::isValidName() with the
	 * a-z message, so the rule the agent was told is the rule that applies.
	 */
	public static function chooseName( ?string $fixed, ?string $requested ): ?string {
		if ( $fixed !== null && $fixed !== '' ) {
			return $fixed;
		}

		if ( $requested === null ) {
			return null;
		}

		$name = trim( $requested );

		return $name === '' ? null : $name;
	}

	/**
	 * @param array<string, mixed> $record A pending row from RegistrationStore.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function register( array $record, string $keyHash, ?string $requestedName ) {
		$parent = (int) ( $record['parent_id'] ?? 0 );
		if ( $parent <= 0 ) {
			return self::registerKey( $record, $keyHash, $requestedName );
		}

		// #1188: a key for a proxy is checked against the live-children limit and
		// used under the proxy's lock, so two redemptions cannot both take the
		// last slot. A busy lock refuses without burning the key or counting
		// toward the lockout.
		$locked = ProxyAgent::lockSpawns( $parent );
		if ( $locked instanceof \WP_Error ) {
			return self::fail( $record, $keyHash, $locked, false );
		}

		try {
			return self::registerKey( $record, $keyHash, $requestedName );
		} finally {
			ProxyAgent::unlockSpawns( $parent );
		}
	}

	/**
	 * @param array<string, mixed> $record
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function registerKey( array $record, string $keyHash, ?string $requestedName ) {
		// #1188: a key made for a proxy agent is checked against that proxy as
		// it is now. A refusal says why, does not burn the key and does not
		// count toward the lockout (the key itself is valid).
		$gate = ProxyKeys::redeemGate( $record );
		if ( $gate instanceof \WP_Error ) {
			return self::fail( $record, $keyHash, $gate, false );
		}

		if ( RegistrationStore::isShared( $record ) ) {
			return self::registerShared( $record, $keyHash, $requestedName );
		}

		$fixed = isset( $record['agent_name'] ) ? (string) $record['agent_name'] : '';
		$name  = self::chooseName( $fixed !== '' ? $fixed : null, $requestedName );

		if ( $name === null ) {
			return self::fail( $record, $keyHash, new \WP_Error( 'ab_agent_name_required', 'Choose an agent_name (3 to 32 characters, a-z, 0-9 and "-").', [ 'status' => 422 ] ) );
		}

		if ( ! Fqdn::isValidName( $name ) ) {
			return self::fail( $record, $keyHash, new \WP_Error( 'ab_invalid_agent_name', 'Invalid agent_name: use 3 to 32 characters, a-z, 0-9 and "-", starting with a letter.', [ 'status' => 422 ] ) );
		}

		$id = (int) $record['id'];

		// #1189: a name the caller chose is checked against existing agents and
		// against names other unused keys hold, under the same name lock as a
		// shared key. A key that fixes its own name skips this: its own row
		// holds the name, so the check would find the key itself.
		$lock = '';
		if ( $fixed === '' ) {
			$lock = self::takeNameLock( $name );
			if ( $lock === null ) {
				return self::fail( $record, $keyHash, self::busy(), false );
			}
		}

		global $wpdb;
		// One transaction for the whole registration (RFC section 6.3, #236):
		// a savepoint when one is already open (autocommit off, as in the test
		// suite), else START TRANSACTION — the Portability\Transaction pattern.
		// The audit `agent.issue` row the issuer writes mid-registration is on
		// this same connection, so a rollback removes it too: no orphan row can
		// claim an identity was issued for an agent that does not exist.
		$nested   = (string) $wpdb->get_var( 'SELECT @@autocommit' ) === '0';
		$begin    = $nested ? 'SAVEPOINT ab_registration' : 'START TRANSACTION';
		$rollback = $nested ? 'ROLLBACK TO SAVEPOINT ab_registration' : 'ROLLBACK';
		$commit   = $nested ? 'RELEASE SAVEPOINT ab_registration' : 'COMMIT';
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- fixed statements, no values.
		$wpdb->query( $begin );

		$userId  = 0;
		$error   = null;
		$counted = true;
		try {
			$clash = $fixed === '' ? self::nameClash( $name ) : null;
			if ( $clash instanceof \WP_Error ) {
				// Refused before the claim: the key stays unspent, and a valid
				// key does not count toward its own lockout.
				$counted = false;
				$error   = $clash;
			} elseif ( ! RegistrationStore::claim( $id ) ) {
				$error = new \WP_Error( 'ab_registration_unavailable', 'This registration key has already been used, expired or was revoked.', [ 'status' => 409 ] );
			} else {
				$result = self::create( $record, $name, (string) $record['register_id'] );
				if ( $result instanceof \WP_Error ) {
					$userId = (int) ( $result->get_error_data()['user_id'] ?? 0 );
					$error  = $result;
				} else {
					$userId = (int) $result['user_id'];
					if ( ! RegistrationStore::markSpent( $id, $userId ) ) {
						$error = new \WP_Error( 'ab_registration_unavailable', 'This registration key could not be completed.', [ 'status' => 409 ] );
					}
				}
			}
		} catch ( \Throwable $e ) {
			$error = new \WP_Error( 'ab_registration_failed', 'Registration failed; the key was not used.', [ 'status' => 500 ] );
		}

		if ( $error instanceof \WP_Error ) {
			$wpdb->query( $rollback );
			wp_cache_flush();

			// Outer safety only: the rollback already restored the pending
			// claim, removed the user and its meta and erased the `agent.issue`
			// audit row. This stays for side effects a rollback cannot reach
			// (third-party user_register handlers, non-DB state).
			self::undo( $id, $userId );
			self::releaseNameLock( $lock );

			return self::fail( $record, $keyHash, $error, $counted );
		}

		$wpdb->query( $commit );
		self::releaseNameLock( $lock );
		// phpcs:enable

		unset( $result['user_id'] );

		// Say so when the agent asked for a different name than the fixed one.
		// Only reachable with a valid, pending key, so it leaks nothing.
		if ( $fixed !== '' && $requestedName !== null && trim( $requestedName ) !== '' && trim( $requestedName ) !== $fixed ) {
			$result['note'] = 'agent_name was fixed by the person who created this registration';
		}

		\AgentBrain\Core\Hooks::action( 'audit', [
			'actor_id'    => (int) $record['issued_by'],
			'event'       => 'agent.register',
			'status'      => 'ok',
			'object_type' => 'user',
			'object_id'   => (string) $userId,
			'meta'        => [ 'fqdn' => $result['fqdn'], 'class' => $result['class'], 'registration' => $id ],
		] );
		ProxyKeys::auditEnrolled( $record, $userId, (string) $result['fqdn'] );

		return $result;
	}

	/**
	 * One bot redeems a key for several bots (#807).
	 *
	 * @param array<string, mixed> $record A pending shared row from RegistrationStore.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function registerShared( array $record, string $keyHash, ?string $requestedName ) {
		$name = self::chooseName( null, $requestedName );

		// The key is valid, so these say nothing about it: they are refused
		// without a use and without counting toward the key's lockout, which
		// would otherwise shut out every other bot sharing it.
		if ( $name === null ) {
			return self::fail( $record, $keyHash, new \WP_Error( 'ab_agent_name_required', 'This key is shared by several bots: choose an agent_name of your own (3 to 32 characters, a-z, 0-9 and "-"), for example your bot\'s name.', [ 'status' => 422 ] ), false );
		}

		if ( ! Fqdn::isValidName( $name ) ) {
			return self::fail( $record, $keyHash, new \WP_Error( 'ab_invalid_agent_name', 'Invalid agent_name: use 3 to 32 characters, a-z, 0-9 and "-", starting with a letter.', [ 'status' => 422 ] ), false );
		}

		$id   = (int) $record['id'];
		$lock = self::takeNameLock( $name );
		if ( $lock === null ) {
			return self::fail( $record, $keyHash, self::busy(), false );
		}

		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Db::prepare() is the enforcement point; the rest are fixed statements.

		$nested   = (string) $wpdb->get_var( 'SELECT @@autocommit' ) === '0';
		$begin    = $nested ? 'SAVEPOINT ab_registration' : 'START TRANSACTION';
		$rollback = $nested ? 'ROLLBACK TO SAVEPOINT ab_registration' : 'ROLLBACK';
		$commit   = $nested ? 'RELEASE SAVEPOINT ab_registration' : 'COMMIT';
		$wpdb->query( $begin );

		$userId  = 0;
		$error   = null;
		$counted = true;
		try {
			$clash = self::nameClash( $name );
			if ( $clash instanceof \WP_Error ) {
				$counted = false;
				$error   = $clash;
			} elseif ( ! RegistrationStore::claimUse( $id ) ) {
				$error = new \WP_Error( 'ab_registration_unavailable', 'This registration key has no uses left, expired or was revoked.', [ 'status' => 409 ] );
			} else {
				$registerId = AgentIssuer::freeRegisterId( $name );
				$result     = $registerId === null
					? new \WP_Error( 'ab_fqdn_taken', 'Could not find a free agent ID for that name. Try again, or choose another agent_name.', [ 'status' => 409 ] )
					: self::create( $record, $name, $registerId );
				if ( $result instanceof \WP_Error ) {
					$userId = (int) ( $result->get_error_data()['user_id'] ?? 0 );
					$error  = $result;
				} else {
					$userId = (int) $result['user_id'];
					update_user_meta( $userId, RegistrationStore::META_REGISTRATION, $id );
				}
			}
		} catch ( \Throwable $e ) {
			$error = new \WP_Error( 'ab_registration_failed', 'Registration failed; the key was not used.', [ 'status' => 500 ] );
		}

		if ( $error instanceof \WP_Error ) {
			$wpdb->query( $rollback );
			wp_cache_flush();
			self::releaseNameLock( $lock );
			// Outer safety, as for a one-time key; the rollback already gave
			// the use back.
			self::undo( $id, $userId );

			return self::fail( $record, $keyHash, $error, $counted );
		}

		$wpdb->query( $commit );
		self::releaseNameLock( $lock );
		// phpcs:enable

		unset( $result['user_id'] );

		$after = RegistrationStore::find( $id );
		$left  = $after === null ? 0 : RegistrationStore::usesLeft( $after );

		\AgentBrain\Core\Hooks::action( 'audit', [
			'actor_id'    => (int) $record['issued_by'],
			'event'       => 'agent.register',
			'status'      => 'ok',
			'object_type' => 'user',
			'object_id'   => (string) $userId,
			'meta'        => [ 'fqdn' => $result['fqdn'], 'class' => $result['class'], 'registration' => $id, 'shared' => true, 'uses_left' => $left ],
		] );

		$result['note'] = 'This key is shared: from now on connect with your own credential, not the key.';

		return $result;
	}

	/**
	 * The error when $name is already an agent (or a waiting proposal), or is
	 * held by a registration key that has not been used yet; null when free.
	 * One rule for single-use and shared keys. Both refusals say the key was
	 * not used, and the caller does not count them toward the key's lockout.
	 */
	private static function nameClash( string $name ): ?\WP_Error {
		if ( AgentProposals::nameTaken( $name ) ) {
			return new \WP_Error( 'ab_agent_name_taken', sprintf( 'An agent called "%s" already exists. Choose another agent_name; the key was not used.', $name ), [ 'status' => 409 ] );
		}

		if ( RegistrationStore::nameReserved( $name ) ) {
			// #1189: a key not used yet (a proxy's, for one) already fixes this name.
			return new \WP_Error( 'ab_agent_name_taken', sprintf( 'The name "%s" is reserved by a registration key that has not been used yet. Choose another agent_name; the key was not used.', $name ), [ 'status' => 409 ] );
		}

		return null;
	}

	/**
	 * Takes the per-name lock that serializes two redemptions of one name.
	 * Returns the lock name when held, '' when the database has no named
	 * locks (the SQLite drop-in answers GET_LOCK with NULL and serves one
	 * request at a time, so it runs unlocked, as Migrations does), and null
	 * when another request holds it.
	 */
	private static function takeNameLock( string $name ): ?string {
		if ( SqliteRuntime::isActive() ) {
			return '';
		}

		global $wpdb;
		$lock = NewAgent::nameLock( $name );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Db::prepare() is the enforcement point.
		if ( (string) $wpdb->get_var( Db::prepare( 'SELECT GET_LOCK(%s, %d)', [ $lock, NewAgent::lockWait() ] ) ) !== '1' ) {
			return null;
		}

		return $lock;
	}

	private static function releaseNameLock( string $lock ): void {
		if ( $lock === '' ) {
			return;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Db::prepare() is the enforcement point.
		$wpdb->get_var( Db::prepare( 'SELECT RELEASE_LOCK(%s)', [ $lock ] ) );
	}

	private static function busy(): \WP_Error {
		return new \WP_Error( 'ab_registration_busy', 'Another agent with this name is being added right now. Try again in a moment.', [ 'status' => 409 ] );
	}

	/**
	 * @param array<string, mixed> $record
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function create( array $record, string $name, string $registerId ) {
		$class      = (string) $record['agent_class'];
		$issuedBy   = (int) $record['issued_by'];
		$login      = $name . '-' . $registerId;

		if ( username_exists( $login ) !== false || Principals::loginReserved( $login ) ) {
			return new \WP_Error( 'ab_fqdn_taken', 'That agent ID is already in use.', [ 'status' => 409 ] );
		}

		$insert = static fn () => wp_insert_user( [
			'user_login'   => $login,
			'user_pass'    => wp_generate_password( 48, true, true ),
			'display_name' => $login,
			'description'  => (string) ( $record['job'] ?? '' ),
			'role'         => Capabilities::ROLE_AGENT,
		] );

		AgentIssuer::deferAutoIssue( true );
		try {
			// A key made for a proxy (#1188) grants exactly its recorded lists:
			// the default-scope listener stays out of that account's creation.
			$userId = (int) ( $record['parent_id'] ?? 0 ) > 0 ? DefaultScope::withoutAgentGrants( $insert ) : $insert();
		} finally {
			AgentIssuer::deferAutoIssue( false );
		}

		if ( $userId instanceof \WP_Error ) {
			return new \WP_Error( 'ab_registration_failed', 'Could not create the agent.', [ 'status' => 500 ] );
		}

		$fail = static fn ( string $code, string $msg, int $status = 500 ): \WP_Error => new \WP_Error( $code, $msg, [ 'status' => $status, 'user_id' => $userId ] );

		$fqdn = ( new AgentIssuer() )->issue( $userId, $name, $class, $issuedBy, $registerId );
		if ( $fqdn instanceof \WP_Error ) {
			return $fail( $fqdn->get_error_code(), $fqdn->get_error_message(), 409 );
		}

		// The ceiling was validated when the person created the key.
		update_user_meta( $userId, Scopes::META_READ_SCOPES, $record['read_ids'] );
		update_user_meta( $userId, Scopes::META_WRITE_SCOPES, $record['write_ids'] );
		ProxyKeys::adopt( $record, $userId );

		if ( ! class_exists( '\WP_Application_Passwords' ) ) {
			return $fail( 'ab_registration_failed', 'Application passwords are not available.' );
		}

		$created = \WP_Application_Passwords::create_new_application_password( $userId, [ 'name' => $fqdn ] );
		if ( $created instanceof \WP_Error ) {
			return $fail( 'ab_registration_failed', 'Could not create the credential.' );
		}

		$password = (string) $created[0];

		return [
			'user_id'    => $userId,
			'fqdn'       => $fqdn,
			'login'      => $login,
			'class'      => $class,
			'scopes'     => [
				'read'  => self::scopeNames( $record['read_ids'] ),
				'write' => self::scopeNames( $record['write_ids'] ),
			],
			'credential' => [ 'type' => 'application_password', 'value' => $password ],
			'connect'    => self::connectCommand( $login, $password ),
			// The same Basic header as in `connect`, as its own secret field so
			// clients can store it without echoing a command line.
			'authorization_header' => [
				'name'   => 'Authorization',
				'value'  => self::basicHeader( $login, $password ),
				'secret' => true,
			],
			'connect_from_file'    => self::connectFromFileCommand(),
			'secret_fields'        => [ 'credential.value', 'authorization_header.value', 'connect' ],
			'handling'             => 'The fields listed in secret_fields are secrets. Never print, echo, quote or log them, including their base64 form. Store authorization_header.value in a secret store or a private file and reconnect with connect_from_file.',
		];
	}

	/**
	 * Outer-safety net after a rolled-back registration. The transaction
	 * rollback already removed the user, its meta, the `agent.issue` audit row
	 * and the claim; this only mops up side effects a rollback cannot reach
	 * (third-party user_register handlers, non-DB state), and its store
	 * release/updates simply no-op on the already-restored rows.
	 */
	private static function undo( int $registrationId, int $userId ): void {
		if ( $userId > 0 ) {
			if ( ! function_exists( 'wp_delete_user' ) ) {
				require_once ABSPATH . 'wp-admin/includes/user.php';
			}
			wp_delete_user( $userId );
			// The agent never existed for anyone: free its principal id so
			// the released key can register the same name again.
			Principals::discardUnused( $userId );
		}

		RegistrationStore::release( $registrationId );
	}

	/**
	 * @param array<string, mixed> $record
	 */
	private static function fail( array $record, string $keyHash, \WP_Error $error, bool $countFailure = true ): \WP_Error {
		if ( $countFailure ) {
			RegistrationStore::recordFailure( $keyHash );
		}

		\AgentBrain\Core\Hooks::action( 'audit', [
			'actor_id'    => (int) $record['issued_by'],
			'event'       => 'agent.register_failed',
			'status'      => 'denied',
			'object_type' => 'registration',
			'object_id'   => (string) $record['id'],
			'meta'        => [ 'reason' => $error->get_error_code() ],
		] );

		// Strip internal detail before returning to the caller.
		return new \WP_Error( $error->get_error_code(), $error->get_error_message(), [ 'status' => $error->get_error_data()['status'] ?? 400 ] );
	}

	/**
	 * @param int[] $ids
	 * @return array<int, string>
	 */
	public static function scopeNames( array $ids ): array {
		$names = [];
		foreach ( $ids as $id ) {
			$term = get_term( $id, Scopes::TAXONOMY );
			if ( $term instanceof \WP_Term ) {
				$names[] = $term->name;
			}
		}

		return $names;
	}

	private static function basicHeader( string $login, string $password ): string {
		return 'Basic ' . base64_encode( $login . ':' . $password );
	}

	/** Reconnect command that reads the header from a private file, so it holds no secret. */
	public static function connectFromFileCommand(): string {
		return sprintf(
			'claude mcp add --transport http %s %s --header "Authorization: $(cat ~/.config/agent-brain/authorization)"',
			ConnectPage::connectorSlug(),
			ConnectPage::mcpUrl()
		);
	}

	private static function connectCommand( string $login, string $password ): string {
		return sprintf(
			'claude mcp add --transport http %s %s --header "Authorization: Basic %s"',
			ConnectPage::connectorSlug(),
			ConnectPage::mcpUrl(),
			base64_encode( $login . ':' . $password )
		);
	}
}
