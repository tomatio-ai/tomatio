<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Mcp;

use AgentBrain\Core\ActionContext;
use AgentBrain\Core\ClientContext;
use AgentBrain\Core\RestNamespaces;
use AgentBrain\Modules\DataStore\TioDayNeeds;
use AgentBrain\Modules\OAuth\Bearer;
use AgentBrain\Modules\OAuth\Connections;
use WP\MCP\Core\McpAdapter;
use WP\MCP\Core\McpServer;
use WP\MCP\Infrastructure\ErrorHandling\ErrorLogMcpErrorHandler;
use WP\MCP\Infrastructure\Observability\ErrorLogMcpObservabilityHandler;
use WP\MCP\Transport\HttpTransport;
use WP\MCP\Transport\Infrastructure\McpWireOrchestrator;
use WP\MCP\Transport\Infrastructure\SessionManager;
use WP\McpSchema\Schemas;

/**
 * THE ONLY FILE in this codebase allowed to reference `WP\MCP\*`
 * (wordpress/mcp-adapter, pinned exactly to 0.7.1) classes. Every other
 * module talks to MCP exclusively through the static methods here, so an
 * adapter upgrade or replacement is a one-file change plus
 * tests/integration/Mcp/AdapterBridgeContractTest.php.
 *
 * Responsibilities:
 *  - Boot the adapter singleton and register our one custom server on the
 *    `mcp_adapter_init` hook, at route namespace `agent-brain/v1`, route
 *    `mcp` (⇒ REST URL `/wp-json/agent-brain/v1/mcp`), listing exactly the
 *    abilities in AbilityNames::ALL as tools (plus their `tomatio/` rename
 *    aliases during the #184 alias window, via AbilityNames::allWithAliases()).
 *    The alias namespace `tomatio/v1` is mirrored by registerAliasRoute().
 *  - Supply the transport-level permission callback (TransportGuard::check)
 *    so every request to that route is refused unless
 *    Core\Health::isDegraded() is false AND
 *    Identity\TransportAuth::check() passes (app password or OAuth; never
 *    cookie/nonce).
 *  - Filter `mcp_adapter_tools_list` (adapter public hook, since 0.5.0) so
 *    discovery (tools/list) for OUR server only ever lists abilities the
 *    requesting user may actually execute — never all of them unconditionally
 *    — and lists each tool once, under its `tomatio-` spelling (#637; the
 *    `agent-brain-` spelling stays callable, see AbilityNames::isListedToolName()).
 *
 * Transport session rule (pinned in docs/mcp-transport-session-rule.md and
 * tests/integration/Mcp/TransportSessionTest.php, #251): a legacy request
 * (protocol 2025-11-25 and older) needs a valid `Mcp-Session-Id` on EVERY
 * JSON-RPC request except `initialize`, for read-only tools and mutations
 * alike: there is no tool-dependent split. #948: an MCP 2026-07-28 request
 * is stateless (no initialize, no session; each request carries its
 * protocol version, client info and capabilities in `params._meta`), and
 * the adapter serves it without one. Both rules are enforced inside the
 * pinned adapter (HttpRequestHandler / McpWireOrchestrator /
 * HttpSessionValidator); this class contributes the per-request
 * observability log line (see registerServer()) that makes any refusal
 * diagnosable, and fillSessionProtocolVersion() below.
 */
final class AdapterBridge {

	public const SERVER_ID              = 'agent-brain-mcp';

	public const SERVER_ROUTE_NAMESPACE = 'agent-brain/v1';
	public const SERVER_ROUTE           = 'mcp';

	/** Where server/discover carries the serverInfo (MCP 2026-07-28). */
	public const DISCOVER_SERVER_INFO = 'io.modelcontextprotocol/serverInfo';

	/**
	 * The role-switching connector address (#647): agent-brain/v1/mcp-roles
	 * and tomatio/v1/mcp-roles, the same server as SERVER_ROUTE
	 * (registerRolesRoutes()). OAuth\RoleSwitching treats it as the roles
	 * resource.
	 */
	public const ROLES_ROUTE = 'mcp-roles';
	public const SERVER_NAME            = 'TomaTío MCP Server';
	public const SERVER_VERSION         = 'v1';

	/** JSON-RPC codes MCP Adapter answers a tools/call for an unknown name with (-32003 before 0.7, -32602 since). */
	private const TOOL_NOT_FOUND_CODES = [-32003, -32602];

	/** MCP 2026-07-28 per-request `_meta` keys (#948). */
	private const META_PROTOCOL_VERSION = 'io.modelcontextprotocol/protocolVersion';
	private const META_CLIENT_INFO      = 'io.modelcontextprotocol/clientInfo';

	/** B362: the client's capabilities on an MCP 2026-07-28 request. */
	private const META_CLIENT_CAPABILITIES = 'io.modelcontextprotocol/clientCapabilities';

	/** #1210: whether quietLateAdapterPluginBoot() already ran this request. */
	private static bool $lateBootQuieted = false;

