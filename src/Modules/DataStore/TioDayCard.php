<?php

declare(strict_types=1);

namespace AgentBrain\Modules\DataStore;

use AgentBrain\Modules\Mcp\AbilityNames;
use AgentBrain\Modules\Mcp\McpApps;
use AgentBrain\Modules\Mcp\Module as McpModule;
use AgentBrain\Modules\Sharing\ShareAbilities;
use WP_Error;

/**
 * The TíoDay card in the chat (#1317, B61, step 1: read only).
 *
 * Two abilities. tioday-card-get answers a short summary of the person's
 * TíoDay (what needs them now, in flight, done and decided today, the
 * last day's comments), small enough for any chat app. Its tool points at
 * the card page (McpApps::toolMeta()), so an app that supports MCP Apps
 * (Claude, ChatGPT) draws the card from that answer; any other app shows
 * the answer as text. tioday-card-page is the page itself, a resource.
 *
 * tioday-get stays the full read: its answer can run to well over a
 * hundred thousand characters, past what a chat app hands a card.
 */
final class TioDayCard {

	/** The page's address. A changed page gets a new version: ChatGPT keeps pages by address. */
	public const URI = 'ui://tomatio/tioday-card-v1.html';

	/** The page's file in McpApps::pagesDir(). */
	public const FILE = 'tioday-card.html';

	/** How many items of each list the card shows. */
	private const SHOW = 6;

	/** Comments from the last this many hours. */
	private const COMMENT_HOURS = 24;

	/** Longest title or comment the card carries. */
	private const MAX_CHARS = 160;

	public static function register(): void {
		$item = [
			'type'       => 'object',
			'properties' => [
				'id'    => [ 'type' => 'string' ],
				'title' => [ 'type' => 'string' ],
			],
		];

		ShareAbilities::registerOnce(
			AbilityNames::TIODAY_CARD,
			[
				'label'               => __( 'Show my TíoDay as a card', 'tomatio' ),
				'description'         => __( 'Show the person their TíoDay as a card: what needs them now, what is in flight, what got done and decided today, and the last day\'s comments, with a link to the full page. Call it when they ask to see their day, their TíoDay or what needs them. In an app that draws cards they see the card itself: say in one line that it is shown and do not repeat it. In one that does not, sum it up in a few lines. For the full lists, an item by its ID, or another day, use tioday-get.', 'tomatio' ),
				'category'            => McpModule::CATEGORY,
				'input_schema'        => [
					'type'       => 'object',
					'properties' => [
						'artifact_id' => [ 'type' => 'integer', 'description' => 'The TíoDay to show; default the person\'s own.' ],
					],
				],
				'output_schema'       => [
					'type'       => 'object',
					'properties' => [
						'artifact_id' => [ 'type' => 'integer' ],
						'url'         => [ 'type' => 'string' ],
						'owner'       => [ 'type' => 'string' ],
						'date'        => [ 'type' => 'string' ],
						'now'         => [ 'type' => 'array', 'items' => $item, 'description' => 'Open tasks in the "now" group, first ones only.' ],
						'inflight'    => [ 'type' => 'array', 'items' => $item ],
						'done'        => [ 'type' => 'array', 'items' => $item ],
						'decisions'   => [ 'type' => 'array', 'items' => $item ],
						'comments'    => [ 'type' => 'array', 'description' => 'The last day\'s comments: {on, by, text, at}.' ],
						'counts'      => [ 'type' => 'object', 'description' => 'How many there are in all: open tasks, now, inflight, done, decisions, comments.' ],
						'release'     => [ 'type' => [ 'object', 'null' ], 'description' => 'The release being worked towards: {version, title}.' ],
					],
					'required'   => [ 'artifact_id', 'url', 'now', 'inflight', 'done', 'decisions', 'comments', 'counts' ],
				],
				// The owner and the TíoDay's keepers only: an agent that only
				// has tasks assigned reads them with tioday-get.
				'permission_callback' => static fn ( $input ) => TioDay::check( $input, false ),
				'execute_callback'    => [ self::class, 'summary' ],
				'meta'                => [
					'mcp' => [
						'_meta' => McpApps::toolMetaWithStatus( self::URI, __( 'Opening your TíoDay', 'tomatio' ), __( 'TíoDay shown', 'tomatio' ) ),
					],
				],
			]
		);

		ShareAbilities::registerOnce(
			AbilityNames::TIODAY_CARD_PAGE,
			[
				'label'               => __( 'TíoDay card', 'tomatio' ),
				'description'         => __( 'The page of the TíoDay card, drawn by apps that support MCP Apps. It holds no data: the card draws what tioday-card-get answers.', 'tomatio' ),
				'category'            => McpModule::CATEGORY,
				'permission_callback' => [ self::class, 'canSeePage' ],
				'execute_callback'    => static fn () => McpApps::pageContents( self::URI, McpApps::pagesDir() . '/' . self::FILE ),
				'meta'                => [
					'mcp' => McpApps::pageAbilityMeta( self::URI ),
				],
			]
		);
	}

