<?php

declare(strict_types=1);

namespace AgentBrain\Modules\DataStore;

use AgentBrain\Modules\Admin\HomeWorkspace;
use AgentBrain\Modules\Artifacts\ArtifactService;
use AgentBrain\Modules\Artifacts\Cpts;
use AgentBrain\Modules\Artifacts\Stages;
use AgentBrain\Modules\Artifacts\Versions;
use AgentBrain\Modules\Voice\Contexts;
use AgentBrain\Modules\Voice\Measure;
use AgentBrain\Modules\Voice\Service as Voice;
use WP_Error;

/**
 * B374: what happens to a task's draft (TioDayDraft) after it was saved.
 *
 * - A later draft for the same task is a new version of the same document.
 * - The TíoDay's person sees the text on the task, with Copy and Edit: the
 *   `drafts` feed. It answers its person only; the text never enters the
 *   TíoDay's own store, which its keepers read too. An edit is saved as a
 *   version of the document (tomatio/store_feed_write), by the person.
 * - What the person changed is measured into their voice profile once, when
 *   the task is done or an AI writes a newer version: the AI's last text
 *   against the person's. Only their own edits on the page count, never an
 *   AI's, and nothing is learned from a cancelled task, or when the context
 *   or the language is not known.
 */
final class TioDayDraftVersions {

	/** The page's feed: one entry per open task with a draft, under the task's key. */
	public const COLLECTION = 'drafts';

	/** On a document: its language, when the AI said it. */
	public const META_LANGUAGE = 'ab_task_draft_language';

	/** On a document: {from, to}, the section versions before and after the person's edit, until it is learned. */
	public const META_EDIT = 'ab_task_draft_edit';

	/** Drafts on the page, at most. */
	private const LIST_MAX = 50;

	public static function register(): void {
		add_filter( 'tomatio/store_feed', [ self::class, 'feed' ], 10, 4 );
		add_filter( 'tomatio/store_feed_write', [ self::class, 'edit' ], 10, 7 );
		add_action( 'tomatio/store_written', [ self::class, 'written' ], 20, 4 );
	}

	/**
	 * tomatio/store_feed: a TíoDay's `drafts`, for its person only.
	 *
	 * @param mixed $docs
	 * @return mixed
	 */
	public static function feed( $docs, int $artifactId, string $collection, int $viewerId ) {
		if ( $collection !== self::COLLECTION || ! TioDayIds::isTioDay( $artifactId ) ) {
			return $docs;
		}
		if ( ! self::isPerson( $artifactId, $viewerId ) ) {
			return [];
		}

		$out = [];
		foreach ( StoreData::list( $artifactId, 'tasks' ) as $doc ) {
			$value = is_array( $doc['value'] ?? null ) ? $doc['value'] : [];
			$entry = ( $value['status'] ?? '' ) === 'done' ? null : self::entry( $artifactId, $viewerId, $value );
			if ( $entry !== null ) {
				$out[] = [ 'key' => (string) $doc['key'], 'value' => $entry ];
			}
			if ( count( $out ) >= self::LIST_MAX ) {
				break;
			}
		}

		return $out;
	}

	/**
	 * tomatio/store_feed_write: the person saved their edit of a draft.
	 *
	 * @param mixed $saved
	 * @param mixed $patch {text}
	 * @return mixed
	 */
	public static function edit( $saved, int $artifactId, string $collection, string $key, $patch, ?int $expected, int $viewerId ) {
		if ( $collection !== self::COLLECTION || ! TioDayIds::isTioDay( $artifactId ) ) {
			return $saved;
		}
		$task  = self::isPerson( $artifactId, $viewerId ) ? StoreData::get( $artifactId, 'tasks', $key ) : null;
		$value = is_array( $task['value'] ?? null ) ? $task['value'] : [];
		$found = ( $value['status'] ?? '' ) === 'done' ? null : self::document( $artifactId, $viewerId, $value );
		if ( $found === null ) {
			return new WP_Error( 'not_found', __( 'This task has no draft you can edit.', 'tomatio' ), [ 'status' => 404 ] );
		}
		$text  = is_array( $patch ) && is_string( $patch['text'] ?? null ) ? $patch['text'] : '';
		$draft = TioDayDraft::parse( [ TioDayDraft::FIELD => [ 'text' => $text ] ] );
		if ( ! is_array( $draft ) ) {
			return $draft instanceof WP_Error ? $draft : new WP_Error( 'ab_tioday_invalid', __( 'draft has no text.', 'tomatio' ), [ 'status' => 400 ] );
		}

		[ $documentId, $sectionId ] = $found;
		$version                    = self::version( $sectionId );
		if ( $expected !== null && $expected !== $version ) {
			return new WP_Error( 'version_conflict', __( 'A newer version of this draft was saved meanwhile.', 'tomatio' ), [ 'status' => 409 ] );
		}
		if ( $draft['text'] !== self::text( $documentId ) ) {
			// The text being changed must be in the history, to learn from.
			Versions::recordSection( $documentId, $sectionId, (int) get_post_meta( $sectionId, Cpts::META_LAST_WRITER, true ) );
			$to = self::write( $documentId, $sectionId, $viewerId, $draft['text'], __( 'Edited on the task', 'tomatio' ) );
			if ( $to instanceof WP_Error ) {
				return $to;
			}
			// Several edits in a row are one: from the AI's text to the last.
			$open = get_post_meta( $documentId, self::META_EDIT, true );
			$from = is_array( $open ) && (int) ( $open['to'] ?? 0 ) === $version ? (int) $open['from'] : $version;
			update_post_meta( $documentId, self::META_EDIT, [ 'from' => $from, 'to' => $to ] );
		}

		return self::entry( $artifactId, $viewerId, $value );
	}

