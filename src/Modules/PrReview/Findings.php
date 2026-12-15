<?php

declare(strict_types=1);

namespace AgentBrain\Modules\PrReview;

use AgentBrain\Core\Db;

/**
 * #1295: what reviewers found in a pull request, one row per finding.
 *
 * A finding belongs to a pull request (pr_ref, as TioDayLinks::ref() spells
 * the tracker's address: "git.example.com/team/project#12") and to a scope:
 * only someone who can read the scope sees it. When a second reviewer
 * reports the same thing (same pull request, scope and file, lines close
 * together, a claim in mostly the same words, or agrees_with naming it),
 * it is not a new row: the reviewer is added to the finding's agents and
 * its agreement (the number of different reviewers) goes up. The highest
 * severity anyone gave wins.
 *
 * Two tables: ab_pr_findings (the finding) and ab_pr_finding_agents (who
 * reported it, with the severity each gave).
 */
final class Findings {

	public const SEVERITIES = [ 'blocker', 'major', 'minor', 'nit' ];

	public const MAX_CLAIM = 2000;
	public const MAX_FILE  = 191;

	/** Lines this close count as the same place. */
	public const NEAR_LINES = 3;

	/** Share of words two claims must have in common to be the same claim. */
	public const SAME_CLAIM = 0.5;

	public const MAX_LIST = 200;

	private const RANK = [
		'blocker' => 4,
		'major'   => 3,
		'minor'   => 2,
		'nit'     => 1,
	];

	private const STOPWORDS = [ 'the', 'and', 'for', 'this', 'that', 'with', 'are', 'was', 'not', 'but', 'from', 'when', 'what', 'which', 'its', 'has', 'have', 'into', 'than', 'then', 'there', 'here', 'will', 'can', 'should', 'would', 'could', 'does', 'did', 'one', 'all', 'any', 'only', 'also', 'just', 'out', 'you', 'your' ];

	public static function table(): string {
		return Db::table( 'pr_findings' );
	}

	public static function agentsTable(): string {
		return Db::table( 'pr_finding_agents' );
	}

