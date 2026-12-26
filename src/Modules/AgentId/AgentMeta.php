<?php

declare(strict_types=1);

namespace AgentBrain\Modules\AgentId;

/**
 * Names for the agent-ID storage (docs/rfc/agent-id-fqdn.md section 3 and 4).
 * Constants only plus two option readers, so every unit uses the same keys.
 */
final class AgentMeta {

	public const FQDN        = 'ab_agent_fqdn';
	public const REGISTER_ID = 'ab_agent_register_id';
	public const CLASS_NAME  = 'ab_agent_class';
	public const STATUS      = 'ab_agent_status';
	public const ISSUED_BY   = 'ab_agent_issued_by';
	public const ISSUED_AT   = 'ab_agent_issued_at';

	/**
	 * The master agent whose approved proposal created this agent (#1188).
	 * Set by the server only, never by an agent or from a profile (see
	 * protectParent()). issued_by stays the approving person.
	 */
	public const PARENT = 'ab_agent_parent';

	/**
	 * When a proxy's child lapses, as a Unix timestamp (#1188). Set by the
	 * server at spawn from the proxy's child_lifetime_days, never by an
	 * agent or from a profile (see protectParent()). Enforced: from that
	 * second on, AgentIssuer::blockReason() refuses the agent like a
	 * suspended one. A person extends or removes it on the Agents page.
	 */
	public const EXPIRES_AT = 'ab_agent_expires_at';

	/**
	 * Marker: the expiry the first refusal was audited for (#1188), so one
	 * lapse is audited once. Extending or removing the expiry deletes it.
	 */
	public const LAPSE_AUDITED = 'ab_agent_lapse_audited';

	public const OPTION_ORG  = 'ab_agent_org';
	public const OPTION_BASE = 'ab_agent_base';

	public const STATUS_PENDING   = 'pending';
	public const STATUS_ACTIVE    = 'active';
	public const STATUS_SUSPENDED = 'suspended';
	public const STATUS_REVOKED   = 'revoked';

	public const CLASS_OBSERVER    = 'observer';
	public const CLASS_EXECUTOR    = 'executor';
	public const CLASS_CONTRIBUTOR = 'contributor';
	public const CLASS_LEAD        = 'lead';

	/** @var array<int, string> */
	public const STATUSES = [
		self::STATUS_PENDING,
		self::STATUS_ACTIVE,
		self::STATUS_SUSPENDED,
		self::STATUS_REVOKED,
	];

	/** @var array<int, string> */
	public const CLASSES = [
		self::CLASS_OBSERVER,
		self::CLASS_EXECUTOR,
		self::CLASS_CONTRIBUTOR,
		self::CLASS_LEAD,
	];

	public const DEFAULT_ORG = 'agnt';

	/**
	 * Allowed status transitions (section 4). REVOKED is terminal.
	 *
	 * @var array<string, array<int, string>>
	 */
	public const TRANSITIONS = [
		self::STATUS_PENDING   => [ self::STATUS_ACTIVE ],
		self::STATUS_ACTIVE    => [ self::STATUS_SUSPENDED, self::STATUS_REVOKED ],
		self::STATUS_SUSPENDED => [ self::STATUS_ACTIVE, self::STATUS_REVOKED ],
		self::STATUS_REVOKED   => [],
	];

	/** The parent agent's user id, or 0 when the agent has none (#1188). */
	public static function parentOf( int $agentId ): int {
		return $agentId > 0 ? (int) get_user_meta( $agentId, self::PARENT, true ) : 0;
	}

	/**
	 * The user ids of the agents whose parent is $parentId (#1188).
	 *
	 * @return int[]
	 */
	public static function childrenOf( int $parentId ): array {
		if ( $parentId <= 0 ) {
			return [];
		}

		return array_map( 'intval', get_users( [
			'meta_key'   => self::PARENT, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- a short, admin-only lookup.
			'meta_value' => (string) $parentId, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			'fields'     => 'ID',
			'orderby'    => 'ID',
		] ) );
	}

	/**
	 * Keeps the parent link, the expiry and the lapse marker out of reach of profile and REST user-meta
	 * writes; only the server sets it (update_user_meta checks no capability).
	 *
	 * @param bool|mixed $protected
	 * @param string      $key
	 */
	public static function protectParent( $protected, $key ): bool {
		return $key === self::PARENT || $key === self::EXPIRES_AT || $key === self::LAPSE_AUDITED ? true : (bool) $protected;
	}

	/**
	 * Pure: a stored expiry as a Unix timestamp. Anything that is not a
	 * whole number above zero (missing, empty, text, negative) means no expiry.
	 *
	 * @param mixed $raw
	 */
	public static function parseExpiry( $raw ): int {
		if ( is_int( $raw ) ) {
			return max( 0, $raw );
		}

		return is_string( $raw ) && ctype_digit( $raw ) ? (int) $raw : 0;
	}

	/** Pure: has an expiry passed? A lapse at exactly $now counts. */
	public static function lapsed( int $expiresAt, int $now ): bool {
		return $expiresAt > 0 && $now >= $expiresAt;
	}

	/** When the agent lapses (Unix time), or 0 when it has no expiry. */
	public static function expiresAt( int $userId ): int {
		return $userId > 0 ? self::parseExpiry( get_user_meta( $userId, self::EXPIRES_AT, true ) ) : 0;
	}

	public static function isExpired( int $userId, ?int $now = null ): bool {
		return self::lapsed( self::expiresAt( $userId ), $now ?? time() );
	}

	public static function canTransition( string $from, string $to ): bool {
		return in_array( $to, self::TRANSITIONS[ $from ] ?? [], true );
	}

	public static function org(): string {
		$org = function_exists( 'get_option' ) ? (string) get_option( self::OPTION_ORG, self::DEFAULT_ORG ) : self::DEFAULT_ORG;

		return Fqdn::isValidOrg( $org ) ? $org : self::DEFAULT_ORG;
	}

	/**
	 * The instance host (default: the site URL's host).
	 */
	public static function base(): string {
		$base = function_exists( 'get_option' ) ? trim( (string) get_option( self::OPTION_BASE, '' ) ) : '';

		if ( $base === '' && function_exists( 'home_url' ) ) {
			$host = wp_parse_url( home_url(), PHP_URL_HOST );
			$base = is_string( $host ) ? $host : '';
		}

		return Fqdn::normalize( $base );
	}
}
