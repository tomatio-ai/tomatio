<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Portability;

use AgentBrain\Core\Db;
use AgentBrain\Modules\Artifacts\Cpts as ArtifactCpts;
use AgentBrain\Modules\Comments\Cpt as CommentCpt;
use AgentBrain\Modules\DataStore\StoreData;
use AgentBrain\Modules\DataStore\StoreHistory;
use AgentBrain\Modules\DataStore\StoreSeats;
use AgentBrain\Modules\Identity\DefaultScope;
use AgentBrain\Modules\Identity\Scopes;
use AgentBrain\Modules\Memory\Cpts;
use AgentBrain\Modules\Memory\MemoryRepository;
use AgentBrain\Modules\Projects\Repository as ProjectRepository;
use AgentBrain\Modules\Recall\Orientation;
use AgentBrain\Modules\Review\HandoffCpt;
use AgentBrain\Modules\Uploads\UploadStore;

/**
 * #1297: empties this brain's TomaTío content so a backup of it can be
 * restored over it (Backup\Restore). It removes exactly what a restore
 * writes (RestoreWriter, ExtensionRestore, StoreRestore, ProjectsRestore)
 * and what Restores::notEmpty() looks for, nothing else:
 *
 *  - memory rows and their links, the page index and data kept from a
 *    migration;
 *  - knowledge, procedures, artifacts, sections, handoffs, comments and
 *    compiled documents, with their revisions, meta and scope terms;
 *  - scopes, the grants to them (user meta) and projects;
 *  - the page store and upload records (their files are swept by
 *    sweepUploadFiles() once the restore has committed);
 *  - house rules, waiting agent proposals and the default scope mark;
 *  - registry rows of people and agents whose account no longer exists,
 *    so the archive can bring them back.
 *
 * Kept as they are: accounts, roles and passwords; connections (OAuth
 * clients and tokens, application passwords); the registry rows of
 * existing accounts (the restore lets each account take its archive
 * identity over again, #582); forget receipts and erasure tombstones; the
 * audit log and the ledger; share links (artifacts keep their ids, so they
 * keep working); the brain's settings.
 *
 * Direct SQL, no hooks, like the writer: deleting through wp_delete_post()
 * would fire the listeners that notify, propose and record each deletion.
 * The caller runs this inside the restore's transaction, so a restore that
 * fails leaves the brain as it was.
 */
final class Wipe {

	public static function run(): void {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table names only; values go through prepare().
		$tables = [
			MemoryRepository::memoryTable(),
			MemoryRepository::linksTable(),
			PageIndex::table(),
			Kept::table(),
			UploadStore::table(),
			StoreData::table(),
			StoreHistory::table(),
			StoreSeats::table(),
			ProjectRepository::links(),
			ProjectRepository::projects(),
		];
		foreach ($tables as $table) {
			$wpdb->query("DELETE FROM {$table}");
		}

		self::posts();
		self::scopes();

		// Principals whose account is gone: the archive brings them back.
		foreach (Db::getResults('SELECT principal_id, user_id FROM ' . Principals::table()) as $row) {
			$id = (string) $row['principal_id'];
			if (! str_starts_with($id, 'human:') && ! str_starts_with($id, 'agent:')) {
				continue;
			}
			$userId = (int) $row['user_id'];
			$exists = $userId > 0 && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->users} WHERE ID = %d", $userId)) > 0;
			if (! $exists) {
				$wpdb->delete(Principals::table(), ['principal_id' => $id], ['%s']);
			}
		}
		// phpcs:enable

		delete_option(Orientation::OPTION_HOUSE_RULES);
		delete_option('agent_brain_agent_proposals');
		update_option(DefaultScope::OPTION, 0, false);

