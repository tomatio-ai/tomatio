<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Sso;

/**
 * The daily check (#1296): someone disabled in the identity provider never
 * signs in again, so sign-in alone would never take their AI connections
 * away. Once a day, for everyone linked to the provider:
 *
 *  - with a refresh token (asked for at sign-in, "offline access"), use it.
 *    The provider refusing it (invalid_grant) means they were removed,
 *    disabled or signed out everywhere: offboard them. A new ID token (or
 *    userinfo) with groups re-applies the mapping, and no mapped group left
 *    offboards them. A provider that cannot be reached changes nothing.
 *  - without one (the provider gives none), and with "offboard after N
 *    days" set, offboard anyone not heard of for that long.
 *
 * One sso.daily_check audit line sums each run up; each offboarding has
 * its own lines (Offboard).
 *
 * Safety stop: when the provider refuses the refresh tokens of more than
 * half the people checked in one run (and at least HALT_MIN), the run
 * removes nobody. That is what a changed or broken client, or a provider
 * that expires refresh tokens early (Google in "Testing" mode), looks
 * like, not a mass departure. The Sign-in tab shows a warning (HEALTH)
 * after such a run, or after runs where the provider could not be asked.
 */
final class DailyCheck {

	public const HOOK = 'tomatio_sso_daily_check';

	/** User meta: when the daily check last looked at them (orders the batch). */
	public const META_RAN = 'ab_sso_check_ran';

	/** People checked per run, oldest check first. */
	private const BATCH = 500;

	/** Refusals in one run below which the safety stop never applies. */
	private const HALT_MIN = 5;

	/** Option: {bad_runs:int, last:string, at:int}, how recent runs went. */
	public const HEALTH = 'ab_sso_check_health';

