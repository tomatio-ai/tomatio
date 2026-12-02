<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Ledger;

/**
 * #1264: a person's passkeys, for signing off their own ledger entries.
 *
 * WebAuthn Level 2, the parts a relying party must check, with
 * attestation "none" (we trust the key the person registers while signed
 * in, not a statement about the device). Registration stores the public
 * key as SubjectPublicKeyInfo DER, so a sign-off can be checked later by
 * anyone with openssl, without TomaTío.
 *
 * Credentials live in user meta `ab_ledger_passkeys`: a list of
 * {id (base64url), alg, public_key (base64 SPKI DER), sign_count, label,
 * created}. Challenges are one-use and last five minutes.
 *
 * The verify* methods and parseAuthData() are pure (no WordPress calls),
 * so a unit test drives them with a real key.
 */
final class Passkey {

	public const META = 'ab_ledger_passkeys';

	/** 16 random bytes per person, base64url: the WebAuthn user handle. */
	public const META_HANDLE = 'ab_ledger_passkey_handle';

	public const CHALLENGE_TTL = 300;

	public const MAX_PER_USER = 10;

	public const FLAG_UP = 0x01;

	public const FLAG_UV = 0x04;

	public const FLAG_AT = 0x40;

	private const TRANSIENT = 'ab_ledger_pk_';

	public static function b64u(string $raw): string {
		return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
	}

	public static function unb64u(string $text): string {
		if (preg_match('/^[A-Za-z0-9_-]*$/', $text) !== 1) {
			throw new \UnexpectedValueException('Not base64url.');
		}

		$raw = base64_decode(strtr($text, '-_', '+/') . str_repeat('=', (4 - strlen($text) % 4) % 4), true);
		if ($raw === false) {
			throw new \UnexpectedValueException('Not base64url.');
		}

		return $raw;
	}

	/**
	 * Splits authenticator data (WebAuthn section 6.1). With the AT flag it
	 * also returns the credential id and the decoded COSE key.
	 *
	 * @return array{rp_id_hash:string, flags:int, sign_count:int, credential_id:?string, cose_key:?array<int|string, mixed>}
	 */
	public static function parseAuthData(string $authData): array {
		if (strlen($authData) < 37) {
			throw new \UnexpectedValueException('The passkey sent authenticator data that is too short.');
		}

		$flags = ord($authData[32]);
		$out   = [
			'rp_id_hash'    => substr($authData, 0, 32),
			'flags'         => $flags,
			'sign_count'    => (int) unpack('N', substr($authData, 33, 4))[1],
			'credential_id' => null,
			'cose_key'      => null,
		];

		if (($flags & self::FLAG_AT) === 0) {
			return $out;
		}

		if (strlen($authData) < 55) {
			throw new \UnexpectedValueException('The passkey sent no credential.');
		}

		$idLength = (int) unpack('n', substr($authData, 53, 2))[1];
		if ($idLength < 1 || $idLength > 1023 || strlen($authData) < 55 + $idLength) {
			throw new \UnexpectedValueException('The passkey sent a credential id of a bad length.');
		}

		$offset = 55 + $idLength;
		$key    = Cbor::decodeAt($authData, $offset);
		if (! is_array($key)) {
			throw new \UnexpectedValueException('The passkey sent no public key.');
		}

		$out['credential_id'] = substr($authData, 55, $idLength);
		$out['cose_key']      = $key;

		return $out;
	}

	/**
	 * Checks a registration (navigator.credentials.create) and returns the
	 * credential to store.
	 *
	 * @param string $challenge the raw challenge bytes we issued
	 * @return array{id:string, alg:int, public_key:string, sign_count:int}
	 */
	public static function verifyRegistration(string $clientDataJson, string $attestationObject, string $challenge, string $origin, string $rpId): array {
		self::checkClientData($clientDataJson, 'webauthn.create', $challenge, $origin);

		$attestation = Cbor::decode($attestationObject);
		if (! is_array($attestation) || ! is_string($attestation['authData'] ?? null)) {
			throw new \UnexpectedValueException('The passkey sent an attestation without authenticator data.');
		}

		$auth = self::parseAuthData($attestation['authData']);
		self::checkAuthData($auth, $rpId);
		if ($auth['credential_id'] === null || $auth['cose_key'] === null) {
			throw new \UnexpectedValueException('The passkey sent no credential.');
		}

		$spki = Cose::toSpki($auth['cose_key']);

		return [
			'id'         => self::b64u($auth['credential_id']),
			'alg'        => $spki['alg'],
			'public_key' => base64_encode($spki['der']),
			'sign_count' => $auth['sign_count'],
		];
	}

