<?php

declare(strict_types=1);

namespace AgentBrain\Modules\DataStore;

use AgentBrain\Modules\Admin\HomeWorkspace;
use AgentBrain\Modules\Mcp\AbilityNames;
use WP_Error;

/**
 * #1566 (B371): `needs_person` on tioday-done, tioday-decided and
 * tioday-inflight: what the person must now do, each entry a task on their
 * TíoDay in the same call, or an empty list said on purpose. An AI that
 * listed the person's action items only in its reply is refused, instead of
 * leaving a TíoDay that shows nothing waiting.
 *
 * - The tools ask for it (refusal()); code inside the plugin that calls
 *   TioDay::done(), decided() or inflight() directly need not send it.
 * - A hooks login (HooksLogin) is not refused for leaving it out: hooks
 *   already installed on people's computers do not know the field. Nor is
 *   tioday-inflight with clear: true, which only takes an item away.
 * - Entries are checked before anything is written (parse()) and written by
 *   TioDay::task() after the item itself (add()).
 * - An entry whose title an open task of the person already has updates that
 *   task, so a call sent twice asks once.
 * - An in-flight item that waits on the person already shows its `needs`
 *   under Needs you: an entry that says the same makes no task.
 */
final class TioDayNeeds {

	public const FIELD = 'needs_person';

	/** Most entries one call may have. */
	public const MAX = 10;

	/** What an entry may say, as on tioday-task. */
	public const KEYS = [ 'title', 'why', 'how', 'links', 'group', 'who_can', TioDayDraft::FIELD ];

	/** Who can do an entry: never "ai", which does not need the person. */
	public const WHO_CAN = [ 'human', 'go' ];

	/** The tools that ask for the field. */
	public const TOOLS = [ AbilityNames::TIODAY_DONE, AbilityNames::TIODAY_DECIDED, AbilityNames::TIODAY_INFLIGHT ];

	/**
	 * The field as the tools describe it.
	 *
	 * @param array<string, mixed> $links The tools' own `links` property.
	 * @return array<string, mixed>
	 */
	public static function property( array $links ): array {
		return [
			'type'        => [ 'array', 'string' ],
			'description' => 'Required: what the person must now do because of this, or [] when nothing needs them (say it on purpose). A list of up to 10; each becomes a task on their TíoDay in this call, so do not add it again with tomatio-tioday-task. An entry is {"title": "...", "why": "...", "who_can": "human"} or just the title. Include every action item your reply gives them.',
			'items'       => [
				'type'       => [ 'object', 'string' ],
				'properties' => [
					'title'   => [ 'type' => 'string', 'description' => 'What they must do, up to 200 characters.' ],
					'why'     => [ 'type' => 'string' ],
					'how'     => [ 'type' => 'string' ],
					'links'   => $links,
					TioDayDraft::FIELD => TioDayDraft::property(),
					'group'   => [ 'type' => 'string', 'enum' => TioDay::GROUPS, 'description' => 'Default now.' ],
					'who_can' => [ 'type' => 'string', 'enum' => self::WHO_CAN, 'description' => 'human (the default): only a person can. go: an AI can, once the person says go.' ],
				],
			],
		];
	}

	/**
	 * What the tools answer with besides the item.
	 *
	 * @return array<string, mixed>
	 */
	public static function outputProperties(): array {
		return [
			self::FIELD     => [ 'type' => 'array', 'description' => 'The tasks needs_person added or updated: {key, id, title, is_new}.' ],
			'already_asked' => [ 'type' => 'array', 'description' => 'Titles in needs_person that made no task, because the in-flight item already asks the same with needs.' ],
			'not_added'     => [ 'type' => 'array', 'description' => 'Titles in needs_person that could not be saved: add each with tomatio-tioday-task. Do not send this call again.' ],
		];
	}

	/**
	 * The required fields of $tool as a tool list shows them: with this one
	 * for TOOLS. The ability's own schema does not require it, because
	 * WordPress would then also refuse the calls that may leave it out, and
	 * refuse the others without saying what to send.
	 *
	 * @param array<int, string> $required
	 * @return array<int, string>
	 */
	public static function listedRequired( string $tool, array $required ): array {
		$short = (string) preg_replace( '#^(?:agent-brain|tomatio)[/-]#', '', $tool );
		$names = array_map( static fn ( string $name ): string => substr( $name, (int) strrpos( $name, '/' ) + 1 ), self::TOOLS );

		return in_array( $short, $names, true ) ? array_values( array_unique( array_merge( $required, [ self::FIELD ] ) ) ) : $required;
	}

