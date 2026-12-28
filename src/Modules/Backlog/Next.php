<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Backlog;

use AgentBrain\Modules\AgentId\TaskTakers;
use AgentBrain\Modules\DataStore\StoreData;
use AgentBrain\Modules\DataStore\TioDay;
use AgentBrain\Modules\DataStore\TioDayAssignee;
use AgentBrain\Modules\Mcp\AbilityNames;
use AgentBrain\Modules\Mcp\Module as McpModule;
use AgentBrain\Modules\Sharing\ShareAbilities;
use WP_Error;

/**
 * #1319 (B55, vision task A2): "continue work on this project" works in
 * any AI. tomatio-project-next-get (the board's "project-next"; named by
 * the tool naming rule, #1167) tells a fresh session, in this order:
 *
 *  1. what is waiting for it (WaitingList, the count and the first rows);
 *  2. the work it already has: the open items it owns on the board;
 *  3. the next item that fits it: the highest ready item nobody owns that
 *     an AI can do now, by the board's own pickup order (#1078: urgent,
 *     then priority, then rank), the current ones (Now, or the next
 *     release) before the rest;
 *  4. what it must ask a person first: the items ranked above that one
 *     that need a person's go, and the decisions the item's estimate
 *     counts for a person.
 *
 * With take: true the next item is assigned to the calling agent with
 * compare-and-set on the version it was read at (Change::write), so two
 * agents asking at the same moment never take the same one: whoever writes
 * second gets a conflict and is given the item after it.
 *
 * An item fits when it is ready (accepted and ranked), has no owner, no
 * person marked it done or not needed, and its who_can is ai or unset.
 * who_can go items are offered once a person said go: named with `item`
 * by a connection that has a person behind it. who_can human items are
 * never offered.
 */
final class Next {

	/** Candidates tried before a take gives up: each lost to another agent. */
	private const TRIES = 5;

	/** Rows of each short list in the answer. */
	private const ROWS = 5;

	/** Characters of an item's detail the answer carries. */
	private const DETAIL = 600;

	public static function register(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		ShareAbilities::registerOnce(
			AbilityNames::PROJECT_NEXT,
			[
				'label'               => __( 'Get the next backlog item to work on', 'tomatio' ),
				'description'         => __( 'Continue work on the project: what waits for you (waiting), the open items you already own (mine: finish those first), then the next item that fits you (next: the highest ready item nobody owns that an AI can do now), and what to ask a person first (ask_first, needs_go). Pass take: true to take next for yourself: it is assigned to you so no other agent gets it, and if another agent took it at the same moment you get the one after it. item takes a named item instead. session is a short label for this conversation, kept on the item (taken_by), so sessions that share an agent can tell their items apart. After taking, mark it building with tomatio-project-status and a link when you start, and shipped when it is done.', 'tomatio' ),
				'category'            => McpModule::CATEGORY,
				'input_schema'        => [
					'type'       => 'object',
					'properties' => [
						'artifact_id' => [ 'type' => 'integer', 'minimum' => 1, 'description' => 'Only when you can read several backlogs: which one.' ],
						'project'     => [ 'type' => 'string', 'maxLength' => 80, 'description' => 'Only the items of this project: its short name.' ],
						'take'        => [ 'type' => 'boolean', 'description' => 'Assign the next item to yourself.' ],
						'item'        => [ 'type' => 'string', 'description' => 'With take: this item instead of the next one: its short ID (B12), key or alias.' ],
						'session'     => [ 'type' => 'string', 'maxLength' => 100, 'description' => 'A short label for this conversation, such as "Claude · docs session".' ],
					],
				],
				'output_schema'       => [
					'type'       => 'object',
					'properties' => [
						'artifact_id' => [ 'type' => 'integer' ],
						'url'         => [ 'type' => 'string' ],
						'you'         => [ 'type' => 'string', 'description' => 'The name items you take are assigned to.' ],
						'waiting'     => [ 'type' => 'object', 'description' => 'total, and the first unanswered comments (tomatio-waiting-list has the rest).' ],
						'mine'        => [ 'type' => 'array', 'description' => 'Open items you own, the ones being built first.' ],
						'next'        => [ 'type' => [ 'object', 'null' ], 'description' => 'The next item that fits you, with ask_first when its estimate counts decisions for a person.' ],
						'needs_go'    => [ 'type' => 'array', 'description' => 'Items ranked above next that need a person\'s go first.' ],
						'taken'       => [ 'type' => 'boolean' ],
						'lost'        => [ 'type' => 'array', 'description' => 'Items another agent took while you asked.' ],
						'say'         => [ 'type' => 'string' ],
					],
					'required'   => [ 'artifact_id', 'mine', 'next' ],
				],
				'permission_callback' => static fn ( $input ) => Backlog::check( $input, is_array( $input ) && ! empty( $input['take'] ) ),
				'execute_callback'    => static function ( $input ) {
					$input = is_array( $input ) ? $input : [];
					$known = Projects::check( $input );
					if ( $known instanceof WP_Error ) {
						return $known;
					}
					$target = Backlog::resolve( (int) ( $input['artifact_id'] ?? 0 ), empty( $input['take'] ) ? null : TioDay::writerId() );
					if ( $target instanceof WP_Error ) {
						return $target;
					}
					if ( empty( $input['take'] ) ) {
						return self::next( $target, $input );
					}

					return ShareAbilities::withLimiter( static fn () => self::next( $target, $input ) );
				},
			]
		);
	}

