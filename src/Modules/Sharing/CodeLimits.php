<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Sharing;

/**
 * #1367: limits on invite codes (ArtifactInvites), per hour:
 *
 *  - codes sent to one address (across every artifact): SEND_PER_ADDRESS;
 *  - codes sent from one IP: SEND_PER_IP;
 *  - wrong codes from one IP: FAIL_PER_IP (then every check is refused
 *    for the rest of the hour). Each code also allows only
 *    ArtifactInvites::CODE_ATTEMPTS tries.
 *
 * Counters are transients keyed by a hash of the address or of the IP
 * hash: no address or IP is stored in clear.
 */
final class CodeLimits {

	public const SEND_PER_ADDRESS = 5;
	public const SEND_PER_IP      = 20;
	public const FAIL_PER_IP      = 20;

	/**
	 * Count one code sent. Null when within the limits, else which limit
	 * ('address' or 'ip') was hit (nothing is counted then).
	 */
	public static function takeSend( string $email, string $ipHash ): ?string {
		$address = self::key( 'send_a', strtolower( $email ) );
		$ip      = self::key( 'send_i', $ipHash );
		if ( self::count( $address ) >= self::SEND_PER_ADDRESS ) {
			return 'address';
		}
		if ( $ipHash !== '' && self::count( $ip ) >= self::SEND_PER_IP ) {
			return 'ip';
		}
		self::bump( $address );
		if ( $ipHash !== '' ) {
			self::bump( $ip );
		}

		return null;
	}

	/** Null while this IP may still try a code, else 'ip'. */
	public static function checkFailures( string $ipHash ): ?string {
		return $ipHash !== '' && self::count( self::key( 'fail_i', $ipHash ) ) >= self::FAIL_PER_IP ? 'ip' : null;
	}

	public static function recordFailure( string $ipHash ): void {
		if ( $ipHash !== '' ) {
			self::bump( self::key( 'fail_i', $ipHash ) );
		}
	}

	/** The hashed IP of this request, or ''. */
	public static function currentIpHash(): string {
		$ip = Config::clientIp();

		return $ip !== '' ? Config::ipHash( $ip ) : '';
	}

	private static function key( string $kind, string $value ): string {
		return 'ab_invite_' . $kind . '_' . substr( hash( 'sha256', $kind . '|' . $value ), 0, 32 );
	}

	private static function count( string $key ): int {
		return (int) get_transient( $key );
	}

	private static function bump( string $key ): void {
		set_transient( $key, self::count( $key ) + 1, HOUR_IN_SECONDS );
	}
}