		wp_cache_flush();
	}

	/**
	 * Upload files that no upload record names any more, once a restore has
	 * committed (the restore wrote its own under new names). Never inside
	 * the transaction: a file deleted there would not come back on rollback.
	 */
	public static function sweepUploadFiles(): int {
		$base = UploadStore::baseDir();
		if (! is_dir($base)) {
			return 0;
		}

		$keep = [];
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		foreach (Db::getResults('SELECT artifact_id, stored_name FROM ' . UploadStore::table()) as $row) {
			$keep[(int) $row['artifact_id'] . '/' . (string) $row['stored_name']] = true;
		}

		$removed = 0;
		foreach ((array) glob($base . '/*', GLOB_ONLYDIR) as $dir) {
			$artifact = basename((string) $dir);
			if (preg_match('/^[0-9]+$/', $artifact) !== 1) {
				continue;
			}
			foreach ((array) glob($dir . '/*') as $file) {
				$name = basename((string) $file);
				if (! is_file((string) $file) || $name === 'index.php' || str_starts_with($name, '.') || isset($keep[$artifact . '/' . $name])) {
					continue;
				}
				wp_delete_file((string) $file);
				++$removed;
			}
		}

		return $removed;
	}

	private static function posts(): void {
		global $wpdb;

		$types = array_merge(Cpts::postTypes(), [ArtifactCpts::ARTIFACT_POST_TYPE, ArtifactCpts::SECTION_POST_TYPE, HandoffCpt::POST_TYPE, CommentCpt::POST_TYPE]);
		$in    = implode(', ', array_fill(0, count($types), '%s'));

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery -- Db::prepare() is the enforcement point.
		$ids = array_map(static fn (array $row): int => (int) $row['ID'], Db::getResults("SELECT ID FROM {$wpdb->posts} WHERE post_type IN ({$in})", $types));
		// Compiled documents are ordinary posts that name their artifact.
		foreach (Db::getResults("SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s", ['ab_compiled_from']) as $row) {
			$ids[] = (int) $row['post_id'];
		}
		$ids = array_values(array_unique(array_filter($ids)));

		foreach (array_chunk($ids, 500) as $chunk) {
			$list = implode(', ', array_fill(0, count($chunk), '%d'));
			foreach (Db::getResults("SELECT ID FROM {$wpdb->posts} WHERE post_parent IN ({$list}) AND post_type = 'revision'", $chunk) as $row) {
				$ids[] = (int) $row['ID'];
			}
		}

		foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
			$list = implode(', ', array_map('intval', $chunk));
			$wpdb->query("DELETE FROM {$wpdb->postmeta} WHERE post_id IN ({$list})");
			$wpdb->query("DELETE FROM {$wpdb->term_relationships} WHERE object_id IN ({$list})");
			$wpdb->query("DELETE FROM {$wpdb->posts} WHERE ID IN ({$list})");
		}
		// phpcs:enable
	}

	private static function scopes(): void {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery -- Db::prepare() is the enforcement point.
		$rows = Db::getResults("SELECT term_id, term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s", [Scopes::TAXONOMY]);
		if ($rows !== []) {
			$terms = implode(', ', array_map(static fn (array $row): int => (int) $row['term_id'], $rows));
			$tts   = implode(', ', array_map(static fn (array $row): int => (int) $row['term_taxonomy_id'], $rows));
			$wpdb->query("DELETE FROM {$wpdb->term_relationships} WHERE term_taxonomy_id IN ({$tts})");
			$wpdb->query("DELETE FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id IN ({$tts})");
			$wpdb->query("DELETE FROM {$wpdb->termmeta} WHERE term_id IN ({$terms})");
			// A term shared with another taxonomy keeps its name row.
			$wpdb->query("DELETE FROM {$wpdb->terms} WHERE term_id IN ({$terms}) AND term_id NOT IN (SELECT term_id FROM {$wpdb->term_taxonomy})");
		}

		$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->usermeta} WHERE meta_key IN (%s, %s)", Scopes::META_READ_SCOPES, Scopes::META_WRITE_SCOPES));
		// phpcs:enable
	}
}
