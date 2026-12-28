<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Provenance;

use AgentBrain\Core\Untrusted;
use AgentBrain\Modules\Artifacts\Cpts;
use AgentBrain\Modules\Identity\Scopes;
use AgentBrain\Modules\Memory\MemoryEdit;
use AgentBrain\Modules\Memory\MemoryRepository;
use AgentBrain\Modules\Review\ReviewChat;
use AgentBrain\Modules\Sensitivity\Ceiling;

/**
 * B383: what depends on this? The items that cite an item, replaced it or
 * were built from it, a few steps deep, each with the links that connect it.
 *
 * Only what the reader could open is walked. A hidden item is not listed,
 * not counted, and nothing is reached through it, so its absence looks the
 * same as if it never existed; `cut` too speaks only of items the reader
 * may see. Breadth first, each item once, so a loop of links ends.
 */
final class Dependents {

	public const CITES      = 'cites';
	public const REPLACES   = 'replaces';
	public const BUILT_FROM = 'built_from';

	public const KINDS = [ 'memory', 'knowledge', 'section', 'artifact' ];

	public const DEFAULT_DEPTH = 3;
	public const MAX_DEPTH     = 5;
	public const DEFAULT_LIMIT = 50;
	public const MAX_LIMIT     = 100;

	/** How many earlier versions and replaced memories stand in for a memory. */
	private const MAX_EARLIER = 50;

	/** @var int[] */
	private array $scopes;

	/** @var array<string, bool> */
	private array $visible = [];

	public function __construct( private int $readerId ) {
		$this->scopes = array_map( 'intval', ( new Scopes() )->readScopeIds( $readerId ) );
	}

	/**
	 * @return array{about: array<int, array{kind:string, id:int}>, items: array<int, array<string, mixed>>, cut: string|null}|null
	 *         null when the reader may not read the item, or there is none.
	 */
	public function of( string $kind, int $id, int $depth = self::DEFAULT_DEPTH, int $limit = self::DEFAULT_LIMIT ): ?array {
		$about = $this->about( $kind, $id );
		if ( $about === [] ) {
			return null;
		}

		$depth = max( 1, min( self::MAX_DEPTH, $depth ) );
		$limit = max( 1, min( self::MAX_LIMIT, $limit ) );
		$roots = [];
		foreach ( $about as $root ) {
			$roots[ $root['kind'] . ':' . $root['id'] ] = true;
		}

		$items = [];
		$level = $about;
		$cut   = null;

		// One step past $depth is looked at, never listed: it only tells
		// whether the list stops short.
		foreach ( range( 1, $depth + 1 ) as $step ) {
			if ( $level === [] ) {
				break;
			}
			$next = [];
			foreach ( $level as $node ) {
				foreach ( LinkOrigin::linksTo( $node['kind'], $node['id'] ) as $link ) {
					$item = $this->normalize( $link['kind'], $link['id'] );
					$key  = $item['kind'] . ':' . $item['id'];
					if ( isset( $roots[ $key ] ) || ! $this->canRead( $item['kind'], $item['id'] ) ) {
						continue;
					}
					if ( ! isset( $items[ $key ] ) ) {
						if ( $step > $depth ) {
							$cut = 'depth';
							break 3;
						}
						if ( count( $items ) >= $limit ) {
							$cut = 'limit';
							break 3;
						}
						$items[ $key ] = $item + [ 'title' => $this->title( $item['kind'], $item['id'] ), 'steps' => $step, 'links' => [] ];
						$next[]        = $item;
					}
					$items[ $key ]['links'][] = [
						'relation' => $link['relation'],
						'kind'     => $node['kind'],
						'id'       => $node['id'],
						'origin'   => $link['origin'],
					];
				}
			}
			$level = $next;
		}

		return [
			'about' => $about,
			'items' => array_values( $items ),
			'cut'   => $cut,
		];
	}

