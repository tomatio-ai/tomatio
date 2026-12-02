<?php

declare(strict_types=1);

namespace AgentBrain\Modules\AskBrain;

/**
 * ART-26 (#166): daily cost caps for ask-the-brain calls, the CMP-5
 * Compression\SpendGuard pattern applied per day instead of per month.
 *
 * Two caps are enforced before every provider call, both projected with
 * THIS call's own estimate (never silently allows past the cap, L26):
 *
 * - per-artifact daily cap in USD of model tokens (post meta
 *   Mode::META_CAP, empty = DEFAULT_ARTIFACT_CAP_USD, 0 or less = unlimited);
 * - site-wide daily cap in USD (option OPT_SITE_CAP_USD);
 * - #1197: guests' daily cap in USD (option OPT_GUEST_CAP_USD), for
 *   questions about no artifact, inside the site cap.
 *
 * Accounting: checkAndReserve() adds the estimate to both current-day keys
 * and returns the reserved USD; after the call commit() reconciles the
 * reservation to the provider's reported usage. Day keys rotate with the
 * UTC date, so budgets renew automatically at midnight and a curator's cap
 * change takes effect on the very next call. evaluate()/estimateUsd() are
 * pure and WP-free so the cap math is unit-testable.
 */
final class Spend {

	public const REASON_ARTIFACT_CAP = 'ab_ask_artifact_cap_reached';
	public const REASON_SITE_CAP     = 'ab_ask_site_cap_reached';
	public const REASON_GUEST_CAP    = 'ab_ask_guest_cap_reached';

	public const OPT_SITE_CAP_USD   = 'ab_ask_site_daily_cap_usd';
	public const OPT_PRICE_PER_1K   = 'ab_ask_price_per_1k_usd';
	public const OPT_GUEST_CAP_USD  = 'ab_ask_guest_daily_cap_usd';

	public const DEFAULT_ARTIFACT_CAP_USD = 0.10;
	public const DEFAULT_SITE_CAP_USD     = 2.0;
	/** #1197: guests together may spend a quarter of the default site budget a day. */
	public const DEFAULT_GUEST_CAP_USD    = 0.5;
	public const DEFAULT_PRICE_PER_1K_USD = 0.002;

	private const PREFIX_ART  = 'ab_ask_spend_art_';
	private const PREFIX_SITE = 'ab_ask_spend_site_';
	private const PREFIX_GUEST = 'ab_ask_spend_guest_';

	/**
	 * Pure decision: a cap of 0 or less means "unlimited".
	 *
	 * @return true|string true when allowed, otherwise one of the REASON_* constants.
	 */
	public static function evaluate( float $artifactDayUsd, float $artifactCapUsd, float $siteDayUsd, float $siteCapUsd ): bool|string {
		if ( $artifactCapUsd > 0 && $artifactDayUsd >= $artifactCapUsd ) {
			return self::REASON_ARTIFACT_CAP;
		}

		if ( $siteCapUsd > 0 && $siteDayUsd >= $siteCapUsd ) {
			return self::REASON_SITE_CAP;
		}

		return true;
	}

	public static function estimateUsd( int $tokens, float $pricePer1k ): float {
		if ( $tokens <= 0 || $pricePer1k <= 0 ) {
			return 0.0;
		}

		return ( $tokens / 1000 ) * $pricePer1k;
	}

	/**
	 * Rough token estimate for when a provider reports no usage: 4
	 * characters per token, at least 1.
	 */
	public static function estimateTokens( string $text ): int {
		$chars = mb_strlen( $text );

		return max( 1, (int) ceil( $chars / 4 ) );
	}

	/**
	 * Whether the option-backed accounting can run in this environment (the
	 * unit bootstrap has no WordPress); callers treat a false the same as
	 * "unlimited" because there is nothing to persist against.
	 */
	public static function accountingAvailable(): bool {
		return function_exists( 'get_option' ) && function_exists( 'update_option' );
	}

	/**
	 * The per-artifact cap: post meta override, default when unset, 0 when
	 * the stored value is 0 or less (unlimited).
	 */
	public static function artifactCap( int $artifactId ): float {
		if ( ! function_exists( 'get_post_meta' ) ) {
			return 0.0;
		}

		$meta = get_post_meta( $artifactId, Mode::META_CAP, true );
		if ( $meta === '' || ! is_numeric( $meta ) ) {
			return self::DEFAULT_ARTIFACT_CAP_USD;
		}

		$value = (float) $meta;

		return $value <= 0 ? 0.0 : $value;
	}

	public static function siteCap(): float {
		if ( ! self::accountingAvailable() ) {
			return 0.0;
		}

		$value = (float) get_option( self::OPT_SITE_CAP_USD, self::DEFAULT_SITE_CAP_USD );

		return $value <= 0 ? 0.0 : $value;
	}

	public static function pricePer1k(): float {
		if ( ! self::accountingAvailable() ) {
			return self::DEFAULT_PRICE_PER_1K_USD;
		}

		$value = (float) get_option( self::OPT_PRICE_PER_1K, self::DEFAULT_PRICE_PER_1K_USD );

		return $value > 0 ? $value : self::DEFAULT_PRICE_PER_1K_USD;
	}

