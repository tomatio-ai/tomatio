<?php

declare(strict_types=1);

namespace AgentBrain\Modules\OAuth;

use AgentBrain\Core\RestNamespaces;
use AgentBrain\Modules\Identity\Scopes;

/**
 * The human-facing authorize page (ID-5): a logged-in WP user consents for
 * themselves or, if they manage the brain, for one of its agents (Delegation:
 * "Connect this AI as"). Two admin-post actions:
 *
 *  - ab_oauth_authorize (GET): requires a logged-in user (redirects to
 *    wp-login.php?redirect_to=<back here> otherwise), resolves the client
 *    (ClientDirectory: CIMD document or DCR registration), validates the
 *    request, and renders an escaped consent form.
 *  - ab_oauth_consent (POST): CSRF-nonce-checked; on approve, re-checks the
 *    chosen account (Delegation::canActAs), issues a code bound to that
 *    user+client+redirect_uri+code_challenge and 302s back to the
 *    client's redirect_uri; on deny, 302s back with error=access_denied.
 *    "Connect as a new agent" (NewAgent, #807) makes the agent and issues
 *    the code for it in one transaction; a problem with the new agent's
 *    fields (a name clash, a scope the person does not hold) shows the
 *    consent screen again with the message and what they typed.
 *
 * #942: the metadata advertises .../oauth/authorize, a REST route with no
 * query string that 302s to ab_oauth_authorize with the same parameters,
 * because some clients add theirs after a second "?". A request that
 * already arrives mangled on the old address is repaired in admin_init.
 *
 * #853: the steps before a grant leave light audit rows too, so a brain
 * can tell where a connection stopped: `oauth.signin_asked` when the
 * authorize address sends a signed-out visitor to sign in, and
 * `oauth.consent_shown` when the consent screen (status ok) or its error
 * page (status error) is shown.
 */
final class AuthorizeController {

	public const ACTION = 'ab_oauth_authorize';
	/** #942: the query-free authorize address, under each REST namespace. */
	public const ROUTE = '/oauth/authorize';
	public const CONSENT_ACTION = 'ab_oauth_consent';
	public const NONCE_ACTION = 'ab_oauth_consent_nonce';
	public const NONCE_FIELD = '_ab_oauth_nonce';

	/** #853: at most this many oauth.signin_asked rows a day, and one per client an hour. */
	public const SIGNIN_DAILY_CAP = 50;
	public const SIGNIN_COUNT_OPTION = 'ab_oauth_signin_asked_today';

	public function registerHooks(): void {
		if (! function_exists('add_action')) {
			return;
		}

		// admin-post.php fires admin_init before it looks the action up.
		add_action('admin_init', [self::class, 'repairMangledAction'], 0);
		add_action('admin_post_' . self::ACTION, [$this, 'handleAuthorize']);
		add_action('admin_post_nopriv_' . self::ACTION, [$this, 'handleAuthorize']);
		add_action('admin_post_' . self::CONSENT_ACTION, [$this, 'handleConsent']);
		add_action('admin_post_nopriv_' . self::CONSENT_ACTION, [$this, 'handleConsent']);
	}

	/**
	 * The authorize address the metadata advertises (#942): a REST route
	 * with no query string of its own, because some clients (Grok) add
	 * their parameters after a second "?" when the address already has
	 * one. It forwards to the admin-post handler with every parameter.
	 */
	public static function authorizeUrl(): string {
		return rest_url(RestNamespaces::ADVERTISED . self::ROUTE);
	}

	public static function handleRestAuthorize(\WP_REST_Request $request): \WP_REST_Response {
		$response = new \WP_REST_Response(null, 302);
		$response->header('Location', self::adminPostUrl($request->get_query_params()));
		$response->header('Cache-Control', 'no-store');

		return $response;
	}

	/**
	 * The admin-post authorize URL carrying $query (unslashed values).
	 * Our action always wins; a plain-permalink rest_route is dropped.
	 *
	 * @param array<array-key, mixed> $query
	 */
	public static function adminPostUrl(array $query): string {
		$pairs = ['action' => self::ACTION];
		foreach ($query as $key => $value) {
			if (! is_string($key) || $key === 'action' || $key === 'rest_route' || ! is_scalar($value)) {
				continue;
			}
			$pairs[$key] = (string) $value;
		}

		return admin_url('admin-post.php') . '?' . http_build_query($pairs, '', '&', PHP_QUERY_RFC3986);
	}