	/**
	 * The item asked about and what stands for it: a memory's earlier
	 * versions and the memories it replaced (others still cite those), an
	 * artifact's sections. Empty when the reader may not read the item. A
	 * memory that was replaced may be asked about for as long as the reader
	 * can read what took its place.
	 *
	 * @return array<int, array{kind:string, id:int}>
	 */
	private function about( string $kind, int $id ): array {
		if ( $id <= 0 || ! in_array( $kind, self::KINDS, true ) ) {
			return [];
		}
		if ( ! $this->canRead( $kind, $id ) && ! ( $kind === 'memory' && $this->isReplaced( $id ) ) ) {
			return [];
		}

		$about = [ $kind . ':' . $id => [ 'kind' => $kind, 'id' => $id ] ];

		if ( $kind === 'memory' ) {
			$queue = [ $id ];
			while ( $queue !== [] && count( $about ) <= self::MAX_EARLIER ) {
				foreach ( MemoryEdit::earlier( (int) array_shift( $queue ) ) as $row ) {
					$earlier = (int) $row['id'];
					if ( isset( $about[ 'memory:' . $earlier ] ) || ! $this->inScope( $earlier, (int) $row['scope_id'] ) ) {
						continue;
					}
					$about[ 'memory:' . $earlier ] = [ 'kind' => 'memory', 'id' => $earlier ];
					$queue[]                       = $earlier;
				}
			}
		} elseif ( $kind === 'artifact' ) {
			$sections = get_posts( [
				'post_type'        => Cpts::SECTION_POST_TYPE,
				'post_parent'      => $id,
				'post_status'      => 'any',
				'numberposts'      => -1,
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'fields'           => 'ids',
				'suppress_filters' => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- the read check is canRead() below.
			] );
			foreach ( $sections as $sectionId ) {
				if ( $this->canRead( 'section', (int) $sectionId ) ) {
					$about[ 'section:' . (int) $sectionId ] = [ 'kind' => 'section', 'id' => (int) $sectionId ];
				}
			}
		}

		return array_values( $about );
	}

	/** A deleted memory in a scope of the reader whose place another memory took that they can read. */
	private function isReplaced( int $id ): bool {
		$row = ( new MemoryRepository() )->get( $id, $this->scopes, true );
		if ( $row === null || (string) $row['status'] !== 'deleted' || ! $this->inScope( $id, (int) $row['scope_id'] ) ) {
			return false;
		}
		foreach ( MemoryEdit::replacedBy( $id ) as $newer ) {
			if ( $this->canRead( 'memory', $newer ) ) {
				return true;
			}
		}

		return false;
	}

	private function inScope( int $memoryId, int $scopeId ): bool {
		return in_array( $scopeId, $this->scopes, true ) && ! $this->withheld( 'memory', $memoryId );
	}

	/**
	 * Links name every post "post"; a fact or procedure is "knowledge" to
	 * every tool that reads one.
	 *
	 * @return array{kind:string, id:int}
	 */
	private function normalize( string $kind, int $id ): array {
		if ( $kind === 'post' && in_array( get_post_type( $id ), [ 'ab_knowledge', 'ab_procedure' ], true ) ) {
			$kind = 'knowledge';
		}

		return [ 'kind' => $kind, 'id' => $id ];
	}

	private function canRead( string $kind, int $id ): bool {
		$key = $kind . ':' . $id;

		return $this->visible[ $key ] ??= Provenance::canRead( $kind, $id, $this->readerId ) && ! $this->withheld( $kind, $id );
	}

	/** #1551: marked sensitive, and the reader is an agent that may not read such items. */
	private function withheld( string $kind, int $id ): bool {
		return Ceiling::filterRows( [ [ 'kind' => $kind, 'id' => $id ] ], $this->readerId ) === [];
	}

	private function title( string $kind, int $id ): string {
		if ( $kind !== 'memory' ) {
			// Not get_the_title(): it writes "Private: " before a private page.
			return html_entity_decode( (string) get_post_field( 'post_title', $id, 'raw' ), ENT_QUOTES, 'UTF-8' );
		}

		$row = ( new MemoryRepository() )->get( $id, $this->scopes );

		return $row === null ? '' : Untrusted::wrap( ReviewChat::line( (string) $row['content'] ), [
			'source'        => 'memory',
			'agent_id'      => (int) $row['agent_id'],
			'memory_id'     => $id,
			'agent_written' => (bool) (int) $row['agent_written'],
		] );
	}
}