	/**
	 * Checks an assertion (navigator.credentials.get) made with $credential
	 * and returns the passkey's new signature counter.
	 *
	 * @param array<string, mixed> $credential a stored credential
	 * @param string               $challenge  the raw challenge bytes we issued
	 */
	public static function verifyAssertion(array $credential, string $clientDataJson, string $authData, string $signature, string $challenge, string $origin, string $rpId): int {
		self::checkClientData($clientDataJson, 'webauthn.get', $challenge, $origin);

		$auth = self::parseAuthData($authData);
		self::checkAuthData($auth, $rpId);

		$der = base64_decode((string) ($credential['public_key'] ?? ''), true);
		if ($der === false || $der === '') {
			throw new \UnexpectedValueException('This passkey has no stored public key.');
		}

		if (! Cose::verify((int) ($credential['alg'] ?? 0), $der, $authData . hash('sha256', $clientDataJson, true), $signature)) {
			throw new \UnexpectedValueException('The passkey signature does not check out.');
		}

		$stored = (int) ($credential['sign_count'] ?? 0);
		$count  = $auth['sign_count'];
		if (! ($count === 0 && $stored === 0) && $count <= $stored) {
			throw new \UnexpectedValueException('The passkey counter went backwards; it may have been copied.');
		}

		return $count;
	}

	private static function checkClientData(string $json, string $type, string $challenge, string $origin): void {
		$client = json_decode($json, true);
		if (! is_array($client)) {
			throw new \UnexpectedValueException('The browser sent unreadable client data.');
		}
		if (($client['type'] ?? null) !== $type) {
			throw new \UnexpectedValueException('The browser sent client data for the wrong step.');
		}

		try {
			$sent = self::unb64u(is_string($client['challenge'] ?? null) ? $client['challenge'] : '');
		} catch (\UnexpectedValueException $e) {
			$sent = '';
		}
		if ($sent === '' || ! hash_equals($challenge, $sent)) {
			throw new \UnexpectedValueException('The passkey answered a different challenge.');
		}
		if (($client['origin'] ?? null) !== $origin) {
			throw new \UnexpectedValueException('The passkey was used on a different site.');
		}
		if (($client['crossOrigin'] ?? false) === true) {
			throw new \UnexpectedValueException('The passkey was used from inside another site.');
		}
	}

	/**
	 * @param array{rp_id_hash:string, flags:int, sign_count:int, credential_id:?string, cose_key:?array<int|string, mixed>} $auth
	 */
	private static function checkAuthData(array $auth, string $rpId): void {
		if (! hash_equals(hash('sha256', $rpId, true), $auth['rp_id_hash'])) {
			throw new \UnexpectedValueException('The passkey belongs to a different site.');
		}
		if (($auth['flags'] & self::FLAG_UP) === 0) {
			throw new \UnexpectedValueException('The passkey did not see you there.');
		}
		if (($auth['flags'] & self::FLAG_UV) === 0) {
			throw new \UnexpectedValueException('The passkey did not check it was you (PIN, fingerprint or face).');
		}
	}

	/** The relying party id: the host wp-admin runs on. */
	public static function rpId(): string {
		$host = (string) wp_parse_url(admin_url(), PHP_URL_HOST);

		return (string) \AgentBrain\Core\Hooks::filter('ledger_passkey_rp_id', strtolower($host));
	}