	/**
	 * #942: a client that already discovered the old admin-post address and
	 * appends with a second "?" sends action=ab_oauth_authorize?response_type=…,
	 * which no hook matches, so WordPress answers with an empty 400 page.
	 * Send it to the same query with that "?" read as "&".
	 */
	public static function repairMangledAction(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only compared, never used.
		$action = isset($_GET['action']) && is_string($_GET['action']) ? (string) wp_unslash($_GET['action']) : '';
		if (! str_starts_with($action, self::ACTION . '?')) {
			return;
		}

		$raw   = isset($_SERVER['QUERY_STRING']) ? (string) wp_unslash($_SERVER['QUERY_STRING']) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- rewritten below, then passed through wp_safe_redirect().
		$fixed = self::repairedQuery($raw);
		if ($fixed === null) {
			return;
		}

		wp_safe_redirect(admin_url('admin-post.php') . '?' . $fixed);
		exit;
	}

	/**
	 * $raw with the "?" right after our action turned into "&", or null when
	 * there is nothing to repair. Works on the raw query, so values are
	 * never decoded twice.
	 */
	public static function repairedQuery(string $raw): ?string {
		$fixed = preg_replace('/(^|&)action=' . preg_quote(self::ACTION, '/') . '(?:\?|%3F)/i', '$1action=' . self::ACTION . '&', $raw, 1);

		return is_string($fixed) && $fixed !== $raw ? $fixed : null;
	}

	public function handleAuthorize(): void {
		$params = self::readAuthorizeParams($_GET); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		// #1235: consent is a person in a browser, never an access token.
		if (Bearer::authenticatedThisRequest()) {
			wp_die(esc_html__('Sign in with your browser to approve a connection.', 'tomatio'), 401);
		}

		if (! is_user_logged_in()) {
			self::recordSignInAsked($params);
			$returnUrl = add_query_arg(array_map('rawurlencode', $params), admin_url('admin-post.php?action=' . self::ACTION));
			wp_safe_redirect(wp_login_url($returnUrl));
			exit;
		}

		$this->renderConsent($params);
		exit;
	}

	public function handleConsent(): void {
		if (Bearer::authenticatedThisRequest()) {
			wp_die(esc_html__('Sign in with your browser to approve a connection.', 'tomatio'), 401);
		}

		if (! is_user_logged_in()) {
			wp_die(esc_html__('You must be logged in to approve this request.', 'tomatio'), 401);
		}

		if (! isset($_POST[self::NONCE_FIELD]) || ! wp_verify_nonce((string) wp_unslash($_POST[self::NONCE_FIELD]), self::NONCE_ACTION)) {
			wp_die(esc_html__('Security check failed. Please try again.', 'tomatio'), 403);
		}

		$params   = self::readAuthorizeParams($_POST); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$userId   = get_current_user_id();
		$decision = isset($_POST['ab_oauth_decision']) ? (string) wp_unslash($_POST['ab_oauth_decision']) : 'deny';
		$choice   = isset($_POST[Delegation::FIELD]) ? sanitize_key((string) wp_unslash($_POST[Delegation::FIELD])) : '';
		$newAgent = $choice === NewAgent::CHOICE ? NewAgent::readFields($_POST) : null; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
		$actAsId  = $newAgent === null ? absint($choice) : 0;
		// #1441: a connection acts with the person's rights unless they tick "Limit".
		$limit    = isset($_POST[DelegatedAuthority::LIMIT_FIELD]) && (string) wp_unslash($_POST[DelegatedAuthority::LIMIT_FIELD]) === '1'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- compared to a literal.

		$destination = $this->decideConsent($params, $decision, $userId, $actAsId, $limit, $newAgent);
		if (is_wp_error($destination)) {
			if ($newAgent !== null && self::isNewAgentProblem($destination)) {
				// Show the screen again, with the message and what they typed.
				nocache_headers();
				status_header((int) ($destination->get_error_data()['status'] ?? 422));
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- ConsentPage escapes every value it renders.
				echo $this->consentHtml($params, ['message' => $destination->get_error_message(), 'fields' => $newAgent]);
				exit;
			}

			wp_die(esc_html($destination->get_error_message()), 400);
		}

		self::allowRedirectHostFor($destination);
		wp_safe_redirect($destination);
		exit;
	}

