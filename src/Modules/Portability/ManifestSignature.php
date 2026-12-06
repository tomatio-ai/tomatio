<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Portability;

use AgentBrain\Core\BrainIdentity;

/**
 * The signed export manifest (PROV-8, #177, #566): manifest.signature.json,
 * the small document next to manifest.json that proves the manifest — and
 * so, through the manifest's file hashes, the whole archive — is what the
 * exporting brain exported, unaltered.
 *
 * Two forms are read.
 *
 * ed25519 (#566, written since 1.11.2): a signature with the brain's
 * identity key (Core\BrainIdentity) that any brain can check. The document
 * names the brain (domain), the key (selector), carries the public key, and
 * signs, under the domain "pcp-export-manifest-v1",
 *
 *   domain LF selector LF signed_at LF sha256(manifest.json) as hex
 *
 * so the signature also covers who claims to have signed and when: it
 * cannot be lifted into a document that names another brain. Checking it
 * has two parts. The signature must verify under the public key in the
 * document, or the archive was altered: refused. Then OriginCheck asks
 * whether that key really is the named brain's (its own keys, DNS with
 * DNSSEC, DNS, its well-known address). A different key published there
 * means the archive is not that brain's: refused. So does a brain that
 * answers with its keys and does not list this one (#1346). Nothing
 * published, or the brain cannot be reached: imported with a note, origin
 * unverified, and then (#1346) nothing in it is approved at once, and an
 * import or a move needs a confirmation of its own (confirm_unverified).
 *
 * hmac-sha256 (#177, older archives, and a brain without libsodium): an
 * HMAC under the per-brain SigningKey over the manifest's SHA-256. Only
 * the brain that made it can check it. An archive signed that way by
 * another brain imports with a note (#563); one that names this brain's
 * key and does not verify is refused.
 *
 * The file is archive metadata like manifest.json itself: never listed in
 * the manifest's files[] and never imported as a page. An archive without
 * it imports normally, with a note that its origin cannot be verified. A
 * malformed signature document is refused.
 */
final class ManifestSignature {

	public const FILE = 'manifest.signature.json';

	public const ALG_ED25519 = 'ed25519';

	/** The BrainIdentity domain export manifests are signed under. */
	public const DOMAIN = 'pcp-export-manifest-v1';

	/**
	 * The signature document for a manifest with this SHA-256, signed now:
	 * Ed25519 with the brain's identity key, or the HMAC form when the
	 * brain cannot sign with it (no libsodium, a locked key, no host name).
	 *
	 * @return array<string, string>
	 */
	public static function create(string $manifestSha256): array {
		return self::createEd25519($manifestSha256) ?? self::createHmac($manifestSha256);
	}

	/**
	 * @return array{alg:string, domain:string, selector:string, public_key:string, fingerprint:string, signed_at:string, signature:string}|null
	 */
	public static function createEd25519(string $manifestSha256): ?array {
		$domain = PublicKeys::domain();
		if ($domain === '' || ! BrainIdentity::usable() || preg_match('/^[a-f0-9]{64}$/D', $manifestSha256) !== 1) {
			return null;
		}

		$public    = (string) hex2bin(BrainIdentity::publicKeyHex());
		$selector  = BrainIdentity::selectorFor($public);
		$signedAt  = gmdate('Y-m-d\TH:i:s\Z');
		$signature = BrainIdentity::sign(self::DOMAIN, self::message($domain, $selector, $signedAt, $manifestSha256));
		if ($signature === '') {
			return null;
		}

		return [
			'alg'         => self::ALG_ED25519,
			'domain'      => $domain,
			'selector'    => $selector,
			'public_key'  => base64_encode($public),
			'fingerprint' => BrainIdentity::fingerprintOf($public),
			'signed_at'   => $signedAt,
			'signature'   => base64_encode($signature),
		];
	}

	/**
	 * The older form, which only this brain can check.
	 *
	 * @return array{alg:string, key_id:string, fingerprint:string, signed_at:string, signature:string}
	 */
	public static function createHmac(string $manifestSha256): array {
		return [
			'alg'         => SigningKey::ALG,
			'key_id'      => SigningKey::id(),
			'fingerprint' => SigningKey::fingerprint(),
			'signed_at'   => gmdate('Y-m-d\TH:i:s\Z'),
			'signature'   => SigningKey::sign($manifestSha256),
		];
	}

	/**
	 * #1346: the origin of an archive in one word, from its provenance
	 * (assess()'s third value): self, dnssec, dns or https when the key is
	 * confirmed as the named brain's (an older HMAC signature this brain
	 * checked counts as self), unverified when it is signed and not
	 * confirmed, unsigned when it carries no signature.
	 *
	 * @param array<string, mixed>|null $provenance
	 */
	public static function origin(?array $provenance): string {
		if ($provenance === null || empty($provenance['signed'])) {
			return 'unsigned';
		}
		if (($provenance['alg'] ?? null) === self::ALG_ED25519) {
			$level = (string) ($provenance['origin_check'] ?? OriginCheck::UNVERIFIED);

			return in_array($level, OriginCheck::VERIFIED, true) ? $level : OriginCheck::UNVERIFIED;
		}

		// HMAC: verified only by the brain that made it, which is this one.
		return ($provenance['verified'] ?? true) === false ? OriginCheck::UNVERIFIED : OriginCheck::SELF;
	}

