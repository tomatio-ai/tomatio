<?php

declare(strict_types=1);

namespace AgentBrain\Modules\DataStore;

use AgentBrain\Modules\Admin\HomeWorkspace;
use AgentBrain\Modules\Artifacts\HtmlFiles;
use AgentBrain\Modules\Extensions\Binding;
use AgentBrain\Modules\Mcp\AbilityNames;
use AgentBrain\Modules\Mcp\Module as McpModule;
use WP_Error;

/**
 * B69 (approvals, step 2): a coding tool's permission request, answered on
 * the person's TíoDay while the hook on their computer waits.
 *
 * Who may do what is the point of this class:
 *
 * - Only a hooks login (HooksLogin) asks and reads the answer, for its
 *   person's own TíoDay. No other connection sees these tools.
 * - Only the TíoDay's person answers, on the page, signed in (the
 *   `permissions` feed). There is no tool that answers, so no AI can say yes
 *   to itself, whatever rights it was given.
 * - A yes also needs the plugin's own page (trustedPage). A page someone
 *   changed could press the button for the person, so there it is no only.
 * - A yes needs the whole request on the screen: the hook says whether what
 *   it sent is exactly what will run, and text that could show as something
 *   else (control or direction characters) is refused.
 * - No answer in time is never a yes, and each answer is given once.
 *
 * "Always allow this" is for sessions nobody types in, such as a scheduled
 * task: the same request, character for character, from the same tool,
 * computer and folder. The page lists these rules, with Remove.
 *
 * Requests and rules are hidden meta of the TíoDay, not its store: its
 * keepers read and write the store. A request's text is dropped once it is
 * answered. The hook acts on its own copy of the
 * request, never on anything sent back, and the coding tool's deny rules
 * still win over a yes.
 */
final class TioDayPermission {

	/** The page's feed: requests waiting, and the rules. */
	public const COLLECTION = 'permissions';

	/** Longest request that can be approved. */
	public const WHAT_MAX = 4000;

	/** How long a hook may wait, in seconds. */
	public const WAIT_MIN = 30;
	public const WAIT_MAX = 900;

	/** Requests waiting at once, and rules, at most. */
	public const WAITING_MAX = 20;
	public const RULES_MAX   = 20;

	/** An answered or expired request is kept this long, for its hook to read. */
	private const KEEP = 3600;

	private const ASK  = '_ab_tioday_permission_';
	private const RULE = '_ab_tioday_permission_rule_';

	public static function register(): void {
		add_filter( 'tomatio/store_feed', [ self::class, 'feed' ], 10, 4 );
		add_filter( 'tomatio/store_feed_write', [ self::class, 'answer' ], 10, 7 );
		add_action( 'wp_abilities_api_init', [ self::class, 'registerAbilities' ] );
	}