	/** The origin the browser reports on wp-admin pages. */
	public static function origin(): string {
		$parts  = wp_parse_url(admin_url());
		$scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
		$origin = $scheme . '://' . strtolower((string) ($parts['host'] ?? ''));
		$port   = (int) ($parts['port'] ?? 0);
		if ($port > 0 && ! ($scheme === 'https' && $port === 443) && ! ($scheme === 'http' && $port === 80)) {
			$origin .= ':' . $port;
		}

		return (string) \AgentBrain\Core\Hooks::filter('ledger_passkey_origin', $origin);
	}

	/**
	 * @return array<int, array{id:string, alg:int, public_key:string, sign_count:int, label:string, created:string}>
	 */
	public static function credentials(int $userId): array {
		$stored = get_user_meta($userId, self::META, true);
		$out    = [];
		foreach (is_array($stored) ? $stored : [] as $item) {
			if (! is_array($item) || ! is_string($item['id'] ?? null) || ! is_string($item['public_key'] ?? null)) {
				continue;
			}
			$out[] = [
				'id'         => $item['id'],
				'alg'        => (int) ($item['alg'] ?? 0),
				'public_key' => $item['public_key'],
				'sign_count' => (int) ($item['sign_count'] ?? 0),
				'label'      => (string) ($item['label'] ?? ''),
				'created'    => (string) ($item['created'] ?? ''),
			];
		}

		return $out;
	}

	/**
	 * @return array{id:string, alg:int, public_key:string, sign_count:int, label:string, created:string}|null
	 */
	public static function find(int $userId, string $credentialId): ?array {
		foreach (self::credentials($userId) as $credential) {
			if (hash_equals($credential['id'], $credentialId)) {
				return $credential;
			}
		}

		return null;
	}

	/**
	 * Stores a checked credential (from verifyRegistration(), or a test key).
	 *
	 * @param array{id:string, alg:int, public_key:string, sign_count:int} $credential
	 * @return array{id:string, alg:int, public_key:string, sign_count:int, label:string, created:string}
	 */
	public static function add(int $userId, array $credential, string $label = ''): array {
		$list = self::credentials($userId);
		if (count($list) >= self::MAX_PER_USER) {
			throw new \UnexpectedValueException('You already have the most passkeys allowed. Remove one first.');
		}
		if (self::find($userId, $credential['id']) !== null) {
			throw new \UnexpectedValueException('This passkey is already added.');
		}
		if (! in_array($credential['alg'], Cose::ALGS, true)) {
			throw new \UnexpectedValueException('This passkey uses a key type TomaTío does not accept.');
		}

		$label = self::cleanLabel($label);
		$entry = [
			'id'         => $credential['id'],
			'alg'        => $credential['alg'],
			'public_key' => $credential['public_key'],
			'sign_count' => max(0, $credential['sign_count']),
			/* translators: %d: how many passkeys the person has, counting this one */
			'label'      => $label !== '' ? $label : sprintf(__('Passkey %d', 'tomatio'), count($list) + 1),
			'created'    => gmdate('Y-m-d\TH:i:s\Z'),
		];

		$list[] = $entry;
		update_user_meta($userId, self::META, $list);

		return $entry;
	}

	public static function remove(int $userId, string $credentialId): bool {
		$list = self::credentials($userId);
		$kept = array_values(array_filter($list, static fn (array $c): bool => ! hash_equals($c['id'], $credentialId)));
		if (count($kept) === count($list)) {
			return false;
		}

		if ($kept === []) {
			delete_user_meta($userId, self::META);
		} else {
			update_user_meta($userId, self::META, $kept);
		}

		return true;
	}

	public static function rename(int $userId, string $credentialId, string $label): bool {
		$label = self::cleanLabel($label);
		if ($label === '') {
			return false;
		}

		return self::change($userId, $credentialId, static function (array $c) use ($label): array {
			$c['label'] = $label;

			return $c;
		});
	}

	public static function updateSignCount(int $userId, string $credentialId, int $count): void {
		self::change($userId, $credentialId, static function (array $c) use ($count): array {
			$c['sign_count'] = max(0, $count);

			return $c;
		});
	}