	/**
	 * #1346: whether the archive's origin is confirmed, which the approval
	 * shortcuts (approve_all, keep_approved) need.
	 *
	 * @param array<string, mixed>|null $provenance
	 */
	public static function originVerified(?array $provenance): bool {
		return in_array(self::origin($provenance), OriginCheck::VERIFIED, true);
	}

	/**
	 * #1346: whether the archive claims a brain's signature that brain did
	 * not confirm (an Ed25519 signature, origin unverified). Importing or
	 * moving it needs confirm_unverified. An unsigned archive claims no
	 * origin and needs no such confirmation; it is still never approved at
	 * once.
	 *
	 * @param array<string, mixed>|null $provenance
	 */
	public static function needsOriginConfirmation(?array $provenance): bool {
		return $provenance !== null
			&& ($provenance['alg'] ?? null) === self::ALG_ED25519
			&& self::origin($provenance) === OriginCheck::UNVERIFIED;
	}

	/**
	 * The error an unverified archive gets without confirm_unverified (#1346).
	 *
	 * @param array<string, mixed> $provenance
	 */
	public static function confirmationError(array $provenance, string $verb): string {
		return sprintf(
			'This archive is signed in the name of %1$s, but %1$s did not confirm the key: it may be genuine (that brain is offline or gone) or forged. Check where the file came from, then %2$s with confirm_unverified (--confirm-unverified, or the "origin not verified" box). Nothing in it is approved at once.',
			(string) ($provenance['domain'] ?? 'another brain'),
			$verb
		);
	}

	/** What an Ed25519 signature signs, after the domain and its 0x00. */
	public static function message(string $domain, string $selector, string $signedAt, string $manifestSha256): string {
		return $domain . "\n" . $selector . "\n" . $signedAt . "\n" . $manifestSha256;
	}

	/**
	 * Whether $doc is this brain's own valid signature of $manifestSha256:
	 * under its identity key (current or retired) or one of its HMAC keys.
	 * False for a malformed document, an unknown algorithm, or a key that
	 * is not this brain's.
	 *
	 * @param array<string, mixed> $doc
	 */
	public static function verify(string $manifestSha256, array $doc): bool {
		if (self::isEd25519($doc)) {
			$own = BrainIdentity::find((string) $doc['selector']);
			$key = PublicKeys::decodeKey((string) $doc['public_key']);

			return $own !== null && $key !== null && hash_equals($own, bin2hex($key)) && self::signatureHolds($manifestSha256, $doc);
		}

		if (! self::isHmac($doc)) {
			return false;
		}

		return SigningKey::verify($manifestSha256, (string) $doc['key_id'], (string) $doc['signature']);
	}

	/**
	 * Whether an Ed25519 document's signature verifies under the public
	 * key it carries. It says the archive is unaltered since that key
	 * signed it, not whose key it is.
	 *
	 * @param array<string, mixed> $doc
	 */
	public static function signatureHolds(string $manifestSha256, array $doc): bool {
		if (! self::isEd25519($doc)) {
			return false;
		}

		$key       = PublicKeys::decodeKey((string) $doc['public_key']);
		$signature = base64_decode((string) $doc['signature'], true);
		if ($key === null || $signature === false) {
			return false;
		}

		return BrainIdentity::verify(
			self::DOMAIN,
			self::message((string) $doc['domain'], (string) $doc['selector'], (string) $doc['signed_at'], $manifestSha256),
			$signature,
			$key
		);
	}

	/**
	 * An Ed25519 signature document this version can read.
	 *
	 * @param array<string, mixed> $doc
	 */
	private static function isEd25519(array $doc): bool {
		return ($doc['alg'] ?? null) === self::ALG_ED25519
			&& is_string($doc['domain'] ?? null) && PublicKeys::isDomain($doc['domain'])
			&& is_string($doc['selector'] ?? null) && PublicKeys::isSelector($doc['selector'])
			&& is_string($doc['public_key'] ?? null) && PublicKeys::decodeKey($doc['public_key']) !== null
			&& is_string($doc['signed_at'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,9})?Z$/D', $doc['signed_at']) === 1
			&& is_string($doc['signature'] ?? null) && preg_match('#^[A-Za-z0-9+/]{86}==$#D', $doc['signature']) === 1;
	}