	/**
	 * wp_safe_redirect() only allows this site's own host, so without this
	 * the client's redirect_uri silently falls back to admin_url() and the
	 * client never receives its code. decideConsent() only returns a
	 * destination after validate() matched redirect_uri exactly against the
	 * client's CIMD document, so allowing that one host is safe.
	 */
	public static function allowRedirectHostFor(string $destination): void {
		$host = wp_parse_url($destination, PHP_URL_HOST);
		if (! is_string($host) || $host === '') {
			return;
		}

		add_filter('allowed_redirect_hosts', static function (array $hosts) use ($host): array {
			$hosts[] = $host;

			return $hosts;
		});
	}

	/**
	 * Pure decision logic (no header output, no exit) so it is directly
	 * testable: validates the request, then either issues a code and
	 * returns the client's redirect_uri with ?code=&state=, or (on deny)
	 * returns it with ?error=access_denied&state=.
	 *
	 * $actAsId is the account the client will act as: 0 or $userId for the
	 * approver themselves, otherwise an agent they may delegate to. It is
	 * re-checked here, never trusted from the form.
	 *
	 * $limit is the consent screen's "Limit" box (#1441, unticked; before,
	 * this was the opt-in box of #629). Ticked, the connection's scope
	 * carries DelegatedAuthority::LIMIT_SCOPE and its AI drafts for review;
	 * unticked, it acts with the person's rights when they ask. The client
	 * cannot ask for either itself: the scope is built here.
	 *
	 * $newAgent is "Connect as a new agent" (#807): the posted name, class
	 * and scopes (NewAgent::readFields()), or null. Given, and not on the
	 * role-switching address, it wins over $actAsId: the agent is made and
	 * the code issued for it in one transaction (NewAgent::createAndBind).
	 *
	 * @param array{response_type:string, client_id:string, redirect_uri:string, code_challenge:string, code_challenge_method:string, state:string, scope:string, resource?:string} $params
	 * @param array{name:string, class:string, read:int[], write:int[]}|null $newAgent
	 * @return string|\WP_Error redirect URL (the client's redirect_uri, with a code or an OAuth error), or a WP_Error for a request refused before its redirect_uri matched.
	 */
	public function decideConsent(array $params, string $decision, int $userId, int $actAsId = 0, bool $limit = false, ?array $newAgent = null) {
		$validated = $this->validate($params);
		if (is_wp_error($validated)) {
			Audit::emit($userId, 'oauth.authorize', 'error', ['client_id' => $params['client_id'], 'reason' => $validated->get_error_code()]);

			// Approve or deny alike: a request that is malformed after the
			// redirect_uri matched goes back to the client with the error.
			$data = $validated->get_error_data();
			if (is_array($data) && isset($data['redirect']) && is_string($data['redirect'])) {
				return $data['redirect'];
			}

			return $validated;
		}

		$redirectUri = $params['redirect_uri'];

		if ($decision !== 'approve') {
			Audit::emit($userId, 'oauth.authorize', 'denied', ['client_id' => $params['client_id']]);

			return self::withQueryArgs($redirectUri, ['error' => 'access_denied', 'state' => $params['state'], 'iss' => Metadata::issuer()]);
		}

		// #1197: a guest account (an invite's) connects as itself, with the
		// scope "mcp guest" and nothing else: no agent, no delegated
		// authority, no role switching. The form's choices are ignored.
		if (\AgentBrain\Modules\Guests\Gate::isGuest($userId)) {
			$code = \AgentBrain\Modules\Guests\GuestConsent::issueCode($params, $userId);
			if (is_wp_error($code)) {
				return $code;
			}

			return self::withQueryArgs($redirectUri, ['code' => $code, 'state' => $params['state'], 'iss' => Metadata::issuer()]);
		}

		// The role-switching address always connects as the person; the client
		// then picks agents per task (act-as). The scope marks the connection.
		$rolesMode = self::isRolesMode($params);
		if ($newAgent !== null && ! $rolesMode) {
			return $this->approveNewAgent($params, $userId, $newAgent, $limit);
		}

		$actAsId   = $rolesMode ? $userId : ($actAsId > 0 ? $actAsId : $userId);
		if (! Delegation::canActAs($userId, $actAsId)) {
			Audit::emit($userId, 'oauth.authorize', 'denied', ['client_id' => $params['client_id'], 'reason' => 'delegation_forbidden', 'on_behalf_of' => $actAsId]);

			return new \WP_Error('ab_oauth_delegation_forbidden', __('You cannot connect an AI client as that account.', 'tomatio'), ['status' => 403]);
		}

		// #962: one address. Connecting as yourself on the main address works
		// like the role-switching address (act-as included), and saves work
		// from the first message: a person with no agent to write through
		// gets their own one now, when they may add agents.
		// B99 (#976): the client's requested scope decides read only or not
		// (ReadOnlyScope::grantFor); a read-only connection never delegates
		// and never needs an agent to save through.
		$readOnly = ReadOnlyScope::requested($params['scope']);
		$asSelf   = $actAsId === $userId;
		if ($asSelf && ! $rolesMode) {
			if (! $readOnly) {
				OwnAgent::ensureFor($userId);
			}
			$rolesMode = RoleSwitching::enabled();
		}

		$scope    = ReadOnlyScope::grantFor($params['scope']) . ($rolesMode ? ' ' . RoleSwitching::SCOPE : '');
		// #1441: never for a proxy or a proxy's child, nor read-only, nor when
		// the brain forbids it; otherwise unless the person limited it.
		$delegate = ! $limit && ! $readOnly && DelegatedAuthority::allowed() && ! DelegatedAuthority::forbiddenFor($actAsId);
		if (($limit || DelegatedAuthority::forbiddenFor($actAsId)) && ! $readOnly) {
			$scope = DelegatedAuthority::withLimit($scope);
		}
		$code  = TokenStore::issueCode($actAsId, $params['client_id'], $redirectUri, $params['code_challenge'], $scope, $actAsId !== $userId ? $userId : 0, $params['resource'] ?? '');
		if (is_wp_error($code)) {
			Audit::emit($userId, 'oauth.authorize', 'error', ['client_id' => $params['client_id'], 'reason' => $code->get_error_code()]);

			return $code;
		}

		$meta = ['client_id' => $params['client_id']];
		if ($actAsId !== $userId) {
			$meta['on_behalf_of'] = $actAsId;
		}
		if ($rolesMode) {
			$meta['role_switching'] = true;
		}
		if ($delegate) {
			$meta['delegated_authority'] = true;
		}
		if ($readOnly) {
			$meta['read_only'] = true;
		}
		Audit::emit($userId, 'oauth.grant', 'ok', $meta);

		// RFC 9207: iss lets the client check which server answered (mix-up defense).
		return self::withQueryArgs($redirectUri, ['code' => $code, 'state' => $params['state'], 'iss' => Metadata::issuer()]);
	}