	/**
	 * @param callable(array<string, mixed>): array<string, mixed> $edit
	 */
	private static function change(int $userId, string $credentialId, callable $edit): bool {
		$list  = self::credentials($userId);
		$found = false;
		foreach ($list as $i => $credential) {
			if (hash_equals($credential['id'], $credentialId)) {
				$list[ $i ] = $edit($credential);
				$found      = true;
			}
		}
		if ($found) {
			update_user_meta($userId, self::META, $list);
		}

		return $found;
	}

	private static function cleanLabel(string $label): string {
		$label = trim(sanitize_text_field($label));

		return function_exists('mb_substr') ? mb_substr($label, 0, 60) : substr($label, 0, 60);
	}

	/** The person's WebAuthn user handle, made on first use. */
	public static function userHandle(int $userId): string {
		$stored = get_user_meta($userId, self::META_HANDLE, true);
		if (is_string($stored) && $stored !== '') {
			try {
				$raw = self::unb64u($stored);
				if (strlen($raw) === 16) {
					return $raw;
				}
			} catch (\UnexpectedValueException $e) {
				// Made again below.
				unset($e);
			}
		}

		$raw = random_bytes(16);
		update_user_meta($userId, self::META_HANDLE, self::b64u($raw));

		return $raw;
	}

	/**
	 * Options for navigator.credentials.create, binary fields in base64url.
	 * Issues a new challenge.
	 *
	 * @return array<string, mixed>
	 */
	public static function registrationOptions(int $userId): array {
		$user      = get_userdata($userId);
		$challenge = random_bytes(32);
		self::putChallenge($userId, 'reg', ['challenge' => bin2hex($challenge)]);

		return [
			'challenge'              => self::b64u($challenge),
			'rp'                     => ['id' => self::rpId(), 'name' => (string) get_bloginfo('name')],
			'user'                   => [
				'id'          => self::b64u(self::userHandle($userId)),
				'name'        => $user instanceof \WP_User ? $user->user_login : (string) $userId,
				'displayName' => $user instanceof \WP_User ? $user->display_name : (string) $userId,
			],
			'pubKeyCredParams'       => array_map(static fn (int $alg): array => ['type' => 'public-key', 'alg' => $alg], Cose::ALGS),
			'timeout'                => self::CHALLENGE_TTL * 1000,
			'attestation'            => 'none',
			'authenticatorSelection' => ['residentKey' => 'preferred', 'userVerification' => 'required'],
			'excludeCredentials'     => array_map(static fn (array $c): array => ['type' => 'public-key', 'id' => $c['id']], self::credentials($userId)),
		];
	}

	/**
	 * Checks what the browser sent back from create() against the
	 * challenge we issued, and stores the passkey.
	 *
	 * @param array<string, mixed> $payload clientDataJSON and attestationObject, base64url
	 * @return array{id:string, alg:int, public_key:string, sign_count:int, label:string, created:string}
	 */
	public static function finishRegistration(int $userId, array $payload, string $label = ''): array {
		$issued = self::takeChallenge($userId, 'reg');
		if ($issued === null || ! is_string($issued['challenge'] ?? null)) {
			throw new \UnexpectedValueException('The passkey request ran out of time. Try again.');
		}

		$credential = self::verifyRegistration(
			self::unb64u((string) ($payload['clientDataJSON'] ?? '')),
			self::unb64u((string) ($payload['attestationObject'] ?? '')),
			(string) hex2bin($issued['challenge']),
			self::origin(),
			self::rpId()
		);

		return self::add($userId, $credential, $label);
	}

	/**
	 * @param array<string, mixed> $value
	 */
	public static function putChallenge(int $userId, string $purpose, array $value): void {
		set_transient(self::TRANSIENT . $purpose . '_' . $userId, $value, self::CHALLENGE_TTL);
	}

	/**
	 * One use: the challenge is gone once read.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function takeChallenge(int $userId, string $purpose): ?array {
		$key   = self::TRANSIENT . $purpose . '_' . $userId;
		$value = get_transient($key);
		delete_transient($key);

		return is_array($value) ? $value : null;
	}
}