	/**
	 * tomatio/store_written: a task was closed. What its person changed in
	 * the draft is learned; a cancelled task teaches nothing.
	 *
	 * @param mixed $value
	 */
	public static function written( int $artifactId, string $collection, string $key, $value ): void {
		if ( $collection !== 'tasks' || ! is_array( $value ) || ( $value['status'] ?? '' ) !== 'done' || (int) ( $value[ TioDayDraft::FIELD ] ?? 0 ) <= 0 || ! TioDayIds::isTioDay( $artifactId ) ) {
			return;
		}
		$owner = (int) get_post_meta( $artifactId, HomeWorkspace::META_OWNER, true );
		$found = self::document( $artifactId, $owner, $value );
		if ( $found === null ) {
			return;
		}
		if ( ( $value['flow'] ?? '' ) === 'cancelled' ) {
			delete_post_meta( $found[0], self::META_EDIT );

			return;
		}
		self::learn( $found[0], $found[1], $owner );
	}

	/**
	 * The document and section of the draft a stored task holds, when it is
	 * $owner's draft for this TíoDay and may still be written; else null.
	 *
	 * @param array<string, mixed> $task
	 * @return array{0: int, 1: int}|null
	 */
	public static function document( int $artifactId, int $owner, array $task ): ?array {
		$documentId = (int) ( $task[ TioDayDraft::FIELD ] ?? 0 );
		$post       = $documentId > 0 ? get_post( $documentId ) : null;
		if ( ! $post instanceof \WP_Post || $post->post_type !== Cpts::ARTIFACT_POST_TYPE || $post->post_status === 'trash'
			|| (int) get_post_meta( $documentId, TioDayDraft::META, true ) !== $artifactId
			|| (int) get_post_meta( $documentId, Cpts::META_LEAD_AGENT, true ) !== $owner ) {
			return null;
		}
		$sectionId = (int) ( ( new ArtifactService() )->outlineSectionIds( $documentId )[0] ?? 0 );

		return $sectionId > 0 && Stages::sectionIsEditable( $sectionId ) ? [ $documentId, $sectionId ] : null;
	}

	/**
	 * An AI's later draft for the same task, as a new version. What the
	 * person had changed in the version before it is learned first.
	 *
	 * @param array{0: int, 1: int}                                                $found As document() gives it.
	 * @param array{title: string, text: string, context: string, language: string} $draft
	 */
	public static function revise( array $found, int $owner, int $writer, string $title, array $draft ): ?WP_Error {
		[ $documentId, $sectionId ] = $found;
		self::learn( $documentId, $sectionId, $owner );
		if ( $draft['text'] !== self::text( $documentId ) ) {
			$written = self::write( $documentId, $sectionId, $writer, $draft['text'], 'Draft' );
			if ( $written instanceof WP_Error ) {
				return $written;
			}
		}
		if ( $title !== '' && $title !== get_post( $documentId )->post_title ) {
			wp_update_post( [ 'ID' => $documentId, 'post_title' => wp_slash( $title ) ] );
		}
		self::describe( $documentId, $draft );

		return null;
	}

	/**
	 * Keeps what the AI said the text is.
	 *
	 * @param array{context: string, language: string} $draft
	 */
	public static function describe( int $documentId, array $draft ): void {
		foreach ( [ TioDayDraft::META_CONTEXT => $draft['context'], self::META_LANGUAGE => $draft['language'] ] as $meta => $said ) {
			if ( $said !== '' ) {
				update_post_meta( $documentId, $meta, wp_slash( $said ) );
			}
		}
	}