	/**
	 * The refusal when a tool call leaves the field out, or null when it
	 * may: see the class comment.
	 *
	 * @param array<string, mixed> $input
	 */
	public static function refusal( string $ability, array $input ): ?WP_Error {
		if ( ! in_array( $ability, self::TOOLS, true ) || isset( $input[ self::FIELD ] ) || HooksLogin::active() ) {
			return null;
		}
		if ( $ability === AbilityNames::TIODAY_INFLIGHT && ! empty( $input['clear'] ) ) {
			return null;
		}

		return new WP_Error(
			'ab_tioday_needs_person',
			__( 'Nothing was written: say what the person must now do. Send the same call again with needs_person, a list with one entry for each thing you ask of them (a decision, an approval, a message to send, a step only they can take), such as [{"title": "Approve the brief", "why": "It goes out on Friday"}]. Each becomes a task on their TíoDay in that call. When nothing needs them, send needs_person: [].', 'tomatio' ),
			[ 'status' => 400 ]
		);
	}

	/**
	 * The entries $input gives, checked and ready for TioDay::task(); null
	 * when it leaves the field out. One bad entry refuses them all.
	 *
	 * @param array<string, mixed> $input
	 * @param int                  $artifactId The TíoDay, for the entries that ask to send something (TioDayDraft).
	 * @return array<int, array<string, mixed>>|null|WP_Error
	 */
	public static function parse( array $input, int $artifactId = 0 ) {
		$given = $input[ self::FIELD ] ?? null;
		if ( $given === null ) {
			return null;
		}
		if ( is_string( $given ) ) {
			$given = json_decode( $given, true );
		}
		if ( ! is_array( $given ) || ! array_is_list( $given ) ) {
			return self::invalid( __( 'needs_person is a list of what the person must do, each a title or {title, why, how, links, group, who_can, draft}; [] when nothing needs them.', 'tomatio' ) );
		}
		if ( count( $given ) > self::MAX ) {
			/* translators: %d: most entries one call may have. */
			return self::invalid( sprintf( __( 'needs_person has at most %d entries.', 'tomatio' ), self::MAX ) );
		}

		$entries = [];
		foreach ( $given as $i => $one ) {
			$entry = self::entry( $one );
			if ( is_array( $entry ) && $artifactId > 0 ) {
				// B370: a new task that asks to send something carries the text;
				// one that is open already only has the text it is given checked.
				$asked = $entry;
				if ( self::open( $artifactId, [ $entry ] ) !== [] ) {
					$asked += [ TioDayDraft::FIELD => false ];
				}
				$entry = TioDayDraft::refusal( $artifactId, (int) get_post_meta( $artifactId, HomeWorkspace::META_OWNER, true ), $asked ) ?? $entry;
			}
			if ( $entry instanceof WP_Error ) {
				/* translators: 1: the entry's place in the list, 2: what is wrong with it. */
				return self::invalid( sprintf( __( 'needs_person, entry %1$d: %2$s Nothing was written.', 'tomatio' ), $i + 1, $entry->get_error_message() ) );
			}
			$same = TioDayAssignee::normalize( (string) $entry['title'] );
			if ( isset( $entries[ $same ] ) ) {
				/* translators: %s: a task's title. */
				return self::invalid( sprintf( __( 'needs_person asks “%s” twice. Nothing was written.', 'tomatio' ), (string) $entry['title'] ) );
			}
			$entries[ $same ] = $entry;
		}

		return array_values( $entries );
	}