	public static function registerAbilities(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		$answer = [
			'type'       => 'object',
			'properties' => [
				'id'      => [ 'type' => 'string' ],
				'status'  => [ 'type' => 'string', 'enum' => [ 'waiting', 'allow', 'deny', 'expired', 'closed' ] ],
				'by_rule' => [ 'type' => 'boolean', 'description' => 'The person allowed this same request before, for sessions nobody types in.' ],
			],
			'required'   => [ 'status' ],
		];

		AbilityNames::registerOnce(
			AbilityNames::TIODAY_PERMISSION_CREATE,
			[
				'label'               => __( 'Ask the person for a permission', 'tomatio' ),
				'description'         => __( 'For the TomaTío hooks on a person\'s computer only: put a coding tool\'s permission request on their TíoDay and get an id to read the answer with (tioday-permission-get). task is the key of the TíoDay task it shows on. exact says what holds the whole request, word for word; without it the person can only deny. unattended says nobody types in that session. close: true ends the task\'s open requests, once the session moved on.', 'tomatio' ),
				'category'            => McpModule::CATEGORY,
				'input_schema'        => [
					'type'                 => 'object',
					'properties'           => [
						'task'       => [ 'type' => 'string', 'maxLength' => 64 ],
						'tool'       => [ 'type' => 'string', 'maxLength' => 60 ],
						'machine'    => [ 'type' => 'string', 'maxLength' => 100 ],
						'folder'     => [ 'type' => 'string', 'maxLength' => 1000 ],
						'what'       => [ 'type' => 'string' ],
						'exact'      => [ 'type' => 'boolean' ],
						'unattended' => [ 'type' => 'boolean' ],
						'wait'       => [ 'type' => 'integer', 'minimum' => self::WAIT_MIN, 'maximum' => self::WAIT_MAX, 'description' => 'Seconds the hook waits.' ],
						'close'      => [ 'type' => 'boolean' ],
					],
					'required'             => [ 'task' ],
					'additionalProperties' => false,
				],
				'output_schema'       => $answer,
				'permission_callback' => static fn (): bool => HooksLogin::active(),
				'execute_callback'    => static function ( $input ) {
					$id = self::own();

					return $id instanceof WP_Error ? $id : self::ask( $id, is_array( $input ) ? $input : [], time() );
				},
			]
		);

		AbilityNames::registerOnce(
			AbilityNames::TIODAY_PERMISSION_GET,
			[
				'label'               => __( 'Read the answer to a permission request', 'tomatio' ),
				'description'         => __( 'For the TomaTío hooks on a person\'s computer only: the person\'s answer to a request made with tioday-permission-create. waiting: not answered yet. expired: nobody answered in time, which is never a yes.', 'tomatio' ),
				'category'            => McpModule::CATEGORY,
				'input_schema'        => [
					'type'                 => 'object',
					'properties'           => [ 'id' => [ 'type' => 'string', 'maxLength' => 64 ] ],
					'required'             => [ 'id' ],
					'additionalProperties' => false,
				],
				'output_schema'       => $answer,
				'permission_callback' => static fn (): bool => HooksLogin::active(),
				'execute_callback'    => static function ( $input ) {
					$id = self::own();

					return $id instanceof WP_Error ? $id : self::get( $id, is_array( $input ) ? (string) ( $input['id'] ?? '' ) : '', time() );
				},
			]
		);
	}

	/**
	 * The hook asks.
	 *
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>|WP_Error
	 */
	public static function ask( int $artifactId, array $input, int $now ) {
		$task = self::line( $input['task'] ?? '', 64 );
		if ( $task === '' ) {
			return new WP_Error( 'ab_tioday_invalid', __( 'task is needed.', 'tomatio' ), [ 'status' => 400 ] );
		}
		if ( ! empty( $input['close'] ) ) {
			foreach ( self::rows( $artifactId, self::ASK ) as $id => $row ) {
				if ( $row['task'] === $task && $row['status'] === 'waiting' ) {
					self::swap( $artifactId, self::ASK . $id, $row, [ 'status' => 'closed', 'what' => '' ] + $row );
				}
			}

			return [ 'status' => 'closed' ];
		}

		$what = is_string( $input['what'] ?? null ) ? trim( $input['what'] ) : '';
		if ( $what === '' ) {
			return new WP_Error( 'ab_tioday_invalid', __( 'what is needed.', 'tomatio' ), [ 'status' => 400 ] );
		}
		$plain = self::isPlain( $what );
		$fits  = strlen( $what ) <= self::WHAT_MAX;
		$row   = [
			'task'       => $task,
			'tool'       => self::line( $input['tool'] ?? '', 60 ),
			'machine'    => self::line( $input['machine'] ?? '', 100 ),
			'folder'     => is_string( $input['folder'] ?? null ) ? $input['folder'] : '',
			'what'       => $fits ? $what : mb_strcut( $what, 0, self::WHAT_MAX, 'UTF-8' ) . '…',
			'exact'      => ! empty( $input['exact'] ) && $fits && $plain && self::isPlain( (string) ( $input['folder'] ?? '' ) ),
			'unattended' => ! empty( $input['unattended'] ),
			'status'     => 'waiting',
			'at'         => $now,
			'expires'    => $now + max( self::WAIT_MIN, min( self::WAIT_MAX, (int) ( $input['wait'] ?? 300 ) ) ),
		];

		if ( $row['exact'] && $row['unattended'] && self::trustedPage( $artifactId ) ) {
			$key  = self::ruleKey( $row );
			$rule = self::rows( $artifactId, self::RULE )[ $key ] ?? null;
			if ( $rule !== null ) {
				self::swap( $artifactId, self::RULE . $key, $rule, [ 'used' => $now ] + $rule );
				self::audit( $artifactId, 'tioday.permission_by_rule', 0, $key, $row );

				return [ 'id' => '', 'status' => 'allow', 'by_rule' => true ];
			}
		}

		$waiting = 0;
		foreach ( self::rows( $artifactId, self::ASK ) as $id => $old ) {
			if ( $old['expires'] + self::KEEP < $now ) {
				delete_post_meta( $artifactId, self::ASK . $id );
			} elseif ( $old['status'] === 'waiting' && $old['expires'] > $now ) {
				++$waiting;
			}
		}
		if ( $waiting >= self::WAITING_MAX ) {
			return new WP_Error( 'ab_tioday_permission_full', __( 'Too many requests already wait for an answer.', 'tomatio' ), [ 'status' => 429 ] );
		}

		$id = bin2hex( random_bytes( 16 ) );
		add_post_meta( $artifactId, self::ASK . $id, wp_slash( $row ), true );
		self::audit( $artifactId, 'tioday.permission_asked', 0, $id, $row );

		return [ 'id' => $id, 'status' => 'waiting', 'by_rule' => false ];
	}