	/**
	 * The text as one code block, which keeps line breaks and Markdown as
	 * written. The block builder leaves an entity as it is, so an ampersand
	 * is written out here: a text that says &amp;lt; reads back as &amp;lt;.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function blocks( string $text ): array {
		return [ [ 'name' => 'core/code', 'attributes' => [ 'content' => str_replace( '&', '&amp;', $text ) ] ] ];
	}

	/** The draft's text now, exactly as it should be sent. */
	public static function text( int $documentId ): string {
		$sectionId = (int) ( ( new ArtifactService() )->outlineSectionIds( $documentId )[0] ?? 0 );

		return self::plain( $sectionId > 0 ? (string) get_post_field( 'post_content', $sectionId, 'raw' ) : '' );
	}

	/** The text in a section's stored markup. Free of WordPress for unit tests. */
	public static function plain( string $markup ): string {
		$text = (string) preg_replace( [ '/\s*<!--.*?-->\s*/s', '#<br\s*/?>#i', '#</(?:p|h[1-6]|li|pre)>\s*#i' ], [ '', "\n", "\n\n" ], $markup );

		return trim( html_entity_decode( (string) preg_replace( '/<[^>]*>/', '', $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ), "\n\t " );
	}

	/**
	 * Saves $text as $writer's. The section goes to whoever wrote last, so
	 * an AI that did not write it can send a later draft, and one that did
	 * does not write over the person's edit unasked.
	 *
	 * @return int|WP_Error The section's new version.
	 */
	private static function write( int $documentId, int $sectionId, int $writer, string $text, string $note ) {
		$before = get_post_meta( $sectionId, Cpts::META_SECTION_OWNER, true );
		update_post_meta( $sectionId, Cpts::META_SECTION_OWNER, $writer );
		$stored = ( new ArtifactService() )->updateSection( $writer, $sectionId, self::blocks( $text ), self::version( $sectionId ) );
		if ( $stored instanceof WP_Error ) {
			update_post_meta( $sectionId, Cpts::META_SECTION_OWNER, $before );

			return $stored;
		}
		Versions::recordSection( $documentId, $sectionId, $writer, $note );

		return (int) $stored['version'];
	}

	/** Measures the person's open edit into their voice profile, once. */
	private static function learn( int $documentId, int $sectionId, int $owner ): void {
		$edit = get_post_meta( $documentId, self::META_EDIT, true );
		if ( ! is_array( $edit ) ) {
			return;
		}
		delete_post_meta( $documentId, self::META_EDIT );

		$before  = Versions::sectionSnapshot( $documentId, $sectionId, (int) ( $edit['from'] ?? 0 ) );
		$after   = Versions::sectionSnapshot( $documentId, $sectionId, (int) ( $edit['to'] ?? 0 ) );
		$context = Contexts::normalize( (string) get_post_meta( $documentId, TioDayDraft::META_CONTEXT, true ) );
		if ( $before === null || $after === null || $context === '' || $context === Contexts::GLOBAL_CONTEXT ) {
			return;
		}
		$texts = [ 'before' => self::plain( $before['content'] ), 'after' => self::plain( $after['content'] ) ];
		$said  = (string) get_post_meta( $documentId, self::META_LANGUAGE, true );
		// Never measured as English for want of knowing.
		$language = $said !== '' ? $said : Measure::guessLanguage( $texts['after'] );
		if ( $texts['before'] === $texts['after'] || $language === '' ) {
			return;
		}

		// The edit is the person's own; the task may be closed from a page
		// request, which has no current user, or by their AI.
		$current = (int) get_current_user_id();
		wp_set_current_user( $owner );
		try {
			Voice::learn( [ 'owner' => $owner, 'context' => $context, 'language' => $language, 'edit' => $texts ] );
		} finally {
			wp_set_current_user( $current );
		}
	}

	/**
	 * @param array<string, mixed> $task
	 * @return array<string, mixed>|null
	 */
	private static function entry( int $artifactId, int $owner, array $task ): ?array {
		$found = self::document( $artifactId, $owner, $task );
		if ( $found === null ) {
			return null;
		}

		$version = self::version( $found[1] );
		$edit    = get_post_meta( $found[0], self::META_EDIT, true );

		return [
			'title'   => (string) get_post_field( 'post_title', $found[0], 'raw' ),
			'text'    => self::text( $found[0] ),
			'version' => $version,
			'edited'  => is_array( $edit ) && (int) ( $edit['to'] ?? 0 ) === $version,
			'at'      => (string) get_post_field( 'post_modified_gmt', $found[1], 'raw' ),
		];
	}

	private static function version( int $sectionId ): int {
		return max( 1, (int) get_post_meta( $sectionId, Cpts::META_VERSION, true ) );
	}

	private static function isPerson( int $artifactId, int $userId ): bool {
		return $userId > 0 && $userId === (int) get_post_meta( $artifactId, HomeWorkspace::META_OWNER, true );
	}
}
