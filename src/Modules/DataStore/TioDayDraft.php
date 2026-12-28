<?php

declare(strict_types=1);

namespace AgentBrain\Modules\DataStore;

use AgentBrain\Modules\AgentId\TaskTakers;
use AgentBrain\Modules\Artifacts\ArtifactService;
use AgentBrain\Modules\Artifacts\Cpts;
use AgentBrain\Modules\Artifacts\Versions;
use AgentBrain\Modules\Identity\Capabilities;
use AgentBrain\Modules\Identity\Scopes;
use AgentBrain\Modules\Memory\Routing\RulesClassifier;
use AgentBrain\Modules\Sharing\MembersAddress;
use AgentBrain\Modules\Voice\Access;
use WP_Error;

/**
 * B370: a text an AI wrote for the person to send travels with the task
 * that asks them to send it, instead of staying in a chat.
 *
 * - tioday-task, and an entry of needs_person (TioDayNeeds), take `draft`.
 *   It is saved as a document in the person's own private scope and linked
 *   on the task, in the same call. The person leads the document, so they
 *   can open and edit it; the AI that wrote it owns the text.
 * - Nothing is ever saved to a scope other people read: with no private
 *   scope the call is refused, and says so.
 * - A new task that asks the person to send, post, publish, reply or submit
 *   something, with neither a draft nor a link to one, is refused.
 *   `draft: false` says on purpose that there is no text.
 * - A text is never cut: too long is refused, also in why and how.
 *
 * Code inside the plugin calls TioDay::task() and is not asked.
 */
final class TioDayDraft {

	public const FIELD = 'draft';

	/** On a document: the TíoDay (artifact ID) whose task it was written for. */
	public const META = 'ab_task_draft';

	/** On a document: what the text is, such as email-external. */
	public const META_CONTEXT = 'ab_task_draft_context';

	/** The longest draft, in characters: about 15,000 words. */
	public const MAX = 100000;

	private const MAX_CONTEXT = 60;

	/** Asks to send a text, at the start of a sentence, accents folded. */
	private const VERBS = '(?:please\s+|por favor,?\s+)?(?:re)?(?:send|post(?![\s-]*(?:mortem|office))|publish(?!\s+(?:the\s+|a\s+)?(?:new\s+)?(?:v?\d|release|version|plugin|package|app\b|site|website|page))|reply(?!\s+(?:from|by)\b)|submit|envia|enviar|manda|mandar|publica|publicar|responde|responder|contesta|contestar)\b(?!:)';

	/**
	 * The field as the tools describe it.
	 *
	 * @return array<string, mixed>
	 */
	public static function property(): array {
		return [
			'type'        => [ 'object', 'string', 'boolean' ],
			'description' => 'The full text you wrote for the person to send or publish (a message, email, post, comment or prompt): {"title": "...", "text": "...", "context": "email-external"} or just the text. It is saved as a document in the person\'s private scope and linked on the task, so it does not stay in the chat. A later draft for the same task (its slug) is saved as a new version of it; read the task\'s draft first, the person may have edited it. Up to 100,000 characters, never cut. Required on a new task that asks them to send, post, publish, reply or submit something, unless links has the text; false says there is no text to send.',
			'properties'  => [
				'title'    => [ 'type' => 'string', 'description' => 'Default the task\'s title.' ],
				'text'     => [ 'type' => 'string', 'description' => 'The text exactly as it should be sent.' ],
				'context'  => [ 'type' => 'string', 'description' => 'What it is, such as github-discussion, email-external or slack.' ],
				'language' => [ 'type' => 'string', 'description' => 'The text\'s language, such as en or es.' ],
			],
		];
	}