	/**
	 * "Connect as a new agent": checks the fields, then makes the agent and
	 * issues the code for it in one transaction, so the token family the
	 * client gets is the new agent's (with the person as authorized_by,
	 * like any agent connection they approve).
	 *
	 * @param array{response_type:string, client_id:string, redirect_uri:string, code_challenge:string, code_challenge_method:string, state:string, scope:string, resource?:string} $params
	 * @param array{name:string, class:string, read:int[], write:int[]} $fields
	 * @return string|\WP_Error
	 */
	private function approveNewAgent(array $params, int $userId, array $fields, bool $limit) {
		$agent = NewAgent::validate($userId, $fields);
		if (is_wp_error($agent)) {
			Audit::emit($userId, 'oauth.authorize', 'denied', ['client_id' => $params['client_id'], 'reason' => $agent->get_error_code(), 'new_agent' => true]);

			return $agent;
		}

		$readOnly = ReadOnlyScope::requested($params['scope']);
		$scope    = ReadOnlyScope::grantFor($params['scope']);
		// #1441: a new agent is a bot that runs on its own, not the person
		// acting through an AI, so it starts limited; the person can remove
		// the limit from their profile. The consent screen's box ($limit)
		// changes nothing here.
		unset($limit);
		if (! $readOnly) {
			$scope = DelegatedAuthority::withLimit($scope);
		}

		$made = NewAgent::createAndBind(
			$userId,
			$params['client_id'],
			$agent,
			static fn (int $agentId) => TokenStore::issueCode($agentId, $params['client_id'], $params['redirect_uri'], $params['code_challenge'], $scope, $userId, $params['resource'] ?? '')
		);
		if (is_wp_error($made)) {
			return $made;
		}

		// The agent.issue row (AgentIssuer) records the new agent; this one
		// records the connection and what the person gave it.
		$meta = ['client_id' => $params['client_id'], 'on_behalf_of' => $made['agent_id'], 'new_agent' => $made['fqdn'], 'read' => $agent['read'], 'write' => $agent['write']];
		if ($readOnly) {
			$meta['read_only'] = true;
		}
		Audit::emit($userId, 'oauth.grant', 'ok', $meta);

		return self::withQueryArgs($params['redirect_uri'], ['code' => $made['code'], 'state' => $params['state'], 'iss' => Metadata::issuer()]);
	}

