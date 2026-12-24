<?php

declare(strict_types=1);

namespace AgentBrain\Modules\OAuth;

/**
 * PCP's own scope words on a connection (#1492, PCP SPEC §7.1).
 *
 * A client may ask for them at sign-in. What was granted is kept on the
 * token family as ONE extra word, "pcp=" and a letter per scope
 * ("pcp=rp" is memory:read memory:propose), so it rides through the code
 * exchange and every refresh like the rest of the scope string, fits the
 * 191 characters of the scope column, and cannot be mistaken for the
 * read-only word (`memory:read`, ReadOnlyScope) that limits the brain's
 * own address.
 *
 * The words bound what the PCP address (Modules\Pcp) lets the connection
 * do. The brain's access lists decide within them (SPEC §7.3). They
 * change nothing on the brain's own address: there "mcp", the read-only
 * word and the delegation words decide, as before.
 *
 * The token response says what was granted in PCP's words (SPEC §7.1
 * last paragraph): publicScope().
 */
final class PcpScopes {

	public const MARK = 'pcp=';

	/** The scopes this brain grants, and their letters. In this order everywhere. */
	public const LETTERS = [
		'memory:read'            => 'r',
		'memory:propose'         => 'p',
		'memory:write'           => 'w',
		'memory:review'          => 'v',
		'memory.sensitive:read'  => 's',
		'memory.sensitive:write' => 'S',
		'audit:read'             => 'a',
	];

	/** The default grant of a team context (SPEC §7.2). */
	public const DEFAULTS = ['memory:read', 'memory:propose'];

	/**
	 * PCP scopes this brain does not offer: well formed (SPEC §7.1), so a
	 * request that names one is not refused; the scope is left out of the
	 * grant and the token response says what was granted. This context has
	 * no profile, no connections, and no export or erase tool on the PCP
	 * address yet.
	 */
	private const NOT_OFFERED = '/^(profile\.[a-z0-9_.-]{1,64}:(read|write)|conn\.[a-z][a-z0-9]{0,15}:(read|write)|ext\.[a-z][a-z0-9_]{0,39}:(read|write)|export:read|erase:write)$/';

	/**
	 * @return array<int, string>
	 */
	public static function words(): array {
		return array_keys(self::LETTERS);
	}

	public static function notOffered(string $word): bool {
		return preg_match(self::NOT_OFFERED, $word) === 1;
	}

	/**
	 * The PCP scopes a request asks for that this brain grants, in the
	 * fixed order. A qualifier without its base is left out (SPEC §7.1:
	 * `memory.sensitive:*` and `memory:review` do nothing on their own).
	 *
	 * @return array<int, string>
	 */
	public static function requested(string $requested): array {
		$asked = ReadOnlyScope::words($requested);
		$words = array_values(array_filter(self::words(), static fn (string $word): bool => in_array($word, $asked, true)));

		// `memory:write` implies `memory:propose` (SPEC §7.1), the only implication.
		if (in_array('memory:write', $words, true) && ! in_array('memory:propose', $words, true)) {
			$words = array_values(array_filter(self::words(), static fn (string $word): bool => $word === 'memory:propose' || in_array($word, $words, true)));
		}

		$has = static fn (string $word): bool => in_array($word, $words, true);
		$out = [];
		foreach ($words as $word) {
			$keep = match ($word) {
				'memory:review', 'memory.sensitive:read' => $has('memory:read'),
				'memory.sensitive:write'                  => $has('memory:write') || $has('memory:propose'),
				default                                   => true,
			};
			if ($keep) {
				$out[] = $word;
			}
		}

		return $out;
	}

	/**
	 * The word that keeps $words on a token: "pcp=rp". Empty for none.
	 *
	 * @param array<int, string> $words
	 */
	public static function mark(array $words): string {
		$letters = '';
		foreach (self::LETTERS as $word => $letter) {
			if (in_array($word, $words, true)) {
				$letters .= $letter;
			}
		}

		return $letters !== '' ? self::MARK . $letters : '';
	}

	/**
	 * The PCP scopes a stored scope string carries, or null when it has no
	 * PCP word (a connection made before this, or one that asked for none).
	 *
	 * @return array<int, string>|null
	 */
	public static function of(string $scope): ?array {
		foreach (ReadOnlyScope::words($scope) as $part) {
			if (str_starts_with($part, self::MARK)) {
				$letters = substr($part, strlen(self::MARK));

				return array_values(array_filter(
					self::words(),
					static fn (string $word): bool => str_contains($letters, self::LETTERS[$word])
				));
			}
		}

		return null;
	}

	/**
	 * A stored scope string as the token response gives it (SPEC §7.1:
	 * tokens carry PCP scope strings): the PCP scopes it stands for
	 * spelled out, after the brain's own words. "mcp pcp=rw" is
	 * "mcp memory:read memory:write"; "mcp limited" is
	 * "mcp limited memory:read memory:propose".
	 */
	public static function publicScope(string $scope): string {
		$rest = array_filter(
			ReadOnlyScope::words($scope),
			// The read-only word says the same as the PCP words do.
			static fn (string $part): bool => ! str_starts_with($part, self::MARK) && $part !== ReadOnlyScope::SCOPE
		);

		return implode(' ', array_merge(array_values($rest), self::forToken($scope)));
	}

	/**
	 * $scope with the PCP word for $requested added (once), when it says
	 * something the string does not say already: a request for the default
	 * grant, for `memory:read` alone (the read-only word says that) or for
	 * no PCP scope keeps the string as it was, and is read by forToken().
	 */
	public static function with(string $scope, string $requested): string {
		$words = self::requested($requested);
		$rest  = array_filter(ReadOnlyScope::words($scope), static fn (string $part): bool => ! str_starts_with($part, self::MARK));
		$mark  = in_array($words, [[], self::DEFAULTS, [ReadOnlyScope::SCOPE]], true) ? '' : self::mark($words);

		return trim(implode(' ', $rest) . ($mark !== '' ? ' ' . $mark : ''));
	}

	/**
	 * The PCP scopes a token's stored scope string stands for. With a PCP
	 * word: those. Without one: `memory:read` for the read-only connection
	 * (#976), else the default grant of a team context (SPEC §7.2), which
	 * is what such a client asked for or would have been given.
	 *
	 * @return array<int, string>
	 */
	public static function forToken(string $scope): array {
		$pcp = self::of($scope);
		if ($pcp !== null) {
			return $pcp;
		}

		$stored = ReadOnlyScope::words($scope);
		if (in_array(ReadOnlyScope::SCOPE, $stored, true)) {
			return [ReadOnlyScope::SCOPE];
		}

		return in_array('mcp', $stored, true) ? self::DEFAULTS : [];
	}

	/**
	 * What the opt-in scopes among $words let a client do, for the consent
	 * screen (SPEC §7.2: sensitive scopes, review and audit are opt-in per
	 * client, so the person is told). Plain sentences, in the fixed order.
	 *
	 * @param array<int, string> $words
	 * @return array<int, string>
	 */
	public static function optInLines(array $words): array {
		$lines = [
			'memory:write'           => __('Save and change memory pages directly, where this account may write', 'tomatio'),
			'memory:review'          => __('Approve or reject proposed changes, where this account may review', 'tomatio'),
			'memory.sensitive:read'  => __('Read pages marked sensitive', 'tomatio'),
			'memory.sensitive:write' => __('Write pages marked sensitive, and change that mark', 'tomatio'),
			'audit:read'             => __('Read the access log', 'tomatio'),
		];

		return array_values(array_intersect_key($lines, array_flip($words)));
	}
}
