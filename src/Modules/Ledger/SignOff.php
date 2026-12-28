<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Ledger;

use AgentBrain\Core\Db;

/**
 * #1264: a person signs off their own ledger entries with a passkey.
 *
 * The person picks entries they made, or that an agent made on their
 * behalf. The passkey signs one challenge for all of them:
 *
 *   challenge = SHA-256("tomatio-ledger-signoff-v1" 0x00 || root)
 *
 * where root is the raw Merkle root (RFC 6962, as Merkle::root) of the
 * chosen entries' leaf hashes in id order. What the passkey signs is
 * authenticator_data || SHA-256(client_data_json), and client_data_json
 * holds that challenge, so the signature ties the person's key to exactly
 * those entries. The sign-off is itself a ledger entry (kind "signoff",
 * event "ledger.signoff"), sealed and timestamped like every other, with
 * everything an outside verifier needs in its data:
 *
 *   {entries, leaves, root, challenge, credential_id, alg, public_key,
 *    authenticator_data, client_data_json, signature, user_id}
 *
 * Evidence reads that shape; keep it.
 */
final class SignOff {

	public const DOMAIN = "tomatio-ledger-signoff-v1\x00";

	public const KIND = 'signoff';

	public const EVENT = 'ledger.signoff';

	/** Most entries one sign-off covers. */
	public const MAX_ENTRIES = 500;

	/**
	 * Pure: the Merkle root of $leafHashes (hex, id order) and the challenge
	 * the passkey signs (raw bytes).
	 *
	 * @param array<int, string> $leafHashes
	 * @return array{root:string, challenge:string}
	 */
	public static function challenge(array $leafHashes): array {
		$root = Merkle::root($leafHashes);

		return ['root' => $root, 'challenge' => hash('sha256', self::DOMAIN . hex2bin($root), true)];
	}

	/**
	 * The entries $userId may sign, in id order. Refuses the whole set when
	 * any id is missing, is not theirs, or is a sign-off itself.
	 *
	 * @param array<int, mixed> $ids
	 * @return array<int, array{id:int, leaf_hash:string}>
	 */
	public static function signable(int $userId, array $ids): array {
		$ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
		sort($ids);
		if ($userId <= 0 || $ids === []) {
			throw new \UnexpectedValueException(esc_html__('Choose at least one entry to sign.', 'tomatio'));
		}
		if (count($ids) > self::MAX_ENTRIES) {
			/* translators: %d: the most entries one sign-off may cover */
			throw new \UnexpectedValueException(esc_html(sprintf(__('Sign at most %d entries at a time.', 'tomatio'), self::MAX_ENTRIES)));
		}

		$rows = Db::getResults(
			'SELECT id, kind, actor_id, via_id, leaf_hash FROM ' . Repository::entries() . ' WHERE id IN (' . implode(',', array_fill(0, count($ids), '%d')) . ') ORDER BY id ASC',
			$ids
		);
		if (count($rows) !== count($ids)) {
			throw new \UnexpectedValueException(esc_html__('Some of those entries are not in the ledger.', 'tomatio'));
		}

		$out = [];
		foreach ($rows as $row) {
			if ((int) $row['actor_id'] !== $userId && (int) $row['via_id'] !== $userId) {
				throw new \UnexpectedValueException(esc_html__('You can sign only what you did or what was done on your behalf.', 'tomatio'));
			}
			if ((string) $row['kind'] === self::KIND) {
				throw new \UnexpectedValueException(esc_html__('A sign-off cannot be signed again.', 'tomatio'));
			}
			$out[] = ['id' => (int) $row['id'], 'leaf_hash' => (string) $row['leaf_hash']];
		}

		return $out;
	}

	/**
	 * Options for navigator.credentials.get, binary fields in base64url.
	 * Issues a one-use challenge for exactly these entries.
	 *
	 * @param array<int, mixed> $ids
	 * @return array<string, mixed>
	 */
	public static function begin(int $userId, array $ids): array {
		$credentials = Passkey::credentials($userId);
		if ($credentials === []) {
			throw new \UnexpectedValueException(esc_html__('Add a passkey first.', 'tomatio'));
		}

		$entries = self::signable($userId, $ids);
		$leaves  = array_map(static fn (array $e): string => $e['leaf_hash'], $entries);
		$made    = self::challenge($leaves);

		Passkey::putChallenge($userId, 'sign', [
			'entries'   => array_map(static fn (array $e): int => $e['id'], $entries),
			'leaves'    => $leaves,
			'root'      => $made['root'],
			'challenge' => bin2hex($made['challenge']),
		]);

		return [
			'challenge'        => Passkey::b64u($made['challenge']),
			'rpId'             => Passkey::rpId(),
			'allowCredentials' => array_map(static fn (array $c): array => ['type' => 'public-key', 'id' => $c['id']], $credentials),
			'userVerification' => 'required',
			'timeout'          => Passkey::CHALLENGE_TTL * 1000,
			'entries'          => count($entries),
			'root'             => $made['root'],
		];
	}