	/**
	 * An HMAC signature document: the known algorithm, a key id and a
	 * 64-digit hex HMAC.
	 *
	 * @param array<string, mixed> $doc
	 */
	private static function isHmac(array $doc): bool {
		return ($doc['alg'] ?? null) === SigningKey::ALG
			&& is_string($doc['key_id'] ?? null) && $doc['key_id'] !== ''
			&& is_string($doc['signature'] ?? null) && preg_match('/^[a-f0-9]{64}$/', $doc['signature']) === 1;
	}

	/**
	 * What a restore or an import concludes from the archive's signature,
	 * in one place so both modes word it identically.
	 *
	 * @param array<string, mixed>|null $doc The parsed signature document.
	 * @return array{0:?string, 1:?string, 2:array<string, mixed>|null} An
	 *   error (reject the archive), a note (show the requester), and the
	 *   provenance imported items keep under x_agent_brain.import_signature
	 *   (null when the archive is rejected).
	 */
	public static function assess(?string $manifestSha256, ?array $doc): array {
		if ($doc === null || $manifestSha256 === null || $manifestSha256 === '') {
			return [
				null,
				'This archive carries no manifest signature: it may be genuine, but its origin cannot be verified.',
				['signed' => false],
			];
		}

		if (self::isEd25519($doc)) {
			return self::assessEd25519($manifestSha256, $doc);
		}

		if (! self::verify($manifestSha256, $doc)) {
			$keyId = is_string($doc['key_id'] ?? null) ? $doc['key_id'] : '';
			if (self::isHmac($doc) && ! SigningKey::knows($keyId)) {
				$fingerprint = is_string($doc['fingerprint'] ?? null) ? $doc['fingerprint'] : '';

				return [
					null,
					sprintf('This archive was signed by another brain (key %s, fingerprint %s). Only that brain can check the signature, so its origin cannot be verified here.', $keyId, $fingerprint),
					['signed' => true, 'verified' => false, 'key_id' => $keyId, 'fingerprint' => $fingerprint],
				];
			}

			return [
				"The archive's manifest signature does not verify: manifest.json was altered after export, or the archive was signed by a different brain.",
				null,
				null,
			];
		}

		return [
			null,
			sprintf('Manifest signature verified (key %s).', $doc['key_id']),
			[
				'signed'      => true,
				'key_id'      => $doc['key_id'],
				'fingerprint' => is_string($doc['fingerprint'] ?? null) ? $doc['fingerprint'] : '',
			],
		];
	}

	/**
	 * @param array<string, mixed> $doc A well-formed Ed25519 document.
	 * @return array{0:?string, 1:?string, 2:array<string, mixed>|null}
	 */
	private static function assessEd25519(string $manifestSha256, array $doc): array {
		$domain   = (string) $doc['domain'];
		$selector = (string) $doc['selector'];
		$key      = (string) PublicKeys::decodeKey((string) $doc['public_key']);

		if (! self::signatureHolds($manifestSha256, $doc)) {
			return [
				"The archive's manifest signature does not verify: manifest.json or the signature was altered after export.",
				null,
				null,
			];
		}

		$origin = OriginCheck::check($domain, $selector, $key);
		if ($origin['mismatch'] && ! empty($origin['unlisted'])) {
			return [
				sprintf("The archive's manifest signature names %1\$s, but %1\$s is online and does not publish the key %2\$s among its keys, current or retired: the archive does not come from that brain, or someone signed it again with a key of their own.", $domain, $selector),
				null,
				null,
			];
		}
		if ($origin['mismatch']) {
			return [
				sprintf("The archive's manifest signature names %1\$s, but %1\$s publishes a different key under %2\$s: the archive does not come from that brain, or someone signed it again.", $domain, $selector),
				null,
				null,
			];
		}

		$provenance = [
			'signed'       => true,
			'alg'          => self::ALG_ED25519,
			'verified'     => $origin['level'] !== OriginCheck::UNVERIFIED,
			'origin_check' => $origin['level'],
			'domain'       => $domain,
			'selector'     => $selector,
			'fingerprint'  => BrainIdentity::fingerprintOf($key),
		];

		switch ($origin['level']) {
			case OriginCheck::SELF:
				$note = sprintf('Manifest signature verified: this brain signed it (key %s).', $selector);
				break;
			case OriginCheck::DNSSEC:
				$note = sprintf('Manifest signature verified: signed by %s (key %s), confirmed by its DNS record with DNSSEC.', $domain, $selector);
				break;
			case OriginCheck::DNS:
				$note = sprintf('Manifest signature verified: signed by %s (key %s), confirmed by its DNS record.', $domain, $selector);
				break;
			case OriginCheck::HTTPS:
				$note = sprintf('Manifest signature verified: signed by %s (key %s), confirmed at its well-known address.', $domain, $selector);
				break;
			default:
				$note = sprintf('This archive is unaltered since it was signed in the name of %1$s (key %2$s), but %1$s did not confirm that key: its origin is not verified.', $domain, $selector);
		}

		return [null, $note, $provenance];
	}
}
