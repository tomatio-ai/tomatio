<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Mcp;

use AgentBrain\Core\WriteLimiter;
use AgentBrain\Modules\Identity\Capabilities;
use AgentBrain\Modules\Memory\MemoryEdit;
use WP_Error;

/**
 * #1421 (B333): memory-update and memory-delete. Listed for every connection
 * that may use MCP, like memory-write; MemoryEdit decides per memory.
 */
final class MemoryEditAbilities {

	public static function register(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		$who = __( 'Allowed on a memory in a scope you read for: the agent that wrote it, the person who wrote it through that agent, the person who issued that agent, and curators and managers (the person behind a role-switching connection counts). Other agents are refused: write a new memory that corrects it instead. Only active notes change here: a held memory waits for review, a rolled-up one is history, and a voice profile has its own tools. The audit log records who changed what (identifiers, never the content).', 'tomatio' );

		AbilityNames::registerOnce(
			AbilityNames::MEMORY_UPDATE,
			[
				'label'               => __( 'Fix a memory', 'tomatio' ),
				'description'         => __( 'Fix a wrong or stale memory in place, instead of writing a second one beside it: give memory_id (from memory-search or memory-get) and any of content, search_keys and importance (0-100). The previous version is kept as a deleted row (previous_version_id) that no read returns. reason is a short note for the audit log. Fix a memory only when the person says it is wrong or you know it is out of date.', 'tomatio' ) . ' ' . $who,
				'category'            => Module::CATEGORY,
				'input_schema'        => [
					'type'       => 'object',
					'properties' => [
						'memory_id'   => [ 'type' => 'integer', 'minimum' => 1 ],
						'content'     => [ 'type' => 'string' ],
						'search_keys' => [ 'type' => 'string' ],
						'importance'  => [ 'type' => 'integer', 'minimum' => 0, 'maximum' => 100 ],
						'reason'      => [ 'type' => 'string', 'maxLength' => 200 ],
					],
					'required'   => [ 'memory_id' ],
				],
				'output_schema'       => [
					'type'       => 'object',
					'properties' => [
						'memory_id'           => [ 'type' => 'integer' ],
						'status'              => [ 'type' => 'string' ],
						'scope_id'            => [ 'type' => 'integer' ],
						'importance'          => [ 'type' => 'integer' ],
						'search_keys'         => [ 'type' => [ 'string', 'null' ] ],
						'changed'             => [ 'type' => 'array', 'items' => [ 'type' => 'string' ] ],
						'previous_version_id' => [ 'type' => [ 'integer', 'null' ] ],
						'message'             => [ 'type' => 'string' ],
					],
					'required'   => [ 'memory_id', 'status', 'changed' ],
				],
				'permission_callback' => static fn (): bool => self::canUseMcp(),
				'execute_callback'    => static function ( $input ) {
					$input   = is_array( $input ) ? $input : [];
					$changes = array_intersect_key( $input, array_flip( [ 'content', 'search_keys', 'importance' ] ) );

					return self::limited( static fn () => MemoryEdit::update( (int) get_current_user_id(), (int) ( $input['memory_id'] ?? 0 ), $changes, is_string( $input['reason'] ?? null ) ? trim( $input['reason'] ) : '' ) );
				},
			]
		);

		AbilityNames::registerOnce(
			AbilityNames::MEMORY_DELETE,
			[
				'label'               => __( 'Delete a memory', 'tomatio' ),
				'description'         => __( 'Delete a wrong or unwanted memory: give memory_id. It stops showing in every read and search; the row is kept as deleted. To correct a memory rather than remove it, use memory-update. reason is a short note for the audit log. Delete only on the person\'s request or when the memory is plainly wrong.', 'tomatio' ) . ' ' . $who,
				'category'            => Module::CATEGORY,
				'input_schema'        => [
					'type'       => 'object',
					'properties' => [
						'memory_id' => [ 'type' => 'integer', 'minimum' => 1 ],
						'reason'    => [ 'type' => 'string', 'maxLength' => 200 ],
					],
					'required'   => [ 'memory_id' ],
				],
				'output_schema'       => [
					'type'       => 'object',
					'properties' => [
						'memory_id' => [ 'type' => 'integer' ],
						'status'    => [ 'type' => 'string' ],
						'scope_id'  => [ 'type' => 'integer' ],
						'message'   => [ 'type' => 'string' ],
					],
					'required'   => [ 'memory_id', 'status' ],
				],
				'permission_callback' => static fn (): bool => self::canUseMcp(),
				'execute_callback'    => static function ( $input ) {
					$input = is_array( $input ) ? $input : [];

					return self::limited( static fn () => MemoryEdit::delete( (int) get_current_user_id(), (int) ( $input['memory_id'] ?? 0 ), is_string( $input['reason'] ?? null ) ? trim( $input['reason'] ) : '' ) );
				},
			]
		);
	}

	private static function canUseMcp(): bool {
		$actorId = (int) get_current_user_id();

		return $actorId > 0 && user_can( $actorId, Capabilities::CAP_USE_MCP );
	}

	/**
	 * @param callable(): mixed $fn
	 * @return mixed
	 */
	private static function limited( callable $fn ) {
		$limiter  = new WriteLimiter();
		$acquired = $limiter->acquire();
		if ( $acquired instanceof WP_Error ) {
			return $acquired;
		}

		try {
			return $fn();
		} finally {
			$limiter->release();
		}
	}
}