	/**
	 * Checks what the browser sent back from get() and records the
	 * sign-off. Returns the sign-off's ledger entry id.
	 *
	 * @param array<string, mixed> $payload id, clientDataJSON, authenticatorData, signature (base64url)
	 */
	public static function finish(int $userId, array $payload): int {
		$issued = Passkey::takeChallenge($userId, 'sign');
		if ($issued === null || ! is_array($issued['entries'] ?? null) || ! is_string($issued['challenge'] ?? null)) {
			throw new \UnexpectedValueException(esc_html__('The signing request ran out of time. Try again.', 'tomatio'));
		}

		$credential = Passkey::find($userId, (string) ($payload['id'] ?? ''));
		if ($credential === null) {
			throw new \UnexpectedValueException(esc_html__('That passkey is not one of yours here.', 'tomatio'));
		}

		$clientData = Passkey::unb64u((string) ($payload['clientDataJSON'] ?? ''));
		$authData   = Passkey::unb64u((string) ($payload['authenticatorData'] ?? ''));
		$signature  = Passkey::unb64u((string) ($payload['signature'] ?? ''));
		$challenge  = (string) hex2bin($issued['challenge']);

		$count = Passkey::verifyAssertion($credential, $clientData, $authData, $signature, $challenge, Passkey::origin(), Passkey::rpId());
		Passkey::updateSignCount($userId, $credential['id'], $count);

		// The entries cannot change once written, but check they still are
		// the person's and still give the same root.
		$entries = self::signable($userId, $issued['entries']);
		$leaves  = array_map(static fn (array $e): string => $e['leaf_hash'], $entries);
		if (! hash_equals(bin2hex(self::challenge($leaves)['challenge']), $issued['challenge'])) {
			throw new \UnexpectedValueException(esc_html__('Those entries changed while you were signing.', 'tomatio'));
		}

		return self::record($userId, $entries, $challenge, $credential, $authData, $clientData, $signature);
	}

	/**
	 * Writes the sign-off entry.
	 *
	 * @param array<int, array{id:int, leaf_hash:string}> $entries
	 * @param array<string, mixed>                       $credential
	 */
	public static function record(int $userId, array $entries, string $challenge, array $credential, string $authData, string $clientDataJson, string $signature): int {
		$ids    = array_map(static fn (array $e): int => $e['id'], $entries);
		$leaves = array_map(static fn (array $e): string => $e['leaf_hash'], $entries);

		$data = [
			'entries'            => $ids,
			'leaves'             => $leaves,
			'root'               => Merkle::root($leaves),
			'challenge'          => bin2hex($challenge),
			'credential_id'      => (string) $credential['id'],
			'alg'                => (int) $credential['alg'],
			'public_key'         => (string) $credential['public_key'],
			'authenticator_data' => Passkey::b64u($authData),
			'client_data_json'   => Passkey::b64u($clientDataJson),
			'signature'          => Passkey::b64u($signature),
			'user_id'            => $userId,
		];

		$id = Recorder::record(self::KIND, self::EVENT, 'ok', 'ledger', (string) $ids[0], $data, $userId);
		if ($id === 0) {
			throw new \UnexpectedValueException(esc_html__('The ledger is off or could not store the sign-off.', 'tomatio'));
		}

		return $id;
	}

	/**
	 * Ids of the entries $userId has signed off, ascending.
	 *
	 * @return array<int, int>
	 */
	public static function signedEntryIds(int $userId): array {
		if ($userId <= 0) {
			return [];
		}

		$rows = Db::getResults(
			'SELECT data FROM ' . Repository::entries() . ' WHERE kind = %s AND event = %s AND actor_id = %d AND data IS NOT NULL ORDER BY id ASC',
			[self::KIND, self::EVENT, $userId]
		);

		$ids = [];
		foreach ($rows as $row) {
			$data = json_decode((string) $row['data'], true);
			if (! is_array($data) || ! is_array($data['entries'] ?? null)) {
				continue;
			}
			foreach ($data['entries'] as $id) {
				$ids[ (int) $id ] = true;
			}
		}

		$out = array_keys($ids);
		sort($out);

		return $out;
	}

	/**
	 * The person's entries (theirs or on their behalf), newest first.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function entriesOf(int $userId, int $limit, int $offset): array {
		return Db::getResults(
			'SELECT id, ts, kind, event, object_type, object_id, actor_id, via_id, batch_seq, erased_at FROM ' . Repository::entries()
			. ' WHERE actor_id = %d OR via_id = %d ORDER BY id DESC LIMIT %d OFFSET %d',
			[$userId, $userId, max(1, $limit), max(0, $offset)]
		);
	}

	public static function countOf(int $userId): int {
		$rows = Db::getResults(
			'SELECT COUNT(*) AS c FROM ' . Repository::entries() . ' WHERE actor_id = %d OR via_id = %d',
			[$userId, $userId]
		);

		return (int) ($rows[0]['c'] ?? 0);
	}
}