	/**
	 * The CREATE TABLE statements, for the module's migration.
	 *
	 * @return array<int, string>
	 */
	public static function schema( string $charsetCollate ): array {
		$findings = self::table();
		$agents   = self::agentsTable();

		return [
			"CREATE TABLE {$findings} (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				pr_ref VARCHAR(191) NOT NULL,
				scope_id BIGINT(20) UNSIGNED NOT NULL,
				file VARCHAR(191) NOT NULL DEFAULT '',
				line_start INT(11) UNSIGNED NOT NULL DEFAULT 0,
				line_end INT(11) UNSIGNED NOT NULL DEFAULT 0,
				severity VARCHAR(16) NOT NULL,
				claim TEXT NOT NULL,
				claim_words TEXT NOT NULL,
				agent_id BIGINT(20) UNSIGNED NOT NULL,
				agreement INT(11) UNSIGNED NOT NULL DEFAULT 1,
				created DATETIME NOT NULL,
				updated DATETIME NOT NULL,
				PRIMARY KEY  (id),
				KEY pr (pr_ref, scope_id),
				KEY file (file)
			) {$charsetCollate};",
			"CREATE TABLE {$agents} (
				finding_id BIGINT(20) UNSIGNED NOT NULL,
				agent_id BIGINT(20) UNSIGNED NOT NULL,
				severity VARCHAR(16) NOT NULL,
				created DATETIME NOT NULL,
				PRIMARY KEY  (finding_id, agent_id),
				KEY agent (agent_id)
			) {$charsetCollate};",
		];
	}

	/** A file path as findings keep it: forward slashes, no leading "./" or "/". */
	public static function file( string $file ): string {
		$file = str_replace( '\\', '/', trim( $file ) );
		$file = (string) preg_replace( '~^(\./|/)+~', '', $file );

		return mb_substr( $file, 0, self::MAX_FILE );
	}

	/**
	 * The words of a claim that say something, lower case, sorted, once each.
	 *
	 * @return array<int, string>
	 */
	public static function words( string $claim ): array {
		$parts = preg_split( '~[^\p{L}\p{N}_]+~u', mb_strtolower( $claim ) );
		$words = [];
		foreach ( is_array( $parts ) ? $parts : [] as $word ) {
			if ( mb_strlen( $word ) < 3 || in_array( $word, self::STOPWORDS, true ) ) {
				continue;
			}
			$words[ $word ] = true;
		}
		$words = array_keys( $words );
		sort( $words );

		return array_map( 'strval', $words );
	}

	/**
	 * Whether two claims say the same thing: the words they share are at
	 * least SAME_CLAIM of all their words (Jaccard).
	 *
	 * @param array<int, string> $a
	 * @param array<int, string> $b
	 */
	public static function sameClaim( array $a, array $b ): bool {
		if ( $a === [] || $b === [] ) {
			return $a === $b;
		}
		$shared = count( array_intersect( $a, $b ) );
		$all    = count( array_unique( array_merge( $a, $b ) ) );

		return $shared / $all >= self::SAME_CLAIM;
	}

	/**
	 * Whether two places in one file are the same place: both the whole
	 * file (line 0), or ranges that overlap or lie within NEAR_LINES.
	 */
	public static function samePlace( int $startA, int $endA, int $startB, int $endB ): bool {
		if ( $startA === 0 || $startB === 0 ) {
			return $startA === $startB;
		}
		$endA = max( $startA, $endA );
		$endB = max( $startB, $endB );

		return $startA <= $endB + self::NEAR_LINES && $startB <= $endA + self::NEAR_LINES;
	}

	public static function rank( string $severity ): int {
		return self::RANK[ $severity ] ?? 0;
	}

	/**
	 * Record a finding, or add $agentId to the same finding already there.
	 *
	 * @param array{pr_ref:string, scope_id:int, file:string, line_start:int, line_end:int, severity:string, claim:string} $finding
	 * @param array<int, int> $readScopes Where $agentId may read: agrees_with must name a finding there.
	 * @return array{finding_id:int, merged:bool, agreement:int, already:bool}|null Null when agrees_with names nothing $agentId may read in this pull request.
	 */
	public static function add( array $finding, int $agentId, array $readScopes, int $agreesWith = 0 ): ?array {
		global $wpdb;

		$words = self::words( $finding['claim'] );
		$same  = $agreesWith > 0 ? self::agreeable( $agreesWith, $finding['pr_ref'], $readScopes ) : self::match( $finding, $words );
		if ( $agreesWith > 0 && $same === null ) {
			return null;
		}
		$now = gmdate( 'Y-m-d H:i:s' );

		if ( $same !== null ) {
			$id      = (int) $same['id'];
			$already = self::reported( $id, $agentId );
			if ( ! $already ) {
				$wpdb->insert( self::agentsTable(), [ 'finding_id' => $id, 'agent_id' => $agentId, 'severity' => $finding['severity'], 'created' => $now ], [ '%d', '%d', '%s', '%s' ] );
			}
			$agreement = self::countAgents( $id );
			$severity  = self::rank( $finding['severity'] ) > self::rank( (string) $same['severity'] ) ? $finding['severity'] : (string) $same['severity'];
			$wpdb->update( self::table(), [ 'agreement' => $agreement, 'severity' => $severity, 'updated' => $now ], [ 'id' => $id ], [ '%d', '%s', '%s' ], [ '%d' ] );

			return [ 'finding_id' => $id, 'merged' => true, 'agreement' => $agreement, 'already' => $already ];
		}

		$ok = $wpdb->insert(
			self::table(),
			[
				'pr_ref'      => $finding['pr_ref'],
				'scope_id'    => $finding['scope_id'],
				'file'        => $finding['file'],
				'line_start'  => $finding['line_start'],
				'line_end'    => max( $finding['line_start'], $finding['line_end'] ),
				'severity'    => $finding['severity'],
				'claim'       => $finding['claim'],
				'claim_words' => implode( ' ', $words ),
				'agent_id'    => $agentId,
				'agreement'   => 1,
				'created'     => $now,
				'updated'     => $now,
			],
			[ '%s', '%d', '%s', '%d', '%d', '%s', '%s', '%s', '%d', '%d', '%s', '%s' ]
		);
		if ( $ok === false ) {
			return [ 'finding_id' => 0, 'merged' => false, 'agreement' => 0, 'already' => false ];
		}
		$id = (int) $wpdb->insert_id;
		$wpdb->insert( self::agentsTable(), [ 'finding_id' => $id, 'agent_id' => $agentId, 'severity' => $finding['severity'], 'created' => $now ], [ '%d', '%d', '%s', '%s' ] );

		return [ 'finding_id' => $id, 'merged' => false, 'agreement' => 1, 'already' => false ];
	}

	/**
	 * The findings of one pull request that $readScopes may see, the ones
	 * most reviewers agree on first, then by severity, file and line.
	 *
	 * @param array<int, int> $readScopes
	 * @return array<int, array<string, mixed>>
	 */
	public static function forPull( string $prRef, array $readScopes, string $file = '', int $limit = self::MAX_LIST ): array {
		$readScopes = self::ids( $readScopes );
		if ( $readScopes === [] ) {
			return [];
		}
		$in     = implode( ',', array_fill( 0, count( $readScopes ), '%d' ) );
		$table  = self::table();
		$params = array_merge( [ $prRef ], $readScopes );
		$where  = '';
		if ( $file !== '' ) {
			$where    = ' AND file = %s';
			$params[] = self::file( $file );
		}
		$params[] = max( 1, min( self::MAX_LIST, $limit ) );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point; $in is only %d placeholders.
		$rows = Db::getResults( "SELECT * FROM {$table} WHERE pr_ref = %s AND scope_id IN ({$in}){$where} ORDER BY agreement DESC, id ASC LIMIT %d", $params );
		// phpcs:enable

		return self::present( $rows );
	}

	/**
	 * Earlier findings on these files in other pull requests that
	 * $readScopes may see (the newest $limit), most agreed first.
	 *
	 * @param array<int, string> $files
	 * @param array<int, int>    $readScopes
	 * @return array<int, array<string, mixed>>
	 */
	public static function earlier( array $files, string $exceptPrRef, array $readScopes, int $limit = 20 ): array {
		$readScopes = self::ids( $readScopes );
		$files      = array_values( array_unique( array_filter( array_map( [ self::class, 'file' ], $files ) ) ) );
		if ( $readScopes === [] || $files === [] ) {
			return [];
		}
		$files  = array_slice( $files, 0, 150 );
		$in     = implode( ',', array_fill( 0, count( $readScopes ), '%d' ) );
		$fileIn = implode( ',', array_fill( 0, count( $files ), '%s' ) );
		$table  = self::table();
		$params = array_merge( $readScopes, $files, [ $exceptPrRef, max( 1, min( 50, $limit ) ) ] );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point; $in and $fileIn are only placeholders.
		$rows = Db::getResults( "SELECT * FROM {$table} WHERE scope_id IN ({$in}) AND file IN ({$fileIn}) AND pr_ref <> %s ORDER BY id DESC LIMIT %d", $params );
		// phpcs:enable

		return self::present( $rows );
	}

	/**
	 * Ids of findings whose claim or file mentions $subject (Forget).
	 *
	 * @return array<int, int>
	 */
	public static function mentioning( string $subject ): array {
		$subject = trim( $subject );
		if ( $subject === '' ) {
			return [];
		}
		global $wpdb;
		$like  = '%' . $wpdb->esc_like( $subject ) . '%';
		$table = self::table();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point.
		$rows = Db::getResults( "SELECT id FROM {$table} WHERE claim LIKE %s OR file LIKE %s", [ $like, $like ] );
		// phpcs:enable

		return array_map( static fn ( array $row ): int => (int) $row['id'], $rows );
	}

	/**
	 * Delete findings and who reported them.
	 *
	 * @param array<int, int> $ids
	 */
	public static function delete( array $ids ): int {
		$ids = self::ids( $ids );
		if ( $ids === [] ) {
			return 0;
		}
		global $wpdb;
		$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- Db::prepare() is the enforcement point; $in is only %d placeholders.
		$wpdb->query( Db::prepare( 'DELETE FROM ' . self::agentsTable() . " WHERE finding_id IN ({$in})", $ids ) );
		$deleted = $wpdb->query( Db::prepare( 'DELETE FROM ' . self::table() . " WHERE id IN ({$in})", $ids ) );
		// phpcs:enable

		return is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * The finding already in this pull request, scope and file that says
	 * the same thing at the same place, or null.
	 *
	 * @param array{pr_ref:string, scope_id:int, file:string, line_start:int, line_end:int, severity:string, claim:string} $finding
	 * @param array<int, string> $words
	 * @return array<string, mixed>|null
	 */
	private static function match( array $finding, array $words ): ?array {
		$table = self::table();
		$rows  = Db::getResults(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Db::table().
			"SELECT id, severity, line_start, line_end, claim_words FROM {$table} WHERE pr_ref = %s AND scope_id = %d AND file = %s ORDER BY id ASC LIMIT 500",
			[ $finding['pr_ref'], $finding['scope_id'], $finding['file'] ]
		);
		foreach ( $rows as $row ) {
			$theirs = (string) $row['claim_words'] === '' ? [] : explode( ' ', (string) $row['claim_words'] );
			if ( self::samePlace( $finding['line_start'], $finding['line_end'], (int) $row['line_start'], (int) $row['line_end'] ) && self::sameClaim( $words, $theirs ) ) {
				return $row;
			}
		}

		return null;
	}

	/**
	 * Finding $id when it is in this pull request and a scope in $readScopes.
	 *
	 * @param array<int, int> $readScopes
	 * @return array<string, mixed>|null
	 */
	private static function agreeable( int $id, string $prRef, array $readScopes ): ?array {
		$table = self::table();
		$rows  = Db::getResults(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Db::table().
			"SELECT id, severity, scope_id FROM {$table} WHERE id = %d AND pr_ref = %s",
			[ $id, $prRef ]
		);
		$row = $rows[0] ?? null;

		return $row !== null && in_array( (int) $row['scope_id'], self::ids( $readScopes ), true ) ? $row : null;
	}

	private static function reported( int $id, int $agentId ): bool {
		$table = self::agentsTable();
		$rows  = Db::getResults(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Db::table().
			"SELECT agent_id FROM {$table} WHERE finding_id = %d AND agent_id = %d",
			[ $id, $agentId ]
		);

		return $rows !== [];
	}

	private static function countAgents( int $id ): int {
		$table = self::agentsTable();
		$rows  = Db::getResults(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Db::table().
			"SELECT COUNT(*) AS n FROM {$table} WHERE finding_id = %d",
			[ $id ]
		);

		return max( 1, (int) ( $rows[0]['n'] ?? 1 ) );
	}

	/**
	 * Rows as tools give them, with who reported each.
	 *
	 * @param array<int, array<string, mixed>> $rows
	 * @return array<int, array<string, mixed>>
	 */
	private static function present( array $rows ): array {
		if ( $rows === [] ) {
			return [];
		}
		$ids   = array_map( static fn ( array $row ): int => (int) $row['id'], $rows );
		$in    = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$table = self::agentsTable();
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point; $in is only %d placeholders.
		$agents = Db::getResults( "SELECT finding_id, agent_id, severity FROM {$table} WHERE finding_id IN ({$in}) ORDER BY created ASC, agent_id ASC", $ids );
		// phpcs:enable
		$by = [];
		foreach ( $agents as $agent ) {
			$by[ (int) $agent['finding_id'] ][] = [ 'agent_id' => (int) $agent['agent_id'], 'severity' => (string) $agent['severity'] ];
		}

		$out = [];
		foreach ( $rows as $row ) {
			$id    = (int) $row['id'];
			$out[] = [
				'finding_id' => $id,
				'pr_ref'     => (string) $row['pr_ref'],
				'scope_id'   => (int) $row['scope_id'],
				'file'       => (string) $row['file'],
				'line_start' => (int) $row['line_start'],
				'line_end'   => (int) $row['line_end'],
				'severity'   => (string) $row['severity'],
				'claim'      => (string) $row['claim'],
				'agreement'  => (int) $row['agreement'],
				'agents'     => $by[ $id ] ?? [],
				'created'    => (string) $row['created'],
			];
		}
		usort(
			$out,
			static function ( array $a, array $b ): int {
				return [ $b['agreement'], self::rank( $b['severity'] ), $a['file'], $a['line_start'], $a['finding_id'] ]
					<=> [ $a['agreement'], self::rank( $a['severity'] ), $b['file'], $b['line_start'], $b['finding_id'] ];
			}
		);

		return $out;
	}

	/**
	 * @param array<int, mixed> $ids
	 * @return array<int, int>
	 */
	private static function ids( array $ids ): array {
		return array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn ( int $id ): bool => $id > 0 ) ) );
	}
}
