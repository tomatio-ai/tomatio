<?php

declare(strict_types=1);

namespace AgentBrain\Modules\AgentRegistration;

use AgentBrain\Core\Db;
use AgentBrain\Core\SqliteRuntime;
use AgentBrain\Modules\AgentId\AgentMeta;
use AgentBrain\Modules\AgentId\Fqdn;
use AgentBrain\Modules\Identity\AgentProposals;
use AgentBrain\Modules\OAuth\NewAgent;

/**
 * Persistence for pending agent registrations. Only the sha256 of the key is
 * stored. State changes are single atomic UPDATEs guarded by the expected
 * status, so two concurrent registrations can never both win.
 */
final class RegistrationStore {

	public const STATUS_PENDING = 'pending';
	public const STATUS_CLAIMED = 'claimed';
	public const STATUS_SPENT   = 'spent';
	public const STATUS_REVOKED = 'revoked';

	public const DEFAULT_TTL_HOURS = 24;
	public const OPTION_TTL_HOURS  = 'ab_agent_registration_ttl_hours';

	/**
	 * A key for several bots (#807): each bot redeems the same key under its
	 * own name and becomes its own agent, up to the key's use limit.
	 */
	public const MAX_USES            = 100;
	public const DEFAULT_SHARED_USES = 10;
	public const DEFAULT_SHARED_DAYS = 7;
	public const MAX_SHARED_DAYS     = 30;

	/** User meta on an agent a shared key made: the key's registration id. */
	public const META_REGISTRATION = 'ab_agent_registration_id';

	public static function table(): string {
		return Db::table( 'agent_registrations' );
	}

	/** @var bool|null Test seam: what proxyColumnsPresent() answers, or null to look at the table. */
	private static ?bool $assumedProxyColumns = null;

	/** @var bool Remembered once the table is seen complete (never remembered while it is not). */
	private static bool $proxyColumnsSeen = false;

	/**
	 * Tests only: make the store behave as if the proxy columns are present
	 * (true), missing (false) or to be looked up again (null).
	 */
	public static function assumeProxyColumns( ?bool $present ): void {
		self::$assumedProxyColumns = $present;
		self::$proxyColumnsSeen    = false;
	}

	/**
	 * What migration 3 (#1188) should have left on the table and has not: the
	 * parent_id and job columns and the parent_status index. Empty when the
	 * schema is complete. A table that cannot be read counts as everything
	 * missing here; schemaReadError() tells the two apart.
	 *
	 * @return string[]
	 */
	public static function missingProxySchema( ?string $table = null ): array {
		$read = self::readSchema( $table ?? self::table() );

		return self::proxySchemaGaps( $read['columns'], $read['indexes'], $read['sqlite'] );
	}

	/**
	 * Why the table structure could not be read, or null when it can: the
	 * database's own error, or a note that the table has no `id` column
	 * (every registrations table has one, so a result without it is no
	 * structure at all). Not the same as a column being missing.
	 */
	public static function schemaReadError( ?string $table = null ): ?string {
		return self::readSchema( $table ?? self::table() )['error'];
	}

	/**
	 * Pure: the names in one column of each row. SHOW COLUMNS has the field
	 * name in column 0, SHOW INDEX the key name in column 2; the SQLite
	 * PRAGMAs table_info and index_list have the name in column 1. A row
	 * without that column is skipped.
	 *
	 * @param array<int, array<int, mixed>> $rows
	 * @return string[]
	 */
	public static function namesFromRows( array $rows, int $column ): array {
		$names = [];
		foreach ( $rows as $row ) {
			if ( is_array( $row ) && isset( $row[ $column ] ) && is_scalar( $row[ $column ] ) ) {
				$names[] = (string) $row[ $column ];
			}
		}

		return $names;
	}