	/**
	 * Called once from Mcp\Module::register() on every request. Registering
	 * the same WordPress action callback twice is a documented no-op in
	 * WordPress core (add_action() dedupes identical callbacks), so this is
	 * safe to call unconditionally.
	 */
	public static function registerHooks(): void {
		if (! class_exists(McpAdapter::class)) {
			// wordpress/mcp-adapter did not load (composer dependency
			// missing/broken). Nothing to wire; ModuleRegistry/Health
			// already surfaces a degraded state for a module whose
			// register() throws, but this path deliberately does NOT throw
			// — a missing adapter must not fatal an unrelated request, it
			// must simply mean no MCP server exists this request.
			return;
		}

		if (function_exists('add_filter')) {
			// The PRD calls for exactly ONE custom MCP server (route
			// `agent-brain/v1/mcp`) — the adapter's own generic default
			// server (mcp-adapter/discover-abilities etc., at route `mcp`)
			// is not part of that contract, so our bundled copy never
			// creates it. #905: when the site runs the MCP Adapter plugin,
			// that server is the site's own, so it is left alone
			// (defaultServerWanted()).
			add_filter('mcp_adapter_create_default_server', [self::class, 'defaultServerWanted']);

			// #905: our abilities are served by our server only. The
			// default server and the AI plugin's "MCP Access" screen
			// (which overrides exposure at priority 100) would otherwise
			// run them outside our per-agent tool list and client context.
			// #1210: at PHP_INT_MAX, so no other plugin's filter (Respira's
			// Inhale, an exposure screen) can make one public after us.
			// Nothing of ours reads meta.mcp.public in this filter, so the
			// read-only guard below may run before it.
			add_filter('wp_register_ability_args', [self::class, 'keepOffOtherServers'], PHP_INT_MAX, 2);
			// B99 (#976): a read-only (memory:read) connection is refused
			// every tool not annotated read only, in tools/list and tools/call.
			add_filter('wp_register_ability_args', [\AgentBrain\Modules\OAuth\ReadOnlyScope::class, 'guardArgs'], PHP_INT_MAX - 5, 2);
			// #1249: an observer agent is refused every tool not annotated read only,
			// at call time and in tools/list, whatever scopes it holds.
			add_filter('wp_register_ability_args', [ObserverGuard::class, 'guardArgs'], PHP_INT_MAX - 4, 2);
		}

		// Boots the adapter singleton (idempotent: instance() short-circuits
		// on repeat calls) so its own `rest_api_init`/`init` wiring runs and
		// `mcp_adapter_init` fires at all.
		McpAdapter::instance();

		if (function_exists('add_action')) {
			// #1210: see quietLateAdapterPluginBoot().
			add_action('mcp_adapter_init', [self::class, 'quietLateAdapterPluginBoot'], 0);
			add_action('mcp_adapter_init', [self::class, 'registerServer']);
			// #184 rename alias: tomatio/v1/mcp mirrors the canonical server
			// route for at least one minor release.
			add_action('rest_api_init', [self::class, 'registerAliasRoute']);
			// #647: the role-switching address, a path with no query.
			add_action('rest_api_init', [self::class, 'registerRolesRoutes']);
		}

		if (function_exists('add_filter')) {
			add_filter('mcp_adapter_tools_list', [self::class, 'filterToolsForCurrentUser'], 10, 2);
			// #1317: a card page is listed only to who may read it.
			add_filter('mcp_adapter_resources_list', [self::class, 'filterResourcesForCurrentUser'], 10, 2);
			add_filter('mcp_adapter_tool_call_result', [self::class, 'explainInvalidInput'], 10, 4);
			// #1448: an answer that names a tool off the caller's list says how to reach it.
			add_filter('mcp_adapter_tool_call_result', [self::class, 'routeUnlistedTools'], 20, 5);
		}

		// M1 (the design contracts "Fix wave — mixed Kimi +
		// Claude team test", Unit M): capture Core\ClientContext from the
		// `initialize` request's clientInfo, and restore it (from the
		// adapter's own session store, never a client-supplied value on a
		// later request) for every subsequent request over the same
		// Mcp-Session-Id. Plain WordPress REST hooks, not `WP\MCP\*` — the
		// adapter itself exposes no filter carrying both the raw request
		// params and the negotiated session id, so this reads the same
		// transport-level request/response our own REST route already
		// handles rather than reaching into adapter internals.
		if (function_exists('add_filter')) {
			add_filter('rest_request_before_callbacks', [self::class, 'restoreClientContext'], 10, 3);

			// #948: a legacy session request without MCP-Protocol-Version
			// gets the version its session negotiated (see the method).
			add_filter('rest_request_before_callbacks', [self::class, 'fillSessionProtocolVersion'], 10, 3);

			// #948: MCP 2026-07-28 clients read the server's instructions
			// from server/discover, which the adapter builds without a
			// filter; this gives them the same per-connection instructions
			// that initialize carries (ServerIdentity).
			add_filter('rest_post_dispatch', [self::class, 'decorateDiscover'], 10, 3);

			// #1331: every tool schema in tools/list keeps `properties` a
			// JSON object, also when empty (ChatGPT drops the whole list
			// over one `"properties": []`).
			add_filter('rest_post_dispatch', [self::class, 'normaliseToolList'], 10, 3);

			// #1445: a call to a tool this brain does not have (often one an
			// out-of-date tool list still shows) says how to refresh.
			add_filter('rest_post_dispatch', [self::class, 'explainUnknownTool'], 10, 3);

			// #1317: tell the client our server serves cards (MCP Apps).
			add_filter('rest_post_dispatch', [self::class, 'declareMcpApps'], 11, 3);

			// Adapter 0.7 writes the Mcp-Session-Id header on the response
			// itself (HttpRequestHandler::handle_post()); 0.6 wrote it from
			// a `rest_post_dispatch` filter at the default priority. The
			// late priority (PHP_INT_MAX - 10, leaving headroom for anything
			// that legitimately wants to run last) keeps this reading the
			// header after anything else that may set it.
			// captureClientContext() itself still tolerates the header
			// being absent (e.g. a non-MCP-adapter transport): it simply
			// never persists a session, it does not guess one.
			add_filter('rest_post_dispatch', [self::class, 'captureClientContext'], PHP_INT_MAX - 10, 3);
		}
	}

	/**
	 * `rest_request_before_callbacks`: for our own route only, restores any
	 * previously captured client (keyed by the incoming Mcp-Session-Id
	 * header) into Core\ClientContext before the request reaches
	 * tools/call's execute_callback.
	 *
	 * @param mixed                                            $response
	 * @param array<string, mixed>                              $handler
	 * @param \WP_REST_Request                                  $request
	 * @return mixed
	 */
	public static function restoreClientContext($response, $handler, $request) {
		if (! self::isOwnRoute($request)) {
			return $response;
		}

		$sessionId = self::sessionIdFromRequest($request);
		if ($sessionId !== null) {
			ClientContext::restoreFromSession($sessionId);
			// PROV-6 (#175): same handshake, same session key — the read set
			// this session accumulated follows it across requests so a later
			// tools/call write can attach what the session has read.
			ActionContext::restoreFromSession($sessionId);

			return $response;
		}

		// #948: an MCP 2026-07-28 request has no session; it names its
		// client on every request instead (`params._meta`), the same
		// client-supplied value a legacy session records once at
		// initialize. Nothing is persisted: the next request names it again.
		$body       = self::jsonBody($request);
		$clientInfo = self::modernClientInfo($body);
		if ($clientInfo !== null) {
			ClientContext::set($clientInfo['name'], $clientInfo['version']);
			// B362: the handshake fingerprint, from the same _meta.
			$meta = is_array($body['params']['_meta'] ?? null) ? $body['params']['_meta'] : [];
			$info = is_array($meta[self::META_CLIENT_INFO] ?? null) ? $meta[self::META_CLIENT_INFO] : [];
			ClientContext::setFingerprint(ClientContext::fingerprintOf(
				is_string($meta[self::META_PROTOCOL_VERSION] ?? null) ? $meta[self::META_PROTOCOL_VERSION] : null,
				$meta[self::META_CLIENT_CAPABILITIES] ?? null,
				$info['title'] ?? null
			));
			// PROV-6 (#175): with no session, what this connection read
			// before it writes is kept per connection, the unit role
			// switching keeps its choice by (Dennis, 13 Nov 2026).
			ActionContext::restoreFromConnection(self::connectionKey());
		}

		return $response;
	}

