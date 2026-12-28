<?php

declare(strict_types=1);

namespace AgentBrain\Modules\MailIn;

/**
 * Whether a message comes from a sender the scope's manager approved, and
 * whether the mail server that received it could verify that (#1547).
 *
 * The brain cannot check SPF or DKIM itself: it never sees the SMTP
 * connection. It reads the verdict of the mail server the brain's owner
 * chose, from that server's Authentication-Results header (RFC 8601) or
 * from the X-Tomatio-Auth hint the owner's forwarder adds. The request
 * that carries them is checked against the brain's mail key first, so
 * these words come from the owner's own provider, not from the sender.
 *
 * Pure: no WordPress.
 */
final class Verdict {

	/** Gmail's sender of "confirm this forwarding address" messages. */
	public const GMAIL_CONFIRM = 'forwarding-noreply@google.com';

	/**
	 * The verdicts of one trusted server.
	 *
	 * @param array<int, string> $values Authentication-Results header values, newest first.
	 * @param string $trusted The server's id (authserv-id), such as mx.example.com; '' reads no header.
	 * @return array{spf: string, spf_domain: string, dkim: array<int, string>, dmarc: string}
	 */
	public static function fromHeaders(array $values, string $trusted): array {
		$trusted = strtolower(trim($trusted));
		$auth    = self::none();
		if ($trusted === '') {
			return $auth;
		}

		foreach ($values as $value) {
			$value = self::uncomment($value);
			$parts = explode(';', $value);
			$id    = strtolower(trim((string) preg_replace('/\s+\d+\s*$/', '', (string) array_shift($parts))));
			if ($id !== $trusted) {
				continue;
			}
			$auth = self::merge($auth, self::results($parts));
		}

		return $auth;
	}

	/**
	 * The verdicts in a hint: "spf=pass smtp.mailfrom=sam@example.com;
	 * dkim=pass header.d=example.com; dmarc=pass".
	 *
	 * @return array{spf: string, spf_domain: string, dkim: array<int, string>, dmarc: string}
	 */
	public static function fromHint(string $hint): array {
		return self::merge(self::none(), self::results(explode(';', self::uncomment($hint))));
	}

	/**
	 * @param array{spf: string, spf_domain: string, dkim: array<int, string>, dmarc: string} $a
	 * @param array{spf: string, spf_domain: string, dkim: array<int, string>, dmarc: string} $b
	 * @return array{spf: string, spf_domain: string, dkim: array<int, string>, dmarc: string}
	 */
	public static function merge(array $a, array $b): array {
		return [
			'spf'        => $a['spf'] !== '' ? $a['spf'] : $b['spf'],
			'spf_domain' => $a['spf_domain'] !== '' ? $a['spf_domain'] : $b['spf_domain'],
			'dkim'       => array_values(array_unique(array_merge($a['dkim'], $b['dkim']))),
			'dmarc'      => $a['dmarc'] !== '' ? $a['dmarc'] : $b['dmarc'],
		];
	}

	/**
	 * The account that forwarded a message, from its envelope sender.
	 * Gmail forwards with "+caf_=" and the destination added to the
	 * account's name, before the @; that part is dropped.
	 */
	public static function forwarder(string $envelope): string {
		$envelope = strtolower(trim($envelope, " \t<>"));
		if (! str_contains($envelope, '@')) {
			return '';
		}

		return (string) preg_replace('/\+caf_=[^@]*@/', '@', $envelope);
	}

