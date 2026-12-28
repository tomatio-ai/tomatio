<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Mcp;

/**
 * Cards in the chat (#1317, B61): the MCP Apps extension
 * (`io.modelcontextprotocol/ui`, spec 2026-01-26), which Claude (web,
 * Desktop, iOS, Android) and ChatGPT draw from a connector added by
 * address. A card is two things on our MCP server:
 *
 *  - a page: a resource ability whose `meta.mcp.uri` is a `ui://` address
 *    and whose MIME type is MIME. It returns one self-contained HTML page
 *    (pageContents()). Its name goes in AbilityNames::RESOURCES, which
 *    AdapterBridge passes to the adapter;
 *  - a tool whose `meta.mcp._meta` points at that page (toolMeta()). When
 *    the AI calls the tool, an app that supports MCP Apps draws the page in
 *    the chat and hands it the tool's result; any other app shows the
 *    result as text.
 *
 * The page talks to the app over postMessage (JSON-RPC: ui/initialize,
 * ui/notifications/tool-result, tools/call). It loads nothing from the
 * network: the app's default sandbox allows inline script and style only.
 * B60 (tests/fixtures/b60-card) is the test this follows.
 *
 * Like every Mcp class but AdapterBridge, it never touches `WP\MCP\*`.
 */
final class McpApps {

	/** The extension id, declared under capabilities.extensions. */
	public const EXTENSION = 'io.modelcontextprotocol/ui';

	/** The MIME type of a card page. */
	public const MIME = 'text/html;profile=mcp-app';

	/**
	 * `meta.mcp._meta` for a tool that shows the page at $uri: the standard
	 * key, the flat key older MCP Apps hosts read, and ChatGPT's alias.
	 *
	 * @return array<string, mixed>
	 */
	public static function toolMeta(string $uri): array {
		return [
			'ui'                    => [
				'resourceUri' => $uri,
				'visibility'  => ['model', 'app'],
			],
			'ui/resourceUri'        => $uri,
			'openai/outputTemplate' => $uri,
		];
	}

	/**
	 * toolMeta() plus the two status lines ChatGPT shows while the tool runs
	 * and once it has answered.
	 *
	 * @return array<string, mixed>
	 */
	public static function toolMetaWithStatus(string $uri, string $invoking, string $invoked): array {
		return self::toolMeta($uri) + [
			'openai/toolInvocation/invoking' => $invoking,
			'openai/toolInvocation/invoked'  => $invoked,
		];
	}

	/**
	 * What the app reads next to the page: a border round the card, and no
	 * network, no outside images or fonts (an empty CSP list is the app's
	 * strict default, said out loud). No `domain`: Claude rejects one that
	 * is not its own hash of the connector address.
	 *
	 * @return array<string, mixed>
	 */
	public static function pageMeta(): array {
		return [
			'ui' => [
				'prefersBorder' => true,
				'csp'           => [
					'connectDomains'  => [],
					'resourceDomains' => [],
				],
			],
		];
	}

	/**
	 * `meta.mcp` for a page's resource ability.
	 *
	 * @return array<string, mixed>
	 */
	public static function pageAbilityMeta(string $uri): array {
		return [
			'uri'      => $uri,
			'mimeType' => self::MIME,
			'_meta'    => self::pageMeta(),
		];
	}

	/**
	 * What a page's resource ability returns: the HTML in $file, as the one
	 * item of resources/read contents. A missing file is an error, never an
	 * empty card.
	 *
	 * @return array<int, array<string, mixed>>|\WP_Error
	 */
	public static function pageContents(string $uri, string $file) {
		$html = is_readable($file) ? file_get_contents($file) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a file shipped in the plugin.
		if (! is_string($html) || $html === '') {
			return new \WP_Error('ab_card_page_missing', __('The card page is missing from this copy of the plugin.', 'tomatio'), ['status' => 500]);
		}

		return [
			[
				'uri'      => $uri,
				'mimeType' => self::MIME,
				'text'     => $html,
				'_meta'    => self::pageMeta(),
			],
		];
	}

	/** The folder the card pages ship in. */
	public static function pagesDir(): string {
		return (defined('AGENT_BRAIN_PLUGIN_DIR') ? \AGENT_BRAIN_PLUGIN_DIR : dirname(__DIR__, 3)) . '/assets/mcp-apps';
	}
}
