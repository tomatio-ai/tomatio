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
 * connection may switch roles). A resource on another host, or on any
 * other route, is not ours: key() returns null, authorize refuses it
 * (invalid_target), and Bearer refuses a token whose stored resource is
 * not this site's MCP resource.
 *
 * Documented fallback: a grant with no resource (the client sent none, or
 * the token predates #1223) stores an empty string and is not bound.
 */
final class Resource {

	/** The OAuth error code RFC 8707 section 2 names for an unacceptable resource. */
	public const ERROR_INVALID_TARGET = 'ab_oauth_invalid_target';

	/**
	 * The folded identity of an MCP address ("host[:port]/base|mcp"), or
	 * null when $url is not one of this brain's MCP addresses. Scheme, a
	 * trailing slash, the namespace spelling, the roles route and ?roles=1
	 * do not matter; the host, the port and the site's REST base do.
	 */
	public static function key(string $url): ?string {
		$parts = wp_parse_url($url);
		if (! is_array($parts) || empty($parts['host'])) {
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
		$host = strtolower((string) ($parts['host'] ?? ''));
		$port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
		$base = untrailingslashit((string) ($own['path'] ?? ''));

		return $host . $port . $base . '|mcp';
	}

	private static function isMcpRoute(string $route): bool {
		$route = '/' . trim($route, '/');
		foreach (RestNamespaces::all() as $namespace) {
			if ($route === '/' . $namespace . '/mcp' || $route === '/' . $namespace . '/' . AdapterBridge::ROLES_ROUTE) {
				return true;
			}
		}

		return false;
	}
}