	/**
	 * One entry as the input of TioDay::task().
	 *
	 * @param mixed $one
	 * @return array<string, mixed>|WP_Error
	 */
	private static function entry( $one ) {
		$entry = is_string( $one ) ? [ 'title' => $one ] : $one;
		if ( ! is_array( $entry ) || ( $entry !== [] && array_is_list( $entry ) ) ) {
			return self::invalid( __( 'it is a title or {title, why, how, links, group, who_can, draft}.', 'tomatio' ) );
		}
		$unknown = array_diff( array_map( 'strval', array_keys( $entry ) ), self::KEYS );
		if ( $unknown !== [] ) {
			/* translators: 1: a field that is not known, 2: the fields an entry may have. */
			return self::invalid( sprintf( __( 'it cannot have %1$s, only %2$s.', 'tomatio' ), implode( ', ', $unknown ), implode( ', ', self::KEYS ) ) );
		}
		foreach ( [ 'title', 'why', 'how', 'group', 'who_can' ] as $field ) {
			if ( isset( $entry[ $field ] ) && ! is_string( $entry[ $field ] ) ) {
				/* translators: %s: a field's name. */
				return self::invalid( sprintf( __( '%s is text.', 'tomatio' ), $field ) );
			}
		}
		// A field left empty is a field left out.
		$entry = array_filter( $entry, static fn ( $value ): bool => $value !== null && $value !== [] && ( ! is_string( $value ) || trim( $value ) !== '' ) );

		if ( mb_strlen( trim( (string) ( $entry['title'] ?? '' ) ) ) > TioDay::MAX_TITLE ) {
			/* translators: %d: the most characters a title may have. */
			return self::invalid( sprintf( __( 'its title has more than %d characters; put the rest in why.', 'tomatio' ), TioDay::MAX_TITLE ) );
		}
		if ( isset( $entry['who_can'] ) && ! in_array( strtolower( trim( (string) $entry['who_can'] ) ), self::WHO_CAN, true ) ) {
			return self::invalid( __( 'who_can is human (only a person can do it) or go (an AI can, once the person says go). What an AI can do now does not need the person.', 'tomatio' ) );
		}
		$patch = TioDay::taskPatch( $entry );
		if ( $patch instanceof WP_Error ) {
			return $patch;
		}
		if ( ( $patch['title'] ?? '' ) === '' ) {
			return self::invalid( __( 'it needs a title.', 'tomatio' ) );
		}
		$entry['title'] = $patch['title'];

		return $entry;
	}

	/**
	 * The person's open tasks that $entries ask for again, by title.
	 *
	 * @param array<int, array<string, mixed>> $entries
	 * @return array<string, string> Normalized title => the task's key.
	 */
	public static function open( int $artifactId, array $entries ): array {
		if ( $entries === [] ) {
			return [];
		}

		$asked = array_map( static fn ( array $entry ): string => TioDayAssignee::normalize( (string) $entry['title'] ), $entries );
		$names = self::names( $artifactId );
		$open  = [];
		foreach ( StoreData::list( $artifactId, 'tasks' ) as $doc ) {
			$task = is_array( $doc['value'] ) ? $doc['value'] : [];
			if ( ! in_array( (string) ( $task['status'] ?? 'open' ), [ 'open', 'waiting' ], true ) ) {
				continue;
			}
			$title = TioDayAssignee::normalize( (string) ( $task['title'] ?? '' ) );
			$who   = TioDayAssignee::normalize( (string) ( $task['who'] ?? '' ) );
			if ( in_array( $title, $asked, true ) && ( $who === '' || in_array( $who, $names, true ) ) ) {
				$open[ $title ] ??= (string) $doc['key'];
			}
		}

		return $open;
	}

	/**
	 * Write the entries as the person's tasks, and say so in $out. Nothing
	 * to do when the call left the field out ($entries null). The item is
	 * already written, so a task that cannot be saved is named, not an error.
	 *
	 * @param array<string, mixed>                  $out
	 * @param array<int, array<string, mixed>>|null $entries
	 * @return array<string, mixed>
	 */
	public static function add( int $artifactId, array $out, ?array $entries ): array {
		if ( $entries === null ) {
			return $out;
		}

		$item    = is_array( $out['value'] ?? null ) ? $out['value'] : [];
		$project = is_string( $item['project'] ?? null ) ? $item['project'] : '';
		$owner   = (int) get_post_meta( $artifactId, HomeWorkspace::META_OWNER, true );
		$asks    = self::waitsOnPerson( $artifactId, $item ) ? (string) ( $item['needs'] ?? '' ) : '';
		$open    = self::open( $artifactId, $entries );
		$tasks   = [];
		$covered = [];
		$failed  = [];
		foreach ( $entries as $entry ) {
			$title = (string) $entry['title'];
			if ( self::covers( $asks, $title ) ) {
				$covered[] = $title;
				continue;
			}
			$key = $open[ TioDayAssignee::normalize( $title ) ] ?? null;
			if ( $key !== null ) {
				// Asked again: what this call adds, and the task is current again.
				unset( $entry['title'] );
				$entry += [ 'slug' => $key, 'still_waiting' => true ];
			} else {
				$entry += [ 'who_can' => 'human' ] + ( $project !== '' ? [ 'project' => $project ] : [] );
			}
			$task = TioDayDraft::task( $artifactId, $owner, $entry );
			if ( ! is_array( $task ) ) {
				$failed[] = $title;
				continue;
			}
			$tasks[] = [ 'key' => $task['key'], 'id' => $task['id'], 'title' => $title, 'is_new' => $key === null ];
		}

		$out[ self::FIELD ] = $tasks;
		if ( $covered !== [] ) {
			$out['already_asked'] = $covered;
		}
		if ( $failed !== [] ) {
			$out['not_added'] = $failed;
		}

		return $out;
	}