	/**
	 * The draft $input gives, checked; null when it gives none.
	 *
	 * @param array<string, mixed> $input
	 * @return array{title: string, text: string, context: string, language: string}|null|WP_Error
	 */
	public static function parse( array $input ) {
		$given = $input[ self::FIELD ] ?? null;
		if ( $given === null || $given === false ) {
			return null;
		}
		if ( is_string( $given ) ) {
			$decoded = json_decode( $given, true );
			$given   = is_array( $decoded ) && isset( $decoded['text'] ) ? $decoded : [ 'text' => $given ];
		}
		if ( ! is_array( $given ) || ! is_string( $given['text'] ?? null ) ) {
			return self::invalid( __( 'draft is the text to send, or {title, text, context, language}.', 'tomatio' ) );
		}
		$unknown = array_diff( array_map( 'strval', array_keys( $given ) ), [ 'title', 'text', 'context', 'language' ] );
		if ( $unknown !== [] ) {
			/* translators: %s: fields that are not known. */
			return self::invalid( sprintf( __( 'draft cannot have %s, only title, text, context and language.', 'tomatio' ), implode( ', ', $unknown ) ) );
		}

		$text = trim( str_replace( [ "\r\n", "\r", "\0" ], [ "\n", "\n", '' ], wp_check_invalid_utf8( $given['text'] ) ), "\n\t " );
		if ( $text === '' ) {
			return self::invalid( __( 'draft has no text.', 'tomatio' ) );
		}
		if ( mb_strlen( $text ) > self::MAX ) {
			/* translators: 1: characters given, 2: most characters allowed. */
			return self::invalid( sprintf( __( 'draft has %1$d characters; the most is %2$d. Nothing was written.', 'tomatio' ), mb_strlen( $text ), self::MAX ) );
		}

		return [
			'title'    => TioDay::text( $given['title'] ?? '', TioDay::MAX_TITLE ),
			'text'     => $text,
			'context'  => TioDay::text( $given['context'] ?? '', self::MAX_CONTEXT ),
			'language' => TioDay::text( $given['language'] ?? '', self::MAX_CONTEXT ),
		];
	}

	/**
	 * Why a task cannot be written as the tool sent it, checked before
	 * anything is written; null when it can.
	 *
	 * @param array<string, mixed> $input The input of tioday-task, or an entry of needs_person.
	 */
	public static function refusal( int $artifactId, int $owner, array $input ): ?WP_Error {
		foreach ( [ 'why', 'how' ] as $field ) {
			$length = is_string( $input[ $field ] ?? null ) ? mb_strlen( trim( $input[ $field ] ) ) : 0;
			if ( $length > TioDay::MAX_TEXT ) {
				/* translators: 1: a field's name, 2: characters given, 3: most characters allowed. */
				return self::invalid( sprintf( __( '%1$s has %2$d characters; the most is %3$d. Nothing was written. Put a long text for the person in draft.', 'tomatio' ), $field, $length, TioDay::MAX_TEXT ) );
			}
		}

		$draft = self::parse( $input );
		if ( $draft instanceof WP_Error ) {
			return $draft;
		}
		if ( $draft !== null ) {
			$scope = self::scope( $owner );

			return $scope instanceof WP_Error ? $scope : null;
		}
		if ( ( $input[ self::FIELD ] ?? null ) === false || HooksLogin::active() || ! self::isNew( $artifactId, $input ) || ! self::forPerson( $input ) ) {
			return null;
		}
		if ( ! self::asksToSend( (string) ( $input['title'] ?? '' ), (string) ( $input['why'] ?? '' ) ) || self::linksText( $input['links'] ?? null, $artifactId, $owner ) ) {
			return null;
		}

		return new WP_Error(
			'ab_tioday_draft_missing',
			__( 'Nothing was written: this task asks the person to send something, and the text is not with it. Send the same call again with draft: {"title": "...", "text": "the full text"}; it is saved in their private scope and linked on the task. If the text already is somewhere they can open, link it in links with a label that says "draft". Only when there is no text to send (a file, a form, a button), pass draft: false.', 'tomatio' ),
			[ 'status' => 400 ]
		);
	}

