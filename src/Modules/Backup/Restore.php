<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Backup;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestoreFailed messages are escaped where they are shown (Notices::html(), Ui::callout()).

use AgentBrain\Modules\Forget\ReceiptRepository;
use AgentBrain\Modules\Portability\ArchiveCheck;
use AgentBrain\Modules\Portability\ArchiveReader;
use AgentBrain\Modules\Portability\ExportStore;
use AgentBrain\Modules\Portability\ExtensionIds;
use AgentBrain\Modules\Portability\ImportFailed;
use AgentBrain\Modules\Portability\Principals;
use AgentBrain\Modules\Portability\Restores;
use AgentBrain\Modules\Portability\RestoreWriter;
use AgentBrain\Modules\Portability\Wipe;

/**
 * #1297: restores a backup, from the Backups page (RestoreActions).
 *
 * A backup holds a full PCP archive of the brain (PcpStage) beside its SQL
 * dump and Markdown pages. Restoring reads that archive with the writer
 * that migrates a brain (Portability\Restores, RestoreWriter), rather than
 * replaying the SQL: the SQL dump covers only the ab_* tables, not the
 * posts, scopes and accounts a brain also lives in, and replaying it would
 * be a second, untested way of writing a brain. One writer, one set of
 * checks, tested by every migration.
 *
 * In order, and nothing changes before the last check passes:
 *  1. administrators only (ab_manage and manage_options), with a nonce at
 *     the caller;
 *  2. the backup is decrypted and unpacked into a private temp directory:
 *     a wrong key or a damaged file stops here (Encryptor authenticates
 *     every chunk);
 *  3. a backup taken before a completed forget is refused: restoring it
 *     would bring back what was forgotten;
 *  4. a dry run, inside a transaction that is always rolled back, of
 *     emptying the brain and writing the archive, so every check of the
 *     writer runs against the state it will really meet;
 *  5. the undo backup (UndoBackups): a fresh backup of the brain as it is,
 *     kept here and sent to the cloud when connected; no undo backup, no
 *     restore;
 *  6. emptying the brain (Wipe) and writing the archive, in ONE
 *     transaction: when anything fails the brain is left as it was;
 *  7. one backup.restore audit entry (the ledger records it too), with
 *     who, which backup, the undo backup and counts.
 *
 * A backup of this brain (decrypted with its own key) is restored over it:
 * accounts take their identities back (#582), and its audit log and forget
 * receipts stay live. A backup of another brain (its key given) is a
 * migration: it needs an empty brain, exactly as Migrate a brain here.
 */
final class Restore {

	public const AUDIT_EVENT = 'backup.restore';

	public static function canRestore(int $userId): bool {
		return $userId > 0 && user_can($userId, AdminActions::CAPABILITY) && Restores::canRestore($userId);
	}

	/**
	 * Decrypts $encryptedBlobPath (with the site's ab_backup_key, or $key)
	 * and unpacks the tar into a fresh temp directory. Throws (never
	 * silently no-ops) when the key is missing, decryption fails, or the
	 * file cannot be unpacked. The caller removes the directory.
	 *
	 * @param string|null $key Raw key bytes of another brain's backup.
	 * @return array{dir:string, files:array<int,string>}
	 */
	public static function unpack(string $encryptedBlobPath, ?string $key = null): array {
		if ($key === null) {
			if (! KeyManager::exists()) {
				throw new \RuntimeException('No ab_backup_key is present on this site; cannot decrypt any backup.');
			}
			$key = KeyManager::getOrCreateKey();
		}

		$base    = function_exists('get_temp_dir') ? get_temp_dir() : sys_get_temp_dir();
		$destDir = rtrim($base, '/') . '/ab-restore-' . bin2hex(random_bytes(8));

		if (! mkdir($destDir, 0700, true) && ! is_dir($destDir)) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- internal file path, not user-facing output.
			throw new \RuntimeException("Unable to create restore directory: {$destDir}");
		}

		$tarPath = $destDir . '.tar';