	/**
	 * Pure: what the proxy schema lacks, given the column and index names read
	 * from the table. The SQLite drop-in may store an index as
	 * `<table>__<name>`, so with $sqlite that form counts as the index.
	 *
	 * @param string[] $columns
	 * @param string[] $indexes
	 * @return string[]
	 */
	public static function proxySchemaGaps( array $columns, array $indexes, bool $sqlite = false ): array {
		$missing = [];
		foreach ( [ 'parent_id', 'job' ] as $column ) {
			if ( ! in_array( $column, $columns, true ) ) {
				$missing[] = $column;
			}
		}

		$hasIndex = in_array( 'parent_status', $indexes, true );
		if ( ! $hasIndex && $sqlite ) {
			foreach ( $indexes as $index ) {
				if ( str_ends_with( $index, '__parent_status' ) ) {
					$hasIndex = true;
					break;
				}
			}
		}
		if ( ! $hasIndex ) {
			$missing[] = 'parent_status';
		}

		return $missing;
	}

	/**
	 * Column and index names of $table, and the reason they could not be read.
	 *
	 * @return array{columns: string[], indexes: string[], sqlite: bool, error: ?string}
	 */
	private static function readSchema( string $table ): array {
		global $wpdb;

		return self::readSchemaFrom( $wpdb, $table, SqliteRuntime::isActive() );
	}

	/**
	 * The same, from any wpdb-like object (get_col, get_results, last_error,
	 * suppress_errors). Public so a test can hand it a stand-in for the SQLite
	 * drop-in.
	 *
	 * SHOW is asked first, everywhere: MySQL answers it, and so does the SQLite
	 * drop-in (3.1.3 rejects PRAGMA with a parse error). Only when SHOW fails
	 * or returns no `id` column on SQLite is PRAGMA tried, for a drop-in that
	 * does not translate SHOW. If neither reads the table, it is unreadable,
	 * never "missing".
	 *
	 * @return array{columns: string[], indexes: string[], sqlite: bool, error: ?string}
	 */
	public static function readSchemaFrom( object $db, string $table, bool $sqlite ): array {
		$quiet = $db->suppress_errors( true );
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name from Db::table() or the caller, fixed statements.
		$read = self::readWithShow( $db, $table );
		if ( $sqlite && $read['error'] !== null ) {
			$pragma = self::readWithPragma( $db, $table );
			if ( $pragma['error'] === null ) {
				$read = $pragma;
			}
		}
		// phpcs:enable
		$db->suppress_errors( $quiet );

		return [
			'columns' => $read['columns'],
			'indexes' => $read['indexes'],
			'sqlite'  => $sqlite,
			'error'   => $read['error'],
		];
	}

	/**
	 * @return array{columns: string[], indexes: string[], error: ?string}
	 */
	private static function readWithShow( object $db, string $table ): array {
		$columns = array_map( 'strval', (array) $db->get_col( "SHOW COLUMNS FROM {$table}", 0 ) );
		$error   = (string) $db->last_error;
		$indexes = array_map( 'strval', (array) $db->get_col( "SHOW INDEX FROM {$table}", 2 ) );
		$error   = $error !== '' ? $error : (string) $db->last_error;

		return self::withIdCheck( $columns, $indexes, $error );
	}

	/**
	 * @return array{columns: string[], indexes: string[], error: ?string}
	 */
	private static function readWithPragma( object $db, string $table ): array {
		$columnRows = (array) $db->get_results( "PRAGMA table_info({$table})", ARRAY_N );
		$error      = (string) $db->last_error;
		$indexRows  = (array) $db->get_results( "PRAGMA index_list({$table})", ARRAY_N );
		$error      = $error !== '' ? $error : (string) $db->last_error;

		return self::withIdCheck( self::namesFromRows( $columnRows, 1 ), self::namesFromRows( $indexRows, 1 ), $error );
	}

	/**
	 * @param string[] $columns
	 * @param string[] $indexes
	 * @return array{columns: string[], indexes: string[], error: ?string}
	 */
	private static function withIdCheck( array $columns, array $indexes, string $error ): array {
		if ( $error === '' && ! in_array( 'id', $columns, true ) ) {
			$error = 'no id column came back';
		}

		return [
			'columns' => $columns,
			'indexes' => $indexes,
			'error'   => $error === '' ? null : $error,
		];
	}