	/**
	 * Opaque key of the connection that authenticated this request: the
	 * OAuth connection (user, client, token family) or the application
	 * password (user, password uuid). Null for anything else, such as a
	 * cookie session. Never derived from client input.
	 */
	public static function connectionKey(): ?string {
		$oauth = Bearer::currentConnectionKey();
		if ($oauth !== null) {
			return $oauth;
		}

		$uuid   = $GLOBALS['wp_rest_application_password_uuid'] ?? null;
		$userId = function_exists('get_current_user_id') ? get_current_user_id() : 0;
		if (is_string($uuid) && $uuid !== '' && $userId > 0) {
			return hash('sha256', 'app-password|' . $userId . '|' . $uuid);
		}

		return null;
	}

	/**
	 * The `io.modelcontextprotocol/clientInfo` of an MCP 2026-07-28 request
	 * (one whose `_meta` names protocol version 2026-07-28 or later), or
	 * null for any other request.
	 *
	 * @param array<string, mixed> $body
	 * @return array{name: ?string, version: ?string}|null
	 */
	public static function modernClientInfo(array $body): ?array {
		$params = is_array($body['params'] ?? null) ? $body['params'] : [];
		$meta   = is_array($params['_meta'] ?? null) ? $params['_meta'] : [];

		$version = $meta[self::META_PROTOCOL_VERSION] ?? null;
		if (! is_string($version) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $version) !== 1 || strcmp($version, Schemas::V2026_07_28) < 0) {
			return null;
		}

		$info = is_array($meta[self::META_CLIENT_INFO] ?? null) ? $meta[self::META_CLIENT_INFO] : [];

