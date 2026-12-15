<?php

declare(strict_types=1);

namespace AgentBrain\Modules\OAuth;

use AgentBrain\Core\Db;

/**
 * Persistence for OAuth authorization codes and access/refresh tokens
 * (ID-5). Every secret (code, access token, refresh token) is stored ONLY
 * as its sha256 hash - the plaintext value is returned to the caller once,
 * at issuance, and never persisted or logged.
 *
 * Refresh rotation: each refresh token belongs to a "family" (a random id
 * shared by every token descended from one authorization). Using a token
 * marks it rotated and issues a new one in the same family. Presenting an
 * already-rotated (or already-revoked) refresh token revokes the entire
 * family - a strong signal that a refresh token was stolen and replayed.
 */
final class TokenStore {

	public const CODE_TTL_SECONDS = 60;
	public const ACCESS_TOKEN_TTL_SECONDS = 3600; // 1h
	/**
	 * 30 days from the LAST refresh, not from authorization: issueTokenPair()
	 * always stamps `expires` relative to now, and rotateRefreshToken()
	 * issues the next pair through issueTokenPair() — so every refresh
	 * (every use of the connection) slides the window and an actively used
	 * connector never expires (#225). Only a connection unused for 30 days
	 * actually expires. OAuth\Connections warns from 7 days before expiry.
	 */
	public const REFRESH_TOKEN_TTL_SECONDS = 30 * DAY_IN_SECONDS; // 30d, sliding

	/** Daily cron (scheduled by the OAuth module) that runs pruneStale(). */
	public const PRUNE_HOOK = 'ab_oauth_token_prune';

	/** Rows that are expired, used, rotated or revoked are kept this long, then deleted (#1244). */
	public const RETENTION_SECONDS = 30 * DAY_IN_SECONDS;

	public static function codesTable(): string {
		return Db::table('oauth_codes');
	}

	public static function tokensTable(): string {
		return Db::table('oauth_tokens');
	}