	/**
	 * TioDay::task() with the draft $input gives saved and linked. The
	 * caller has asked refusal() first.
	 *
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>|WP_Error
	 */
	public static function task( int $artifactId, int $owner, array $input ) {
		$draft = self::parse( $input );
		if ( $draft instanceof WP_Error ) {
			return $draft;
		}
		unset( $input[ self::FIELD ] );
		if ( $draft === null ) {
			return TioDay::task( $artifactId, $owner, $input );
		}

		$patch = TioDay::taskPatch( $input );
		if ( $patch instanceof WP_Error ) {
			return $patch;
		}
		$existing = self::existing( $artifactId, $input );
		$title    = $draft['title'] !== '' ? $draft['title'] : (string) ( $patch['title'] ?? $existing['title'] ?? '' );
		$links    = $patch['links'] ?? ( is_array( $existing['links'] ?? null ) ? $existing['links'] : [] );
		if ( $title === '' ) {
			return self::invalid( __( 'A new task needs a title.', 'tomatio' ) );
		}
		$found = $existing === null ? null : TioDayDraftVersions::document( $artifactId, $owner, $existing );
		if ( $found !== null ) {
			// The same document: its link is written again below.
			$links = array_values( array_filter( $links, static fn ( array $link ): bool => $link['url'] !== MembersAddress::url( $found[0] ) ) );
		}
		if ( count( $links ) >= TioDay::MAX_LINKS ) {
			/* translators: %d: most links an item may have. */
			return self::invalid( sprintf( __( 'The draft is linked on the task too, so give at most %d links with it.', 'tomatio' ), TioDay::MAX_LINKS - 1 ) );
		}

		if ( $found !== null ) {
			// B374: a later draft for the same task is a new version.
			if ( $draft['title'] === '' ) {
				$title = (string) get_post_field( 'post_title', $found[0], 'raw' );
			}
			$failed = TioDayDraftVersions::revise( $found, $owner, self::writer( $owner, (int) get_post_meta( $found[0], Cpts::META_SCOPE_ID, true ) ), $title, $draft );
			if ( $failed !== null ) {
				return $failed;
			}
			$documentId = $found[0];
		} else {
			$documentId = self::save( $artifactId, $owner, $title, $draft );
			if ( $documentId instanceof WP_Error ) {
				return $documentId;
			}
		}

		$url = MembersAddress::url( $documentId );
		/* translators: %s: a draft's title. */
		$label = mb_substr( sprintf( __( 'Draft: %s', 'tomatio' ), $title ), 0, TioDay::MAX_NAME );
		$out   = TioDay::task( $artifactId, $owner, $input, [
			'links'     => array_merge( [ [ 'label' => $label, 'url' => $url ] ], $links ),
			self::FIELD => $documentId,
		] );
		if ( ! is_array( $out ) ) {
			if ( $found === null ) {
				self::discard( $documentId );
			}

			return $out;
		}
		$out[ self::FIELD ] = [ 'artifact_id' => $documentId, 'url' => $url ];

		return $out;
	}

	/** Whether $artifactId is a draft saved for a task: its page shows the text without an approval. */
	public static function is( int $artifactId ): bool {
		return (int) get_post_meta( $artifactId, self::META, true ) > 0;
	}

	/** Whether a task's title or why asks to send a text. Free of WordPress for unit tests. */
	public static function asksToSend( string $title, string $why ): bool {
		$title = RulesClassifier::fold( trim( $title ) );
		$why   = RulesClassifier::fold( trim( $why ) );

		return preg_match( '/(?:^|[.!?:;]\s+|\R\s*|\b(?:and|then|y|luego)\s+)' . self::VERBS . '/u', $title ) === 1
			|| preg_match( '/(?:^|[.!?:;]\s+|\R\s*)' . self::VERBS . '/u', $why ) === 1;
	}

	/**
	 * A link to the text: a document of this brain that the person can open,
	 * or a link whose label says it is the draft. Any other page of this
	 * brain, the TíoDay itself included, is not the text.
	 *
	 * @param mixed $links
	 */
	private static function linksText( $links, int $artifactId, int $owner ): bool {
		$links = TioDay::links( $links );
		if ( $links instanceof WP_Error ) {
			return true; // task() says what is wrong with the links.
		}
		$home = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		foreach ( $links as $link ) {
			if ( preg_match( '/\b(?:draft|text|borrador|texto)\b/i', $link['label'] ) === 1 ) {
				return true;
			}
			if ( (string) wp_parse_url( $link['url'], PHP_URL_HOST ) !== $home
				|| preg_match( '#/a/([a-z0-9][a-z0-9-]*)/?$#', (string) wp_parse_url( $link['url'], PHP_URL_PATH ), $m ) !== 1 ) {
				continue;
			}
			$linked = MembersAddress::resolve( $m[1] )['artifact_id'];
			if ( $linked > 0 && $linked !== $artifactId && MembersAddress::canSeeAddress( $owner, $linked ) ) {
				return true;
			}
		}

		return false;
	}