	/**
	 * A problem the person can fix on the consent screen (the new agent's
	 * name, class or scopes), as opposed to a broken request.
	 */
	public static function isNewAgentProblem(\WP_Error $error): bool {
		return NewAgent::isFixable((string) $error->get_error_code());
	}

	/**
	 * The authorize parameters as the authorize and consent requests carry
	 * them (slashed, from $_GET or $_POST). A CIMD client_id is a URL; a
	 * DCR client_id is opaque (`dcr_…`) and is kept as text, because
	 * esc_url_raw() would turn it into `http://dcr_…`, which no
	 * registration matches (#581).
	 *
	 * @param array<string, mixed> $source
	 * @return array{response_type:string, client_id:string, redirect_uri:string, code_challenge:string, code_challenge_method:string, state:string, scope:string, resource?:string}
	 */
	public static function readAuthorizeParams(array $source): array {
		$clientId = isset($source['client_id']) ? trim((string) wp_unslash($source['client_id'])) : '';

		// #1403: esc_url_raw() turns a value it cannot keep (javascript:, data:)
		// into '', which would read as "no resource" and give an unbound
		// grant. A value that was sent but cannot be kept as text becomes
		// Resource::UNACCEPTABLE, which Resource refuses; the raw value is
		// never carried on (it can hold control bytes). Blank is no resource.
		// A value without http:// or https:// is refused too: esc_url_raw()
		// would add "http://" to it, and "example.org/..." would then pass
		// as an http address.
		$rawResource = isset($source['resource']) ? trim((string) wp_unslash($source['resource'])) : '';
		$resource    = $rawResource === '' ? '' : esc_url_raw($rawResource);
		if ($rawResource !== '' && ($resource === '' || strlen($rawResource) > self::MAX_RESOURCE_LENGTH || preg_match('#^https?://#i', $rawResource) !== 1)) {
			$resource = Resource::UNACCEPTABLE;
		}

		return [
			'response_type'         => isset($source['response_type']) ? sanitize_text_field((string) wp_unslash($source['response_type'])) : '',
			'client_id'             => Dcr::isManaged($clientId) ? sanitize_text_field($clientId) : esc_url_raw($clientId),
			'redirect_uri'          => isset($source['redirect_uri']) ? esc_url_raw((string) wp_unslash($source['redirect_uri'])) : '',
			'code_challenge'        => isset($source['code_challenge']) ? sanitize_text_field((string) wp_unslash($source['code_challenge'])) : '',
			'code_challenge_method' => isset($source['code_challenge_method']) ? sanitize_text_field((string) wp_unslash($source['code_challenge_method'])) : '',
			// #1248: state is opaque to us (RFC 6749 section 4.1.1) and goes
			// back byte for byte; validate() refuses what is not VSCHAR.
			'state'                 => isset($source['state']) ? (string) wp_unslash($source['state']) : '',
			'scope'                 => isset($source['scope']) ? sanitize_text_field((string) wp_unslash($source['scope'])) : 'mcp',
			// RFC 8707 resource indicator: which connector address this is
			// (the role-switching address is .../mcp-roles, or the older
			// .../mcp?roles=1). Kept through the login and "Not you?" redirects.
			'resource'              => $resource,
		];
	}

	/**
	 * The client's redirect_uri with an OAuth error, the state and the issuer
	 * (RFC 9207). Only called after redirect_uri matched the client's document.
	 *
	 * @param array<string, string> $params
	 */
	private static function errorRedirect(array $params, string $error, string $description): string {
		return self::withQueryArgs($params['redirect_uri'], ['error' => $error, 'error_description' => $description, 'state' => $params['state'], 'iss' => Metadata::issuer()]);
	}