	/**
	 * The hook reads the answer.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public static function get( int $artifactId, string $id, int $now ) {
		$row = self::row( $artifactId, $id );
		if ( $row === null ) {
			return new WP_Error( 'not_found', __( 'No such request.', 'tomatio' ), [ 'status' => 404 ] );
		}
		$late = $row['status'] === 'waiting' && $row['expires'] <= $now;

		return [ 'id' => $id, 'status' => $late ? 'expired' : $row['status'], 'by_rule' => false ];
	}

	/**
	 * tomatio/store_feed: a TíoDay's `permissions`, for its person only.
	 *
	 * @param mixed $docs
	 * @return mixed
	 */
	public static function feed( $docs, int $artifactId, string $collection, int $viewerId ) {
		if ( $collection !== self::COLLECTION || ! TioDayIds::isTioDay( $artifactId ) ) {
			return $docs;
		}
		if ( ! self::isPerson( $artifactId, $viewerId ) ) {
			return [];
		}

		$now     = time();
		$trusted = self::trustedPage( $artifactId );
		$out     = [];
		foreach ( self::rows( $artifactId, self::ASK ) as $id => $row ) {
			if ( $row['status'] === 'waiting' && $row['expires'] > $now ) {
				$out[] = [ 'key' => $id, 'value' => self::shown( $row, $trusted ) ];
			}
		}
		foreach ( self::rows( $artifactId, self::RULE ) as $id => $rule ) {
			$out[] = [
				'key'   => 'rule-' . $id,
				'value' => [
					'kind'    => 'rule',
					'tool'    => $rule['tool'],
					'machine' => $rule['machine'],
					'folder'  => $rule['folder'],
					'what'    => $rule['what'],
					'since'   => gmdate( 'c', $rule['at'] ),
					'used'    => $rule['used'] > 0 ? gmdate( 'c', $rule['used'] ) : '',
				],
			];
		}

		return $out;
	}