	/**
	 * $line with what a write that carried the field asks of the person:
	 * the tasks, or that nothing needs them.
	 *
	 * @param array<string, mixed> $out
	 */
	public static function say( string $line, array $out, int $artifactId ): string {
		if ( ! is_array( $out[ self::FIELD ] ?? null ) ) {
			return $line;
		}

		$tasks = [];
		foreach ( $out[ self::FIELD ] as $task ) {
			/* translators: 1: a task's short ID, such as T4; 2: its title. */
			$tasks[] = sprintf( __( '%1$s “%2$s”', 'tomatio' ), (string) ( $task['id'] ?? $task['key'] ), mb_substr( (string) $task['title'], 0, 80 ) );
		}
		$failed = array_map( static fn ( $title ): string => '“' . mb_substr( (string) $title, 0, 80 ) . '”', (array) ( $out['not_added'] ?? [] ) );
		$waits  = self::waitsOnPerson( $artifactId, is_array( $out['value'] ?? null ) ? $out['value'] : [] );

		if ( $tasks !== [] ) {
			/* translators: 1: what was recorded; 2: the tasks added for the person, such as T4 “Approve the brief”. */
			$line = sprintf( __( '%1$s. Needs you: %2$s', 'tomatio' ), $line, implode( ', ', $tasks ) );
		} elseif ( $waits ) {
			/* translators: %s: the in-flight item, such as F2 in flight, “Ship it”. */
			$line = sprintf( __( '%s. It waits on you', 'tomatio' ), $line );
		} elseif ( $failed === [] ) {
			/* translators: %s: what was recorded, such as D3 recorded, “First draft”. */
			$line = sprintf( __( '%s. Nothing needs you', 'tomatio' ), $line );
		}
		if ( $failed !== [] ) {
			/* translators: 1: what was recorded; 2: titles of tasks that could not be saved. */
			$line = sprintf( __( '%1$s. Not added to your tasks: %2$s', 'tomatio' ), $line, implode( ', ', $failed ) );
		}

		return $line;
	}

	/**
	 * Whether an in-flight item's waiting_on names the person, read as the
	 * page reads it: one of their names, alone or in a list ("Sam and Alex").
	 *
	 * @param array<string, mixed> $item
	 */
	private static function waitsOnPerson( int $artifactId, array $item ): bool {
		$on = is_string( $item['waiting_on'] ?? null ) ? trim( $item['waiting_on'] ) : '';
		if ( $on === '' ) {
			return false;
		}
		$parts = preg_split( '/\s*(?:,|&|\band\b|\+)\s*/iu', $on );

		return array_intersect( array_map( [ TioDayAssignee::class, 'normalize' ], is_array( $parts ) ? $parts : [] ), self::names( $artifactId ) ) !== [];
	}

	/**
	 * The names the page knows the TíoDay's person by, normalized.
	 *
	 * @return array<int, string>
	 */
	private static function names( int $artifactId ): array {
		$owner = (int) get_post_meta( $artifactId, HomeWorkspace::META_OWNER, true );
		$user  = get_userdata( $owner );
		$page  = StoreData::get( $artifactId, 'meta', 'page' );
		$meta  = is_array( $page['value'] ?? null ) ? $page['value'] : [];
		$names = array_merge(
			[ 'you', TioDay::name( $owner ), $meta['owner'] ?? '', $meta['owner_full'] ?? '', $meta['owner_login'] ?? '' ],
			$user instanceof \WP_User ? [ (string) $user->display_name, (string) $user->user_login ] : [],
			is_array( $meta['owner_aliases'] ?? null ) ? $meta['owner_aliases'] : []
		);
		$names = array_map( static fn ( $name ): string => is_string( $name ) ? TioDayAssignee::normalize( $name ) : '', $names );

		return array_values( array_unique( array_filter( $names, static fn ( string $name ): bool => $name !== '' ) ) );
	}

	/** Whether $needs already asks for $title: the same text, or one with every significant word of it. */
	private static function covers( string $needs, string $title ): bool {
		if ( trim( $needs ) === '' ) {
			return false;
		}
		if ( rtrim( TioDayAssignee::normalize( $needs ), '.' ) === rtrim( TioDayAssignee::normalize( $title ), '.' ) ) {
			return true;
		}
		$words = TioDayMatch::words( $title );

		return count( $words ) >= TioDayMatch::MIN_SHARED && array_diff( $words, TioDayMatch::words( $needs ) ) === [];
	}

	private static function invalid( string $message ): WP_Error {
		return new WP_Error( 'ab_tioday_invalid', $message, [ 'status' => 400 ] );
	}
}