	/**
	 * Request errors before the redirect_uri matched come back as a plain
	 * WP_Error (the error page). Errors after the match carry the client
	 * redirect in the error data under 'redirect'.
	 *
	 * @param array<string, string> $params
	 * @return true|\WP_Error
	 */
	private function validate(array $params) {
		if ($params['response_type'] !== 'code') {
			return new \WP_Error('ab_oauth_unsupported_response_type', 'Only response_type=code is supported.');
		}

		if (! Pkce::isSupportedMethod($params['code_challenge_method']) || $params['code_challenge'] === '') {
			return new \WP_Error('ab_oauth_invalid_pkce', 'A code_challenge with method S256 is required.');
		}

		if ($params['client_id'] === '' || $params['redirect_uri'] === '') {
			return new \WP_Error('ab_oauth_invalid_request', 'client_id and redirect_uri are required.');
		}

		// #1248: state comes back exactly as sent, so it has to be text a
		// URL and a form field carry unchanged: printable ASCII (VSCHAR,
		// RFC 6749 appendix A.5), at most MAX_STATE_LENGTH bytes.
		if (! self::isValidState($params['state'])) {
			return new \WP_Error('ab_oauth_invalid_request', sprintf('state must be printable ASCII (RFC 6749 VSCHAR) of at most %d characters.', self::MAX_STATE_LENGTH));
		}

		$doc = ClientDirectory::fetch($params['client_id']);
		if (is_wp_error($doc)) {
			return $doc;
		}

		// #1404: the database matched the id with a collation that folds case,
		// accents and trailing spaces. A registered (dcr_) client must be named
		// byte for byte, or the code would be stored under a look-alike id.
		// Same error as an unknown id, so the refusal says nothing about the real one.
		if (Dcr::isManaged($params['client_id']) && ! hash_equals((string) $doc['client_id'], $params['client_id'])) {
			return new \WP_Error('ab_oauth_invalid_client', 'Unknown or revoked client_id.', ['status' => 400]);
		}

		if (! RedirectUri::matches($params['redirect_uri'], $doc['redirect_uris'])) {
			return new \WP_Error('ab_oauth_redirect_uri_mismatch', 'redirect_uri does not exactly match a value in the client metadata document (a loopback redirect may differ in the port only).');
		}

		// From here the redirect_uri matched the client's own document, so the
		// two errors below go back to the client as an OAuth error redirect
		// (RFC 6749 4.1.2.1, RFC 8707 section 2), never before the match: that
		// would make an open redirector. Nothing builds a redirect above.

		// #1223 (RFC 8707): a resource that is not one of this brain's MCP
		// addresses is refused, on this site's host, port and scheme as well
		// as on its route. No resource keeps working (an unbound grant).
		$resource = $params['resource'] ?? '';
		if ($resource !== '' && ! Resource::permits($resource)) {
			return new \WP_Error(Resource::ERROR_INVALID_TARGET, 'The resource is not an MCP address of this site (invalid_target).', [
				'redirect' => self::errorRedirect($params, 'invalid_target', 'The resource is not an MCP address of this site.'),
			]);
		}

		// #1389: a scope word outside the vocabulary refuses the whole
		// request (no consent screen, no code), after the redirect_uri matched.
		$unsupported = ReadOnlyScope::unsupportedWords($params['scope']);
		if ($unsupported !== []) {
			$message = sprintf('invalid_scope: the scope %s is not supported. Supported scopes: %s.', implode(' ', $unsupported), implode(' ', ReadOnlyScope::SUPPORTED_WORDS));

			return new \WP_Error('invalid_scope', $message, [
				'redirect' => self::errorRedirect($params, 'invalid_scope', $message),
			]);
		}

		return true;
	}

	/**
	 * @param array{response_type:string, client_id:string, redirect_uri:string, code_challenge:string, code_challenge_method:string, state:string, scope:string, resource?:string} $params
	 */
	private function renderConsent(array $params): void {
		$page = $this->consentResponse($params, get_current_user_id());

		nocache_headers();
		if (isset($page['redirect'])) {
			// validate() built this only after redirect_uri matched.
			self::allowRedirectHostFor($page['redirect']);
			wp_safe_redirect($page['redirect']);
			exit;
		}

		status_header($page['status']);

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- ConsentPage escapes every value it renders.
		echo $page['html'];
	}