		return [
			'name'    => isset($info['name']) && is_string($info['name']) ? $info['name'] : null,
			'version' => isset($info['version']) && is_string($info['version']) ? $info['version'] : null,
		];
	}

	/**
	 * `rest_request_before_callbacks` (#948): a legacy request on a session
	 * that carries no MCP-Protocol-Version header gets the version its
	 * session negotiated at initialize. Adapter 0.7 refuses such a request
	 * for sessions negotiated at 2025-06-18 or later; 0.6 accepted it, and
	 * the spec lets the server rely on the negotiated version when the
	 * header is missing. A header the client did send is never changed.
	 *
	 * @param mixed            $response
	 * @param mixed            $handler
	 * @param \WP_REST_Request $request
	 * @return mixed
	 */
	public static function fillSessionProtocolVersion($response, $handler, $request) {
		// #1492: the PCP address is a second server on the same transport.
		$ours = self::isOwnRoute($request) || (is_object($request) && method_exists($request, 'get_route') && $request->get_route() === RestNamespaces::pcpRoute());
		if (! $ours || $request->get_method() !== 'POST') {
			return $response;
		}

		$version = $request->get_header('Mcp-Protocol-Version');
		if (is_string($version) && $version !== '') {
			return $response;
		}

		$sessionId = self::sessionIdFromRequest($request);
		$userId    = (int) get_current_user_id();
		if ($sessionId === null || $userId <= 0) {
			return $response;
		}

		$session = SessionManager::get_session($userId, $sessionId);
		if (! is_array($session) || ! is_array($session['client_params'] ?? null)) {
			// Unknown or expired session: the adapter answers it as before.
			return $response;
		}

		$request->set_header('Mcp-Protocol-Version', McpWireOrchestrator::negotiated_protocol_version($session['client_params']));

		return $response;
	}

	/**
	 * `rest_post_dispatch` (#948): a successful server/discover on our own
	 * route gets ServerIdentity's instructions (what this brain is, the
	 * scopes this connection reads, when to log), the text initialize
	 * carries for legacy clients. The adapter builds discover from the
	 * server description alone and has no filter for it.
	 *
	 * On every one of our addresses, once: the alias and role-switching
	 * addresses re-dispatch through rest_do_request(), which does not run
	 * this filter, so only the outer request reaches it.
	 *
	 * @param mixed            $response
	 * @param mixed            $server
	 * @param \WP_REST_Request $request
	 * @return mixed
	 */
	public static function decorateDiscover($response, $server, $request) {
		if (! $response instanceof \WP_REST_Response || $response->get_status() !== 200 || ! $request instanceof \WP_REST_Request || ! self::isOwnRoute($request)) {
			return $response;
		}

		if ((self::jsonBody($request)['method'] ?? null) !== 'server/discover') {
			return $response;
		}

		// The adapter's data is a stdClass whose `result` is still a schema
		// Record (DiscoverResult); a JSON round trip gives plain objects in
		// the shape the client receives, `{}` staying `{}`.
		$data = json_decode((string) wp_json_encode($response->get_data()));
		if (! $data instanceof \stdClass || ! isset($data->result) || ! $data->result instanceof \stdClass) {
			return $response;
		}

		$base = isset($data->result->instructions) && is_string($data->result->instructions) ? $data->result->instructions : '';

		$data->result->instructions = ServerIdentity::instructions($base, (int) get_current_user_id());

		// #1332: the serverInfo in `_meta` gets what initialize's has
		// (ServerIdentity::decorate()), for clients that read who the
		// server is from server/discover.
		if (! isset($data->result->_meta) || ! $data->result->_meta instanceof \stdClass) {
			$data->result->_meta = new \stdClass();
		}
		$info = $data->result->_meta->{self::DISCOVER_SERVER_INFO} ?? null;
		$info = $info instanceof \stdClass ? $info : new \stdClass();
		foreach (ServerIdentity::serverInfo() as $key => $value) {
			$info->{$key} = json_decode((string) wp_json_encode($value));
		}
		$data->result->_meta->{self::DISCOVER_SERVER_INFO} = $info;

		$response->set_data($data);

		return $response;
	}

	/**
	 * `rest_post_dispatch` (#1331): a successful tools/list on our own
	 * route sends every `properties` inside a tool's inputSchema or
	 * outputSchema as a JSON object. PHP encodes an empty array as `[]`,
	 * which is not valid JSON Schema, and ChatGPT then drops the whole
	 * tool list and shows "No tools available". The abilities declare no
	 * empty `properties` (the adapter fills in `{}`), so this is the net
	 * that keeps a future tool from bringing it back.
	 *
	 * @param mixed            $response
	 * @param mixed            $server
	 * @param \WP_REST_Request $request
	 * @return mixed
	 */
	public static function normaliseToolList($response, $server, $request) {
		if (! $response instanceof \WP_REST_Response || $response->get_status() !== 200 || ! $request instanceof \WP_REST_Request || ! self::isOwnRoute($request)) {
			return $response;
		}

		if ((self::jsonBody($request)['method'] ?? null) !== 'tools/list') {
			return $response;
		}

		$data = json_decode((string) wp_json_encode($response->get_data()));
		if (! $data instanceof \stdClass || ! isset($data->result) || ! $data->result instanceof \stdClass || ! is_array($data->result->tools ?? null)) {
			return $response;
		}

		// #1448: a listed tool's description that names an unlisted tool
		// says how to reach it.
		$unlisted = self::unlistedTools();

		foreach ($data->result->tools as $tool) {
			if (! $tool instanceof \stdClass) {
				continue;
			}
			if ($unlisted !== [] && isset($tool->description) && is_string($tool->description)) {
				$tool->description = ToolRoutes::annotate($tool->description, $unlisted);
			}
			foreach (['inputSchema', 'outputSchema'] as $key) {
				if (! isset($tool->{$key})) {
					continue;
				}
				$schema = self::objectProperties($tool->{$key});
				// MCP wants an object schema at the top, with properties.
				if ($schema instanceof \stdClass && ! isset($schema->properties)) {
					$schema->properties = new \stdClass();
				}
				$tool->{$key} = $schema;
			}
			// #1566: needs_person is required, though a few calls may leave it out.
			if (isset($tool->inputSchema) && $tool->inputSchema instanceof \stdClass) {
				$required = TioDayNeeds::listedRequired((string) ($tool->name ?? ''), (array) ($tool->inputSchema->required ?? []));
				if ($required !== []) {
					$tool->inputSchema->required = $required;
				}
			}
		}
		$response->set_data($data);

		return $response;
	}

	/**
	 * `rest_post_dispatch` (#1445): the adapter answers a tools/call for a
	 * name it does not know with a bare JSON-RPC -32003 "Tool not found".
	 * The usual cause is an AI whose tool list predates an update of the
	 * brain, so the message says which version the brain runs and how to
	 * refresh the list, and how to reach a tool in the meantime.
	 *
	 * @param mixed            $response
	 * @param mixed            $server
	 * @param \WP_REST_Request $request
	 * @return mixed
	 */
	public static function explainUnknownTool($response, $server, $request) {
		if (! $response instanceof \WP_REST_Response || ! $request instanceof \WP_REST_Request || ! self::isOwnRoute($request)) {
			return $response;
		}

		$body = self::jsonBody($request);
		if (($body['method'] ?? null) !== 'tools/call') {
			return $response;
		}

		// Adapter 0.7 answers -32602 (invalid params) with the same
		// "Tool not found: <name>" message; older versions -32003.
		$data = json_decode((string) wp_json_encode($response->get_data()), true);
		if (! is_array($data) || ! is_array($data['error'] ?? null)
			|| ! in_array((int) ($data['error']['code'] ?? 0), self::TOOL_NOT_FOUND_CODES, true)
			|| ! str_starts_with((string) ($data['error']['message'] ?? ''), 'Tool not found')) {
			return $response;
		}

		$tool = is_array($body['params'] ?? null) && is_string($body['params']['name'] ?? null) ? trim((string) $body['params']['name']) : '';
		$data['error']['message'] = self::unknownToolMessage($tool);
		$response->set_data($data);

		return $response;
	}

	/** The explained "Tool not found" message (#1445). */
	public static function unknownToolMessage(string $tool): string {
		return sprintf(
			/* translators: 1: the tool name the AI called, 2: the TomaTío version this brain runs. */
			__('Tool not found: %1$s. This brain runs TomaTío %2$s and has no tool by that name. If your tool list shows it, the list is out of date: refresh it (reconnect the connector in your AI\'s settings, or start a new conversation if your AI refreshes tools that way). Until then, tomatio-tool-search finds the current tools by what they do, and tomatio-tool-run calls any of them by name.', 'tomatio'),
			$tool,
			self::pluginVersion()
		);
	}

	/**
	 * $schema (decoded with objects, so `{}` stays `{}`) with every
	 * `properties` that is a list turned into an object, at any depth.
	 *
	 * @param mixed $schema
	 * @return mixed
	 */
	public static function objectProperties($schema) {
		if (is_array($schema)) {
			return array_map([self::class, 'objectProperties'], $schema);
		}
		if (! $schema instanceof \stdClass) {
			return $schema;
		}

		foreach (get_object_vars($schema) as $key => $value) {
			if ($key === 'properties' && is_array($value)) {
				// A list here is only ever the empty one PHP wrote.
				$object = new \stdClass();
				foreach ($value as $name => $property) {
					$object->{(string) $name} = self::objectProperties($property);
				}
				$schema->properties = $object;
			} elseif ($key === 'properties' && $value instanceof \stdClass) {
				foreach (get_object_vars($value) as $name => $property) {
					$value->{$name} = self::objectProperties($property);
				}
			} else {
				$schema->{$key} = self::objectProperties($value);
			}
		}

		return $schema;
	}

	/**
	 * `rest_post_dispatch` (#1317): a successful initialize or server/discover
	 * on our own route declares the MCP Apps extension under
	 * `capabilities.extensions`, so a client knows our tools can come with a
	 * card. The adapter declares no extensions and its initialize filter
	 * hands over a schema record, so this edits the JSON the client gets,
	 * as decorateDiscover() does. Only the outer request reaches it (see
	 * there).
	 *
	 * @param mixed            $response
	 * @param mixed            $server
	 * @param \WP_REST_Request $request
	 * @return mixed
	 */
	public static function declareMcpApps($response, $server, $request) {
		if (! $response instanceof \WP_REST_Response || $response->get_status() !== 200 || ! $request instanceof \WP_REST_Request || ! self::isOwnRoute($request)) {
			return $response;
		}

		if (! in_array(self::jsonBody($request)['method'] ?? null, ['initialize', 'server/discover'], true) || ! self::servesCards()) {
			return $response;
		}

		$data = json_decode((string) wp_json_encode($response->get_data()));
		if (! $data instanceof \stdClass || ! isset($data->result) || ! $data->result instanceof \stdClass) {
			return $response;
		}

		if (! isset($data->result->capabilities) || ! $data->result->capabilities instanceof \stdClass) {
			$data->result->capabilities = new \stdClass();
		}
		if (! isset($data->result->capabilities->extensions) || ! $data->result->capabilities->extensions instanceof \stdClass) {
			$data->result->capabilities->extensions = new \stdClass();
		}
		$data->result->capabilities->extensions->{McpApps::EXTENSION} = (object) ['mimeTypes' => [McpApps::MIME]];

		$response->set_data($data);

		return $response;
	}

	/** Whether at least one card page (AbilityNames::RESOURCES) is registered. */
	private static function servesCards(): bool {
		foreach (AbilityNames::RESOURCES as $name) {
			if (function_exists('wp_get_ability') && wp_get_ability($name) !== null) {
				return true;
			}
		}

		return false;
	}

	/**
	 * `mcp_adapter_resources_list` (#1317): on our own server, only the
	 * pages the current user may read, by the same permission check that
	 * resources/read runs. The adapter lists every resource it serves.
	 *
	 * @param array<int|string, mixed> $resources Resource records.
	 * @param mixed                    $server
	 * @return array<int|string, mixed>
	 */
	public static function filterResourcesForCurrentUser(array $resources, $server): array {
		if (! self::isOwnServer($server) || ! method_exists($server, 'get_mcp_resource')) {
			return $resources;
		}

		return array_values(array_filter($resources, static function ($record) use ($server): bool {
			if (! is_object($record) || ! method_exists($record, 'getUri')) {
				return false;
			}

			$resource = $server->get_mcp_resource((string) $record->getUri());
			if ($resource === null) {
				return false;
			}

			try {
				return $resource->check_permission([]) === true;
			} catch (\Throwable $e) {
				return false;
			}
		}));
	}

	/**
	 * `rest_post_dispatch`: for our own route only, on an `initialize`
	 * request, records the client from `clientInfo` into Core\ClientContext
	 * — persisted under the session id the adapter just minted for this
	 * request (available only now, via the `Mcp-Session-Id` response
	 * header; it does not exist yet when the request comes in). Every other
	 * method on this route leaves ClientContext exactly as
	 * restoreClientContext() set it.
	 *
	 * @param mixed              $response
	 * @param mixed              $server
	 * @param \WP_REST_Request   $request
	 * @return mixed
	 */
	public static function captureClientContext($response, $server, $request) {
		if (! self::isOwnRoute($request) || ! is_object($response) || ! method_exists($response, 'get_headers')) {
			return $response;
		}

		$body = self::jsonBody($request);
		if (($body['method'] ?? null) !== 'initialize') {
			return $response;
		}

		$params     = is_array($body['params'] ?? null) ? $body['params'] : [];
		$clientInfo = is_array($params['clientInfo'] ?? null) ? $params['clientInfo'] : [];
		$name       = isset($clientInfo['name']) && is_string($clientInfo['name']) ? $clientInfo['name'] : null;
		$version    = isset($clientInfo['version']) && is_string($clientInfo['version']) ? $clientInfo['version'] : null;

		$headers   = $response->get_headers();
		$sessionId = is_array($headers) && isset($headers['Mcp-Session-Id']) && is_string($headers['Mcp-Session-Id'])
			? $headers['Mcp-Session-Id']
			: null;

		ClientContext::set($name, $version, $sessionId);
		// B362: the handshake fingerprint, names only, kept with the client.
		ClientContext::setFingerprint(ClientContext::fingerprintOf(
			isset($params['protocolVersion']) && is_string($params['protocolVersion']) ? $params['protocolVersion'] : null,
			$params['capabilities'] ?? null,
			$clientInfo['title'] ?? null
		), $sessionId);

		// PROV-6 (#175): a fresh session starts with an empty read set; it
		// must never inherit what a previous session on this transport saw.
		if ($sessionId !== null) {
			ActionContext::resetSession($sessionId);
		}

		return $response;
	}

	private static function isOwnRoute(\WP_REST_Request $request): bool {
		if (! is_object($request) || ! method_exists($request, 'get_route')) {
			return false;
		}

		$route = $request->get_route();

		// Both namespace spellings are this server (#184 alias window):
		// /agent-brain/v1/mcp and /tomatio/v1/mcp, and the role-switching
		// address in both (#647).
		return in_array(
			$route,
			[
				'/' . RestNamespaces::CANONICAL . '/' . self::SERVER_ROUTE,
				'/' . RestNamespaces::ALIAS . '/' . self::SERVER_ROUTE,
				'/' . RestNamespaces::CANONICAL . '/' . self::ROLES_ROUTE,
				'/' . RestNamespaces::ALIAS . '/' . self::ROLES_ROUTE,
			],
			true
		);
	}

	private static function sessionIdFromRequest(\WP_REST_Request $request): ?string {
		if (! method_exists($request, 'get_header')) {
			return null;
		}

		$value = $request->get_header('Mcp-Session-Id');

		return is_string($value) && $value !== '' ? $value : null;
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function jsonBody(\WP_REST_Request $request): array {
		// get_json_params() returns null for a bodyless or non-JSON request
		// (MCP GET/DELETE, an empty POST); that used to fatal the endpoint.
		// Core's docblock claims array, so widen it for phpstan.
		/** @var mixed $params */
		$params = $request->get_json_params();

		return is_array($params) ? $params : [];
	}

	/**
	 * `mcp_adapter_create_default_server` (#905). Without the MCP Adapter
	 * plugin the default server would be ours, so it stays off. With the
	 * plugin, a site may already have an AI connected to that server, and
	 * the AI plugin's MCP Access needs it, so its value passes through.
	 *
	 * Read when the adapter decides (rest_api_init), after every plugin has
	 * loaded, so plugin order does not matter.
	 *
	 * @param mixed     $create
	 * @param bool|null $adapterPlugin Whether the MCP Adapter plugin is running; null (as the filter calls it) asks adapterPluginRunning().
	 */
	public static function defaultServerWanted($create, ?bool $adapterPlugin = null): bool {
		if (! ($adapterPlugin ?? self::adapterPluginRunning())) {
			return false;
		}

		return (bool) $create;
	}

	/**
	 * Whether the MCP Adapter plugin itself is running, not only a copy
	 * bundled as a library like ours. Its plugin file boots
	 * WP\MCP\Plugin, which fires `wp_mcp_init`; a bundled copy never
	 * does. WP_MCP_VERSION no longer tells them apart: since 0.7.0 a
	 * bundled copy defines it itself on first init, right before the
	 * adapter asks this filter (McpAdapter::check_plugin_loaded()).
	 */
	public static function adapterPluginRunning(): bool {
		return function_exists('did_action') && did_action('wp_mcp_init') > 0;
	}

	/**
	 * `mcp_adapter_init`, first (#1210). Our bundled copy has just defined
	 * WP_MCP_VERSION (McpAdapter::check_plugin_loaded()). When the MCP
	 * Adapter plugin's file loads later in the same request, for example
	 * `wp plugin activate mcp-adapter` (WP-CLI initializes the adapter on
	 * `init`, before the command runs), its Plugin::constants() defines the
	 * constant again without checking, and PHP warns "Constant
	 * WP_MCP_VERSION already defined". Both defines are in the adapter's
	 * own code, which we can't patch, so we drop that one warning and pass
	 * everything else to the error handler that was there before. Which
	 * copy of the adapter wins is unchanged (#910).
	 */
	public static function quietLateAdapterPluginBoot(): void {
		if (self::$lateBootQuieted || self::adapterPluginRunning() || ! defined('WP_MCP_VERSION')) {
			return;
		}
		self::$lateBootQuieted = true;

		$previous = null;
		$previous = set_error_handler(
			/** @return mixed */
			static function (int $errno, string $errstr, string $errfile = '', int $errline = 0) use (&$previous) {
				if (self::isDuplicateVersionDefine($errno, $errstr)) {
					return true;
				}

				// false hands the error to PHP's own handler, as if ours were not there.
				return is_callable($previous) ? $previous($errno, $errstr, $errfile, $errline) : false;
			}
		);
	}

	/** The warning quietLateAdapterPluginBoot() drops, and only that one. */
	public static function isDuplicateVersionDefine(int $errno, string $errstr): bool {
		return $errno === E_WARNING && $errstr === 'Constant WP_MCP_VERSION already defined';
	}

	/**
	 * `wp_register_ability_args` (#905): every TomaTío ability (canonical
	 * `agent-brain/` and alias `tomatio/` names) is registered with
	 * `meta.mcp.public = false`, so no other MCP server lists or runs it:
	 * the adapter's discover/execute abilities check that flag, while our
	 * own server names its tools explicitly and never reads it. Runs last
	 * (PHP_INT_MAX, #1210), after the AI plugin's per-ability exposure
	 * overrides (priority 100) and any other plugin's filter.
	 *
	 * @param mixed $args
	 * @param mixed $name
	 * @return mixed
	 */
	public static function keepOffOtherServers($args, $name) {
		if (! is_array($args) || ! is_string($name) || ! self::isOurAbility($name)) {
			return $args;
		}

		$meta = isset($args['meta']) && is_array($args['meta']) ? $args['meta'] : [];
		$mcp  = isset($meta['mcp']) && is_array($meta['mcp']) ? $meta['mcp'] : [];

		$mcp['public'] = false;
		$meta['mcp']   = $mcp;
		$args['meta']  = $meta;

		return $args;
	}

	private static function isOurAbility(string $name): bool {
		return str_starts_with($name, AbilityNames::CANONICAL_PREFIX)
			|| str_starts_with($name, AbilityNames::ALIAS_PREFIX);
	}

	/**
	 * Registered on `mcp_adapter_init` (the only action during which
	 * McpAdapter::create_server() is accepted).
	 */
	public static function registerServer(): void {
		$adapter = McpAdapter::instance();

		if ($adapter->get_server(self::SERVER_ID) !== null) {
			// Already registered (e.g. `mcp_adapter_init` fired more than
			// once in the same process, which happens routinely across a
			// test run since McpAdapter's server list is a process-lifetime
			// singleton): re-calling create_server() for the same id would
			// trigger the adapter's own _doing_it_wrong() and a WP_Error,
			// for no benefit — the existing registration is already correct.
			return;
		}

		$result = $adapter->create_server(
			self::SERVER_ID,
			self::SERVER_ROUTE_NAMESPACE,
			self::SERVER_ROUTE,
			self::SERVER_NAME,
			__('TomaTío memory, knowledge, handoff, and artifact abilities exposed over MCP.', 'tomatio'),
			self::SERVER_VERSION,
			[HttpTransport::class],
			ErrorLogMcpErrorHandler::class,
			// #251: was null (NullMcpObservabilityHandler — every request
			// silently unrecorded). The adapter's RequestRouter emits one
			// `mcp.request` event per routed JSON-RPC message carrying
			// method, session id, status and error code, and
			// ErrorLogMcpObservabilityHandler sanitizes its tags
			// (scalar-sanitized params only, sensitive key patterns
			// redacted, values capped at 1024 chars) before writing a
			// single `[MCP Observability] EVENT mcp.request ...` line to
			// the PHP error log. That line is the audit trail that makes
			// an intermittent transport refusal (e.g. a -32601 whose
			// method string must be read off the wire) diagnosable after
			// the fact instead of unreproducible.
			ErrorLogMcpObservabilityHandler::class,
			AbilityNames::allWithAliases(),
			// #1317: the card pages (MCP Apps). Each is a resource ability
			// with a `ui://` address; a tool's `meta.mcp._meta` points at it.
			AbilityNames::RESOURCES,
			[],
			[TransportGuard::class, 'check']
		);

		if (function_exists('is_wp_error') && is_wp_error($result) && function_exists('error_log')) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- fail-loud (L26.2): a server that could not be created must not fail silently.
			error_log('[agent-brain] MCP server registration failed: ' . $result->get_error_message());
		}
	}

	/**
	 * The rename alias route (#184): `tomatio/v1/mcp` answers exactly like
	 * the canonical `agent-brain/v1/mcp` while the alias window is open
	 * (kept for at least one minor release). There is still exactly ONE
	 * custom MCP server — the alias is a thin REST shim that re-dispatches
	 * the request, byte-for-byte (method, query/body params, body, headers,
	 * so the Mcp-Session-Id header rides along), to the canonical route and
	 * returns its response. Both spellings run the same TransportGuard
	 * permission check, so the permission layer is untouched.
	 */
	public static function registerAliasRoute(): void {
		register_rest_route(
			RestNamespaces::ALIAS,
			'/' . self::SERVER_ROUTE,
			[
				'methods'             => ['POST', 'GET', 'DELETE'],
				'callback'            => [self::class, 'handleAliasRequest'],
				'permission_callback' => [TransportGuard::class, 'check'],
			]
		);
	}

	/**
	 * The role-switching connector address (#647): `agent-brain/v1/mcp-roles`
	 * and `tomatio/v1/mcp-roles`. Re-dispatched to the canonical route the
	 * same way as the alias, so there is still one MCP server, one transport
	 * guard and one session store. What makes it the roles address is
	 * outside the server: OAuth\Challenge points its 401 at resource
	 * metadata naming it, consent from it grants the `roles` scope, and
	 * OAuth\RoleSwitching lets a person's connection on it switch.
	 */
	public static function registerRolesRoutes(): void {
		foreach (RestNamespaces::all() as $namespace) {
			register_rest_route(
				$namespace,
				'/' . self::ROLES_ROUTE,
				[
					'methods'             => ['POST', 'GET', 'DELETE'],
					'callback'            => [self::class, 'handleAliasRequest'],
					'permission_callback' => [TransportGuard::class, 'check'],
				]
			);
		}
	}

	/**
	 * Re-dispatches an alias or role-switching request to the canonical route.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function handleAliasRequest(\WP_REST_Request $request) {
		$canonical = new \WP_REST_Request(
			$request->get_method(),
			'/' . RestNamespaces::CANONICAL . '/' . self::SERVER_ROUTE
		);
		$canonical->set_query_params($request->get_query_params());
		$canonical->set_body_params($request->get_body_params());
		$canonical->set_file_params($request->get_file_params());
		$canonical->set_body($request->get_body());
		foreach ($request->get_headers() as $name => $value) {
			$canonical->set_header($name, $value);
		}

		return rest_do_request($canonical);
	}

	/**
	 * `mcp_adapter_tools_list` filter (adapter 0.5.0+): scopes discovery to
	 * only the tools the CURRENT user may execute, and only for our own
	 * server (a second/third-party server's tool list is left untouched).
	 *
	 * #225: this filter fires exactly when a client (re)lists tools — the
	 * moment its cached snapshot is refreshed — so it also records the
	 * connection's tool-set hash (effective + full surface, with the plugin
	 * version) via OAuth\Connections. A client that never re-lists keeps its
	 * old hash and later gets the out-of-date notice in its briefing.
	 *
	 * `$tools` here are protocol-only `Tool` records (McpServer::get_tools()'s
	 * return type); the ability-backed permission check lives on the
	 * internal `McpTool` wrapper (`McpServer::get_mcp_tool($name)`), so each
	 * record is resolved back to its wrapper and `check_permission([])` is
	 * called — the same check the adapter itself runs at execution time, so
	 * this can never drift from what tools/call would actually allow. A
	 * tool that can't be resolved, or whose check throws or returns
	 * anything other than `true`, is excluded — fail closed.
	 *
	 * @param array<int|string, \WP\McpSchema\Record\Tool> $tools
	 * @param \WP\MCP\Core\McpServer                                 $server
	 * @return array<int, \WP\McpSchema\Record\Tool>
	 */
	public static function filterToolsForCurrentUser(array $tools, $server): array {
		if (! self::isOwnServer($server)) {
			return $tools;
		}

		$permitted = self::permittedTools($tools, $server);

		$userId   = (int) get_current_user_id();
		$clientId = Bearer::currentClientId();
		if ($userId > 0 && $clientId !== null) {
			Connections::recordToolSet($userId, $clientId, self::toolNames($permitted), self::toolNames($tools), self::pluginVersion());
		}

		return $permitted;
	}

	/**
	 * The same permission filtering as filterToolsForCurrentUser(), without
	 * the #225 recording — used by the current-hash helpers below so a
	 * staleness check never mutates the recorded snapshot.
	 *
	 * @param array<int|string, \WP\McpSchema\Record\Tool> $tools
	 * @param mixed                                                  $server Our own McpServer (runtime-checked).
	 * @return array<int, \WP\McpSchema\Record\Tool>
	 */
	private static function permittedTools(array $tools, $server): array {
		$allowed = self::allowedTools($tools, $server);

		// #1307: a long list is cut to the short one; the rest stay callable
		// by name and are reached through tool-search and tool-run.
		$listed = array_flip(ToolList::listed(self::toolNames($allowed)));

		return array_values(array_filter(
			$allowed,
			static fn ($toolDto): bool => isset($listed[(string) $toolDto->getName()])
		));
	}

	/**
	 * Every tool the current user may use, before the short list (#1307)
	 * is applied: the `tomatio-` spelling of each ability whose permission
	 * check passes at discovery.
	 *
	 * @param array<int|string, \WP\McpSchema\Record\Tool> $tools
	 * @param mixed                                                  $server Our own McpServer (runtime-checked).
	 * @return array<int, \WP\McpSchema\Record\Tool>
	 */
	private static function allowedTools(array $tools, $server): array {
		return array_values(array_filter($tools, static function ($toolDto) use ($server): bool {
			if (! is_object($toolDto) || ! method_exists($toolDto, 'getName') || ! method_exists($server, 'get_mcp_tool')) {
				return false;
			}

			if (! AbilityNames::isListedToolName((string) $toolDto->getName())) {
				return false;
			}

			$mcpTool = $server->get_mcp_tool($toolDto->getName());
			if ($mcpTool === null) {
				return false;
			}

			try {
				$result = $mcpTool->check_permission([]);
			} catch (\Throwable $e) {
				return false;
			}

			return self::isListed($result);
		}));
	}

	/**
	 * Hash of the tool list the CURRENT user would get from a fresh
	 * `tools/list` right now, or null when our MCP server is not registered
	 * in this process (e.g. outside a REST request). Feeds the #225
	 * out-of-date notice; never records anything.
	 */
	public static function currentEffectiveToolHash(): ?string {
		$names = self::currentEffectiveToolNames();

		return $names === null ? null : Connections::hashFor($names);
	}

	/**
	 * #1445: the tool names the CURRENT user would get from a fresh
	 * `tools/list` right now (the names behind currentEffectiveToolHash()),
	 * or null outside a request where our server is registered.
	 *
	 * @return array<int, string>|null
	 */
	public static function currentEffectiveToolNames(): ?array {
		$server = self::currentServer();
		if ($server === null) {
			return null;
		}

		$names = self::toolNames(self::permittedTools(self::serverTools($server), $server));

		return $names === [] ? null : $names;
	}

	/**
	 * #1307: whether the current user's `tools/list` is cut to the short
	 * list right now, so the briefing and the connector instructions can
	 * say that tool-search finds the rest. Outside a REST request, where
	 * the server is not registered, it goes by the list mode alone.
	 */
	public static function currentListIsShort(): bool {
		$server = self::currentServer();
		if ($server === null) {
			return ToolList::mode() === ToolList::SHORT;
		}

		return ToolList::cuts(self::toolNames(self::allowedTools(self::serverTools($server), $server)));
	}

	/**
	 * Hash of the full, unfiltered tool surface right now (independent of
	 * the caller's permissions), or null when our MCP server is not
	 * registered in this process. Compared against the surface hash recorded
	 * at the connection's last `tools/list` — the deploy-changed-the-tools
	 * half of the #225 out-of-date check, usable in wp-admin where running
	 * per-user permission callbacks is not practical.
	 */
	public static function currentSurfaceHash(): ?string {
		$server = self::currentServer();
		if ($server === null) {
			return null;
		}

		$names = self::toolNames(self::serverTools($server));

		return $names === [] ? null : Connections::hashFor($names);
	}

	/**
	 * Every tool record $server registers, unfiltered. Adapter 0.7 builds
	 * tool records for one protocol revision; tool names do not depend on
	 * it, so this reads the 2025-11-25 one, valid for every caller.
	 *
	 * @return array<int|string, \WP\McpSchema\Record\Tool>
	 */
	public static function serverTools(McpServer $server): array {
		return $server->get_tools($server->get_schemas()->forVersion(Schemas::V2025_11_25));
	}

	/**
	 * Our MCP server when the adapter registered it in this process, else
	 * null (outside a REST request, or a context where `mcp_adapter_init`
	 * never fired).
	 */
	private static function currentServer(): ?McpServer {
		if (! class_exists(McpAdapter::class)) {
			return null;
		}

		$server = McpAdapter::instance()->get_server(self::SERVER_ID);
		if (! $server instanceof McpServer) {
			return null;
		}

		return $server;
	}

	/**
	 * @param array<int|string, mixed> $tools
	 * @return array<int, string>
	 */
	private static function toolNames(array $tools): array {
		$names = [];
		foreach ($tools as $tool) {
			if (is_object($tool) && method_exists($tool, 'getName')) {
				$names[] = (string) $tool->getName();
			}
		}

		return $names;
	}

	private static function pluginVersion(): string {
		return defined('AGENT_BRAIN_VERSION') ? (string) AGENT_BRAIN_VERSION : '0';
	}

	/**
	 * @param mixed $server
	 */
	private static function isOwnServer($server): bool {
		return is_object($server) && method_exists($server, 'get_server_id') && $server->get_server_id() === self::SERVER_ID;
	}

	/**
	 * Whether a permission-check result keeps a tool in tools/list: allowed,
	 * or an explained curators-only denial (artifact-create for a
	 * non-curator stays listed so the agent can read why, instead of the
	 * tool vanishing). Shared with the Agent View screen so the two agree.
	 *
	 * @param mixed $result
	 */
	public static function isListed($result): bool {
		if (is_object($result) && method_exists($result, 'get_error_code') && $result->get_error_code() === Abilities::CODE_CURATORS_ONLY) {
			return true;
		}

		return $result === true;
	}

	/**
	 * `mcp_adapter_tool_call_result`: replaces WordPress's bare schema
	 * validation message with one that names the tool's parameters.
	 *
	 * Contract (verified against wordpress/mcp-adapter 0.7.1, the pinned
	 * version): ToolsHandler::call_tool() applies
	 * apply_filters('mcp_adapter_tool_call_result', $result, $args,
	 * $tool_name, $mcp_tool, $server) after McpTool::execute(), and
	 * McpTool::get_observability_context() carries 'ability_name'. The
	 * WP_Error code 'ability_invalid_input' comes from WP core's
	 * WP_Ability::execute(). Pinned by ScopeDiscoveryTest through the real
	 * ToolsHandler::call_tool() path.
	 *
	 * @param mixed $result
	 * @param mixed $args
	 * @param mixed $toolName
	 * @param mixed $tool
	 * @return mixed
	 */
	public static function explainInvalidInput($result, $args = null, $toolName = '', $tool = null) {
		if (! is_wp_error($result) || $result->get_error_code() !== 'ability_invalid_input' || ! function_exists('wp_get_ability')) {
			return $result;
		}

		$context     = is_object($tool) && method_exists($tool, 'get_observability_context') ? $tool->get_observability_context() : [];
		$abilityName = is_array($context) && isset($context['ability_name']) ? (string) $context['ability_name'] : '';
		$ability     = $abilityName !== '' ? wp_get_ability($abilityName) : null;
		if ($ability === null) {
			return $result;
		}

		return new \WP_Error(
			'ability_invalid_input',
			InputErrors::message($abilityName, (array) $ability->get_input_schema(), $args, $result->get_error_message()),
			$result->get_error_data()
		);
	}

	/**
	 * `mcp_adapter_tool_call_result` (#1448): the guidance fields of our
	 * tools' answers (next, say, hint, note, *_hint) and refusal messages
	 * name the route to any tool that is not on the caller's list.
	 *
	 * @param mixed $result
	 * @param mixed $args
	 * @param mixed $toolName
	 * @param mixed $tool
	 * @param mixed $server
	 * @return mixed
	 */
	public static function routeUnlistedTools($result, $args = null, $toolName = '', $tool = null, $server = null) {
		if ($server !== null && ! self::isOwnServer($server)) {
			return $result;
		}

		if ($result instanceof \WP_Error) {
			$message = $result->get_error_message();
			if (! str_contains($message, 'tomatio-')) {
				return $result;
			}
			$annotated = ToolRoutes::annotate($message, self::unlistedTools());

			return $annotated === $message ? $result : new \WP_Error($result->get_error_code(), $annotated, $result->get_error_data());
		}

		if (! ToolRoutes::mentionsTools($result)) {
			return $result;
		}

		return ToolRoutes::annotateResult($result, self::unlistedTools());
	}

	/**
	 * #1448: the tools the current user may use that are NOT on their tool
	 * list (the short list's cut), each mapped to whether tool-run runs it.
	 * Empty with the full list, or outside a request where our server is
	 * registered.
	 *
	 * @return array<string, bool>
	 */
	public static function unlistedTools(): array {
		$server = self::currentServer();
		if ($server === null) {
			return [];
		}

		$allowed = self::toolNames(self::allowedTools(self::serverTools($server), $server));
		$listed  = array_flip(ToolList::listed($allowed));

		$unlisted = [];
		foreach ($allowed as $name) {
			if (isset($listed[$name])) {
				continue;
			}
			$canonical       = ToolList::abilityFor($name);
			$unlisted[$name] = $canonical === null || ! ToolList::needsFullList($canonical);
		}

		return $unlisted;
	}

	/**
	 * Whether a permission-check result is the explained curators-only denial.
	 *
	 * @param mixed $result
	 */
	public static function isCuratorsOnlyDenial($result): bool {
		return is_object($result) && method_exists($result, 'get_error_code') && $result->get_error_code() === Abilities::CODE_CURATORS_ONLY;
	}
}