	/** Whether the parent_id and job columns exist (migration 3 ran and held). */
	public static function proxyColumnsPresent(): bool {
		if ( self::$assumedProxyColumns !== null ) {
			return self::$assumedProxyColumns;
		}
		if ( self::$proxyColumnsSeen ) {
			return true;
		}

		$missing                 = self::missingProxySchema();
		self::$proxyColumnsSeen = ! in_array( 'parent_id', $missing, true ) && ! in_array( 'job', $missing, true );

		return self::$proxyColumnsSeen;
	}

	/** Lifetime in seconds: 24h by default, configurable down only. */
	public static function ttlSeconds(): int {
		$hours = (int) get_option( self::OPTION_TTL_HOURS, self::DEFAULT_TTL_HOURS );
		$hours = max( 1, min( self::DEFAULT_TTL_HOURS, $hours ) );

		return $hours * HOUR_IN_SECONDS;
	}

	/** Pure: the lifetime of a key for several bots, in whole days (default 7, 1 to 30). */
	public static function sharedDays( int $days ): int {
		return $days <= 0 ? self::DEFAULT_SHARED_DAYS : min( self::MAX_SHARED_DAYS, $days );
	}

	/**
	 * $maxUses 1 is the classic one-time key (24 hours at most). More than 1
	 * makes a key for several bots: no fixed name (each bot brings its own)
	 * and a lifetime of $sharedDays days (default 7, at most 30).
	 *
	 * $parentId (#1188) is a proxy agent: the agent this key makes becomes its
	 * child. Set by the server from a person's choice or the proxy itself,
	 * never from what the redeeming client sends. A parented key is for one
	 * agent. $job is the one-sentence job the agent starts with. $ttlSeconds
	 * shortens the life of a one-use key (never lengthens it past the brain's
	 * own limit).
	 *
	 * @param int[] $readScopeIds
	 * @param int[] $writeScopeIds
	 * @return array{key:string, id:int, expires:string, max_uses:int}|\WP_Error
	 */
	public static function create( string $class, array $readScopeIds, array $writeScopeIds, ?string $agentName, int $issuedBy, int $maxUses = 1, int $sharedDays = 0, int $parentId = 0, string $job = '', ?int $ttlSeconds = null ) {
		if ( ! in_array( $class, AgentMeta::CLASSES, true ) ) {
			return new \WP_Error( 'ab_invalid_agent_class', 'Unknown agent class.', [ 'status' => 422 ] );
		}

		if ( $agentName !== null && $agentName !== '' && ! Fqdn::isValidName( $agentName ) ) {
			return new \WP_Error( 'ab_invalid_agent_name', 'Invalid agent name.', [ 'status' => 422 ] );
		}

		if ( $maxUses < 1 || $maxUses > self::MAX_USES ) {
			return new \WP_Error( 'ab_invalid_use_limit', sprintf( 'A key can make 1 to %d agents.', self::MAX_USES ), [ 'status' => 422 ] );
		}

		if ( $maxUses > 1 && $agentName !== null && $agentName !== '' ) {
			return new \WP_Error( 'ab_shared_key_fixed_name', 'A key for several bots cannot fix one name: each bot chooses its own.', [ 'status' => 422 ] );
		}

		if ( $parentId > 0 && $maxUses !== 1 ) {
			return new \WP_Error( 'ab_invalid_use_limit', 'A key for a proxy agent makes one agent.', [ 'status' => 422 ] );
		}

		$withProxyColumns = self::proxyColumnsPresent();
		if ( ! $withProxyColumns && ( $parentId > 0 || $job !== '' ) ) {
			return new \WP_Error( 'ab_registration_schema', 'The registrations table is missing its parent_id and job columns (migration 3 did not finish), so keys for a proxy agent cannot be made. Reload the admin to run the migration again, or ask your host to check the database user may alter tables.', [ 'status' => 500 ] );
		}

		// A key that fixes a name is refused when the name is already an agent,
		// a person, a waiting proposal or another unused key, and the check and
		// the insert run under the same per-name lock that redemption and the
		// consent screen take, so two requests for one name cannot both pass
		// (#1463 gap 5). The SQLite drop-in serves one request at a time and
		// runs unlocked.
		$fixedName = ( $agentName === null || $agentName === '' ) ? '' : $agentName;
		$lock      = '';
		if ( $fixedName !== '' ) {
			$lock = self::takeNameLock( $fixedName );
			if ( $lock === null ) {
				return new \WP_Error( 'ab_registration_busy', 'Another agent with this name is being added right now. Try again in a moment.', [ 'status' => 409 ] );
			}
		}

		try {
			if ( $fixedName !== '' ) {
				if ( AgentProposals::nameTaken( $fixedName ) ) {
					return new \WP_Error( 'ab_agent_name_taken', sprintf( 'An agent, a person or a waiting proposal already has the name "%s". Pick another name.', $fixedName ), [ 'status' => 409 ] );
				}
				if ( self::nameReserved( $fixedName ) ) {
					return new \WP_Error( 'ab_agent_name_taken', sprintf( 'The name "%s" is reserved by a registration key that has not been used yet. Pick another name or revoke that key.', $fixedName ), [ 'status' => 409 ] );
				}
			}

			return self::insert( $class, $readScopeIds, $writeScopeIds, $fixedName, $issuedBy, $maxUses, $sharedDays, $parentId, $job, $ttlSeconds, $withProxyColumns );
		} finally {
			self::releaseNameLock( $lock );
		}
	}