	/**
	 * What GET authorize shows a signed-in person: the consent screen, the
	 * error page for a request that does not validate, or a redirect back to
	 * the client for a bad resource or scope. Records which
	 * one in `oauth.consent_shown` (#853). No headers, no output.
	 *
	 * @param array{response_type:string, client_id:string, redirect_uri:string, code_challenge:string, code_challenge_method:string, state:string, scope:string, resource?:string} $params
	 * @return array{status:int, html:string, redirect?:string} 302 with `redirect` set when the request is
	 *         malformed after its redirect_uri matched (the client gets the error); 400 with the error page before that.
	 */
	public function consentResponse(array $params, int $userId): array {
		$validated = $this->validate($params);
		$clientId  = self::shortClientId($params['client_id']);

		if (is_wp_error($validated)) {
			Audit::emit($userId, 'oauth.consent_shown', 'error', ['client_id' => $clientId, 'reason' => $validated->get_error_code()]);

			$data = $validated->get_error_data();
			if (is_array($data) && isset($data['redirect']) && is_string($data['redirect'])) {
				return ['status' => 302, 'html' => '', 'redirect' => $data['redirect']];
			}

			return ['status' => 400, 'html' => ConsentPage::renderError($validated->get_error_message())];
		}

		$meta = ['client_id' => $clientId];
		if (self::isRolesMode($params)) {
			$meta['role_switching'] = true;
		}
		if (ReadOnlyScope::requested($params['scope'])) {
			$meta['read_only'] = true;
		}
		Audit::emit($userId, 'oauth.consent_shown', 'ok', $meta);

		return ['status' => 200, 'html' => $this->consentHtml($params)];
	}

	/**
	 * #853: the authorize address reached while signed out, about to send
	 * the visitor to sign in. Anyone can call that address, so only a
	 * well-formed request counts (response_type code, a PKCE challenge, a
	 * client and a redirect address), once per client an hour and at most
	 * SIGNIN_DAILY_CAP a day. Nothing is fetched and no address is kept:
	 * the row holds the client_id. True when a row was written.
	 *
	 * @param array{response_type:string, client_id:string, redirect_uri:string, code_challenge:string, code_challenge_method:string, state:string, scope:string, resource?:string} $params
	 */
	public static function recordSignInAsked(array $params): bool {
		if ($params['response_type'] !== 'code' || $params['code_challenge'] === '' || $params['client_id'] === '' || $params['redirect_uri'] === '') {
			return false;
		}

		$clientId = self::shortClientId($params['client_id']);
		$seenKey  = 'ab_oauth_signin_' . md5($clientId);
		if (get_transient($seenKey) !== false) {
			return false;
		}

		$today = gmdate('Y-m-d');
		$count = get_option(self::SIGNIN_COUNT_OPTION);
		$count = is_array($count) && ($count['day'] ?? '') === $today ? (int) ($count['n'] ?? 0) : 0;
		if ($count >= self::SIGNIN_DAILY_CAP) {
			return false;
		}

		update_option(self::SIGNIN_COUNT_OPTION, ['day' => $today, 'n' => $count + 1], false);
		set_transient($seenKey, 1, HOUR_IN_SECONDS);

		$meta = ['client_id' => $clientId];
		if (self::isRolesMode($params)) {
			$meta['role_switching'] = true;
		}
		Audit::emit(0, 'oauth.signin_asked', 'ok', $meta);

		return true;
	}

	/** A client_id as the audit row keeps it (object_id holds 191 characters). */
	private static function shortClientId(string $clientId): string {
		return function_exists('mb_substr') ? mb_substr($clientId, 0, 191) : substr($clientId, 0, 191);
	}