	/** @param array<string, mixed> $input */
	private static function isNew( int $artifactId, array $input ): bool {
		return empty( $input['close'] ) && ( $input['status'] ?? '' ) !== 'done' && self::existing( $artifactId, $input ) === null;
	}

	/**
	 * The stored task $input names by its key or short ID.
	 *
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>|null
	 */
	private static function existing( int $artifactId, array $input ): ?array {
		$named = TioDay::withKey( $artifactId, 'tasks', $input, 'slug' );
		$key   = is_array( $named ) && is_string( $named['slug'] ?? null ) ? strtolower( trim( $named['slug'] ) ) : '';
		$doc   = $key !== '' ? StoreData::get( $artifactId, 'tasks', $key ) : null;

		return is_array( $doc['value'] ?? null ) ? $doc['value'] : null;
	}

	/** @param array<string, mixed> $input */
	private static function forPerson( array $input ): bool {
		$who = is_string( $input['who'] ?? null ) ? trim( $input['who'] ) : '';

		return ( $input['who_can'] ?? '' ) !== 'ai' && ( $who === '' || TaskTakers::named( $who ) === 0 );
	}

	/**
	 * The owner's private scope, which they may write.
	 *
	 * @return int|WP_Error
	 */
	private static function scope( int $owner ) {
		$scopeId = Access::homeScope( $owner );
		if ( $scopeId > 0 && ( new Scopes() )->canWrite( $owner, $scopeId ) ) {
			return $scopeId;
		}

		return new WP_Error(
			'ab_tioday_draft_no_scope',
			/* translators: %s: a person's name. */
			sprintf( __( 'Nothing was written: %s has no private scope of their own here to keep a draft in, and a draft is never saved where others read it. An administrator can make one. Until then, keep the text where they can open it and link it on the task, with a label that says "draft".', 'tomatio' ), TioDay::name( $owner ) ),
			[ 'status' => 409 ]
		);
	}

	/**
	 * The draft as a document of one section, led by the person.
	 *
	 * @param array{title: string, text: string, context: string, language: string} $draft
	 * @return int|WP_Error
	 */
	private static function save( int $artifactId, int $owner, string $title, array $draft ) {
		$scopeId = self::scope( $owner );
		if ( $scopeId instanceof WP_Error ) {
			return $scopeId;
		}
		$actor  = (int) get_current_user_id();
		$writer = self::writer( $owner, $scopeId );

		$service    = new ArtifactService();
		$documentId = $service->createBySystem( wp_slash( $title ), $owner, $scopeId, [ 'task_draft' => $artifactId, 'via_agent' => $actor ] );
		if ( $documentId instanceof WP_Error ) {
			return $documentId;
		}
		update_post_meta( $documentId, self::META, $artifactId );
		TioDayDraftVersions::describe( $documentId, $draft );

		$sectionId = $service->createSection( $owner, $documentId, wp_slash( $title ), $writer !== $owner ? $writer : null );
		$stored    = $sectionId instanceof WP_Error ? $sectionId : $service->updateSection(
			$writer,
			$sectionId,
			TioDayDraftVersions::blocks( $draft['text'] ),
			1
		);
		if ( $stored instanceof WP_Error || $sectionId instanceof WP_Error ) {
			self::discard( $documentId );

			return $stored instanceof WP_Error ? $stored : $sectionId;
		}
		Versions::recordSection( $documentId, $sectionId, $writer, 'Draft' );

		return $documentId;
	}

	/** Who writes the text: the calling AI when it may read the draft's scope, else the person. */
	private static function writer( int $owner, int $scopeId ): int {
		$actor = (int) get_current_user_id();

		return $actor > 0 && user_can( $actor, Capabilities::CAP_USE_MCP ) && ( new Scopes() )->canRead( $actor, $scopeId ) ? $actor : $owner;
	}

	/** Takes back a document this call just made, when its task could not be saved. */
	private static function discard( int $documentId ): void {
		foreach ( ( new ArtifactService() )->outlineSectionIds( $documentId ) as $sectionId ) {
			wp_delete_post( (int) $sectionId, true );
		}
		wp_delete_post( $documentId, true );
	}

	private static function invalid( string $message ): WP_Error {
		return new WP_Error( 'ab_tioday_invalid', $message, [ 'status' => 400 ] );
	}
}