	/**
	 * tomatio/store_feed_write: the person answers a request ({answer:
	 * allow, always or deny}) or removes a rule ({remove: true}).
	 *
	 * @param mixed $saved
	 * @param mixed $patch
	 * @return mixed
	 */
	public static function answer( $saved, int $artifactId, string $collection, string $key, $patch, ?int $expected, int $viewerId ) {
		unset( $expected ); // An answer is given once: swap() decides, not a version.
		if ( $collection !== self::COLLECTION || ! TioDayIds::isTioDay( $artifactId ) ) {
			return $saved;
		}
		$gone = new WP_Error( 'not_found', __( 'That request is no longer waiting.', 'tomatio' ), [ 'status' => 404 ] );
		if ( ! self::isPerson( $artifactId, $viewerId ) || ! is_array( $patch ) ) {
			return $gone;
		}

		if ( strpos( $key, 'rule-' ) === 0 ) {
			$id   = substr( $key, 5 );
			$rule = self::rows( $artifactId, self::RULE )[ $id ] ?? null;
			if ( $rule === null || ( $patch['remove'] ?? false ) !== true ) {
				return $gone;
			}
			delete_post_meta( $artifactId, self::RULE . $id );
			self::audit( $artifactId, 'tioday.permission_rule_removed', $viewerId, $id, $rule );

			return [ 'kind' => 'rule', 'removed' => true ];
		}

		$row = self::row( $artifactId, $key );
		if ( $row === null || $row['status'] !== 'waiting' || $row['expires'] <= time() ) {
			return $gone;
		}
		$answer = $patch['answer'] ?? '';
		if ( ! in_array( $answer, [ 'allow', 'always', 'deny' ], true ) ) {
			return new WP_Error( 'ab_tioday_invalid', __( 'answer is allow, always or deny.', 'tomatio' ), [ 'status' => 400 ] );
		}
		$shown = self::shown( $row, self::trustedPage( $artifactId ) );
		if ( ( $answer !== 'deny' && ! $shown['can_allow'] ) || ( $answer === 'always' && ! $shown['can_always'] ) ) {
			return new WP_Error( 'ab_tioday_permission_not_here', __( 'This cannot be approved from TíoDay. Answer it in the session.', 'tomatio' ), [ 'status' => 403 ] );
		}
		if ( $answer === 'always' && count( self::rows( $artifactId, self::RULE ) ) >= self::RULES_MAX ) {
			return new WP_Error( 'ab_tioday_permission_full', __( 'The list of what is always allowed is full. Remove one first.', 'tomatio' ), [ 'status' => 409 ] );
		}

		$status = $answer === 'deny' ? 'deny' : 'allow';
		if ( ! self::swap( $artifactId, self::ASK . $key, $row, [ 'status' => $status, 'what' => '' ] + $row ) ) {
			return $gone;
		}
		if ( $answer === 'always' ) {
			$rule = [
				'tool'    => $row['tool'],
				'machine' => $row['machine'],
				'folder'  => $row['folder'],
				'what'    => $row['what'],
				'at'      => time(),
				'used'    => 0,
			];
			add_post_meta( $artifactId, self::RULE . self::ruleKey( $row ), wp_slash( $rule ), true );
		}
		$event = [
			'allow'  => 'tioday.permission_allow',
			'always' => 'tioday.permission_always',
			'deny'   => 'tioday.permission_deny',
		][ $answer ];
		self::audit( $artifactId, $event, $viewerId, $key, $row );

		return [ 'kind' => 'ask', 'status' => $status ];
	}

	/**
	 * Whether the TíoDay serves the plugin's own page, which nobody else can
	 * write to (Binding), so a click on it is the person's.
	 */
	public static function trustedPage( int $artifactId ): bool {
		if ( Binding::extensionId( $artifactId ) !== TioDayDefault::EXTENSION ) {
			return false;
		}
		$served = HtmlFiles::servedNumber( $artifactId );
		$row    = $served > 0 ? HtmlFiles::version( $artifactId, $served ) : null;

		return $row !== null && (int) $row['created_by'] === 0;
	}

