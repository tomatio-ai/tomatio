<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Sharing;

use AgentBrain\Modules\Mcp\AbilityNames;
use AgentBrain\Modules\Mcp\Module as McpModule;
use WP_Error;

/**
 * #1415 (B334): outside-sources-get / -set, the brain's outside sources
 * (OutsideSources) over MCP. Anyone who may manage share links reads them;
 * only a curator or a manager (or the person behind a role-switching
 * connection) changes them, and a change that allows more needs the
 * person's yes: a confirm token, as artifact-settings-set.
 */
final class OutsideSourcesAbilities {

	private const CONFIRM_PREFIX = 'ab_outside_confirm_';
	private const CONFIRM_TTL    = 600;

	public static function register(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		$entry = [
			'type'       => 'object',
			'properties' => [
				'host'  => [ 'type' => 'string' ],
				'kinds' => [ 'type' => 'array', 'items' => [ 'type' => 'string', 'enum' => OutsideSources::KINDS ] ],
			],
		];

		AbilityNames::registerOnce(
			AbilityNames::OUTSIDE_SOURCES_GET,
			[
				'label'               => __( 'Read the brain\'s outside sources', 'tomatio' ),
				'description'         => __( 'The outside https hosts share pages may load from (HTML pages and documents, on share links, public pages and the members address), each with what it may serve: script, style, font, connect (the page\'s own requests, such as analytics) or img. Also the presets (plausible, google-fonts) and whether you may change the list (curators and managers, with outside-sources-set).', 'tomatio' ),
				'category'            => McpModule::CATEGORY,
				'input_schema'        => [ 'type' => 'object', 'properties' => (object) [] ],
				'output_schema'       => [
					'type'       => 'object',
					'properties' => [
						'sources'    => [ 'type' => 'array', 'items' => $entry ],
						'presets'    => [ 'type' => 'object' ],
						'can_change' => [ 'type' => 'boolean' ],
					],
					'required'   => [ 'sources', 'presets', 'can_change' ],
				],
				'permission_callback' => static fn (): bool => self::canRead(),
				'execute_callback'    => static fn (): array => [
					'sources'    => OutsideSources::all(),
					'presets'    => OutsideSources::PRESETS,
					'can_change' => OutsideSources::canChange( ArtifactSettings::decider() ),
				],
			]
		);

		AbilityNames::registerOnce(
			AbilityNames::OUTSIDE_SOURCES_SET,
			[
				'label'               => __( 'Change the brain\'s outside sources', 'tomatio' ),
				'description'         => sprintf(
					/* translators: %d: the most hosts allowed */
					__( 'Change the outside hosts share pages may load from (see outside-sources-get). Give add (entries {host, kinds}), presets (plausible: plausible.io for script and connect; google-fonts: fonts.googleapis.com for style, fonts.gstatic.com for font), remove (host names), or sources (the whole new list). A host is an https host name, a wildcard only as a leading *.; kinds are script, style, font, connect and img; at most %d hosts. For curators and managers only: an agent asks its person. dry_run=true returns the change without saving. A change that allows more is never saved at once: the call returns needs_confirmation, the widening and a confirm_token valid for 10 minutes; show the person what it allows (scripts from a listed host run inside every share page that has scripts), and only on their explicit yes call again with the same input plus confirm_token. Change the list only on the person\'s explicit request in this chat.', 'tomatio' ),
					OutsideSources::MAX_HOSTS
				),
				'category'            => McpModule::CATEGORY,
				'input_schema'        => [
					'type'       => 'object',
					'properties' => [
						'add'           => [ 'type' => 'array', 'items' => $entry ],
						'presets'       => [ 'type' => 'array', 'items' => [ 'type' => 'string', 'enum' => array_keys( OutsideSources::PRESETS ) ] ],
						'remove'        => [ 'type' => 'array', 'items' => [ 'type' => 'string' ] ],
						'sources'       => [ 'type' => 'array', 'items' => $entry, 'description' => 'The whole new list, in place of add, presets and remove.' ],
						'dry_run'       => [ 'type' => 'boolean' ],
						'confirm_token' => [ 'type' => 'string' ],
					],
				],
				'output_schema'       => [
					'type'       => 'object',
					'properties' => [
						'sources'            => [ 'type' => 'array' ],
						'before'             => [ 'type' => 'array' ],
						'widening'           => [ 'type' => 'array' ],
						'changed'            => [ 'type' => 'boolean' ],
						'dry_run'            => [ 'type' => 'boolean' ],
						'needs_confirmation' => [ 'type' => 'boolean' ],
						'confirm_token'      => [ 'type' => 'string' ],
						'expires_in'         => [ 'type' => 'integer' ],
					],
					'required'   => [ 'sources', 'before', 'widening', 'changed', 'dry_run', 'needs_confirmation' ],
				],
				'permission_callback' => static fn (): bool => self::canRead(),
				'execute_callback'    => static fn ( $input ) => self::set( is_array( $input ) ? $input : [] ),
			]
		);
	}