		try {
			Encryptor::decryptFile($encryptedBlobPath, $tarPath, $key);
			$files = TarReader::extractTo($tarPath, $destDir);
		} catch (\Throwable $e) {
			ExportStore::removeTree($destDir);

			throw $e;
		} finally {
			@unlink($tarPath);
		}

		return [
			'dir'   => $destDir,
			'files' => $files,
		];
	}

	/**
	 * What the backup holds and whether it can be restored here, without
	 * changing anything (step 1 to 4).
	 *
	 * @param string|null $key Raw key bytes of another brain's backup; null for this brain's.
	 * @return array{same_brain:bool, exported_at:string, memories:int, pages:int, documents:int, scopes:int, people:int, agents:int, errors:array<int, string>, notes:array<int, string>}
	 * @throws RestoreFailed When the backup cannot be read at all.
	 */
	public static function preview(string $blobPath, int $userId, ?string $key = null): array {
		self::authorize($userId);

		$opened = self::open($blobPath, $key);
		try {
			$summary = self::summarize($opened['archive']);
			$summary['same_brain'] = $key === null;
			if ($summary['errors'] === []) {
				$summary['errors'] = self::guards($summary, $key === null);
			}
			if ($summary['errors'] === []) {
				$summary['errors'] = self::dryRun($opened['archive'], $userId, $summary['principals'], $key === null);
			}
			unset($summary['principals']);
			$summary['notes'] = $key === null
				? ['This brain\'s content is replaced by the backup. Accounts, passwords, connections, share links, the audit log and the ledger stay as they are.']
				: ['A backup of another brain is migrated into this empty brain. People and agents in it are unbound until an administrator binds them on the Principals screen.'];

			return $summary;
		} finally {
			ExportStore::removeTree($opened['dir']);
		}
	}

	/**
	 * Restores the backup (step 1 to 7).
	 *
	 * @param string $label What the backup is, for the audit entry ("cloud:<id>", "undo:<id>", "file").
	 * @return array{undo:?array<string, mixed>, counts:array<string, int>}
	 * @throws RestoreFailed With a message that says whether anything changed.
	 */
	public static function apply(string $blobPath, int $userId, ?string $key = null, string $label = 'file'): array {
		self::authorize($userId);

		$started = microtime(true);
		$undo    = null;
		$writing = false;

		try {
			$opened = self::open($blobPath, $key);
		} catch (RestoreFailed $e) {
			self::audit($userId, 'error', $label, null, ['message' => $e->getMessage()], $started);

			throw $e;
		}

		try {
			$summary = self::summarize($opened['archive']);
			$errors  = $summary['errors'] !== [] ? $summary['errors'] : self::guards($summary, $key === null);
			if ($errors === []) {
				$errors = self::dryRun($opened['archive'], $userId, $summary['principals'], $key === null);
			}
			if ($errors !== []) {
				throw new RestoreFailed(implode(' ', array_slice($errors, 0, 5)));
			}

			$sameBrain = $key === null;
			if ($sameBrain && Restores::notEmpty(true) !== []) {
				$undo = UndoBackups::take($userId);
			}

			$options = self::options($summary['principals'], $userId, $sameBrain);
			$writing = true;
			$result  = self::atomic(static function () use ($opened, $userId, $options, $sameBrain): array {
				if ($sameBrain) {
					Wipe::run();
				}
				$run = ( new Restores() )->run($opened['archive'], $userId, $options);
				if ($run['errors'] !== []) {
					throw new RestoreFailed(implode(' ', array_slice($run['errors'], 0, 5)));
				}

				return $run;
			});
		} catch (\Throwable $e) {
			$message = $writing
				? 'The restore failed and was rolled back; the brain is as it was. ' . $e->getMessage()
				: 'Nothing was changed: ' . $e->getMessage();
			self::audit($userId, 'error', $label, $undo, ['message' => $message], $started);

			throw new RestoreFailed($message, 0, $e);
		} finally {
			ExportStore::removeTree($opened['dir']);
		}

		Wipe::sweepUploadFiles();
		wp_cache_flush();

		$counts = [
			'memories'  => $summary['memories'],
			'pages'     => $summary['pages'],
			'documents' => $summary['documents'],
			'scopes'    => $summary['scopes'],
			'people'    => $summary['people'],
			'agents'    => $summary['agents'],
		];
		self::audit($userId, 'ok', $label, $undo, $counts + ['import' => (string) ($result['report']['id'] ?? '')], $started);

		return ['undo' => $undo, 'counts' => $counts];
	}

	/**
	 * @return array{dir:string, archive:string}
	 * @throws RestoreFailed
	 */
	private static function open(string $blobPath, ?string $key): array {
		if ($key !== null && strlen($key) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES) {
			throw new RestoreFailed('That is not a backup key: a key file holds one line of base64. Nothing was changed.');
		}

		try {
			$unpacked = self::unpack($blobPath, $key);
		} catch (\Throwable $e) {
			throw new RestoreFailed('This backup cannot be decrypted with ' . ($key === null ? 'this brain\'s backup key' : 'the key you gave') . ', or the file is damaged. Nothing was changed.', 0, $e);
		}

		$archive = PcpStage::find($unpacked['dir']);
		if ($archive === null) {
			ExportStore::removeTree($unpacked['dir']);
			throw new RestoreFailed('This backup has no full archive in it (it was made before restoring was possible, or the archive could not be built), so it cannot be restored from this page. Nothing was changed.');
		}

		return ['dir' => $unpacked['dir'], 'archive' => $archive];
	}

	/**
	 * @return array{exported_at:string, memories:int, pages:int, documents:int, scopes:int, people:int, agents:int, errors:array<int, string>, principals:array<int, string>}
	 */
	private static function summarize(string $archive): array {
		$out = ['exported_at' => '', 'memories' => 0, 'pages' => 0, 'documents' => 0, 'scopes' => 0, 'people' => 0, 'agents' => 0, 'errors' => [], 'principals' => []];

		$work = ( new ExportStore() )->stagingDir(true);
		try {
			try {
				$present = ArchiveReader::unpack($archive, $work . '/archive');
			} catch (ImportFailed $e) {
				$out['errors'][] = $e->getMessage();

				return $out;
			}
			$check = ArchiveCheck::run($work . '/archive', $present);
			$out['errors'] = array_values(array_map('strval', $check['errors']));

			$out['exported_at'] = (string) ($check['manifest']['exported_at'] ?? '');
			foreach ($check['pages'] as $page) {
				if (RestoreWriter::isRowPage((array) $page['frontmatter'])) {
					++$out['memories'];
				} else {
					++$out['pages'];
				}
			}
			$docs = preg_quote(ExtensionIds::path(ExtensionIds::DOC), '#');
			foreach ((array) $check['extension_files'] as $path) {
				if (preg_match('#^' . $docs . 'artifacts/[0-9]+\.json$#', (string) $path) === 1) {
					++$out['documents'];
				}
			}
			$out['scopes'] = count((array) ($check['context']['partitions'] ?? []));
			foreach ((array) ($check['context']['principals'] ?? []) as $principal) {
				$id = (string) ($principal['id'] ?? '');
				$out['principals'][] = $id;
				if (($principal['status'] ?? '') === Principals::STATUS_REMOVED) {
					continue;
				}
				if (str_starts_with($id, 'human:')) {
					++$out['people'];
				} elseif (str_starts_with($id, 'agent:')) {
					++$out['agents'];
				}
			}
		} finally {
			ExportStore::removeTree($work);
		}

		return $out;
	}

	/**
	 * Refusals of this flow on top of the writer's own checks.
	 *
	 * @param array{exported_at:string} $summary
	 * @return array<int, string>
	 */
	private static function guards(array $summary, bool $sameBrain): array {
		$taken = strtotime($summary['exported_at']);
		if ($taken === false) {
			return ['The backup does not say when it was made.'];
		}

		// A forget erases its subject from the brain; a backup taken before it still holds that.
		$latest = ReceiptRepository::recent(1)[0]['created'] ?? null;
		if ($sameBrain && is_string($latest) && strtotime($latest . ' UTC') !== false && strtotime($latest . ' UTC') > $taken) {
			return [sprintf('This backup was made before a forget on %s, so restoring it would bring back what was forgotten.', $latest . ' UTC')];
		}

		return [];
	}

	/**
	 * The writer's own dry run, against the brain as the restore will meet
	 * it: emptied, in a transaction that is always rolled back.
	 *
	 * @param array<int, string> $principals
	 * @return array<int, string>
	 */
	private static function dryRun(string $archive, int $userId, array $principals, bool $sameBrain): array {
		$options = self::options($principals, $userId, $sameBrain) + ['dry_run' => true];

		try {
			$errors = self::atomic(
				static function () use ($archive, $userId, $options, $sameBrain): array {
					if ($sameBrain) {
						Wipe::run();
					}

					return ( new Restores() )->run($archive, $userId, $options)['errors'];
				},
				true
			);
		} catch (ImportFailed $e) {
			$errors = [$e->getMessage()];
		}
		wp_cache_flush();

		return array_values(array_map('strval', $errors));
	}

	/**
	 * @param array<int, string> $principals
	 * @return array{bind_as:string, adopt_accounts:bool, same_brain:bool}
	 */
	private static function options(array $principals, int $userId, bool $sameBrain): array {
		$own = Principals::idFor($userId);

		return [
			// The administrator restoring carries on as the person they are in the backup.
			'bind_as'        => $sameBrain && $own !== null && in_array($own, $principals, true) && str_starts_with($own, 'human:') ? $own : '',
			// Every other account takes its own identity back (#582).
			'adopt_accounts' => $sameBrain,
			'same_brain'     => $sameBrain,
		];
	}

	/**
	 * Runs $work in one transaction that holds the restore's own (the
	 * writer's Transaction becomes a savepoint inside it): a throw rolls
	 * back everything, the emptying included. With $rollback (the dry run)
	 * it is rolled back even when $work succeeds.
	 *
	 * @template T
	 * @param callable(): T $work
	 * @return T
	 */
	private static function atomic(callable $work, bool $rollback = false) {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- fixed statements, no values.
		$outer = (string) $wpdb->get_var('SELECT @@autocommit') !== '0';
		if ($outer) {
			$wpdb->query('SET autocommit = 0');
			$wpdb->query('START TRANSACTION');
		} else {
			$wpdb->query('SAVEPOINT ab_backup_restore');
		}

		try {
			$result = $work();
		} catch (\Throwable $e) {
			$wpdb->query($outer ? 'ROLLBACK' : 'ROLLBACK TO SAVEPOINT ab_backup_restore');
			if ($outer) {
				$wpdb->query('SET autocommit = 1');
			}
			wp_cache_flush();

			throw $e;
		}

		if ($rollback) {
			$wpdb->query($outer ? 'ROLLBACK' : 'ROLLBACK TO SAVEPOINT ab_backup_restore');
		} else {
			$wpdb->query($outer ? 'COMMIT' : 'RELEASE SAVEPOINT ab_backup_restore');
		}
		if ($outer) {
			$wpdb->query('SET autocommit = 1');
		}
		// phpcs:enable

		return $result;
	}

	private static function authorize(int $userId): void {
		if (! self::canRestore($userId)) {
			throw new RestoreFailed('Only administrators can restore a backup. Nothing was changed.');
		}
	}

	/**
	 * @param array<string, mixed>|null $undo
	 * @param array<string, mixed>      $meta
	 */
	private static function audit(int $userId, string $status, string $label, ?array $undo, array $meta, float $started): void {
		\AgentBrain\Core\Hooks::action('audit', [
			'actor_id'    => max(0, $userId),
			'event'       => self::AUDIT_EVENT,
			'status'      => $status,
			'object_type' => 'backup',
			'object_id'   => $label,
			'meta'        => $meta + ['undo_backup' => $undo['id'] ?? null, 'undo_cloud' => ($undo['cloud'] ?? '') !== '' ? $undo['cloud'] : null],
			'duration_ms' => (int) round((microtime(true) - $started) * 1000),
		]);
	}
}