	/**
	 * The consent page for an already validated request, for the signed-in
	 * user. Pure (no headers, no output), so it is directly testable.
	 *
	 * $retry is set when "Connect as a new agent" was refused: the message
	 * to show and the fields as posted, so the person can fix them.
	 *
	 * @param array{response_type:string, client_id:string, redirect_uri:string, code_challenge:string, code_challenge_method:string, state:string, scope:string, resource?:string} $params
	 * @param array{message:string, fields:array{name:string, class:string, read:int[], write:int[]}}|null $retry
	 */
	public function consentHtml(array $params, ?array $retry = null): string {
		$doc  = ClientDirectory::fetch($params['client_id']);
		// What the consent screen calls the "verified host": for a CIMD
		// client that is the host of the metadata document URL; for a DCR
		// client the client_id is opaque, so it is the host of the (exact-
		// matched) redirect URI the client is actually coming back to.
		$host = Dcr::isManaged($params['client_id'])
			? wp_parse_url($params['redirect_uri'], PHP_URL_HOST)
			: wp_parse_url($params['client_id'], PHP_URL_HOST);
		$userId = get_current_user_id();
		$user   = wp_get_current_user();
		$scopes = new Scopes();
		$here   = add_query_arg(array_map('rawurlencode', $params), admin_url('admin-post.php?action=' . self::ACTION));

		$hidden = ['action' => self::CONSENT_ACTION];
		foreach ($params as $key => $value) {
			$hidden[$key] = (string) $value;
		}

		// #1197: a guest gets the guest consent, and nothing of the rest.
		if (\AgentBrain\Modules\Guests\Gate::isGuest($userId)) {
			return \AgentBrain\Modules\Guests\GuestConsent::html($userId, [
				'client_name'   => is_array($doc) ? (string) $doc['client_name'] : '',
				'verified_host' => is_string($host) ? $host : $params['client_id'],
				'action_url'    => admin_url('admin-post.php'),
				'nonce_field'   => wp_nonce_field(self::NONCE_ACTION, self::NONCE_FIELD, true, false),
				'hidden'        => $hidden,
			]);
		}

		// From the role-switching address the client connects as the person
		// and picks agents per task (act-as): no picker, just the list.
		$rolesMode  = self::isRolesMode($params);
		$switchable = $rolesMode ? array_map(static fn (\WP_User $agent): string => $agent->display_name, RoleSwitching::agentsFor($userId)) : [];

		// B99 (#976): a client that asked for memory:read only gets a
		// read-only connection, and the screen says so: no saving, no
		// delegated authority, no new agent.
		$readOnly = ReadOnlyScope::requested($params['scope']);

		// From the fixed-agent address a manager may also make a new agent
		// for this client (#807).
		$newAgent = ! $rolesMode && ! $readOnly && NewAgent::canCreate($userId) ? NewAgent::formFor($userId, $scopes, $retry['fields'] ?? null) : null;
		$options  = $rolesMode ? [] : ConnectChoices::for($userId, $scopes, $newAgent !== null);
		if ($readOnly) {
			foreach (array_keys($options) as $index) {
				$options[$index]['write_scopes'] = [];
				$options[$index]['makes_agent']  = false;
			}
		}

		return ConsentPage::render([
			'site_name'     => (string) get_bloginfo('name'),
			'client_name'   => is_array($doc) ? (string) $doc['client_name'] : '',
			'verified_host' => is_string($host) ? $host : $params['client_id'],
			'user_name'     => $user->display_name,
			'switch_url'    => wp_logout_url($here),
			'revoke_url'    => admin_url('profile.php'),
			'read_scopes'   => self::scopeNames($scopes->readScopeIds($userId)),
			'write_scopes'  => $readOnly ? [] : self::scopeNames($scopes->writeScopeIds($userId)),
			'action_url'    => admin_url('admin-post.php'),
			'nonce_field'   => wp_nonce_field(self::NONCE_ACTION, self::NONCE_FIELD, true, false),
			'hidden'        => $hidden,
			'connect_as'    => $options,
			'switchable'    => $switchable,
			'delegate'      => ! $readOnly && DelegatedAuthority::allowed(),
			'read_only'     => $readOnly,
			'pcp_opt_in'    => PcpScopes::optInLines(PcpScopes::requested($params['scope'])),
			'new_agent'     => $newAgent,
			'notice'        => $retry['message'] ?? '',
		]);
	}

	/**
	 * Whether this authorization request is for a role-switching address
	 * (RoleSwitching::isRolesResource(): .../mcp-roles, or the older
	 * .../mcp?roles=1). Then the consent screen shows no agent picker, the
	 * code is issued to the person, and the scope is "mcp roles".
	 *
	 * @param array{response_type:string, client_id:string, redirect_uri:string, code_challenge:string, code_challenge_method:string, state:string, scope:string, resource?:string} $params
	 */
	public static function isRolesMode(array $params): bool {
		return RoleSwitching::enabled() && RoleSwitching::isRolesResource($params['resource'] ?? '');
	}

	/**
	 * @param int[] $scopeIds
	 * @return string[]
	 */
	private static function scopeNames(array $scopeIds): array {
		$names = [];
		foreach ($scopeIds as $scopeId) {
			$term = get_term((int) $scopeId, Scopes::TAXONOMY);
			if ($term instanceof \WP_Term) {
				$names[] = $term->name;
			}
		}

		return $names;
	}

	/** The width of the resource column; a longer value could not be stored (#1403). */
	public const MAX_RESOURCE_LENGTH = 2048;

	/** The longest state we carry back (#1248). */
	public const MAX_STATE_LENGTH = 2048;

	public static function isValidState(string $state): bool {
		return strlen($state) <= self::MAX_STATE_LENGTH && preg_match('/^[\x20-\x7E]*$/', $state) === 1;
	}

	/**
	 * @param array<string, string> $args
	 */
	private static function withQueryArgs(string $url, array $args): string {
		return add_query_arg(array_map('rawurlencode', $args), $url);
	}
}