	private static function canRead(): bool {
		if ( ! ShareAbilities::canUseMcp() ) {
			return false;
		}

		foreach ( array_unique( [ ShareAbilities::actorId(), ArtifactSettings::decider() ] ) as $userId ) {
			if ( ShareLinks::canManageAny( $userId ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The list $input asks for, from the saved one.
	 *
	 * @param array<string, mixed> $input
	 * @param array<int, array{host: string, kinds: array<int, string>}> $before
	 * @return array<int, array{host: string, kinds: array<int, string>}>|WP_Error
	 */
	public static function wanted( array $input, array $before ) {
		$invalid = [];
		if ( isset( $input['sources'] ) ) {
			$parsed = OutsideSources::parse( is_array( $input['sources'] ) ? $input['sources'] : [] );
			$list   = $parsed['sources'];
			$invalid = $parsed['invalid'];
		} else {
			$remove = array_map( static fn ( $h ): string => strtolower( preg_replace( '#^https://|/$#', '', trim( (string) $h ) ) ?? '' ), is_array( $input['remove'] ?? null ) ? $input['remove'] : [] );
			$kept   = array_values( array_filter( $before, static fn ( array $s ): bool => ! in_array( $s['host'], $remove, true ) ) );

			$presets = OutsideSources::presets( is_array( $input['presets'] ?? null ) ? $input['presets'] : [] );
			if ( $presets['unknown'] !== [] ) {
				/* translators: %s: preset names */
				return new WP_Error( 'ab_outside_sources_invalid', sprintf( __( 'Unknown presets: %s. Use plausible or google-fonts.', 'tomatio' ), implode( ', ', $presets['unknown'] ) ), [ 'status' => 422 ] );
			}

			$added   = OutsideSources::parse( is_array( $input['add'] ?? null ) ? $input['add'] : [] );
			$invalid = $added['invalid'];
			$list    = OutsideSources::parse( array_merge( $kept, $presets['sources'], $added['sources'] ) )['sources'];
		}

		if ( $invalid !== [] ) {
			/* translators: %s: the entries refused */
			return new WP_Error( 'ab_outside_sources_invalid', sprintf( __( 'These entries are not valid: %s. Give an https host name (a wildcard only as a leading *.) and at least one of script, style, font, connect, img. Nothing was changed.', 'tomatio' ), implode( ', ', $invalid ) ), [ 'status' => 422 ] );
		}
		if ( count( $list ) > OutsideSources::MAX_HOSTS ) {
			/* translators: %d: the most hosts allowed */
			return new WP_Error( 'ab_outside_sources_too_many', sprintf( __( 'List at most %d outside hosts.', 'tomatio' ), OutsideSources::MAX_HOSTS ), [ 'status' => 422 ] );
		}

		return $list;
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>|WP_Error
	 */
	public static function set( array $input ) {
		$decider = ArtifactSettings::decider();
		if ( ! OutsideSources::canChange( $decider ) ) {
			return new WP_Error( 'ab_outside_sources_forbidden', __( 'Only a curator or a manager changes the outside sources. Ask your person to make the change, on Settings > Sharing or through a connection where they act. Nothing was changed.', 'tomatio' ), [ 'status' => 403 ] );
		}

		$before = OutsideSources::all();
		$after  = self::wanted( $input, $before );
		if ( $after instanceof WP_Error ) {
			return $after;
		}

		$widening = OutsideSources::widening( $before, $after );
		$out      = [
			'sources'            => $after,
			'before'             => $before,
			'widening'           => $widening,
			'changed'            => $after !== $before,
			'dry_run'            => ! empty( $input['dry_run'] ),
			'needs_confirmation' => false,
		];
		if ( $out['dry_run'] || ! $out['changed'] ) {
			return $out;
		}

		if ( $widening !== [] ) {
			$digest  = hash( 'sha256', $decider . '|' . (string) wp_json_encode( $before ) . '|' . (string) wp_json_encode( $after ) );
			$confirm = isset( $input['confirm_token'] ) && is_string( $input['confirm_token'] ) ? trim( $input['confirm_token'] ) : '';
			if ( $confirm === '' ) {
				$token = wp_generate_password( 32, false );
				set_transient( self::CONFIRM_PREFIX . hash( 'sha256', $token ), $digest, self::CONFIRM_TTL );

				return [ 'needs_confirmation' => true, 'confirm_token' => $token, 'expires_in' => self::CONFIRM_TTL ] + $out;
			}

			$slot  = self::CONFIRM_PREFIX . hash( 'sha256', $confirm );
			$saved = get_transient( $slot );
			delete_transient( $slot );
			if ( ! is_string( $saved ) || ! hash_equals( $saved, $digest ) ) {
				return new WP_Error( 'ab_outside_sources_confirm_invalid', __( 'That confirm token does not match this change, or it expired or was used. Make the same call again without confirm_token to get a new one. Nothing was changed.', 'tomatio' ), [ 'status' => 400 ] );
			}
		}

		$saved = OutsideSources::save( $after, ShareAbilities::actorId() );

		return $saved instanceof WP_Error ? $saved : $out;
	}
}