	public static function register(): void {
		add_action( self::HOOK, static function (): void {
			self::run();
		} );
	}

	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::HOOK );
		}
	}

	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/** @return array<string, int> Counts: checked, kept, offboarded, unavailable, halted. */
	public static function run(): array {
		$counts = [ 'checked' => 0, 'kept' => 0, 'offboarded' => 0, 'unavailable' => 0, 'halted' => 0 ];
		if ( ! Settings::active() ) {
			return $counts;
		}
		$settings = Settings::get();
		$stale    = (int) $settings['stale_days'];
		$refused  = [];

		foreach ( self::linkedPeople() as $userId ) {
			++$counts['checked'];
			update_user_meta( $userId, self::META_RAN, time() );
			$result = self::checkOne( $userId, $stale, false );
			if ( $result === 'refused' ) {
				$refused[] = $userId;
				continue;
			}
			++$counts[ $result ];
		}

		if ( count( $refused ) >= self::HALT_MIN && count( $refused ) * 2 > $counts['checked'] ) {
			$counts['halted'] = count( $refused );
		} else {
			foreach ( $refused as $userId ) {
				Offboard::run( $userId, 'provider_refused' );
				++$counts['offboarded'];
			}
		}

		$bad = $counts['halted'] > 0 ? 'halted' : ( $counts['checked'] > 0 && $counts['unavailable'] === $counts['checked'] ? 'unavailable' : '' );
		self::recordHealth( $bad );

		\AgentBrain\Core\Hooks::action( 'audit', [
			'actor_id'    => 0,
			'event'       => 'sso.daily_check',
			'status'      => $bad === '' ? 'ok' : 'error',
			'object_type' => 'sso',
			'object_id'   => '',
			'meta'        => $counts,
		] );

		return $counts;
	}

	/** Remember whether this run worked; '' when it did. */
	private static function recordHealth( string $bad ): void {
		if ( $bad === '' ) {
			delete_option( self::HEALTH );

			return;
		}
		$health = get_option( self::HEALTH );
		$runs   = is_array( $health ) ? (int) ( $health['bad_runs'] ?? 0 ) : 0;
		update_option( self::HEALTH, [ 'bad_runs' => $runs + 1, 'last' => $bad, 'at' => time() ], false );
	}

	/**
	 * Why the Sign-in tab should warn: 'halted' after a run the safety
	 * stop held, 'unavailable' after two runs in a row that could not ask
	 * the provider; '' when all is well.
	 */
	public static function warning(): string {
		$health = get_option( self::HEALTH );
		if ( ! is_array( $health ) ) {
			return '';
		}
		$last = (string) ( $health['last'] ?? '' );
		if ( $last === 'halted' ) {
			return 'halted';
		}

		return $last === 'unavailable' && (int) ( $health['bad_runs'] ?? 0 ) >= 2 ? 'unavailable' : '';
	}

	/**
	 * One person: 'kept', 'offboarded' or 'unavailable'; 'refused' (not
	 * yet offboarded) when $offboardRefused is false and the provider
	 * refused their refresh token, so run() can apply the safety stop.
	 */
	public static function checkOne( int $userId, int $staleDays, bool $offboardRefused = true ): string {
		$refresh = Login::refreshToken( $userId );
		if ( $refresh === '' ) {
			$last = max( (int) get_user_meta( $userId, Login::META_SIGNED_IN, true ), (int) get_user_meta( $userId, Login::META_CHECKED, true ) );
			if ( $staleDays > 0 && $last > 0 && $last < time() - $staleDays * DAY_IN_SECONDS ) {
				Offboard::run( $userId, 'stale' );

				return 'offboarded';
			}

			return 'kept';
		}

		$answer = Provider::refresh( $refresh );
		if ( $answer['result'] === 'invalid' ) {
			if ( ! $offboardRefused ) {
				return 'refused';
			}
			Offboard::run( $userId, 'provider_refused' );

			return 'offboarded';
		}
		if ( $answer['result'] !== 'ok' ) {
			return 'unavailable';
		}

		$body = $answer['body'];
		if ( isset( $body['refresh_token'] ) && is_string( $body['refresh_token'] ) && $body['refresh_token'] !== '' ) {
			Login::storeRefresh( $userId, $body['refresh_token'] ); // Rotated.
		}

		$groups = self::groupsFromAnswer( $userId, $body );
		if ( $groups !== null ) {
			if ( ! empty( Settings::get()['require_group'] ) && Mapping::matches( $groups ) === [] ) {
				Offboard::run( $userId, 'not_in_group' );

				return 'offboarded';
			}
			Mapping::apply( $userId, $groups, false );
		}
		update_user_meta( $userId, Login::META_CHECKED, time() );

		return 'kept';
	}

	/**
	 * Groups from a refresh answer: its ID token (signature and issuer,
	 * audience and subject checked; no nonce on refresh), else userinfo.
	 * Null when neither says anything about groups, or the subject is not
	 * this person's.
	 *
	 * @param array<string, mixed> $body
	 * @return array<int, string>|null
	 */
	private static function groupsFromAnswer( int $userId, array $body ): ?array {
		$subject = (string) get_user_meta( $userId, Login::META_SUBJECT, true );
		$claim   = (string) Settings::get()['groups_claim'];
		$claims  = null;
		if ( isset( $body['id_token'] ) && is_string( $body['id_token'] ) ) {
			try {
				$claims = Provider::verifiedClaims( $body['id_token'] );
				$issuer = (string) Provider::discovery()['issuer'];
				Jwt::checkClaims( $claims, $issuer, (string) Settings::get()['client_id'], null, time() );
				if ( $issuer . '|' . (string) $claims['sub'] !== $subject ) {
					return null;
				}
			} catch ( SsoException $e ) {
				$claims = null;
			}
		}
		if ( ( $claims === null || ! array_key_exists( $claim, $claims ) ) && isset( $body['access_token'] ) && is_string( $body['access_token'] ) ) {
			$info = Provider::userinfo( $body['access_token'] );
			try {
				$issuer = (string) Provider::discovery()['issuer'];
			} catch ( SsoException $e ) {
				return null;
			}
			if ( is_array( $info ) && is_string( $info['sub'] ?? null ) && $issuer . '|' . $info['sub'] === $subject ) {
				$claims = $info;
			}
		}

		return is_array( $claims ) && array_key_exists( $claim, $claims ) ? Mapping::groupsFrom( $claims ) : null;
	}

	/**
	 * People to check: linked to the provider, not offboarded, not
	 * break-glass; least recently checked first, at most BATCH. Those left
	 * out are filtered in the query, so they never crowd a batch.
	 *
	 * @return array<int, int>
	 */
	private static function linkedPeople(): array {
		$ids = get_users( [
			// phpcs:ignore WordPress.DB.SlowDBQuery -- once a day.
			'meta_query' => [
				'relation' => 'AND',
				[ 'key' => Login::META_SUBJECT, 'compare' => 'EXISTS' ],
				[ 'key' => Offboard::META_AT, 'compare' => 'NOT EXISTS' ],
			],
			'exclude'    => Settings::breakGlass(),
			'fields'     => 'ID',
			'number'     => -1,
		] );
		$ids = array_map( 'intval', $ids );
		update_meta_cache( 'user', $ids );
		usort( $ids, static fn ( int $a, int $b ): int => (int) get_user_meta( $a, self::META_RAN, true ) <=> (int) get_user_meta( $b, self::META_RAN, true ) );

		return array_slice( $ids, 0, self::BATCH );
	}
}
