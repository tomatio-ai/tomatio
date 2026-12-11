<?php

declare(strict_types=1);

namespace AgentBrain\Modules\AgentInbox;

use AgentBrain\Core\Db;
use AgentBrain\Core\Outbound;
use AgentBrain\Core\SecretBox;
use AgentBrain\Core\SecretBoxException;
use AgentBrain\Modules\AgentId\AgentIssuer;
use AgentBrain\Modules\AgentId\TaskTakers;
use AgentBrain\Modules\Identity\Capabilities;
use WP_Error;

/**
 * #1060: wake an agent when an event lands in its inbox.
 *
 * An agent that takes tasks may register an https address (the agent
 * itself, or a curator for it). When push() adds an event, the address
 * gets a small signed POST, outside the request that pushed: a one-off
 * WP-Cron event, spawned at shutdown. The body is {agent, pending, at}
 * and never an event's content; the agent claims its inbox to see what
 * is new, so the handler can answer at once and leave the work to the
 * agent's run.
 *
 * The signature is X-TomaTio-Signature: sha256=<hex HMAC-SHA256 of the
 * body with the wake secret>, as GitHub and Forgejo sign webhooks. The
 * secret is made here, shown once, and stored sealed (Core\SecretBox,
 * like MergeLog\Repos and Integrations\Vault). A failed wake backs off
 * (1, 2, 4 … minutes, at most an hour) and is retried MAX_RETRIES times;
 * polling the feed or peeking stays the fallback.
 *
 * #1312: the address is supplied (by the agent or a curator), so the POST
 * goes through Core\Outbound (docs/outward-calls.md, rules 1 to 5 and 20):
 * every A and AAAA address of the name must be public, the connection is
 * pinned to them, the brain's own host is refused, a redirect is a failure,
 * and each try writes an audit entry without its body or signature.
 *
 * B57 (notices to agents): a person can set the address on the Agents
 * screen (WakeForm), with a key when the receiver wants one. A routine in
 * Claude Code or a bot's trigger cannot check our signature: it has its
 * own token, made on its side and pasted here. The key is sealed like the
 * secret, never shown again, and sent as "Authorization: Bearer" to that
 * one address (pinned, no redirects, so it reaches no other host). Events
 * are gathered for GATHER seconds, so a burst of comments is one notice,
 * and each notice has an id and one line of text: how many events wait
 * and where to read them, never what they say. A 4xx answer other than
 * 408 and 429 is not retried (rule 19): the next event tries again.
 */
final class Wake {

	/** User meta: {url, secret (sealed), key (sealed, or ''), set_by, set_at}. */
	public const META = 'ab_agent_inbox_wake';

	/** User meta: {failures, retry_at, last_at, last_code, last_ok}. */
	public const META_STATE = 'ab_agent_inbox_wake_state';

	public const PURPOSE     = 'agent-inbox-wake';
	public const PURPOSE_KEY = 'agent-inbox-wake-key';

	public const HOOK = 'agent_brain_agent_inbox_wake';

	public const HEADER_SIGNATURE = 'X-TomaTio-Signature';
	public const HEADER_EVENT     = 'X-TomaTio-Event';

	/** Sent with a key to api.anthropic.com: a Claude Code routine's trigger asks for it. */
	public const ANTHROPIC_VERSION = '2023-06-01';

	public const MAX_URL     = 500;
	public const MAX_KEY     = 500;
	public const MAX_RETRIES = 8;
	public const TIMEOUT     = 5;

	/** Seconds events are gathered before one notice goes out (filter tomatio/agent_notice_gather; 0 sends at once). */
	public const GATHER = 90;

	/** @var array<int, true> agents pushed to during this request */
	private static array $queued = [];

	public static function register(): void {
		add_action( self::HOOK, [ self::class, 'cron' ], 10, 1 );
		add_action( 'shutdown', [ self::class, 'flush' ], 30 );
	}

