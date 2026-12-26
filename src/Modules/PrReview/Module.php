<?php

declare(strict_types=1);

namespace AgentBrain\Modules\PrReview;

use AgentBrain\Core\ModuleInterface;

/**
 * #1295: several agents review one pull request with shared brain context.
 *
 * - Brief: one context pack per pull request (the tracker's pull request,
 *   files and linked issues, plus the memories, decisions, conventions and
 *   findings the caller may read).
 * - Findings: what reviewers found, keyed to the pull request; the same
 *   finding from a second reviewer merges and raises its agreement.
 * - Abilities: tomatio-pr-brief-get, tomatio-pr-finding-add and
 *   tomatio-pr-finding-list, listed once an issue tracker is connected.
 */
class Module implements ModuleInterface {

	public const FORGET_STORE = 'pr_findings';

	public function id(): string {
		return 'pr-review';
	}

	public function register(): void {
		add_action( 'wp_abilities_api_init', [ Abilities::class, 'register' ] );
		add_filter( 'tomatio/forget_collect', [ self::class, 'forgetCollect' ], 10, 2 );
		add_action( 'tomatio/forget_delete', [ self::class, 'forgetDelete' ], 10, 2 );
	}

	/**
	 * @return array<int, callable|string>
	 */
	public function migrations(): array {
		return [
			1 => static function (): void {
				global $wpdb;

				if ( ! function_exists( 'dbDelta' ) ) {
					require_once ABSPATH . 'wp-admin/includes/upgrade.php';
				}
				foreach ( Findings::schema( $wpdb->get_charset_collate() ) as $sql ) {
					dbDelta( $sql );
				}
			},
		];
	}

	public function activate(): void {
	}

	public function deactivate(): void {
	}

	/**
	 * tomatio/forget_collect: findings whose claim or file names the subject.
	 *
	 * @param mixed $collected
	 * @return mixed
	 */
	public static function forgetCollect( $collected, string $subject ) {
		if ( ! is_array( $collected ) ) {
			return $collected;
		}
		foreach ( Findings::mentioning( $subject ) as $id ) {
			$collected[] = [ 'store' => self::FORGET_STORE, 'id' => $id ];
		}

		return $collected;
	}

	/**
	 * tomatio/forget_delete
	 *
	 * @param mixed $ids
	 */
	public static function forgetDelete( string $store, $ids ): void {
		if ( $store === self::FORGET_STORE && is_array( $ids ) ) {
			Findings::delete( array_map( 'intval', $ids ) );
		}
	}
}
