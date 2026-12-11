<?php

declare(strict_types=1);

namespace AgentBrain\Modules\OAuth;

/**
 * PCP v0.3 discovery (SPEC §2): the context document at
 * /.well-known/pcp.json that tells PCP clients what this brain is (a team
 * context), where its MCP endpoint and protected resource metadata are, and
 * who can read its data. One site is one context.
 *
 * Hosts adjust the document with the tomatio/pcp_context_document
 * filter, for example controller_type "human" for a brain one person runs.
 */
final class PcpDiscovery {

	public const PATH = '/.well-known/pcp.json';

	/**
	 * The PCP version this brain says it meets, in the context document
	 * and in the MCP extension declaration. It moves to 0.4 when all of
	 * v0.4 is met (#1492), not before.
	 */
	public const VERSION = '0.3';

	/**
	 * The default grant for a new client in a team context (PCP §7.2),
	 * advertised in the protected resource metadata and the 401 challenge.
	 * Tokens carry the plugin's own "mcp" scope. B99 (#976): a client
	 * that asks for `memory:read` alone gets a read-only connection
	 * (ReadOnlyScope); asking for both, as advertised, keeps the full one.
	 */
	public const DEFAULT_SCOPES = ['memory:read', 'memory:propose'];

	/**
	 * The context document's own URL: `pcp_context` in the protected
	 * resource metadata (PCP v0.4 §2.5, §3.2 item 1). Same origin as the
	 * MCP endpoint, since both come from this site's home URL.
	 */
	public static function url(): string {
		return home_url(self::PATH);
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function contextDocument(): array {
		$document = [
			'pcp_version'       => self::VERSION,
			'kind'              => 'team',
			'controller_type'   => 'org',
			// #1492: the PCP address, which lists PCP's standard tools. The
			// brain's own tools stay at .../mcp.
			'mcp_endpoint'      => \AgentBrain\Core\RestNamespaces::pcpUrl(),
			'resource_metadata' => Metadata::pcpResourceMetadataUrl(),
			'profile'           => 'none',
			// Scopes are PCP partitions with per-agent access lists; the
			// curator queue is PCP review.
			'features'          => ['partitions', 'review'],
			// true: a full PCP export and import of our own format exist and
			// the export → restore → export round trip passes in CI (#514).
			'export'            => true,
			// Plaintext in the site's own database: the host can read it.
			'encryption'        => [
				'key_custody' => 'host',
				'readable_by' => ['principals', 'host'],
			],
		];

		/**
		 * Filters the PCP context document served at /.well-known/pcp.json.
		 *
		 * @param array<string, mixed> $document
		 */
		return (array) \AgentBrain\Core\Hooks::filter('pcp_context_document', $document);
	}
}