	/**
	 * The address as stored, or a WP_Error that says why not: https only,
	 * with a host, without credentials, not a local or private address.
	 *
	 * @return string|WP_Error
	 */
	public static function validate( string $url ) {
		$url   = trim( $url );
		$parts = wp_parse_url( $url );
		$fail  = static fn ( string $why ): WP_Error => new WP_Error( 'ab_inbox_wake_url', $why, [ 'status' => 422 ] );

		if ( $url === '' || strlen( $url ) > self::MAX_URL || ! is_array( $parts ) ) {
			return $fail( __( 'The wake address must be an https address of at most 500 characters.', 'tomatio' ) );
		}
		if ( strtolower( (string) ( $parts['scheme'] ?? '' ) ) !== 'https' ) {
			return $fail( __( 'The wake address must use https.', 'tomatio' ) );
		}
		$host = strtolower( trim( (string) ( $parts['host'] ?? '' ), '[]' ) );
		if ( $host === '' || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return $fail( __( 'The wake address needs a host, and no user name or password in it.', 'tomatio' ) );
		}
		$isIp = filter_var( $host, FILTER_VALIDATE_IP ) !== false;
		if ( ! $isIp && Outbound::isLocalName( $host ) ) {
			return $fail( __( 'The wake address must be reachable on the internet, not a local name.', 'tomatio' ) );
		}
		if ( $isIp && ! Outbound::isPublic( $host ) ) {
			return $fail( __( 'The wake address must not be a private or reserved IP address.', 'tomatio' ) );
		}
		if ( Outbound::normalHost( $host ) === Outbound::ownHost() ) {
			return $fail( __( 'The wake address must not be this brain itself.', 'tomatio' ) );
		}
		if ( isset( $parts['fragment'] ) ) {
			return $fail( __( 'The wake address cannot have a #fragment.', 'tomatio' ) );
		}

		return esc_url_raw( $url, [ 'https' ] );
	}

	/**
	 * Register (or with '' remove) an agent's wake address. The agent
	 * itself or a curator may. Answers the address and, when one is set,
	 * the new secret, shown only this once.
	 *
	 * $key is the receiver's own token, for a receiver that wants one (a
	 * routine's API trigger): only a person who is a curator may give it,
	 * so it is typed on the Agents screen and never passes through an AI.
	 *
	 * @return array{url: string, secret?: string, cleared: bool, key?: bool}|WP_Error
	 */
	public static function set( int $actingId, int $agentId, string $url, string $key = '' ) {
		if ( $actingId <= 0 || ( $actingId !== $agentId && ! user_can( $actingId, Capabilities::CAP_MANAGE ) ) ) {
			return new WP_Error( 'ab_forbidden', __( 'Only the agent itself or a curator may set its wake address.', 'tomatio' ), [ 'status' => 403 ] );
		}
		if ( ! TaskTakers::takes( $agentId ) ) {
			return new WP_Error( 'ab_agent_takes_no_tasks', __( 'Only an agent that takes tasks has an inbox to wake it for.', 'tomatio' ), [ 'status' => 422 ] );
		}

		if ( trim( $url ) === '' ) {
			$had = self::get( $agentId ) !== null;
			delete_user_meta( $agentId, self::META );
			delete_user_meta( $agentId, self::META_STATE );
			if ( $had ) {
				self::audit( $actingId, $agentId, true );
			}

			return [ 'url' => '', 'cleared' => true ];
		}

		$clean = self::validate( $url );
		if ( $clean instanceof WP_Error ) {
			return $clean;
		}
		$key = trim( $key );
		if ( $key !== '' ) {
			if ( ! user_can( $actingId, Capabilities::CAP_MANAGE ) || \AgentBrain\Modules\DataStore\TioDayAssignee::isAgent( $actingId ) ) {
				return new WP_Error( 'ab_forbidden', __( 'Only a curator may give the key, on the Agents screen.', 'tomatio' ), [ 'status' => 403 ] );
			}
			if ( strlen( $key ) > self::MAX_KEY || preg_match( '/^[\x21-\x7e]+$/', $key ) !== 1 ) {
				return new WP_Error( 'ab_inbox_wake_key', __( 'The key must be at most 500 characters, without spaces.', 'tomatio' ), [ 'status' => 422 ] );
			}
		}

		$secret = 'whs_' . bin2hex( random_bytes( 24 ) );
		update_user_meta(
			$agentId,
			self::META,
			[
				'url'    => $clean,
				'secret' => SecretBox::seal( $secret, SecretBox::currentMaterial(), self::PURPOSE ),
				'key'    => $key === '' ? '' : SecretBox::seal( $key, SecretBox::currentMaterial(), self::PURPOSE_KEY ),
				'set_by' => $actingId,
				'set_at' => time(),
			]
		);
		delete_user_meta( $agentId, self::META_STATE );
		self::audit( $actingId, $agentId, false, $key !== '' );

		return [ 'url' => $clean, 'secret' => $secret, 'cleared' => false ] + ( $key === '' ? [] : [ 'key' => true ] );
	}

	/**
	 * The agent's wake address and its opened secret, or null.
	 *
	 * @return array{url: string, secret: string, key: string}|null
	 */
	public static function get( int $agentId ): ?array {
		$stored = $agentId > 0 ? get_user_meta( $agentId, self::META, true ) : null;
		if ( ! is_array( $stored ) || ! is_string( $stored['url'] ?? null ) || $stored['url'] === '' ) {
			return null;
		}

		return [
			'url'    => $stored['url'],
			'secret' => self::open( (string) ( $stored['secret'] ?? '' ), self::PURPOSE ),
			'key'    => self::open( is_string( $stored['key'] ?? null ) ? $stored['key'] : '', self::PURPOSE_KEY ),
		];
	}