	/**
	 * Takes the per-name lock (same name as Registrar). Returns the lock name
	 * when held, '' when the database has no named locks (SQLite), null when
	 * another request holds it.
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

	private static function releaseNameLock( ?string $lock ): void {
		if ( $lock === null || $lock === '' ) {
			return;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Db::prepare() is the enforcement point.
		$wpdb->get_var( Db::prepare( 'SELECT RELEASE_LOCK(%s)', [ $lock ] ) );
	}

	/**
	 * @param int[] $readScopeIds
	 * @param int[] $writeScopeIds
	 * @return array{key:string, id:int, expires:string, max_uses:int}|\WP_Error
	 */
	private static function insert( string $class, array $readScopeIds, array $writeScopeIds, string $agentName, int $issuedBy, int $maxUses, int $sharedDays, int $parentId, string $job, ?int $ttlSeconds, bool $withProxyColumns ) {
		global $wpdb;

		$lifetime   = $maxUses > 1 ? self::sharedDays( $sharedDays ) * DAY_IN_SECONDS : self::ttlSeconds();
		if ( $maxUses === 1 && $ttlSeconds !== null ) {
			$lifetime = max( 1, min( $lifetime, $ttlSeconds ) );
		}
		$key        = RegistrationKey::generate();
		$registerId = self::reserveRegisterId();
		$expires    = gmdate( 'Y-m-d H:i:s', time() + $lifetime );

		$row     = [
			'key_hash'     => RegistrationKey::hash( $key ),
			'register_id'  => $registerId,
			'status'       => self::STATUS_PENDING,
			'agent_class'  => $class,
			'read_scopes'  => (string) wp_json_encode( array_values( array_map( 'intval', $readScopeIds ) ) ),
			'write_scopes' => (string) wp_json_encode( array_values( array_map( 'intval', $writeScopeIds ) ) ),
			'agent_name'   => $agentName === '' ? null : $agentName,
			'issued_by'    => $issuedBy,
			'created'      => gmdate( 'Y-m-d H:i:s' ),
			'expires'      => $expires,
			'max_uses'     => $maxUses,
			'uses'         => 0,
		];
		$formats = [ '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%d', '%d' ];
		if ( $withProxyColumns ) {
			$row['parent_id'] = max( 0, $parentId );
			$row['job']       = $job === '' ? null : $job;
			$formats[]        = '%d';
			$formats[]        = '%s';
		}

		$ok = $wpdb->insert( self::table(), $row, $formats );

		if ( $ok !== 1 ) {
			return new \WP_Error( 'ab_registration_store', 'Could not store the registration.', [ 'status' => 500 ] );
		}

		return [ 'key' => $key, 'id' => (int) $wpdb->insert_id, 'expires' => $expires, 'max_uses' => $maxUses ];
	}