	/**
	 * WP-backed enforcement: reserves this call's own estimate against every
	 * cap that applies BEFORE the caller invokes the provider. Returns the
	 * reserved USD for commit(); a WP_Error means the caller must not call
	 * the provider.
	 *
	 * Each reservation is one conditional UPDATE (add the estimate only if
	 * the day's total stays under the cap), so calls that run at the same
	 * time can never take a day past its cap together. When a later cap
	 * refuses, the earlier reservations are given back.
	 *
	 * An $artifactId of 0 is a guest's question (#1197), which is about no
	 * artifact: it is reserved against the guests' own daily cap and the
	 * site cap, so guests can use at most their share of the site's budget
	 * and never all of it.
	 *
	 * @return array{reserved_usd:float}|true|\WP_Error true when the estimate is $0 (nothing to reserve).
	 */
	public static function checkAndReserve( int $artifactId, int $estimatedTokens, ?int $now = null ) {
		if ( ! self::accountingAvailable() ) {
			return true;
		}

		$reservedUsd = self::estimateUsd( $estimatedTokens, self::pricePer1k() );
		if ( $reservedUsd <= 0.0 ) {
			return true;
		}

		$taken = [];
		foreach ( self::capsFor( $artifactId, $now ) as [ $key, $cap, $reason ] ) {
			if ( ! self::reserve( $key, $reservedUsd, $cap ) ) {
				foreach ( $taken as $done ) {
					self::shift( $done, -$reservedUsd );
				}

				return new \WP_Error( $reason, 'Ask-the-brain call blocked: ' . $reason );
			}
			$taken[] = $key;
		}

		return [ 'reserved_usd' => $reservedUsd ];
	}

	/**
	 * Reconcile a reservation to the provider's reported usage: the day
	 * keys shift by (actual - reserved), never below 0. A provider that
	 * reports no usage leaves the (over-)estimate in place, erring toward
	 * the cap.
	 */
	public static function commit( int $artifactId, float $reservedUsd, int $actualTokens, ?int $now = null ): void {
		if ( $reservedUsd <= 0.0 || ! self::accountingAvailable() ) {
			return;
		}

		$delta = self::estimateUsd( $actualTokens, self::pricePer1k() ) - $reservedUsd;
		foreach ( self::capsFor( $artifactId, $now ) as [ $key ] ) {
			self::shift( $key, $delta );
		}
	}

	/** The guests' share of the site's daily budget, in USD (0 or less = no own cap). */
	public static function guestCap(): float {
		if ( ! self::accountingAvailable() ) {
			return 0.0;
		}

		$value = (float) get_option( self::OPT_GUEST_CAP_USD, self::DEFAULT_GUEST_CAP_USD );

		return $value <= 0 ? 0.0 : $value;
	}

	public static function guestDaySpend( ?int $now = null ): float {
		return self::fresh( self::guestDayKey( $now ) );
	}

	/**
	 * The day keys and caps a call counts against, in reservation order.
	 *
	 * @return array<int, array{0:string, 1:float, 2:string}>
	 */
	private static function capsFor( int $artifactId, ?int $now ): array {
		$caps = $artifactId > 0
			? [ [ self::artifactDayKey( $artifactId, $now ), self::artifactCap( $artifactId ), self::REASON_ARTIFACT_CAP ] ]
			: [ [ self::guestDayKey( $now ), self::guestCap(), self::REASON_GUEST_CAP ] ];
		$caps[] = [ self::siteDayKey( $now ), self::siteCap(), self::REASON_SITE_CAP ];

		return $caps;
	}

	/**
	 * Adds $usd to the day key only while the total stays under $cap (0 =
	 * unlimited), in one statement.
	 */
	private static function reserve( string $key, float $usd, float $cap ): bool {
		global $wpdb;

		self::ensureRow( $key );
		if ( $cap > 0 ) {
			$sql = $wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = option_value + %f WHERE option_name = %s AND option_value + %f < %f",
				$usd,
				$key,
				$usd,
				$cap
			);
		} else {
			$sql = $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = option_value + %f WHERE option_name = %s", $usd, $key );
		}
		$changed = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
		self::forgetCached( $key );

		return (int) $changed === 1;
	}

	/**
	 * Makes sure the day key's row exists, straight in the database: an
	 * option cache that still remembers a row gone from the table (a
	 * persistent cache, a rolled-back test) must not turn the UPDATE into
	 * a no-op.
	 */
	private static function ensureRow( string $key ): void {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '0', 'no')", $key ) );
	}

	/**
	 * The UPDATE bypassed the option caches; a day key written earlier with
	 * update_option() may also sit in alloptions, and one read before its
	 * row existed sits in notoptions.
	 */
	private static function forgetCached( string $key ): void {
		wp_cache_delete( $key, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		// A read before the row existed is remembered as "no such option".
		$missing = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $missing ) && isset( $missing[ $key ] ) ) {
			unset( $missing[ $key ] );
			wp_cache_set( 'notoptions', $missing, 'options' );
		}
	}

	/** Moves the day key by $delta USD, never below 0, in one statement. */
	private static function shift( string $key, float $delta ): void {
		global $wpdb;

		self::ensureRow( $key );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = GREATEST(0, option_value + %f) WHERE option_name = %s", $delta, $key ) );
		self::forgetCached( $key );
	}

	/**
	 * Current-day spend for tests/diagnostics.
	 */
	public static function artifactDaySpend( int $artifactId, ?int $now = null ): float {
		return self::fresh( self::artifactDayKey( $artifactId, $now ) );
	}

	public static function siteDaySpend( ?int $now = null ): float {
		return self::fresh( self::siteDayKey( $now ) );
	}

	/** A day key's value from the database, not the option cache. */
	private static function fresh( string $key ): float {
		self::forgetCached( $key );

		return (float) get_option( $key, 0.0 );
	}

	private static function artifactDayKey( int $artifactId, ?int $now = null ): string {
		return self::PREFIX_ART . $artifactId . '_' . gmdate( 'Ymd', $now ?? time() );
	}

	private static function siteDayKey( ?int $now = null ): string {
		return self::PREFIX_SITE . gmdate( 'Ymd', $now ?? time() );
	}

	private static function guestDayKey( ?int $now = null ): string {
		return self::PREFIX_GUEST . gmdate( 'Ymd', $now ?? time() );
	}
}