	/**
	 * Whether the agent has an address, and whether a key goes with it: for a screen, which never opens a secret.
	 *
	 * @return array{url: string, has_key: bool, set_at: int}|null
	 */
	public static function summary( int $agentId ): ?array {
		$stored = $agentId > 0 ? get_user_meta( $agentId, self::META, true ) : null;
		if ( ! is_array( $stored ) || ! is_string( $stored['url'] ?? null ) || $stored['url'] === '' ) {
			return null;
		}

		return [ 'url' => $stored['url'], 'has_key' => is_string( $stored['key'] ?? null ) && $stored['key'] !== '', 'set_at' => (int) ( $stored['set_at'] ?? 0 ) ];
	}

	/** The signature header's value for $body. */
	public static function signature( string $body, string $secret ): string {
		return 'sha256=' . hash_hmac( 'sha256', $body, $secret );
	}

	/**
	 * The wake body: who, how many events wait, when, an id to drop a
	 * repeat by, and the same as one line of text (a routine's trigger
	 * reads only "text"). Never an event's content.
	 */
	public static function body( int $agentId, int $pending, int $now ): string {
		$user = get_userdata( $agentId );
		$name = AgentIssuer::fqdnFor( $agentId ) ?? ( $user instanceof \WP_User ? (string) $user->user_login : (string) $agentId );
		$host = Outbound::ownHost();
		$text = sprintf(
			/* translators: 1: number of events, 2: the brain's host name. */
			_n( 'TomaTío: %1$d new event waits for you on %2$s. Claim your inbox there to read it.', 'TomaTío: %1$d new events wait for you on %2$s. Claim your inbox there to read them.', $pending, 'tomatio' ),
			$pending,
			$host
		);

		return (string) wp_json_encode(
			[
				'agent'   => $name,
				'pending' => $pending,
				'at'      => gmdate( 'Y-m-d\TH:i:s\Z', $now ),
				'id'      => 'ntc_' . substr( hash( 'sha256', $name . '|' . self::newestId( $agentId ) . '|' . $pending ), 0, 24 ),
				'text'    => $text,
			],
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		);
	}

	/** Seconds to gather events before the notice goes out. */
	public static function gather(): int {
		/** B57: how long events are gathered into one notice; 0 sends at once. */
		$seconds = \AgentBrain\Core\Hooks::filter( 'agent_notice_gather', self::GATHER );

		return max( 0, min( 15 * MINUTE_IN_SECONDS, is_numeric( $seconds ) ? (int) $seconds : self::GATHER ) );
	}

	/** push() added an event for $agentId: wake it once this request ends. */
	public static function queue( int $agentId ): void {
		self::$queued[ $agentId ] = true;
	}