	/**
	 * Keys made for proxy agent $proxyId that are not used yet and have not
	 * expired or been revoked (#1188). Each one holds a slot of the proxy's
	 * live-children limit until it is used (then the agent counts) or lapses.
	 */
	public static function reservedFor( int $proxyId ): int {
		global $wpdb;

		if ( $proxyId <= 0 || ! self::proxyColumnsPresent() ) {
			return 0;
		}

		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name from Db::table(), values prepared.
		$count = $wpdb->get_var( Db::prepare( "SELECT COUNT(*) FROM {$table} WHERE parent_id = %d AND status IN (%s, %s) AND expires > %s", [ $proxyId, self::STATUS_PENDING, self::STATUS_CLAIMED, gmdate( 'Y-m-d H:i:s' ) ] ) );

		return (int) $count;
	}

	/** Whether a key that can still be used already fixes the agent name $name. */
	public static function nameReserved( string $name ): bool {
		global $wpdb;

		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name from Db::table(), values prepared.
		$found = $wpdb->get_var( Db::prepare( "SELECT id FROM {$table} WHERE agent_name = %s AND status IN (%s, %s) AND expires > %s LIMIT 1", [ $name, self::STATUS_PENDING, self::STATUS_CLAIMED, gmdate( 'Y-m-d H:i:s' ) ] ) );

		return $found !== null;
	}

