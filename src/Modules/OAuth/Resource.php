<?php

declare(strict_types=1);

namespace AgentBrain\Modules\OAuth;

use AgentBrain\Core\RestNamespaces;
use AgentBrain\Modules\Mcp\AdapterBridge;

/**
 * RFC 8707 resource indicators (#1223): which MCP address an OAuth grant
 * was issued for.
 *
 * One brain has one MCP server, reachable at several spellings: the
 * `agent-brain/v1` and `tomatio/v1` namespaces, the role-switching address
 * (`.../mcp-roles`, #647) and the older `.../mcp?roles=1`. These are ONE
 * resource: key() folds them to the same value, so a token issued for one
 * works on the others (as it always did; RoleSwitching decides whether the
 * connection may switch roles). key() returns null for an address that is
 * not MCP-shaped, but it keeps the supplied scheme, host and port, so it
 * does not say whether the address is this site's: permits() does, by
 * comparing the key to ownKey(). Authorize and Bearer both ask permits():
 * authorize refuses another scheme, host, port or any other route
 * (invalid_target), and Bearer refuses a token whose stored resource is
 * not this site's MCP resource.
 *
 * The scheme and the host and port must equal those of rest_url(). Only a
 * trailing slash, the namespace spelling, the roles route and ?roles=1 are
 * folded. A token stored for the other scheme (a site that moved from http
 * to https, or a proxy that changes what rest_url() reports) is refused by
 * Bearer, and its client signs in again.
 *
 * Decision (#1391): an explicit default port (example.org:80 on http, :443
 * on https) and a trailing-dot host (example.org.) are the same origin in a
 * browser, but they are refused on purpose. The resource is an audience
 * identifier compared byte for byte after lower-casing, the site never
 * writes those spellings in its own metadata, and refusing is fail-closed;
 * accepting them would need a second normaliser for no client we know of.
 * Non-ASCII (IDN) hosts are not folded to punycode and are refused the same
 * way. A backslash, a control character, a space or userinfo anywhere in
 * the address is refused.
 *
 * Documented fallback: a grant with no resource (the client sent none, or
 * the token predates #1223) stores an empty string and is not bound.
 */
final class Resource {

	/** The OAuth error code RFC 8707 section 2 names for an unacceptable resource. */
	public const ERROR_INVALID_TARGET = 'ab_oauth_invalid_target';

	/**
	 * Stands in for a resource value the authorize request carried that
	 * cannot be kept as text (control bytes, too long, not a URL). Never
	 * a valid resource: key() refuses it, so the request is invalid_target.
	 */
	public const UNACCEPTABLE = 'urn:tomatio:invalid-resource';

	/**
	 * The folded identity of an MCP address ("scheme://host[:port]/base|mcp"),
	 * or null when $url is not one of this brain's MCP addresses. A trailing
	 * slash, the namespace spelling, the roles route and ?roles=1 do not
	 * matter; the scheme (http or https, required), the host, the port and
	 * the site's REST base do.
	 */
	public static function key(string $url): ?string {
		// A backslash, a control character or a space: PHP and a browser read
		// the authority differently (https://evil.invalid\@example.org/...
		// is host example.org to PHP), so none is accepted (#1391).
		if (preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1) {
			return null;
		}

		$parts = wp_parse_url($url);
		if (! is_array($parts) || empty($parts['host'])) {
			return null;
		}

		if (! in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)) {
			return null;
		}

		if (isset($parts['user']) || isset($parts['pass'])) {
			return null;
		}

		$own = wp_parse_url(rest_url('/'));
		if (! is_array($own) || empty($own['host'])) {
			return null;
		}

		parse_str((string) ($parts['query'] ?? ''), $query);
		$base = untrailingslashit((string) ($own['path'] ?? ''));
		$path = untrailingslashit((string) ($parts['path'] ?? ''));

		if (isset($query['rest_route'])) {
			// Sites without pretty permalinks: the route is the query argument.
			if ($path !== $base && $path !== untrailingslashit($base . '/index.php') && $path !== '') {
				return null;
			}
			$route = is_string($query['rest_route']) ? untrailingslashit($query['rest_route']) : '';
		} else {
			if ($base !== '' && ! str_starts_with($path, $base . '/')) {
				return null;
			}
			$route = substr($path, strlen($base));
		}

		if (! self::isMcpRoute($route)) {
			return null;
		}

		return self::identity($parts, $own);
	}

	/**
	 * The folded identity of this site's MCP resource: the key every
	 * request on one of its addresses is compared by.
	 */
	public static function ownKey(): string {
		$own = wp_parse_url(rest_url('/'));

		return is_array($own) ? self::identity($own, $own) : '';
	}

	/** True when a token that stored $resource may be used on this site's MCP endpoint. */
	public static function permits(string $resource): bool {
		if ($resource === '') {
			return true; // The documented fallback: an unbound grant.
		}

		$key = self::key($resource);

		return $key !== null && $key === self::ownKey();
	}

	/**
	 * @param array<string, mixed> $parts wp_parse_url() of the address
	 * @param array<string, mixed> $own   wp_parse_url() of rest_url('/')
	 */
	private static function identity(array $parts, array $own): string {
		$scheme = strtolower((string) ($parts['scheme'] ?? ''));
		$host   = strtolower((string) ($parts['host'] ?? ''));
		$port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
		$base = untrailingslashit((string) ($own['path'] ?? ''));

		return $scheme . '://' . $host . $port . $base . '|mcp';
	}

	private static function isMcpRoute(string $route): bool {
		$route = '/' . trim($route, '/');
		// #1492: the PCP address is the same brain and the same grants, so
		// it folds into the one resource like the other spellings.
		if ($route === RestNamespaces::pcpRoute()) {
			return true;
		}
		foreach (RestNamespaces::all() as $namespace) {
			if ($route === '/' . $namespace . '/mcp' || $route === '/' . $namespace . '/' . AdapterBridge::ROLES_ROUTE) {
				return true;
			}
		}

		return false;
	}
}
