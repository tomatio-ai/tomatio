<?php

declare(strict_types=1);

namespace AgentBrain\Modules\OAuth;

use AgentBrain\Core\RestNamespaces;
use AgentBrain\Modules\Admin\BrandIcon;

/**
 * RFC 8414 authorization-server metadata and RFC 9728 protected-resource
 * metadata for the MCP endpoint and for the role-switching address
 * mcp-roles (#647), under either namespace spelling: each spelling's
 * metadata names its own address as the resource (#833).
 */
final class Metadata {

	/**
	 * @return array<string, mixed>
	 */
	public static function authorizationServer(): array {
		return [
			'issuer'                                => self::issuer(),
			// #942: no query string of its own (AuthorizeController::authorizeUrl).
			'authorization_endpoint'                => AuthorizeController::authorizeUrl(),
			'token_endpoint'                         => rest_url(RestNamespaces::ADVERTISED . '/oauth/token'),
			'revocation_endpoint'                    => rest_url(RestNamespaces::ADVERTISED . '/oauth/revoke'),
			'response_types_supported'               => ['code'],
			'grant_types_supported'                  => ['authorization_code', 'refresh_token'],
			'code_challenge_methods_supported'       => [Pkce::METHOD_S256],
			'token_endpoint_auth_methods_supported'  => ['none'],
			// B99 (#976): memory:read alone is a read-only connection (ReadOnlyScope).
			'scopes_supported'                       => ReadOnlyScope::SUPPORTED_WORDS,
			// Clients identify themselves by a Client ID Metadata Document
			// (Cimd); without this flag a client looking for a
			// registration_endpoint concludes it cannot register at all.
			'client_id_metadata_document_supported' => true,
			// #239: RFC 7591 Dynamic Client Registration as the second way
			// in, alongside CIMD (Rest::handleRegister).
			'registration_endpoint'                  => rest_url(RestNamespaces::ADVERTISED . Dcr::ROUTE_BASE),
			// RFC 9207: authorization responses carry iss (AuthorizeController).
			'authorization_response_iss_parameter_supported' => true,
		];
	}

	/** The issuer identifier, also sent as iss in authorization responses (RFC 9207). */
	public static function issuer(): string {
		return untrailingslashit(site_url());
	}

	/**
	 * Where a client finds protectedResource() (RFC 9728 section 3): the
	 * path-suffixed well-known URL of the MCP endpoint, advertised in the
	 * MCP 401's WWW-Authenticate challenge and as resource_metadata in the
	 * PCP context document (PCP §3.2 item 2). The bare root path keeps
	 * serving the same document for clients that fall back to it.
	 */
	public static function protectedResourceMetadataUrl(string $namespace = RestNamespaces::ADVERTISED): string {
		return home_url(WellKnown::RESOURCE_PATH . WellKnown::resourcePath($namespace));
	}

	/**
	 * Where a client finds the role-switching address's metadata
	 * (protectedResource(true)): the path-suffixed well-known URL of
	 * .../mcp-roles, named in that route's 401 challenge (#647).
	 */
	public static function rolesResourceMetadataUrl(string $namespace = RestNamespaces::ADVERTISED): string {
		return home_url(WellKnown::RESOURCE_PATH . WellKnown::rolesResourcePath($namespace));
	}

	/**
	 * @param bool $roles True for the role-switching address's own metadata
	 *                    (WellKnown, at rolesResourceMetadataUrl()).
	 * @param string $namespace The spelling the client asked under; the
	 *                          resource is that spelling's address.
	 * @return array<string, mixed>
	 */
	public static function protectedResource(bool $roles = false, string $namespace = RestNamespaces::ADVERTISED): array {
		// Asked for from a role-switching address (see Challenge), the
		// resource is that address, so clients send it back at consent: the
		// mcp-roles URL with no query (#647), or for the older address the
		// MCP endpoint with ?roles=1.
		if ($roles) {
			$resource = RoleSwitching::rolesUrl($namespace);
		} elseif (RoleSwitching::requestHasRolesQuery()) {
			$resource = RoleSwitching::legacyRolesUrl($namespace);
		} else {
			$resource = RestNamespaces::mcpUrl($namespace);
		}

		return self::resourceDocument($resource);
	}

	/**
	 * Where a client finds pcpResource(): the path-suffixed well-known URL
	 * of the PCP address, named in that route's 401 challenge and as
	 * resource_metadata in the context document (#1492).
	 */
	public static function pcpResourceMetadataUrl(): string {
		return home_url(WellKnown::RESOURCE_PATH . WellKnown::pcpResourcePath());
	}

	/**
	 * The protected resource metadata of the PCP address (#1492). It names
	 * the context document in `pcp_context` (PCP v0.4 §2.5, §3.2 item 1),
	 * so a client that was given only the address finds the document
	 * before it has a token. The other addresses' metadata does not carry
	 * it: the context document names this address, and a client checks
	 * the document's mcp_endpoint against the resource (§2.5 step 3).
	 *
	 * @return array<string, mixed>
	 */
	public static function pcpResource(): array {
		return self::resourceDocument(RestNamespaces::pcpUrl()) + ['pcp_context' => PcpDiscovery::url()];
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function resourceDocument(string $resource): array {
		return [
			'resource'              => $resource,
			'authorization_servers' => [self::issuer()],
			// PCP §3.2 item 1: the default grant, and bearer tokens in the header only.
			'scopes_supported'         => PcpDiscovery::DEFAULT_SCOPES,
			'bearer_methods_supported' => ['header'],
			// RFC 9728 §2: a name people can read, for clients that show one (#778).
			'resource_name'            => BrandIcon::name(),
		];
	}
}