	/** The page is the same for everyone and holds no data: anyone who may use MCP. */
	public static function canSeePage(): bool {
		$userId = (int) get_current_user_id();

		return $userId > 0 && user_can( $userId, \AgentBrain\Modules\Identity\Capabilities::CAP_USE_MCP );
	}

	/**
	 * What the card draws.
	 *
	 * @param mixed $input
	 * @return array<string, mixed>|WP_Error
	 */
	public static function summary( $input = null ) {
		$input  = is_array( $input ) ? $input : [];
		$target = TioDay::resolve( (int) ( $input['artifact_id'] ?? 0 ), true );
		if ( $target instanceof WP_Error ) {
			return $target;
		}

		$day = TioDay::read( $target['id'], $target['owner'], null, gmdate( 'c', time() - self::COMMENT_HOURS * HOUR_IN_SECONDS ) );
		if ( $day instanceof WP_Error ) {
			return $day;
		}

		$now      = array_values( array_filter( $day['tasks'], static fn ( array $t ): bool => ( $t['group'] ?? 'now' ) === 'now' ) );
		$comments = array_reverse( $day['comments'] );
		$current  = is_array( $day['release']['current'] ?? null ) ? $day['release']['current'] : null;

		return [
			'artifact_id' => $day['artifact_id'],
			'url'         => $day['url'],
			'owner'       => $day['owner'],
			'date'        => $day['date'],
			'now'         => self::items( $now ),
			'inflight'    => self::items( $day['inflight'] ),
			'done'        => self::items( array_reverse( $day['done'] ) ),
			'decisions'   => self::items( array_reverse( $day['decisions'] ) ),
			'comments'    => array_map(
				static fn ( array $c ): array => [
					'on'   => (string) ( $c['on'] ?? '' ),
					'by'   => (string) ( $c['by'] ?? '' ),
					'text' => self::clip( (string) ( $c['text'] ?? '' ) ),
					'at'   => (string) ( $c['at'] ?? '' ),
				],
				array_slice( $comments, 0, self::SHOW )
			),
			'counts'      => [
				'tasks'     => count( $day['tasks'] ),
				'now'       => count( $now ),
				'inflight'  => count( $day['inflight'] ),
				'done'      => count( $day['done'] ),
				'decisions' => count( $day['decisions'] ),
				'comments'  => count( $comments ),
			],
			'release'     => $current !== null ? [
				'version' => (string) ( $current['version'] ?? $current['key'] ?? '' ),
				'title'   => self::clip( (string) ( $current['title'] ?? '' ) ),
			] : null,
		];
	}

	/**
	 * The first SHOW items, as {id, title}.
	 *
	 * @param array<int, array<string, mixed>> $items
	 * @return array<int, array{id: string, title: string}>
	 */
	private static function items( array $items ): array {
		return array_map(
			static fn ( array $i ): array => [
				'id'    => is_string( $i['id'] ?? null ) ? $i['id'] : '',
				'title' => self::clip( (string) ( $i['title'] ?? $i['key'] ?? '' ) ),
			],
			array_slice( $items, 0, self::SHOW )
		);
	}

	private static function clip( string $text ): string {
		$text = trim( preg_replace( '/\s+/u', ' ', $text ) ?? $text );

		return mb_strlen( $text ) > self::MAX_CHARS ? rtrim( mb_substr( $text, 0, self::MAX_CHARS - 1 ) ) . '…' : $text;
	}
}