	/**
	 * Issues a one-time authorization code bound to user, client, redirect
	 * URI and PKCE challenge. Returns the plaintext code, or an error when
	 * the code was not stored (it would not exchange).
	 *
	 * @return string|\WP_Error
	 */
	public static function issueCode(
		int $userId,
		string $clientId,
		string $redirectUri,
		string $codeChallenge,
		string $scope,
		int $authorizedBy = 0,
		string $resource = ''
	): string|\WP_Error {
		global $wpdb;

		// #1189: a proxy and a proxy's child never hold the delegate scope.
		$scope = DelegatedAuthority::scopeFor($userId, $scope);

		$code     = self::randomToken();
		$codeHash = hash('sha256', $code);
		$now      = current_time('mysql', true);
		$expires  = gmdate('Y-m-d H:i:s', time() + self::CODE_TTL_SECONDS);

		$stored = $wpdb->insert(
			self::codesTable(),
			[
				'code_hash'      => $codeHash,
				'user_id'        => $userId,
				'client_id'      => $clientId,
				'redirect_uri'   => $redirectUri,
				'code_challenge' => $codeChallenge,
				'scope'          => $scope,
				'used'           => 0,
				'created'        => $now,
				'expires'        => $expires,
				'authorized_by'  => max(0, $authorizedBy),
				'resource'       => $resource,
			],
			['%s', '%d', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%d', '%s']
		);

		if ($stored === false || (int) $stored < 1) {
			return self::notStored('authorization code');
		}

		self::rememberClient($clientId);

		return $code;
	}

	/**
	 * Validates a one-time code against the exchange request, then
	 * atomically consumes it. Every check that can fail for a wrong request
	 * (expiry, client_id, redirect_uri, PKCE verifier) runs BEFORE the code
	 * is burned, so a holder of the code with the wrong client_id cannot make
	 * the legitimate exchange fail (#1247).
	 *
	 * The consuming UPDATE is guarded by used=0, so two concurrent exchanges
	 * of one code never both succeed. The winner stamps the grant's
	 * family_id on the code row; a later, otherwise valid presentation of the
	 * same code is a reuse and revokes that family (RFC 6749 section 4.1.2).
	 * A reuse with the wrong client_id, redirect_uri or verifier revokes
	 * nothing: only someone who could have made the first exchange can.
	 *
	 * @return array{user_id:int, client_id:string, redirect_uri:string, code_challenge:string, scope:string, authorized_by:int, family_id:string, resource:string}|\WP_Error
	 */
	public static function consumeCode(string $code, string $clientId, string $redirectUri, string $codeVerifier) {
		global $wpdb;

		$codeHash = hash('sha256', $code);
		$table    = self::codesTable();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point.
		$row = $wpdb->get_row(
			Db::prepare("SELECT * FROM {$table} WHERE code_hash = %s", [$codeHash]),
			ARRAY_A
		);
		// phpcs:enable

		if (! is_array($row)) {
			return new \WP_Error('ab_oauth_invalid_grant', 'Authorization code is invalid.', ['status' => 400]);
		}

		if (! hash_equals((string) $row['client_id'], $clientId)) {
			return new \WP_Error('ab_oauth_invalid_grant', 'client_id does not match the authorization code.', ['status' => 400]);
		}

		if (! hash_equals((string) $row['redirect_uri'], $redirectUri)) {
			return new \WP_Error('ab_oauth_invalid_grant', 'redirect_uri does not match the authorization code.', ['status' => 400]);
		}

		if (! Pkce::verify($codeVerifier, (string) $row['code_challenge'])) {
			return new \WP_Error('invalid_grant', 'PKCE verification failed.', ['status' => 400, 'pkce' => true]);
		}

		if ((int) $row['used'] !== 1 && strtotime((string) $row['expires'] . ' UTC') < time()) {
			return new \WP_Error('ab_oauth_invalid_grant', 'Authorization code has expired.', ['status' => 400]);
		}

		$familyId = wp_generate_uuid4();
		$updated  = $wpdb->update(
			$table,
			['used' => 1, 'family_id' => $familyId],
			['code_hash' => $codeHash, 'used' => 0],
			['%d', '%s'],
			['%s', '%d']
		);

		if ((int) $updated !== 1) {
			// Already used: a reuse attempt. Revoke what the first exchange issued.
			$issued = (string) ($wpdb->get_var(Db::prepare("SELECT family_id FROM {$table} WHERE code_hash = %s", [$codeHash])) ?? ''); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point.
			if ($issued !== '') {
				self::revokeFamily($issued);
			}

			return new \WP_Error('ab_oauth_code_reused', 'Authorization code has already been used.', ['status' => 400]);
		}

		return [
			'user_id'        => (int) $row['user_id'],
			'client_id'      => (string) $row['client_id'],
			'redirect_uri'   => (string) $row['redirect_uri'],
			'code_challenge' => (string) $row['code_challenge'],
			'scope'          => (string) $row['scope'],
			'authorized_by'  => (int) ($row['authorized_by'] ?? 0),
			'family_id'      => $familyId,
			'resource'       => (string) ($row['resource'] ?? ''),
		];
	}

	/**
	 * Stores and returns a new access and refresh token. A token that was
	 * not stored is never handed out: if either insert fails, the other is
	 * removed and an error is returned (#183).
	 *
	 * @return array{access_token:string, refresh_token:string, token_type:string, expires_in:int, scope:string}|\WP_Error
	 */
	public static function issueTokenPair(int $userId, string $clientId, string $scope, ?string $familyId = null, int $authorizedBy = 0, string $resource = ''): array|\WP_Error {
		global $wpdb;

		// #1189: also on a refresh, so a grant made before the agent was adopted
		// as a child (or given a policy) ends with its next token.
		$scope    = DelegatedAuthority::scopeFor($userId, $scope);
		$familyId = $familyId ?? wp_generate_uuid4();
		$now      = current_time('mysql', true);

		$access  = self::randomToken();
		$refresh = self::randomToken();

		$storedAccess = $wpdb->insert(
			self::tokensTable(),
			[
				'token_hash' => hash('sha256', $access),
				'token_type' => 'access',
				'user_id'    => $userId,
				'client_id'  => $clientId,
				'scope'      => $scope,
				'family_id'  => $familyId,
				'rotated'    => 0,
				'revoked'    => 0,
				'created'       => $now,
				'expires'       => gmdate('Y-m-d H:i:s', time() + self::ACCESS_TOKEN_TTL_SECONDS),
				'authorized_by' => max(0, $authorizedBy),
				'resource'      => $resource,
			],
			['%s', '%s', '%d', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%d', '%s']
		);

		$storedRefresh = $wpdb->insert(
			self::tokensTable(),
			[
				'token_hash' => hash('sha256', $refresh),
				'token_type' => 'refresh',
				'user_id'    => $userId,
				'client_id'  => $clientId,
				'scope'      => $scope,
				'family_id'  => $familyId,
				'rotated'    => 0,
				'revoked'    => 0,
				'created'       => $now,
				'expires'       => gmdate('Y-m-d H:i:s', time() + self::REFRESH_TOKEN_TTL_SECONDS),
				'authorized_by' => max(0, $authorizedBy),
				'resource'      => $resource,
			],
			['%s', '%s', '%d', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%d', '%s']
		);

		if ($storedAccess === false || (int) $storedAccess < 1 || $storedRefresh === false || (int) $storedRefresh < 1) {
			$wpdb->delete(self::tokensTable(), ['token_hash' => hash('sha256', $access)], ['%s']);
			$wpdb->delete(self::tokensTable(), ['token_hash' => hash('sha256', $refresh)], ['%s']);

			return self::notStored('token');
		}

		self::rememberClient($clientId);

		return [
			'access_token'  => $access,
			'refresh_token' => $refresh,
			'token_type'    => 'Bearer',
			'expires_in'    => self::ACCESS_TOKEN_TTL_SECONDS,
			'scope'         => $scope,
		];
	}

	/**
	 * Exchanges a refresh token for a new access+refresh pair, rotating the
	 * refresh token. Reuse of an already-rotated or already-revoked refresh
	 * token revokes the whole family and fails closed.
	 *
	 * Sliding expiry (#225): the new pair's refresh token lives
	 * REFRESH_TOKEN_TTL_SECONDS from THIS exchange, so the window slides on
	 * every use; a connector the person actively uses never ages out.
	 *
	 * @return array{access_token:string, refresh_token:string, token_type:string, expires_in:int, scope:string}|\WP_Error
	 */
	public static function rotateRefreshToken(string $refreshToken, string $clientId) {
		global $wpdb;

		$table     = self::tokensTable();
		$tokenHash = hash('sha256', $refreshToken);

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point.
		$row = $wpdb->get_row(
			Db::prepare(
				"SELECT * FROM {$table} WHERE token_hash = %s AND token_type = 'refresh'",
				[$tokenHash]
			),
			ARRAY_A
		);
		// phpcs:enable

		if (! is_array($row)) {
			return new \WP_Error('ab_oauth_invalid_grant', 'Refresh token is invalid.', ['status' => 400]);
		}

		if (! hash_equals((string) $row['client_id'], $clientId)) {
			return new \WP_Error('ab_oauth_invalid_grant', 'client_id does not match the refresh token.', ['status' => 400]);
		}

		if (! self::userExists((int) $row['user_id'])) {
			// #1244: the person is gone; the grant must not mint new tokens.
			self::revokeFamily((string) $row['family_id']);

			return new \WP_Error('ab_oauth_invalid_grant', 'Refresh token is invalid.', ['status' => 400]);
		}

		if ((int) $row['revoked'] === 1 || (int) $row['rotated'] === 1) {
			// Reuse of a rotated/revoked refresh token: revoke the family.
			self::revokeFamily((string) $row['family_id']);

			return new \WP_Error('ab_oauth_refresh_reuse', 'Refresh token reuse detected; all tokens for this grant were revoked.', ['status' => 400]);
		}

		if (strtotime((string) $row['expires'] . ' UTC') < time()) {
			return new \WP_Error('ab_oauth_invalid_grant', 'Refresh token has expired.', ['status' => 400]);
		}

		// Atomically claim this refresh token for rotation (guards concurrent replay).
		$claimed = $wpdb->update(
			$table,
			['rotated' => 1],
			['token_hash' => $tokenHash, 'rotated' => 0],
			['%d'],
			['%s', '%d']
		);

		if ((int) $claimed !== 1) {
			self::revokeFamily((string) $row['family_id']);

			return new \WP_Error('ab_oauth_refresh_reuse', 'Refresh token reuse detected; all tokens for this grant were revoked.', ['status' => 400]);
		}

		return self::issueTokenPair((int) $row['user_id'], (string) $row['client_id'], (string) $row['scope'], (string) $row['family_id'], (int) ($row['authorized_by'] ?? 0), (string) ($row['resource'] ?? ''));
	}

	public static function revokeFamily(string $familyId): void {
		global $wpdb;

		$wpdb->update(
			self::tokensTable(),
			['revoked' => 1],
			['family_id' => $familyId],
			['%d'],
			['%s']
		);
	}

	/**
	 * #1244: revokes every token family of a user (deleted_user hook).
	 */
	public static function revokeAllForUser(int $userId): int {
		global $wpdb;

		return (int) $wpdb->update(self::tokensTable(), ['revoked' => 1], ['user_id' => $userId], ['%d'], ['%d']);
	}

	/**
	 * #1244: deletes codes and tokens past the retention window: expired
	 * rows (by `expires`), and used, rotated or revoked rows (by `created`),
	 * each older than RETENTION_SECONDS. Returns the number of rows removed.
	 *
	 * #1463: every client_id that lost a row is also forgotten by the
	 * remembered-client memo, matched byte for byte (the ids are collected
	 * without DISTINCT or GROUP BY, which fold look-alike ids, and made unique
	 * in PHP). The memo is only a cache: a client that still has newer rows is
	 * confirmed again by its next request. A row that turns revoked between the
	 * SELECT and the DELETE can be deleted with its memo left; the memo lapses
	 * within a day.
	 */
	public static function pruneStale(): int {
		global $wpdb;

		$cutoff  = gmdate('Y-m-d H:i:s', time() - self::RETENTION_SECONDS);
		$removed = 0;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point.
		$staleIds = array_merge(
			(array) $wpdb->get_col(
				Db::prepare(
					'SELECT client_id FROM ' . self::tokensTable() . ' WHERE expires < %s OR ((rotated = 1 OR revoked = 1) AND created < %s)',
					[$cutoff, $cutoff]
				)
			),
			(array) $wpdb->get_col(
				Db::prepare(
					'SELECT client_id FROM ' . self::codesTable() . ' WHERE expires < %s OR (used = 1 AND created < %s)',
					[$cutoff, $cutoff]
				)
			)
		);

		$tokens = $wpdb->query(
			Db::prepare(
				'DELETE FROM ' . self::tokensTable() . ' WHERE expires < %s OR ((rotated = 1 OR revoked = 1) AND created < %s)',
				[$cutoff, $cutoff]
			)
		);
		$codes = $wpdb->query(
			Db::prepare(
				'DELETE FROM ' . self::codesTable() . ' WHERE expires < %s OR (used = 1 AND created < %s)',
				[$cutoff, $cutoff]
			)
		);
		// phpcs:enable

		foreach (array_unique(array_map('strval', $staleIds)) as $clientId) {
			self::forgetClient($clientId);
		}

		$removed += is_numeric($tokens) ? (int) $tokens : 0;
		$removed += is_numeric($codes) ? (int) $codes : 0;

		return $removed;
	}

	private static function userExists(int $userId): bool {
		return $userId > 0 && get_userdata($userId) instanceof \WP_User;
	}

	/**
	 * @return array{user_id:int, client_id:string, scope:string, authorized_by:int, family_id:string, resource:string}|null
	 */
	public static function findValidAccessToken(string $accessToken): ?array {
		global $wpdb;

		$table = self::tokensTable();
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point.
		$row   = $wpdb->get_row(
			Db::prepare(
				"SELECT user_id, client_id, scope, revoked, expires, authorized_by, family_id, resource FROM {$table} WHERE token_hash = %s AND token_type = 'access'",
				[hash('sha256', $accessToken)]
			),
			ARRAY_A
		);
		// phpcs:enable

		if (! is_array($row)) {
			return null;
		}

		if ((int) $row['revoked'] === 1) {
			return null;
		}

		if (strtotime((string) $row['expires'] . ' UTC') < time()) {
			return null;
		}

		return [
			'user_id'       => (int) $row['user_id'],
			'client_id'     => (string) $row['client_id'],
			'scope'         => (string) $row['scope'],
			'authorized_by' => (int) ($row['authorized_by'] ?? 0),
			'family_id'     => (string) ($row['family_id'] ?? ''),
			'resource'      => (string) ($row['resource'] ?? ''),
		];
	}

	/**
	 * Revokes a token (access or refresh) by its plaintext value, and with
	 * it the whole grant: every token of its family (#1189). Revoking only
	 * the access token used to leave the refresh token alive, so the client
	 * could mint a new access token. Returns true only if a row existed.
	 */
	/** The client a token (access or refresh) was issued to, or null when unknown. */
	public static function clientIdForToken(string $token): ?string {
		global $wpdb;

		$row = $wpdb->get_row($wpdb->prepare('SELECT client_id FROM ' . self::tokensTable() . ' WHERE token_hash = %s', hash('sha256', $token)), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from this class.

		return is_array($row) ? (string) ($row['client_id'] ?? '') : null;
	}

	public static function revokeToken(string $token): bool {
		global $wpdb;

		$hash = hash('sha256', $token);
		$row  = $wpdb->get_row($wpdb->prepare('SELECT family_id FROM ' . self::tokensTable() . ' WHERE token_hash = %s', $hash), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from this class.
		if (! is_array($row)) {
			return false;
		}

		$family = (string) ($row['family_id'] ?? '');
		if ($family !== '') {
			self::revokeFamily($family);

			return true;
		}

		return (int) $wpdb->update(self::tokensTable(), ['revoked' => 1], ['token_hash' => $hash], ['%d'], ['%s']) === 1;
	}

	/**
	 * Distinct, still-relevant (unrevoked) grants for a user, one row per
	 * client_id/family_id, for the wp-admin profile UI.
	 *
	 * @return array<int, array{family_id:string, client_id:string, scope:string, created:string, expires:string}>
	 */
	public static function grantsForUser(int $userId): array {
		global $wpdb;

		$table = self::tokensTable();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point.
		$rows = $wpdb->get_results(
			Db::prepare(
				"SELECT family_id, client_id, scope, MIN(created) AS created, MAX(expires) AS expires
				 FROM {$table}
				 WHERE user_id = %d AND revoked = 0 AND token_type = 'refresh'
				 GROUP BY family_id, client_id, scope
				 ORDER BY MIN(created) DESC",
				[$userId]
			),
			ARRAY_A
		);
		// phpcs:enable

		return is_array($rows) ? $rows : [];
	}

	/**
	 * #629: unrevoked connections (one row per token family) that a person
	 * authorized for one of their agents ("Connect this AI as"), which
	 * carry the delegated-authority scope. Their tokens belong to the agent,
	 * so grantsForUser() of the person does not list them.
	 *
	 * @return array<int, array{family_id:string, user_id:int, client_id:string, scope:string, created:string, expires:string}>
	 */
	public static function delegatedGrantsAuthorizedBy(int $personId): array {
		global $wpdb;

		$table = self::tokensTable();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point.
		$rows = $wpdb->get_results(
			Db::prepare(
				"SELECT family_id, user_id, client_id, scope, MIN(created) AS created, MAX(expires) AS expires
				 FROM {$table}
				 WHERE authorized_by = %d AND user_id <> %d AND revoked = 0 AND token_type = 'refresh'
				 GROUP BY family_id, user_id, client_id, scope
				 ORDER BY MIN(created) DESC",
				[$personId, $personId]
			),
			ARRAY_A
		);
		// phpcs:enable

		if (! is_array($rows)) {
			return [];
		}

		// #1441: every agent connection the person authorized, limited or not
		// (the profile shows which, with Limit or Remove limit).
		return array_values($rows);
	}

	/**
	 * #1441: adds one scope word to every token of a family that belongs to
	 * $personId (their own connection, or an agent connection they
	 * authorized). Returns true when a row changed.
	 */
	public static function addScopeForFamily(int $personId, string $familyId, string $word): bool {
		global $wpdb;

		$table = self::tokensTable();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point.
		$rows = $wpdb->get_results(
			Db::prepare(
				"SELECT id, scope FROM {$table} WHERE family_id = %s AND (user_id = %d OR authorized_by = %d)",
				[$familyId, $personId, $personId]
			),
			ARRAY_A
		);
		// phpcs:enable

		$changed = false;
		foreach (is_array($rows) ? $rows : [] as $row) {
			$parts = preg_split('/\s+/', trim((string) $row['scope'])) ?: [];
			if (in_array($word, $parts, true)) {
				continue;
			}

			$updated = $wpdb->update($table, ['scope' => trim(implode(' ', array_filter($parts, static fn (string $part): bool => $part !== '')) . ' ' . $word)], ['id' => (int) $row['id']], ['%s'], ['%d']);
			$changed = $changed || (int) $updated > 0;
		}

		return $changed;
	}

	/**
	 * #629: removes one scope word from every token of a family that
	 * belongs to $personId: their own connection, or an agent connection
	 * they authorized. Access and refresh tokens alike, so the next request
	 * and every later refresh no longer carry it. Returns true when a row
	 * changed.
	 */
	public static function dropScopeForFamily(int $personId, string $familyId, string $word): bool {
		global $wpdb;

		$table = self::tokensTable();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point.
		$rows = $wpdb->get_results(
			Db::prepare(
				"SELECT id, scope FROM {$table} WHERE family_id = %s AND (user_id = %d OR authorized_by = %d)",
				[$familyId, $personId, $personId]
			),
			ARRAY_A
		);
		// phpcs:enable

		$changed = false;
		foreach (is_array($rows) ? $rows : [] as $row) {
			$parts = preg_split('/\s+/', trim((string) $row['scope'])) ?: [];
			if (! in_array($word, $parts, true)) {
				continue;
			}

			$scope   = implode(' ', array_filter($parts, static fn (string $part): bool => $part !== '' && $part !== $word));
			$updated = $wpdb->update($table, ['scope' => $scope], ['id' => (int) $row['id']], ['%s'], ['%d']);
			$changed = $changed || (int) $updated > 0;
		}

		return $changed;
	}

	public static function revokeGrantForUser(int $userId, string $familyId): bool {
		global $wpdb;

		$table = self::tokensTable();

		// Ownership-scoped: only ever revokes rows that belong to $userId,
		// even if a caller somehow supplied a family_id belonging to someone else.
		$updated = $wpdb->update(
			$table,
			['revoked' => 1],
			['family_id' => $familyId, 'user_id' => $userId],
			['%d'],
			['%s', '%d']
		);

		return (int) $updated > 0;
	}

	/**
	 * @return array<int, array{family_id:string, user_id:int, client_id:string, scope:string, created:string}>
	 */
	public static function grantsForClient(string $clientId): array {
		global $wpdb;

		$table = self::tokensTable();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point.
		$rows = $wpdb->get_results(
			Db::prepare(
				"SELECT family_id, user_id, client_id, scope, MIN(created) AS created
				 FROM {$table}
				 WHERE client_id = %s AND revoked = 0 AND token_type = 'refresh'
				 GROUP BY family_id, user_id, client_id, scope
				 ORDER BY MIN(created) DESC",
				[$clientId]
			),
			ARRAY_A
		);
		// phpcs:enable

		// WHERE and GROUP BY fold look-alike ids, so a row of another id is
		// dropped here (#1467). Two look-alike rows could only merge if they
		// shared family_id, user_id and scope; family_id is a UUID, so that
		// cannot happen in practice and is not handled.
		return array_values(array_filter(
			is_array($rows) ? $rows : [],
			static fn ($row): bool => is_array($row) && hash_equals((string) $row['client_id'], $clientId)
		));
	}

	/**
	 * Whether a code or token was ever stored for exactly this client_id
	 * (byte-for-byte: BINARY defeats the column collation, which would fold
	 * case, accents and trailing spaces). Used by the token endpoint's
	 * limiter to tell a client the brain knows from a made-up id (#1387).
	 */
	public static function hasRecordsForClient(string $clientId): bool {
		global $wpdb;

		foreach ([self::tokensTable(), self::codesTable()] as $table) {
			// Not verified on the SQLite drop-in; see #1467 item 4.
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point.
			$found = $wpdb->get_var(Db::prepare("SELECT 1 FROM {$table} WHERE client_id = BINARY %s LIMIT 1", [$clientId]));
			// phpcs:enable

			if ($found !== null) {
				return true;
			}
		}

		return false;
	}

	private static function clientMemoKey(string $clientId): string {
		return 'ab_oauth_client_known_' . hash('sha256', $clientId);
	}

	/**
	 * Whether this exact client_id was confirmed as known recently (a transient read).
	 *
	 * Without a persistent object cache the memo is stored in wp_options and
	 * read back as the string '1', so the value is compared as an int (#1402).
	 */
	public static function isClientRemembered(string $clientId): bool {
		return (int) get_transient(self::clientMemoKey($clientId)) === 1;
	}

	/** Forget a remembered client_id (it was revoked or deleted). */
	public static function forgetClient(string $clientId): void {
		delete_transient(self::clientMemoKey($clientId));
	}

	/** Remember a confirmed client_id; called only for ids that really have records. */
	public static function rememberClient(string $clientId): void {
		set_transient(self::clientMemoKey($clientId), 1, DAY_IN_SECONDS);
	}

	/**
	 * Distinct active (unrevoked) clients across every user, for the
	 * curator-facing "revoke per client" admin page.
	 *
	 * The client_id column folds case, accents and trailing spaces, so the
	 * database cannot group by it: GROUP BY or DISTINCT on it would merge
	 * look-alike ids into one row, and a revoke of the id shown (matched byte
	 * for byte since #1463) would then miss the other (#1467). The query
	 * returns one row per live refresh token and the grouping is done here, on
	 * the exact id, the same on MySQL and the SQLite drop-in. Cost: one row
	 * per live refresh token instead of one per client; only unrevoked refresh
	 * rows are read, and pruneStale() deletes old rows after RETENTION_SECONDS.
	 *
	 * @return array<int, array{client_id:string, grants:int}>
	 */
	public static function activeClients(): array {
		global $wpdb;

		$table = self::tokensTable();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only, no caller-controlled values.
		$rows = $wpdb->get_results(
			"SELECT client_id, family_id
			 FROM {$table}
			 WHERE revoked = 0 AND token_type = 'refresh'",
			ARRAY_A
		);
		// phpcs:enable

		// Keys are prefixed so a numeric-looking id stays a string, and the
		// family ids are a set per exact client id.
		$families = [];
		$ids      = [];
		foreach (is_array($rows) ? $rows : [] as $row) {
			$id                                   = (string) $row['client_id'];
			$ids['i' . $id]                       = $id;
			$families['i' . $id][(string) $row['family_id']] = true;
		}

		$clients = [];
		foreach ($ids as $key => $id) {
			$clients[] = ['client_id' => $id, 'grants' => count($families[$key])];
		}

		usort($clients, static fn (array $a, array $b): int => strcmp($a['client_id'], $b['client_id']));

		return $clients;
	}

	/**
	 * Revokes every live token of exactly this client_id and returns the
	 * number of rows changed (#1463).
	 *
	 * The client_id column folds case, accents and trailing spaces, so the
	 * query only finds candidates and the id is compared byte for byte in PHP
	 * (the same on MySQL and the SQLite drop-in); the update goes by primary
	 * key. A look-alike id is a different client and is left alone. Rows stored
	 * under a look-alike dcr_ id before 1.11.5 (#1404) are therefore no longer
	 * revoked with the real client; they end when they expire or when the grant
	 * is revoked (see changelog.d/oauth-exact-client-ids.md). The tokens table
	 * has no client_id index, so the candidate query scans, as the old UPDATE did.
	 */
	public static function revokeAllForClient(string $clientId): int {
		global $wpdb;

		self::forgetClient($clientId);

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point.
		$rows = $wpdb->get_results(
			Db::prepare('SELECT id, client_id FROM ' . self::tokensTable() . ' WHERE client_id = %s AND revoked = 0', [$clientId]),
			ARRAY_A
		);
		// phpcs:enable

		$ids = [];
		foreach (is_array($rows) ? $rows : [] as $row) {
			if (hash_equals((string) $row['client_id'], $clientId)) {
				$ids[] = (int) $row['id'];
			}
		}

		$updated = 0;
		foreach (array_chunk($ids, 500) as $chunk) {
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point.
			$changed = $wpdb->query(
				Db::prepare(
					'UPDATE ' . self::tokensTable() . ' SET revoked = 1 WHERE revoked = 0 AND id IN (' . implode(',', array_fill(0, count($chunk), '%d')) . ')',
					$chunk
				)
			);
			// phpcs:enable

			$updated += is_numeric($changed) ? (int) $changed : 0;
		}

		return $updated;
	}

	private static function notStored(string $what): \WP_Error {
		return new \WP_Error('ab_oauth_server_error', sprintf('The %s could not be stored; try again.', $what), ['status' => 500]);
	}

	private static function randomToken(): string {
		return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
	}
}