	/**
	 * tomatio-project-next.
	 *
	 * @param array<string, mixed>      $input
	 * @param array<string, mixed>|null $caller Project::caller() by default.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function next( int $artifactId, array $input, ?array $caller = null ) {
		$caller = $caller ?? Project::caller( $artifactId );
		$agent  = (int) $caller['writer'];
		$you    = self::ownerName( $agent, (string) $caller['by'] );
		$names  = self::namesOf( $agent, $you );
		$only   = is_string( $input['project'] ?? null ) && trim( $input['project'] ) !== '' ? Projects::slugOf( $input['project'] ) : '';
		$take   = ! empty( $input['take'] );

		if ( $take && ! Backlog::canWrite( $agent, $artifactId ) ) {
			return new WP_Error( 'ab_forbidden', __( 'You can read this backlog but not take an item from it: that needs write on its scope, or being its lead, a curator or a manager.', 'tomatio' ), [ 'status' => 403 ] );
		}

		$lost = [];
		$took = null;
		if ( $take ) {
			$named = is_string( $input['item'] ?? null ) && trim( $input['item'] ) !== '' ? trim( $input['item'] ) : '';
			if ( $named !== '' ) {
				$took = self::takeNamed( $artifactId, $named, $caller, $you, $names, $input );
				if ( $took instanceof WP_Error ) {
					return $took;
				}
			} else {
				for ( $try = 0; $try < self::TRIES && $took === null; $try++ ) {
					$board = self::board( $artifactId, $names, $only );
					$doc   = $board['fits'][0]['doc'] ?? null;
					if ( $doc === null ) {
						break;
					}
					/**
					 * Fires after the next item was chosen and before it is
					 * assigned: the moment another agent may take it first.
					 *
					 * @param int                  $artifactId
					 * @param array<string, mixed> $doc The item as read.
					 */
					do_action( 'tomatio/project_next_before_take', $artifactId, $doc );
					$done = self::assign( $artifactId, $doc, $caller, $you, $input );
					if ( $done instanceof WP_Error ) {
						if ( $done->get_error_code() !== 'ab_store_version_conflict' ) {
							return $done;
						}
						$lost[] = self::idOf( $doc );
						continue;
					}
					$took = $done;
				}
			}
		}

		$board = self::board( $artifactId, $names, $only );
		$url   = Assignees::url( $artifactId );
		$next  = null;
		if ( $took !== null ) {
			$next = self::row( $took, $board, $url, true );
		} elseif ( ! $take && isset( $board['fits'][0] ) ) {
			$next = self::row( $board['fits'][0]['doc'], $board, $url, true );
		}

		$out = [
			'artifact_id' => $artifactId,
			'url'         => $url,
			'you'         => $you,
			'waiting'     => WaitingList::summary( 3 ),
			'mine'        => array_map( static fn ( array $doc ): array => self::row( $doc, $board, $url, false ), array_slice( $board['mine'], 0, self::ROWS ) ),
			'next'        => $next,
			'needs_go'    => $took === null ? array_map( static fn ( array $doc ): array => [ 'id' => self::idOf( $doc ), 'title' => (string) ( $doc['value']['title'] ?? '' ) ], array_slice( $board['go'], 0, self::ROWS ) ) : [],
		];
		if ( count( $board['mine'] ) > self::ROWS ) {
			$out['mine_total'] = count( $board['mine'] );
		}
		if ( $take ) {
			$out['taken'] = $took !== null;
		}
		if ( $lost !== [] ) {
			$out['lost'] = $lost;
		}
		$out['say'] = self::say( $out, $take, $took !== null );

		return $out;
	}

	// -----------------------------------------------------------------
	// The board as the caller sees it
	// -----------------------------------------------------------------

	/**
	 * The board's open items for the caller: the ones it owns (building
	 * first), the ones that fit it in pickup order, and the who_can go
	 * items ranked above the first that fits.
	 *
	 * @param array<int, string> $names The names the caller's items carry as owner, normalized.
	 * @return array{mine: array<int, array<string, mixed>>, fits: array<int, array{doc: array<string, mixed>, how: string}>, go: array<int, array<string, mixed>>, project: array<string, mixed>, plan: array<string, mixed>, choices: array<string, array<string, mixed>>}
	 */
	private static function board( int $artifactId, array $names, string $only ): array {
		[ $project ] = Project::project( $artifactId );
		$items       = StoreData::list( $artifactId, 'items' );
		$choices     = Releases::choices( $artifactId );
		$plan        = Releases::plan( $project, $items, $choices );
		$scores      = Assignees::impactScores( $items );

		$mine = [];
		$rows = [];
		foreach ( $items as $doc ) {
			$value  = is_array( $doc['value'] ) ? $doc['value'] : [];
			$status = (string) ( $value['status'] ?? 'inbox' );
			if ( ! in_array( $status, Item::RANKED, true ) || ( $only !== '' && Projects::of( $value ) !== $only ) ) {
				continue;
			}
			$owner = is_string( $value['owner'] ?? null ) ? TioDayAssignee::normalize( $value['owner'] ) : '';
			if ( $owner !== '' ) {
				if ( in_array( $owner, $names, true ) ) {
					$mine[] = $doc;
				}
				continue;
			}
			$verdict = $choices[ (string) $doc['key'] ]['value']['status'] ?? null;
			$can     = in_array( $value['who_can'] ?? '', TioDay::WHO_CAN, true ) ? (string) $value['who_can'] : 'ai';
			if ( $status !== 'ready' || in_array( $verdict, [ 'done', 'drop' ], true ) || $can === 'human' ) {
				continue;
			}
			$release = Releases::resolve( Releases::setOf( $doc, $choices ), $plan );
			$rows[]  = [
				'artifact_id'  => $artifactId,
				'id'           => self::idOf( $doc ),
				'doc'          => $doc,
				'can'          => $can,
				'current'      => Assignees::isCurrent( $doc, $project, $plan, $choices ),
				'release'      => $release !== '' ? $release : null,
				'urgent'       => Item::urgent( $value ),
				'impact_score' => $scores[ (string) $doc['key'] ] ?? null,
				'effort'       => Item::effort( $value['estimate'] ?? null ),
				'rank'         => is_string( $value['rank'] ?? null ) ? $value['rank'] : null,
			];
		}

		// The board's pickup order (#1078), the current items before the rest.
		$ordered = array_merge(
			Assignees::pickupOrder( array_values( array_filter( $rows, static fn ( array $row ): bool => $row['current'] ) ) ),
			Assignees::pickupOrder( array_values( array_filter( $rows, static fn ( array $row ): bool => ! $row['current'] ) ) )
		);
		$fits = [];
		$go   = [];
		foreach ( $ordered as $row ) {
			if ( $row['can'] === 'go' ) {
				if ( $fits === [] ) {
					$go[] = $row['doc'];
				}
				continue;
			}
			$fits[] = [ 'doc' => $row['doc'], 'how' => (string) $row['how'] ];
		}
		usort( $mine, static fn ( array $a, array $b ): int => [ ( $a['value']['status'] ?? '' ) === 'building' ? 0 : 1, (string) ( $a['value']['rank'] ?? '' ) ] <=> [ ( $b['value']['status'] ?? '' ) === 'building' ? 0 : 1, (string) ( $b['value']['rank'] ?? '' ) ] );

		return [ 'mine' => $mine, 'fits' => $fits, 'go' => $go, 'project' => $project, 'plan' => $plan, 'choices' => $choices ];
	}

	/**
	 * One item for the answer: short for the caller's own items, with the
	 * detail an agent needs to start for the next one.
	 *
	 * @param array<string, mixed> $doc
	 * @param array<string, mixed> $board self::board()
	 * @return array<string, mixed>
	 */
	private static function row( array $doc, array $board, string $url, bool $full ): array {
		$value   = is_array( $doc['value'] ) ? $doc['value'] : [];
		$id      = self::idOf( $doc );
		$release = Releases::resolve( Releases::setOf( $doc, $board['choices'] ), $board['plan'] );
		$row     = [
			'id'     => $id,
			'title'  => (string) ( $value['title'] ?? '' ),
			'status' => (string) ( $value['status'] ?? 'inbox' ),
			'band'   => Rank::band( is_string( $value['rank'] ?? null ) ? $value['rank'] : null, $board['project'] ),
		];
		if ( $release !== '' ) {
			$row['release'] = $release;
		}
		if ( is_string( $value['taken_by'] ?? null ) && $value['taken_by'] !== '' ) {
			$row['taken_by'] = $value['taken_by'];
		}
		if ( ! $full ) {
			return $row;
		}

		$row['key'] = (string) $doc['key'];
		foreach ( [ 'kind', 'driver', 'impact' ] as $field ) {
			if ( is_string( $value[ $field ] ?? null ) && $value[ $field ] !== '' ) {
				$row[ $field ] = $value[ $field ];
			}
		}
		$detail = is_string( $value['detail'] ?? null ) ? trim( $value['detail'] ) : '';
		if ( $detail !== '' ) {
			$row['detail'] = function_exists( 'mb_strlen' ) && mb_strlen( $detail ) > self::DETAIL ? mb_substr( $detail, 0, self::DETAIL - 1 ) . '…' : $detail;
		}
		$row['who_can'] = in_array( $value['who_can'] ?? '', TioDay::WHO_CAN, true ) ? $value['who_can'] : null;
		if ( is_array( $value['estimate'] ?? null ) ) {
			$row['estimate'] = $value['estimate'];
		}
		foreach ( $board['fits'] as $fit ) {
			if ( (string) $fit['doc']['key'] === (string) $doc['key'] ) {
				$row['how'] = $fit['how'];
			}
		}
		if ( is_string( $value['owner'] ?? null ) && $value['owner'] !== '' ) {
			$row['owner'] = $value['owner'];
		}
		$decisions = is_array( $value['estimate'] ?? null ) && is_numeric( $value['estimate']['dec'] ?? null ) ? (int) $value['estimate']['dec'] : 0;
		if ( $decisions > 0 ) {
			/* translators: %d: how many decisions. */
			$row['ask_first'] = sprintf( _n( 'Its estimate counts %d decision for a person: read the item (tomatio-project-get, item) and ask them before you build what depends on it.', 'Its estimate counts %d decisions for a person: read the item (tomatio-project-get, item) and ask them before you build what depends on them.', $decisions, 'tomatio' ), $decisions );
		}
		if ( str_starts_with( $url, 'https://' ) ) {
			$row['url'] = $url . '#view=board&item=' . rawurlencode( $id );
		}

		return $row;
	}

	// -----------------------------------------------------------------
	// Taking
	// -----------------------------------------------------------------

	/**
	 * Take the item $ref names: it must be ready and free. A who_can go item
	 * needs a person behind the connection (their naming it is the go); a
	 * who_can human item is refused.
	 *
	 * @param array<string, mixed> $caller
	 * @param array<int, string>   $names
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>|WP_Error The item as stored.
	 */
	private static function takeNamed( int $artifactId, string $ref, array $caller, string $you, array $names, array $input ) {
		$doc = Project::find( $artifactId, $ref );
		if ( $doc === null ) {
			/* translators: %s: what was asked for. */
			return new WP_Error( 'ab_backlog_item_not_found', sprintf( __( 'No item %s on this backlog (tomatio-project-get lists them).', 'tomatio' ), $ref ), [ 'status' => 404 ] );
		}
		$value = is_array( $doc['value'] ) ? $doc['value'] : [];
		$id    = self::idOf( $doc );
		$owner = is_string( $value['owner'] ?? null ) ? $value['owner'] : '';
		if ( $owner !== '' && in_array( TioDayAssignee::normalize( $owner ), $names, true ) ) {
			return $doc;
		}
		if ( $owner !== '' ) {
			/* translators: 1: item ID, 2: its owner. */
			return new WP_Error( 'ab_backlog_taken', sprintf( __( '%1$s is %2$s\'s already. Call tomatio-project-next-get without item for the next free one.', 'tomatio' ), $id, $owner ), [ 'status' => 409 ] );
		}
		if ( ( $value['status'] ?? 'inbox' ) !== 'ready' ) {
			/* translators: 1: item ID, 2: its status. */
			return new WP_Error( 'ab_invalid_input', sprintf( __( '%1$s is %2$s, not ready: only an accepted item nobody is building can be taken. A person accepts it with tomatio-project-rank.', 'tomatio' ), $id, (string) ( $value['status'] ?? 'inbox' ) ), [ 'status' => 400 ] );
		}
		$can = in_array( $value['who_can'] ?? '', TioDay::WHO_CAN, true ) ? (string) $value['who_can'] : 'ai';
		if ( $can === 'human' || ( $can === 'go' && ! $caller['people'] ) ) {
			/* translators: %s: item ID. */
			return new WP_Error( 'ab_forbidden', sprintf( $can === 'human' ? __( '%s is for a person to do (who_can: human).', 'tomatio' ) : __( '%s needs a person\'s go first (who_can: go): ask them, in a comment with to.', 'tomatio' ), $id ), [ 'status' => 403 ] );
		}

		$done = self::assign( $artifactId, $doc, $caller, $you, $input );
		if ( $done instanceof WP_Error && $done->get_error_code() === 'ab_store_version_conflict' ) {
			/* translators: %s: item ID. */
			return new WP_Error( 'ab_backlog_taken', sprintf( __( '%s was changed while you asked, perhaps taken. Call tomatio-project-next-get again.', 'tomatio' ), $id ), [ 'status' => 409 ] );
		}

		return $done;
	}

	/**
	 * Assign $doc to the caller, compare-and-set on the version it was read
	 * at, with its log line. The item as stored, or the conflict.
	 *
	 * @param array<string, mixed> $doc
	 * @param array<string, mixed> $caller
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>|WP_Error
	 */
	private static function assign( int $artifactId, array $doc, array $caller, string $you, array $input ) {
		$value                = is_array( $doc['value'] ) ? $doc['value'] : [];
		$value['owner']       = $you;
		$value['assigned_by'] = $caller['for'] !== '' ? $caller['for'] : $caller['by'];
		$value['assigned_at'] = gmdate( 'Y-m-d\TH:i:s\Z' );
		$session              = TioDay::text( $input['session'] ?? '', TioDay::MAX_NAME );
		$value['taken_by']    = $session !== '' ? $session : (string) $caller['by'];
		$line                 = array_filter(
			[
				'by'     => $caller['by'],
				'for'    => $caller['for'],
				'what'   => 'assignee',
				'to'     => $you,
				'reason' => $session !== '' ? 'taken with project-next (' . $session . ')' : 'taken with project-next',
			],
			static fn ( $v ): bool => $v !== ''
		);

		$done = Change::write( $artifactId, (string) $doc['key'], $value, (int) $doc['version'], $line, $caller['store'] );

		return $done instanceof WP_Error ? $done : $done['item'];
	}

	// -----------------------------------------------------------------
	// Names
	// -----------------------------------------------------------------

	/**
	 * The owner name an item the agent takes carries: what people call an
	 * agent that takes tasks (as an assignment from the board stores it),
	 * else the account's login, as the log names it.
	 */
	private static function ownerName( int $agent, string $login ): string {
		$name = TaskTakers::takes( $agent ) ? TaskTakers::nameOf( $agent ) : '';

		return $name !== '' ? $name : $login;
	}

	/**
	 * Every name an item of the caller may carry as owner, normalized.
	 *
	 * @return array<int, string>
	 */
	private static function namesOf( int $agent, string $you ): array {
		$names = TioDayAssignee::names( $agent );
		$user  = $agent > 0 ? get_userdata( $agent ) : false;
		foreach ( [ $you, $user instanceof \WP_User ? (string) $user->user_login : '', $user instanceof \WP_User ? (string) $user->display_name : '' ] as $name ) {
			$name = TioDayAssignee::normalize( $name );
			if ( $name !== '' ) {
				$names[] = $name;
			}
		}

		return array_values( array_unique( $names ) );
	}

	/** @param array<string, mixed> $doc */
	private static function idOf( array $doc ): string {
		return is_array( $doc['value'] ) && is_string( $doc['value']['id'] ?? null ) && $doc['value']['id'] !== '' ? $doc['value']['id'] : (string) $doc['key'];
	}

	/**
	 * What to do now, in one or two sentences.
	 *
	 * @param array<string, mixed> $out
	 */
	private static function say( array $out, bool $take, bool $took ): string {
		$parts = [];
		$total = (int) ( $out['waiting']['total'] ?? 0 );
		if ( $total > 0 ) {
			/* translators: %d: how many comments. */
			$parts[] = sprintf( _n( 'First, %d comment waits for an answer (tomatio-waiting-list).', 'First, %d comments wait for an answer (tomatio-waiting-list).', $total, 'tomatio' ), $total );
		}
		if ( $took ) {
			/* translators: %s: item ID. */
			$parts[] = sprintf( __( '%s is yours now. When you start, mark it building with tomatio-project-status and a link (the branch or pull request); when it is done, shipped.', 'tomatio' ), (string) $out['next']['id'] );
		} elseif ( $out['mine'] !== [] && ! $take ) {
			/* translators: %s: item IDs. */
			$parts[] = sprintf( __( 'You already own %s: carry on with those before you take another.', 'tomatio' ), implode( ', ', array_column( $out['mine'], 'id' ) ) );
		}
		if ( ! $took && is_array( $out['next'] ) && ! $take ) {
			/* translators: %s: item ID. */
			$parts[] = sprintf( __( 'Next is %s: call again with take: true to make it yours.', 'tomatio' ), (string) $out['next']['id'] );
		}
		if ( ! $took && ! is_array( $out['next'] ) ) {
			$parts[] = $out['needs_go'] !== []
				/* translators: %s: item IDs. */
				? sprintf( __( 'Nothing is free for an AI to start now. %s need a person\'s go first: ask them.', 'tomatio' ), implode( ', ', array_column( $out['needs_go'], 'id' ) ) )
				: __( 'Nothing is ready and free for an AI to start now.', 'tomatio' );
		} elseif ( $out['needs_go'] !== [] ) {
			/* translators: %s: item IDs. */
			$parts[] = sprintf( __( 'Ranked above it, %s need a person\'s go first: ask them.', 'tomatio' ), implode( ', ', array_column( $out['needs_go'], 'id' ) ) );
		}

		return implode( ' ', $parts );
	}
}
