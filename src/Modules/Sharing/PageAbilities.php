<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Sharing;

use AgentBrain\Modules\Mcp\AbilityNames;
use AgentBrain\Modules\Mcp\Module as McpModule;

/**
 * #1413 (B335): MCP abilities for promoted pages: artifact-page-publish,
 * -update and -unpublish. Same authority as share links: the artifact's
 * lead, a curator, or an ab_manage person. An agent's promotion waits for
 * a curator, as a named link does.
 */
final class PageAbilities {

	public static function register(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		$pageOutput = [
			'type'       => 'object',
			'properties' => [
				'artifact_id'      => [ 'type' => 'integer' ],
				'slug'             => [ 'type' => 'string' ],
				'url'              => [ 'type' => 'string' ],
				'link_id'          => [ 'type' => 'integer' ],
				'pending_approval' => [ 'type' => 'boolean' ],
				'redirects_from'   => [ 'type' => [ 'string', 'null' ] ],
				'approve_at'       => [ 'type' => 'string' ],
				'next'             => [ 'type' => 'string' ],
			],
			'required'   => [ 'artifact_id', 'slug', 'url', 'pending_approval' ],
		];

		AbilityNames::registerOnce(
			AbilityNames::ARTIFACT_PAGE_PUBLISH,
			[
				'label'               => __( 'Promote an artifact to a page', 'tomatio' ),
				'description'         => __( 'Promote an artifact to a permanent public page on this site at /{slug}, for example https://brain.example.com/objective-vs-intention. The page never expires, needs no sign-in or token, may be indexed by search engines (canonical address, sitemap entry), and is shown the same sandboxed way as a share page, always the current approved version. Use it for finished pieces meant for the public; share links stay for drafts and sharing. slug: 3 to 64 lowercase letters, digits and hyphens, not used by another page, post or share link on this site and not reserved. The artifact\'s share link /share/{slug} then redirects to the page. An AI acting for a person has that person\'s rights, so the page opens at once when they could open it themselves. Made by an agent with no person behind it, or on a connection the person limited, the page waits for a curator (pending_approval); approve_at and next then say where, and artifact-share-approve makes it live. On an artifact locked as "Review required" the page always waits for a person, whoever the AI acts for. Turning sharing off, unpublishing or trashing the artifact takes the page down too. Authority: the artifact\'s lead, a curator, or a manager.', 'tomatio' ),
				'category'            => McpModule::CATEGORY,
				'input_schema'        => [
					'type'       => 'object',
					'properties' => [
						'artifact_id' => [ 'type' => 'integer', 'minimum' => 1 ],
						'slug'        => [ 'type' => 'string', 'description' => 'The page address below the site, such as objective-vs-intention.' ],
					],
					'required'   => [ 'artifact_id', 'slug' ],
				],
				'output_schema'       => $pageOutput,
				'permission_callback' => static fn ( $input ): bool => ShareAbilities::can( $input ),
				'execute_callback'    => static function ( $input ) {
					$input = is_array( $input ) ? $input : [];

					return ShareAbilities::withLimiter(
						static fn () => PromotedPages::publish( (int) ( $input['artifact_id'] ?? 0 ), ShareAbilities::actorId(), (string) ( $input['slug'] ?? '' ) )
					);
				},
			]
		);

		AbilityNames::registerOnce(
			AbilityNames::ARTIFACT_PAGE_UPDATE,
			[
				'label'               => __( 'Change the address of a promoted page', 'tomatio' ),
				'description'         => __( 'Move an artifact\'s promoted page to a new /{slug}. The old address redirects (301) to the new one for 30 days and no other page can take it in that time. Same slug rules as artifact-page-publish. A change by an agent with no person behind it, or on a limited connection, waits for a curator again. Authority: the artifact\'s lead, a curator, or a manager.', 'tomatio' ),
				'category'            => McpModule::CATEGORY,
				'input_schema'        => [
					'type'       => 'object',
					'properties' => [
						'artifact_id' => [ 'type' => 'integer', 'minimum' => 1 ],
						'slug'        => [ 'type' => 'string', 'description' => 'The new page address.' ],
					],
					'required'   => [ 'artifact_id', 'slug' ],
				],
				'output_schema'       => $pageOutput,
				'permission_callback' => static fn ( $input ): bool => ShareAbilities::can( $input ),
				'execute_callback'    => static function ( $input ) {
					$input = is_array( $input ) ? $input : [];

					return ShareAbilities::withLimiter(
						static fn () => PromotedPages::update( (int) ( $input['artifact_id'] ?? 0 ), ShareAbilities::actorId(), (string) ( $input['slug'] ?? '' ) )
					);
				},
			]
		);

		AbilityNames::registerOnce(
			AbilityNames::ARTIFACT_PAGE_UNPUBLISH,
			[
				'label'               => __( 'Take a promoted page down', 'tomatio' ),
				'description'         => __( 'Take an artifact\'s promoted page down. For 30 days its address answers 410 Gone, or redirects (301) to redirect_to (a full https address) when given, and no other page can take it. The page\'s share link is turned off too, unless keep_link is true: then the artifact stays shared at /share/{slug} and the old address redirects there unless redirect_to says otherwise. Authority: the artifact\'s lead, a curator, or a manager.', 'tomatio' ),
				'category'            => McpModule::CATEGORY,
				'input_schema'        => [
					'type'       => 'object',
					'properties' => [
						'artifact_id' => [ 'type' => 'integer', 'minimum' => 1 ],
						'redirect_to' => [ 'type' => 'string', 'description' => 'Optional https address the old page address redirects to for 30 days.' ],
						'keep_link'   => [ 'type' => 'boolean', 'default' => false, 'description' => 'Keep the share link /share/{slug} working.' ],
					],
					'required'   => [ 'artifact_id' ],
				],
				'output_schema'       => [
					'type'       => 'object',
					'properties' => [
						'artifact_id' => [ 'type' => 'integer' ],
						'slug'        => [ 'type' => 'string' ],
						'answers'     => [ 'type' => 'string', 'enum' => [ 'gone', 'redirect' ] ],
						'redirect_to' => [ 'type' => [ 'string', 'null' ] ],
						'until'       => [ 'type' => 'string' ],
						'link_kept'   => [ 'type' => 'boolean' ],
					],
					'required'   => [ 'artifact_id', 'slug', 'answers' ],
				],
				'permission_callback' => static fn ( $input ): bool => ShareAbilities::can( $input ),
				'execute_callback'    => static function ( $input ) {
					$input = is_array( $input ) ? $input : [];

					return ShareAbilities::withLimiter(
						static fn () => PromotedPages::unpublish( (int) ( $input['artifact_id'] ?? 0 ), ShareAbilities::actorId(), (string) ( $input['redirect_to'] ?? '' ), ! empty( $input['keep_link'] ) )
					);
				},
			]
		);
	}
}