	/**
	 * At shutdown: one wake per agent pushed to, through WP-Cron so the
	 * request that pushed never waits on the agent's endpoint.
	 */
	public static function flush(): void {
		$queued       = array_keys( self::$queued );
		self::$queued = [];
		$scheduled    = false;
		$now          = time();
		$gather       = self::gather();
		foreach ( $queued as $agentId ) {
			if ( self::get( (int) $agentId ) === null ) {
				continue;
			}
			$state = self::state( (int) $agentId );
			if ( $state['retry_at'] > $now ) {
				continue; // Backing off: the retry already scheduled wakes it.
			}
			if ( ! wp_next_scheduled( self::HOOK, [ (int) $agentId ] ) ) {
				// Gathered: events that land before it runs ride on the same notice.
				wp_schedule_single_event( $now + $gather, self::HOOK, [ (int) $agentId ] );
				$scheduled = $scheduled || $gather === 0;
			}
		}
		if ( $scheduled && ! ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) && function_exists( 'spawn_cron' ) ) {
			spawn_cron();
		}
	}

	/** @param mixed $agentId */
	public static function cron( $agentId ): void {
		self::send( (int) $agentId );
	}

	/**
	 * Send the wake now. Answers what happened: sent (with the HTTP code),
	 * nothing (no address, or nothing pending) or failed (and when it is
	 * retried).
	 *
	 * @return array{result: string, code?: int, retry_at?: int, refused?: string}
	 */
	public static function send( int $agentId, ?int $now = null ): array {
		$now  = $now ?? time();
		$wake = self::get( $agentId );
		if ( $wake === null || $wake['secret'] === '' || ! TaskTakers::takes( $agentId ) ) {
			return [ 'result' => 'nothing' ];
		}
		$pending = Inbox::availableCount( $agentId, $now );
		if ( $pending === 0 ) {
			return [ 'result' => 'nothing' ];
		}

		$body    = self::body( $agentId, $pending, $now );
		$headers = [
			'Content-Type'         => 'application/json',
			self::HEADER_EVENT     => 'wake',
			self::HEADER_SIGNATURE => self::signature( $body, $wake['secret'] ),
		];
		if ( $wake['key'] !== '' ) {
			// The receiver's own token: to this address only (Outbound pins it and follows no redirect).
			$headers['Authorization'] = 'Bearer ' . $wake['key'];
			if ( Outbound::normalHost( (string) wp_parse_url( $wake['url'], PHP_URL_HOST ) ) === 'api.anthropic.com' ) {
				$headers['anthropic-version'] = self::ANTHROPIC_VERSION;
			}
		}
		$response = Outbound::post( $wake['url'], 'agent.wake', $body, [ 'timeout' => self::TIMEOUT, 'headers' => $headers ] );
		$code     = $response['status'];
		$state    = self::state( $agentId );

		if ( $response['ok'] ) {
			update_user_meta( $agentId, self::META_STATE, [ 'failures' => 0, 'retry_at' => 0, 'last_at' => $now, 'last_code' => $code, 'last_ok' => $now ] );

			return [ 'result' => 'sent', 'code' => $code ];
		}

		$failures = $state['failures'] + 1;
		// Rule 19: a 4xx answer other than 408 and 429 will not get better by asking again.
		$final = $response['refused'] === null && $code >= 400 && $code < 500 && ! in_array( $code, [ 408, 429 ], true );
		if ( $final ) {
			update_user_meta( $agentId, self::META_STATE, [ 'failures' => $failures, 'retry_at' => 0, 'last_at' => $now, 'last_code' => $code, 'last_ok' => $state['last_ok'] ] );

			return [ 'result' => 'failed', 'code' => $code, 'retry_at' => 0 ];
		}
		$retryAt = $now + min( HOUR_IN_SECONDS, MINUTE_IN_SECONDS * ( 2 ** min( 6, $failures - 1 ) ) );
		update_user_meta( $agentId, self::META_STATE, [ 'failures' => $failures, 'retry_at' => $retryAt, 'last_at' => $now, 'last_code' => $code, 'last_ok' => $state['last_ok'] ] );
		if ( $failures <= self::MAX_RETRIES ) {
			wp_schedule_single_event( $retryAt, self::HOOK, [ $agentId ] );
		}

		$failed = [ 'result' => 'failed', 'code' => $code, 'retry_at' => $retryAt ];
		if ( $response['refused'] !== null ) {
			$failed['refused'] = $response['refused'];
		}

		return $failed;
	}

	/**
	 * @return array{failures: int, retry_at: int, last_at: int, last_code: int, last_ok: int}
	 */
	public static function state( int $agentId ): array {
		$state = get_user_meta( $agentId, self::META_STATE, true );
		$state = is_array( $state ) ? $state : [];

		return [
			'failures'  => (int) ( $state['failures'] ?? 0 ),
			'retry_at'  => (int) ( $state['retry_at'] ?? 0 ),
			'last_at'   => (int) ( $state['last_at'] ?? 0 ),
			'last_code' => (int) ( $state['last_code'] ?? 0 ),
			'last_ok'   => (int) ( $state['last_ok'] ?? 0 ),
		];
	}

	/** Forget what was queued (tests). */
	public static function reset(): void {
		self::$queued = [];
	}

	/** The id of the newest event that waits: a notice sent twice for the same events has the same id. */
	private static function newestId( int $agentId ): int {
		global $wpdb;

		$table = Inbox::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Db::prepare() is the enforcement point.
		return (int) $wpdb->get_var( Db::prepare( "SELECT MAX(id) FROM {$table} WHERE agent_user_id = %d", [ $agentId ] ) );
	}

	private static function open( string $envelope, string $purpose ): string {
		if ( $envelope === '' ) {
			return '';
		}
		foreach ( [ SecretBox::currentMaterial(), SecretBox::previousMaterial() ] as $material ) {
			if ( $material === null ) {
				continue;
			}
			try {
				return SecretBox::open( $envelope, $material, $purpose );
			} catch ( SecretBoxException $e ) {
				continue;
			}
		}

		return '';
	}

	private static function audit( int $actingId, int $agentId, bool $cleared, bool $withKey = false ): void {
		\AgentBrain\Core\Hooks::action(
			'audit',
			[
				'actor_id'    => $actingId,
				'event'       => 'agent_inbox.wake',
				'status'      => 'ok',
				'object_type' => 'user',
				'object_id'   => (string) $agentId,
				'meta'        => [ 'fqdn' => AgentIssuer::fqdnFor( $agentId ), 'cleared' => $cleared, 'with_key' => $withKey ],
			]
		);
	}
}
