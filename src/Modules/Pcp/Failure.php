<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Pcp;

/**
 * A PCP tool error (SPEC §6.3): a code from the fixed list and a message.
 * A tool handler throws it; Tools turns it into an `isError` result whose
 * text starts with "<code>: ", and Server adds `structuredContent.error`.
 */
final class Failure extends \RuntimeException {

	public const CODES = ['invalid_input', 'not_found', 'forbidden', 'conflict', 'too_large', 'rate_limited', 'locked', 'unsupported', 'internal', 'action_required', 'cursor_expired'];

	/** @var array<string, mixed> required_scopes, violations */
	private array $extra;

	/**
	 * @param array<string, mixed> $extra
	 */
	private function __construct(private string $pcpCode, string $message, array $extra = []) {
		parent::__construct($message);
		$this->extra = $extra;
	}

	public static function invalidInput(string $message): self {
		return new self('invalid_input', $message);
	}

	/** A page that does not exist, or that the caller may not know exists: one message for both. */
	public static function notFound(string $message = 'no page there'): self {
		return new self('not_found', $message);
	}

	/**
	 * @param array<int, string> $requiredScopes
	 */
	public static function forbidden(string $message, array $requiredScopes = []): self {
		return new self('forbidden', $message, $requiredScopes !== [] ? ['required_scopes' => array_values($requiredScopes)] : []);
	}

	/** The path is taken, or the page changed since it was read (SPEC §5.2.2, §6.2). */
	public static function conflict(string $message): self {
		return new self('conflict', $message);
	}

	public static function tooLarge(string $message): self {
		return new self('too_large', $message);
	}

	/** Something PCP allows that this server does not do. */
	public static function unsupported(string $message): self {
		return new self('unsupported', $message);
	}

	public static function internal(string $message = 'the call failed'): self {
		return new self('internal', $message);
	}

	public function pcpCode(): string {
		return $this->pcpCode;
	}

	/** The first text block of the result: "<code>: <message>" (SPEC §6.3 item 1). */
	public function text(): string {
		return $this->pcpCode . ': ' . $this->getMessage();
	}

	/**
	 * `structuredContent` of the error result (SPEC §6.3 item 2).
	 *
	 * @return array{error: array<string, mixed>}
	 */
	public function structured(): array {
		return ['error' => ['code' => $this->pcpCode, 'message' => $this->getMessage()] + $this->extra];
	}

	/**
	 * The structured form of an error text this module did not produce
	 * itself (the adapter's own "Permission denied", say): the code when
	 * the text starts with one, else `internal`.
	 *
	 * @return array{error: array{code:string, message:string}}
	 */
	public static function structuredFromText(string $text): array {
		$text  = trim($text);
		$parts = explode(': ', $text, 2);
		if (count($parts) === 2 && in_array($parts[0], self::CODES, true)) {
			return ['error' => ['code' => $parts[0], 'message' => $parts[1]]];
		}

		return ['error' => ['code' => 'internal', 'message' => $text !== '' ? $text : 'the call failed']];
	}
}
