<?php

declare(strict_types=1);

namespace AgentBrain\Core;

/**
 * B353: which conversation an MCP call belongs to, so each tool call
 * (the `ability.invoked` audit row) and each memory can be grouped by
 * conversation and app, and save coverage measured.
 *
 * The raw key is the MCP session when the client keeps one, else the
 * connection that authenticated the request (the OAuth token family or
 * the application password, Mcp\AdapterBridge::connectionKey()), else the
 * client's name; always with the user. A client can choose its session id
 * or name, but never the user it is authenticated as, so a key is never
 * client-chosen alone (the same key Mcp\MemoryDue counts by). Only a keyed
 * hash of it is stored (hash()), never the session id or token family.
 *
 * What the key can and cannot tell apart: apps that reach a brain through
 * the person's claude.ai connector send clientInfo "Anthropic/ClaudeAI"
 * 1.0.0, sign in as the same OAuth client (its metadata document at
 * claude.ai) and share one token family per person, and most of their
 * calls carry no MCP session. For them the key falls back to the
 * connection, which is one per person, not one per chat: the save-coverage
 * read splits such keys at a quiet gap instead (Mcp\SaveCoverage). Seen on
 * a live brain (22 Dec 2026, B362): the Claude Code desktop app sends that
 * label; claude.ai chat in the Claude mobile app sent claude-code builds
 * ending in -ccs instead; Cowork and claude.ai on the web were not seen
 * yet. (The 21 Dec note that claude.ai chat sends "Anthropic/ClaudeAI" was
 * inferred, not observed.) Core\ClientApp names the apps; userAgent() and
 * the handshake fingerprint (ClientContext) are kept with each call so the
 * rest can be told apart once they are seen.
 *
 * Core so the Audit and Memory modules can read it without depending on
 * the Mcp module; the connection key is looked up through the Mcp class
 * only when it is loaded.
 */
final class Conversation {

	/** How the key was formed. */
	public const BY_SESSION    = 'session';
	public const BY_CONNECTION = 'connection';
	public const BY_CLIENT     = 'client';

	/** Hex characters kept of the keyed hash. */
	public const HASH_LENGTH = 32;

	private const USER_AGENT_MAX = 120;

	/**
	 * The raw key and how it was formed, for $userId on this request, or
	 * null outside an MCP request (no session, connection or client).
	 *
	 * @return array{key: string, by: string}|null
	 */
	public static function raw(int $userId): ?array {
		$session = isset($_SERVER['HTTP_MCP_SESSION_ID']) && is_string($_SERVER['HTTP_MCP_SESSION_ID']) ? $_SERVER['HTTP_MCP_SESSION_ID'] : '';
		if ($session !== '') {
			return ['key' => $userId . '|s|' . $session, 'by' => self::BY_SESSION];
		}

		$connection = class_exists(\AgentBrain\Modules\Mcp\AdapterBridge::class) ? \AgentBrain\Modules\Mcp\AdapterBridge::connectionKey() : null;
		if ($connection !== null) {
			return ['key' => $userId . '|c|' . $connection, 'by' => self::BY_CONNECTION];
		}

		$client = ClientContext::current();
		if ($client !== null) {
			return ['key' => $userId . '|a|' . $client, 'by' => self::BY_CLIENT];
		}

		return null;
	}

	/**
	 * The stored form of the current conversation for $userId: its hash and
	 * how it was formed. Null outside an MCP request.
	 *
	 * @return array{conv: string, by: string}|null
	 */
	public static function current(int $userId): ?array {
		$raw = self::raw($userId);

		return $raw === null ? null : ['conv' => self::hash($raw['key']), 'by' => $raw['by']];
	}

	/**
	 * A keyed hash of a raw key (Forget\DigestKey, purpose "conversation"):
	 * equal keys give equal hashes on this brain, and the key cannot be
	 * recovered or guessed from it.
	 */
	public static function hash(string $raw): string {
		return substr(\AgentBrain\Modules\Forget\DigestKey::digest('conversation', $raw), 0, self::HASH_LENGTH);
	}

	/** Whether $value has the stored form of hash(). */
	public static function isHash(string $value): bool {
		return preg_match('/^[0-9a-f]{' . self::HASH_LENGTH . '}$/', $value) === 1;
	}

	/**
	 * The request's User-Agent, cut to letters, digits and a few signs and
	 * to 120 characters, or null when there is none. What a client says
	 * about itself beyond clientInfo; kept so apps that share a clientInfo
	 * can be told apart later if their user agents differ.
	 */
	public static function userAgent(): ?string {
		$agent = isset($_SERVER['HTTP_USER_AGENT']) && is_string($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '';
		$agent = trim(preg_replace('/[^A-Za-z0-9 ._\/();:,+-]/', '', $agent) ?? '');

		return $agent === '' ? null : substr($agent, 0, self::USER_AGENT_MAX);
	}
}