	/**
	 * @param array<int, string> $approved Approved sender addresses, lower case.
	 * @param array{spf: string, spf_domain: string, dkim: array<int, string>, dmarc: string} $auth
	 * @return array{ok: bool, sender: string, reason: string}
	 */
	public static function check(array $approved, string $from, string $envelope, array $auth): array {
		$from      = strtolower(trim($from));
		$forwarder = self::forwarder($envelope);
		$direct    = $from !== '' && in_array($from, $approved, true);
		$forwarded = $forwarder !== '' && in_array($forwarder, $approved, true);

		if (! $direct && ! $forwarded) {
			return ['ok' => false, 'sender' => $from !== '' ? $from : $forwarder, 'reason' => 'sender_not_approved'];
		}

		// Forwarded by an approved account: its server vouches for the
		// envelope sender with SPF.
		if ($forwarded && $auth['spf'] === 'pass' && ($auth['spf_domain'] === '' || $auth['spf_domain'] === self::domain($forwarder))) {
			return ['ok' => true, 'sender' => $forwarder, 'reason' => ''];
		}

		if ($direct && self::fromVerified($from, $auth)) {
			return ['ok' => true, 'sender' => $from, 'reason' => ''];
		}

		return ['ok' => false, 'sender' => $direct ? $from : $forwarder, 'reason' => 'not_verified'];
	}

	/**
	 * Gmail's own message asking to confirm a forwarding address, verified
	 * as Google's.
	 *
	 * @param array{spf: string, spf_domain: string, dkim: array<int, string>, dmarc: string} $auth
	 */
	public static function isGmailConfirmation(string $from, array $auth): bool {
		return strtolower(trim($from)) === self::GMAIL_CONFIRM && self::fromVerified(self::GMAIL_CONFIRM, $auth);
	}

	/**
	 * @param array{spf: string, spf_domain: string, dkim: array<int, string>, dmarc: string} $auth
	 */
	private static function fromVerified(string $from, array $auth): bool {
		$domain = self::domain($from);
		if ($domain === '') {
			return false;
		}
		if ($auth['dmarc'] === 'pass') {
			return true;
		}
		foreach ($auth['dkim'] as $signed) {
			if ($signed === $domain || str_ends_with($domain, '.' . $signed)) {
				return true;
			}
		}

		return $auth['spf'] === 'pass' && $auth['spf_domain'] === $domain;
	}

	private static function domain(string $address): string {
		$at = strrpos($address, '@');

		return $at === false ? strtolower($address) : strtolower(substr($address, $at + 1));
	}

	/**
	 * @return array{spf: string, spf_domain: string, dkim: array<int, string>, dmarc: string}
	 */
	private static function none(): array {
		return ['spf' => '', 'spf_domain' => '', 'dkim' => [], 'dmarc' => ''];
	}

	/** Drops the (comments) a header may carry. */
	private static function uncomment(string $value): string {
		do {
			$value = (string) preg_replace('/\([^()]*\)/', ' ', $value, -1, $n);
		} while ($n > 0);

		return $value;
	}

	/**
	 * @param array<int, string> $parts "method=result prop=value …" pieces.
	 * @return array{spf: string, spf_domain: string, dkim: array<int, string>, dmarc: string}
	 */
	private static function results(array $parts): array {
		$auth = self::none();
		foreach ($parts as $part) {
			if (preg_match('/^\s*(spf|dkim|dmarc)\s*=\s*([a-z]+)/i', $part, $m) !== 1) {
				continue;
			}
			$method = strtolower($m[1]);
			$result = strtolower($m[2]);
			$props  = [];
			if (preg_match_all('/\b([a-z]+\.[a-z-]+)\s*=\s*"?([^\s";]+)/i', $part, $pm, PREG_SET_ORDER) > 0) {
				foreach ($pm as $p) {
					$props[strtolower($p[1])] = strtolower($p[2]);
				}
			}

			if ($method === 'spf' && $auth['spf'] === '') {
				$auth['spf']        = $result;
				$auth['spf_domain'] = self::domain($props['smtp.mailfrom'] ?? '');
			} elseif ($method === 'dmarc' && $auth['dmarc'] === '') {
				$auth['dmarc'] = $result;
			} elseif ($method === 'dkim' && $result === 'pass') {
				$signed = ltrim($props['header.d'] ?? self::domain($props['header.i'] ?? ''), '@');
				if ($signed !== '') {
					$auth['dkim'][] = $signed;
				}
			}
		}

		return $auth;
	}
}