	private static function reserveRegisterId(): string {
		global $wpdb;

		$table = self::table();
		for ( $i = 0; $i < 8; $i++ ) {
			$id = Fqdn::generateRegisterId();
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name from Db::table(), values prepared.
			$taken = $wpdb->get_var( Db::prepare( "SELECT id FROM {$table} WHERE register_id = %s", [ $id ] ) );
			if ( $taken === null ) {
				return $id;
			}
		}

		return Fqdn::generateRegisterId();
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function findByKey( string $key ): ?array {
		global $wpdb;

		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name from Db::table(), values prepared.
		$row = $wpdb->get_row( Db::prepare( "SELECT * FROM {$table} WHERE key_hash = %s", [ RegistrationKey::hash( $key ) ] ), ARRAY_A );

		return is_array( $row ) ? self::normalize( $row ) : null;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function find( int $id ): ?array {
		global $wpdb;

		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name from Db::table(), values prepared.
		$row = $wpdb->get_row( Db::prepare( "SELECT * FROM {$table} WHERE id = %d", [ $id ] ), ARRAY_A );

		return is_array( $row ) ? self::normalize( $row ) : null;
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public static function recent( int $limit = 50 ): array {
		$table = self::table();
		$rows  = Db::getResults( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d", [ $limit ] ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Db::table().

		return array_map( [ self::class, 'normalize' ], $rows );
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	private static function normalize( array $row ): array {
		$row['id']            = (int) $row['id'];
		$row['issued_by']     = (int) $row['issued_by'];
		$row['agent_user_id'] = (int) ( $row['agent_user_id'] ?? 0 );
		$row['max_uses']      = max( 1, (int) ( $row['max_uses'] ?? 1 ) );
		$row['uses']          = (int) ( $row['uses'] ?? 0 );
		$row['parent_id']     = (int) ( $row['parent_id'] ?? 0 );
		$row['job']           = isset( $row['job'] ) ? (string) $row['job'] : '';
		$row['read_ids']      = self::decodeIds( (string) ( $row['read_scopes'] ?? '' ) );
		$row['write_ids']     = self::decodeIds( (string) ( $row['write_scopes'] ?? '' ) );

		return $row;
	}

	/**
	 * @return int[]
	 */
	private static function decodeIds( string $json ): array {
		$decoded = json_decode( $json, true );

		return is_array( $decoded ) ? array_values( array_map( 'intval', $decoded ) ) : [];
	}

	/**
	 * Display state: pending rows past their expiry read as "expired".
	 *
	 * @param array<string, mixed> $row
	 */
	public static function displayStatus( array $row ): string {
		if ( $row['status'] === self::STATUS_PENDING && self::isExpired( $row ) ) {
			return 'expired';
		}

		return (string) $row['status'];
	}

	/**
	 * @param array<string, mixed> $row
	 */
	public static function isExpired( array $row ): bool {
		$ts = strtotime( (string) $row['expires'] . ' UTC' );

		return $ts === false || $ts <= time();
	}

	/**
	 * A key for several bots (#807)?
	 *
	 * @param array<string, mixed> $row
	 */
	public static function isShared( array $row ): bool {
		return (int) ( $row['max_uses'] ?? 1 ) > 1;
	}

	/**
	 * @param array<string, mixed> $row
	 */
	public static function usesLeft( array $row ): int {
		return max( 0, (int) ( $row['max_uses'] ?? 1 ) - (int) ( $row['uses'] ?? 0 ) );
	}

	/**
	 * The statement claimUse() runs, for a key and a moment. Public so a test
	 * can send exactly this SQL from a second connection (#807).
	 *
	 * status and spent_at come before uses and read the count as it was, so
	 * MySQL and SQLite agree on when the last use marks the key spent.
	 */
	public static function claimUseSql( int $id, string $now ): string {
		$table = self::table();

		return Db::prepare( "UPDATE {$table} SET status = IF(uses + 1 >= max_uses, %s, status), spent_at = IF(uses + 1 >= max_uses, %s, spent_at), uses = uses + 1 WHERE id = %d AND status = %s AND uses < max_uses AND expires > %s", [ self::STATUS_SPENT, $now, $id, self::STATUS_PENDING, $now ] ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Db::table().
	}

	/**
	 * Take one use of a shared key, atomically: true only when the key was
	 * pending, unexpired and had a use left. The last use marks it spent.
	 * The row lock this UPDATE takes holds until the caller's transaction
	 * ends, so concurrent redemptions queue up and each sees the count the
	 * one before it left; a rollback gives the use back.
	 */
	public static function claimUse( int $id ): bool {
		global $wpdb;

		$sql      = self::claimUseSql( $id, gmdate( 'Y-m-d H:i:s' ) );
		$affected = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- prepared above.

		return (int) $affected === 1;
	}

	/**
	 * The agents a shared key made, oldest first.
	 *
	 * @return int[] user ids
	 */
	public static function agentsMadeBy( int $id ): array {
		$ids = get_users( [
			'meta_key'   => self::META_REGISTRATION, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- small, admin-only list.
			'meta_value' => (string) $id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- small, admin-only list.
			'fields'     => 'ID',
			'orderby'    => 'ID',
			'order'      => 'ASC',
		] );

		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Atomically move pending -> claimed (the single-use gate). True only for
	 * the one caller that wins.
	 */
	public static function claim( int $id ): bool {
		global $wpdb;

		$table = self::table();
		$sql      = Db::prepare( "UPDATE {$table} SET status = %s WHERE id = %d AND status = %s AND expires > %s", [ self::STATUS_CLAIMED, $id, self::STATUS_PENDING, gmdate( 'Y-m-d H:i:s' ) ] ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Db::table().
		$affected = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- prepared above.

		return (int) $affected === 1;
	}

	/** Undo a claim after a failed registration. */
	public static function release( int $id ): void {
		self::transition( $id, self::STATUS_CLAIMED, self::STATUS_PENDING );
	}

	public static function markSpent( int $id, int $agentUserId ): bool {
		global $wpdb;

		$table = self::table();
		$sql      = Db::prepare( "UPDATE {$table} SET status = %s, agent_user_id = %d, spent_at = %s WHERE id = %d AND status = %s", [ self::STATUS_SPENT, $agentUserId, gmdate( 'Y-m-d H:i:s' ), $id, self::STATUS_CLAIMED ] ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Db::table().
		$affected = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- prepared above.

		return (int) $affected === 1;
	}

	/**
	 * Revoke a key that still has a use left. Spent keys cannot be revoked
	 * (revoke the agent instead); the agents a shared key already made stay.
	 */
	public static function revoke( int $id ): bool {
		return self::transition( $id, self::STATUS_PENDING, self::STATUS_REVOKED );
	}

	/**
	 * Revoke every key made for proxy agent $proxyId that nobody has used yet
	 * (#1188, the kill switch). Keys already spent stay as they are; the
	 * agents they made are the cascade's business. Returns how many.
	 */
	public static function revokePendingFor( int $proxyId ): int {
		global $wpdb;

		if ( $proxyId <= 0 || ! self::proxyColumnsPresent() ) {
			return 0;
		}

		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name from Db::table(), values prepared.
		$affected = $wpdb->query( Db::prepare( "UPDATE {$table} SET status = %s WHERE parent_id = %d AND status = %s", [ self::STATUS_REVOKED, $proxyId, self::STATUS_PENDING ] ) );

		return max( 0, (int) $affected );
	}

	private static function transition( int $id, string $from, string $to ): bool {
		global $wpdb;

		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name from Db::table(), values prepared.
		$affected = $wpdb->query( Db::prepare( "UPDATE {$table} SET status = %s WHERE id = %d AND status = %s", [ $to, $id, $from ] ) );

		return (int) $affected === 1;
	}

	/**
	 * Failed-attempt window for a key hash (transient; never stores the key).
	 *
	 * @return array{count:int, start:int}|null
	 */
	public static function failureState( string $keyHash ): ?array {
		$state = get_transient( self::failureKey( $keyHash ) );

		return is_array( $state ) && isset( $state['count'], $state['start'] )
			? [ 'count' => (int) $state['count'], 'start' => (int) $state['start'] ]
			: null;
	}

	public static function recordFailure( string $keyHash ): void {
		$next = RegistrationKey::afterFailure( self::failureState( $keyHash ), time() );
		set_transient( self::failureKey( $keyHash ), $next, RegistrationKey::FAILURE_WINDOW );
	}

	public static function isLocked( string $keyHash ): bool {
		return RegistrationKey::isLocked( self::failureState( $keyHash ), time() );
	}

	/**
	 * Unknown keys must not create a row each (storage-bloat DoS). They count
	 * in one of UNKNOWN_BUCKETS fixed transients, chosen by client address.
	 */
	public static function recordUnknownFailure(): void {
		$key  = self::unknownKey();
		$raw  = get_transient( $key );
		$cur  = is_array( $raw ) && isset( $raw['count'], $raw['start'] ) ? [ 'count' => (int) $raw['count'], 'start' => (int) $raw['start'] ] : null;
		$next = RegistrationKey::afterFailure( $cur, time() );
		set_transient( $key, $next, RegistrationKey::FAILURE_WINDOW );
	}

	public static function isUnknownLocked(): bool {
		$raw = get_transient( self::unknownKey() );
		$cur = is_array( $raw ) && isset( $raw['count'], $raw['start'] ) ? [ 'count' => (int) $raw['count'], 'start' => (int) $raw['start'] ] : null;

		return RegistrationKey::isLocked( $cur, time(), RegistrationKey::MAX_UNKNOWN_FAILURES );
	}

	private static function unknownKey(): string {
		$ip     = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- hashed into a bucket number, never output.
		$bucket = hexdec( substr( hash( 'sha256', $ip ), 0, 6 ) ) % RegistrationKey::UNKNOWN_BUCKETS;

		return 'ab_regfail_u' . $bucket;
	}

	private static function failureKey( string $keyHash ): string {
		return 'ab_regfail_' . substr( $keyHash, 0, 32 );
	}
}