	/**
	 * Whether a text shows as what it is: no control characters other than a
	 * line break or a tab, and none that are invisible or turn the direction.
	 */
	public static function isPlain( string $text ): bool {
		return preg_match( '/^(?:[^\p{C}\p{Zl}\p{Zp}]|[\n\t])*$/u', $text ) === 1;
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	private static function shown( array $row, bool $trusted ): array {
		return [
			'kind'       => 'ask',
			'task'       => $row['task'],
			'tool'       => $row['tool'],
			'machine'    => $row['machine'],
			'folder'     => $row['folder'],
			'what'       => $row['what'],
			'can_allow'  => $row['exact'] && $trusted,
			'can_always' => $row['exact'] && $trusted && $row['unattended'],
			'why_not'    => ! $row['exact'] ? 'partial' : ( $trusted ? '' : 'page' ),
			'asked'      => gmdate( 'c', $row['at'] ),
			'expires'    => gmdate( 'c', $row['expires'] ),
		];
	}

	/** @param array<string, mixed> $row */
	private static function ruleKey( array $row ): string {
		return hash( 'sha256', (string) wp_json_encode( [ $row['tool'], $row['machine'], $row['folder'], $row['what'] ] ) );
	}

	/** The hooks login's own TíoDay. */
	private static function own(): int|WP_Error {
		$id = HooksLogin::active() ? TioDay::forPerson( TioDay::person() ) : 0;

		return $id > 0 ? $id : new WP_Error( 'ab_tioday_none', __( 'There is no TíoDay to ask on.', 'tomatio' ), [ 'status' => 404 ] );
	}

	private static function isPerson( int $artifactId, int $userId ): bool {
		return $userId > 0 && $userId === (int) get_post_meta( $artifactId, HomeWorkspace::META_OWNER, true );
	}

	/** @return array<string, mixed>|null */
	private static function row( int $artifactId, string $id ): ?array {
		return preg_match( '/^[0-9a-f]{32}$/', $id ) === 1 ? ( self::rows( $artifactId, self::ASK )[ $id ] ?? null ) : null;
	}

	/**
	 * The requests (ASK) or the rules (RULE), oldest first.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function rows( int $artifactId, string $prefix ): array {
		$length = $prefix === self::RULE ? 64 : 32;
		$out    = [];
		foreach ( (array) get_post_meta( $artifactId ) as $name => $values ) {
			$id = strpos( (string) $name, $prefix ) === 0 ? substr( (string) $name, strlen( $prefix ) ) : '';
			if ( strlen( $id ) !== $length || ! ctype_xdigit( $id ) ) {
				continue;
			}
			$row = maybe_unserialize( is_array( $values ) ? ( $values[0] ?? '' ) : '' );
			if ( is_array( $row ) ) {
				$out[ $id ] = $row;
			}
		}
		uasort( $out, static fn ( array $a, array $b ): int => $a['at'] <=> $b['at'] );

		return $out;
	}

	/**
	 * Change a row only if nobody changed it since it was read.
	 *
	 * @param array<string, mixed> $from
	 * @param array<string, mixed> $to
	 */
	private static function swap( int $artifactId, string $name, array $from, array $to ): bool {
		return update_post_meta( $artifactId, $name, wp_slash( $to ), $from ) === true;
	}

	/** @param mixed $value */
	private static function line( $value, int $max ): string {
		$value = is_string( $value ) ? trim( (string) preg_replace( '/[\p{C}\s]+/u', ' ', $value ) ) : '';

		return mb_substr( $value, 0, $max );
	}

	/**
	 * What was asked and answered goes to the audit log, without the request's
	 * text: a command can hold something private.
	 *
	 * @param array<string, mixed> $row
	 */
	private static function audit( int $artifactId, string $event, int $actorId, string $id, array $row ): void {
		\AgentBrain\Core\Hooks::action(
			'audit',
			[
				'actor_id'    => $actorId > 0 ? $actorId : (int) get_current_user_id(),
				'event'       => $event,
				'status'      => 'ok',
				'object_type' => 'artifact',
				'object_id'   => (string) $artifactId,
				'meta'        => [
					'request' => $id,
					'tool'    => $row['tool'],
					'machine' => $row['machine'],
					'sha256'  => hash( 'sha256', (string) $row['what'] ),
				],
			]
		);
	}
}
