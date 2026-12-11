<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Ledger;

/**
 * #1264: the readable parts of an evidence bundle, report.html and
 * README.md. Pure: no WordPress calls, so the unit suite covers them.
 *
 * report.html is one static page: no scripts, no stylesheets or images
 * from elsewhere, so it opens the same offline, years later, in any
 * browser.
 */
final class EvidenceReport {

	/**
	 * @param array<string, mixed> $context brain, filter, entries, batches, signoffs, users, unsealed, generated
	 */
	public static function render(array $context): string {
		$brain    = is_array($context['brain'] ?? null) ? $context['brain'] : [];
		$filter   = is_array($context['filter'] ?? null) ? $context['filter'] : [];
		$entries  = is_array($context['entries'] ?? null) ? $context['entries'] : [];
		$batches  = [];
		$users    = is_array($context['users'] ?? null) ? $context['users'] : [];
		$unsealed = (int) ($context['unsealed'] ?? 0);

		foreach (is_array($context['batches'] ?? null) ? $context['batches'] : [] as $batch) {
			if (is_array($batch) && isset($batch['seq'])) {
				$batches[ (int) $batch['seq'] ] = $batch;
			}
		}

		$signedBy = [];
		foreach (is_array($context['signoffs'] ?? null) ? $context['signoffs'] : [] as $signoff) {
			foreach ((array) ($signoff['covers'] ?? []) as $id) {
				$signedBy[ (int) $id ][] = $signoff;
			}
		}

		$rows = '';
		foreach ($entries as $entry) {
			$header = is_array($entry['header'] ?? null) ? $entry['header'] : [];
			$seq    = (int) ($entry['batch']['seq'] ?? 0);
			$batch  = $batches[ $seq ] ?? [];
			$id     = (int) ($entry['entry_id'] ?? 0);

			$signed = '';
			foreach ($signedBy[ $id ] ?? [] as $signoff) {
				$signed .= ($signed === '' ? '' : '<br>') . 'Signed with a passkey by ' . self::e(self::person($users, (int) $signoff['user_id'])) . ', ' . self::e((string) $signoff['ts']) . ' UTC';
			}

			$rows .= '<tr>'
				. '<td>' . $id . '</td>'
				. '<td>' . self::e(str_replace(['T', 'Z'], [' ', ''], (string) ($header['ts'] ?? ''))) . '</td>'
				. '<td>' . self::e(self::person($users, (int) ($header['actor'] ?? 0))) . '</td>'
				. '<td>' . self::e((int) ($header['via'] ?? 0) > 0 ? self::person($users, (int) $header['via']) : '') . '</td>'
				. '<td>' . self::e((string) ($header['client'] ?? '')) . '</td>'
				. '<td>' . self::e(self::what($header)) . (! empty($entry['erased']) ? '<br><em>content erased</em>' : '') . '</td>'
				. '<td>' . $seq . '</td>'
				. '<td>' . self::e(substr((string) ($batch['sealed_at'] ?? ''), 0, 19)) . '</td>'
				. '<td>' . self::e((string) ($batch['tsa_time'] ?? 'not yet')) . '</td>'
				. '<td>' . self::e(isset($batch['bitcoin_height']) && $batch['bitcoin_height'] !== null ? 'block ' . (int) $batch['bitcoin_height'] : (! empty($batch['has_ots']) ? 'pending' : 'none')) . '</td>'
				. '<td>' . ($signed !== '' ? $signed : 'not signed') . '</td>'
				. '</tr>';
		}

		$about = [];
		if ((int) ($filter['user_id'] ?? 0) > 0) {
			$about[] = 'Entries made by or on behalf of ' . self::person($users, (int) $filter['user_id']);
		}
		if ((int) ($filter['post_id'] ?? 0) > 0) {
			$about[] = 'Entries about post ' . (int) $filter['post_id'];
		}
		if ((int) ($filter['memory_id'] ?? 0) > 0) {
			$about[] = 'Entries about memory ' . (int) $filter['memory_id'];
		}
		if (! empty($filter['from']) || ! empty($filter['to'])) {
			$about[] = 'From ' . ((string) ($filter['from'] ?? '') !== '' ? (string) $filter['from'] : 'the start') . ' to ' . ((string) ($filter['to'] ?? '') !== '' ? (string) $filter['to'] : 'now');
		}
		if ($about === []) {
			$about[] = 'Every entry in the ledger';
		}

		$tsaCount = count(array_filter($batches, static fn (array $b): bool => ! empty($b['has_tsr'])));
		$otsCount = count(array_filter($batches, static fn (array $b): bool => ! empty($b['has_ots'])));

		$css = 'body{font:15px/1.5 -apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif;color:#1d2327;margin:2rem auto;max-width:1200px;padding:0 1rem}'
			. 'h1{font-size:1.6rem;margin:0 0 .25rem}h2{font-size:1.15rem;margin-top:2rem}'
			. 'table{border-collapse:collapse;width:100%;font-size:13px}th,td{border:1px solid #c3c4c7;padding:.35rem .5rem;text-align:left;vertical-align:top}'
			. 'th{background:#f0f0f1}code{font:12px/1.4 ui-monospace,Menlo,Consolas,monospace;word-break:break-all}'
			. '.note{background:#fcf9e8;border-left:4px solid #dba617;padding:.5rem .75rem}dl{display:grid;grid-template-columns:max-content 1fr;gap:.25rem 1rem}dt{font-weight:600}';

		return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
			. '<title>TomaTío ledger evidence: ' . self::e((string) ($brain['name'] ?? '')) . '</title><style>' . $css . '</style></head><body>'
			. '<h1>Ledger evidence</h1>'
			. '<p>From the TomaTío brain <strong>' . self::e((string) ($brain['name'] ?? '')) . '</strong> (' . self::e((string) ($brain['site'] ?? '')) . '), exported ' . self::e((string) ($context['generated'] ?? '')) . ' UTC.</p>'
			. '<dl><dt>About</dt><dd>' . self::e(implode('. ', $about)) . '.</dd>'
			. '<dt>Entries</dt><dd>' . count($entries) . ($unsealed > 0 ? ' (' . $unsealed . ' more matched but are not sealed yet, so they are left out)' : '') . '</dd>'
			. '<dt>Batches</dt><dd>' . count($batches) . ', ' . $tsaCount . ' with an RFC 3161 timestamp, ' . $otsCount . ' with an OpenTimestamps proof</dd>'
			. '<dt>Brain key</dt><dd>' . (! empty($brain['public_key']) ? 'Ed25519 <code>' . self::e((string) $brain['public_key']) . '</code>' : 'none') . '</dd></dl>'
			. '<h2>What this shows</h2>'
			. '<p>Each row below is one write recorded in the brain\'s ledger: who made it, on whose behalf, with which AI app, and what it was. Every entry was sealed into a batch whose fingerprint (the seal) was timestamped by services outside the brain: an RFC 3161 timestamp authority and OpenTimestamps, which anchors it in the Bitcoin blockchain. If any entry had been changed, added or removed after its batch was sealed, the fingerprints would no longer match those timestamps.</p>'
			. '<p class="note">This shows that these records existed at the times shown and have not changed since. It does not show who first had an idea, and it does not measure effort. Whether it is accepted as evidence is for whoever weighs it to decide. The file README.md says how to check every fingerprint yourself; <code>python3 verify.py</code> does it for you.</p>'
			. '<h2>Entries</h2>'
			. '<table><thead><tr><th>#</th><th>Time (UTC)</th><th>Who</th><th>On behalf of</th><th>AI app</th><th>What</th><th>Batch</th><th>Sealed (UTC)</th><th>RFC 3161 time (UTC)</th><th>Bitcoin</th><th>Sign-off</th></tr></thead><tbody>'
			. ($rows !== '' ? $rows : '<tr><td colspan="11">No sealed entries matched.</td></tr>')
			. '</tbody></table>'
			. '</body></html>' . "\n";
	}

	/**
	 * @param array<string, mixed> $brain
	 * @param array<string, mixed> $filter
	 */
	public static function readme(array $brain, array $filter, int $entries, int $unsealed): string {
		unset($filter);

		return "# TomaTío ledger evidence\n\n"
			. 'This bundle comes from the TomaTío brain ' . (string) ($brain['name'] ?? '') . ' (' . (string) ($brain['site'] ?? '') . '). '
			. 'It holds ' . $entries . " ledger entries with everything needed to check them without the brain.\n"
			. ($unsealed > 0 ? "\n" . $unsealed . " more entries matched but were not sealed yet, so they are not in this bundle.\n" : '')
			. "\n## What it shows, and what it does not\n\n"
			. "The ledger is tamper-evident and independently timestamped. Each entry was sealed into a batch, and each batch's seal was timestamped by an RFC 3161 timestamp authority and by OpenTimestamps (Bitcoin). If an entry had been changed, added or removed after sealing, the hashes would no longer match those timestamps.\n\n"
			. "It shows that these records existed by the times shown and have not changed since. It does not show who first had an idea, and it does not measure effort. Whether it is accepted as evidence is for whoever weighs it to decide.\n\n"
			. "## Files\n\n"
			. "- `report.html`: the entries as a readable page.\n"
			. "- `entries.json`: each entry with its header, data (unless erased), salt, hashes and Merkle audit path.\n"
			. "- `batches/<n>.json`, `.tsr`, `.ots`: each batch's header and seal, its RFC 3161 timestamp and its OpenTimestamps proof.\n"
			. "- `signoffs.json`: passkey sign-offs by the people concerned.\n"
			. "- `brain.json`: the brain and its public Ed25519 key.\n"
			. "- `manifest.json` and `manifest.sig`: the SHA-256 of every file, signed by the brain.\n"
			. "- `verify.py`: a checker that needs only Python 3.\n\n"
			. "## Check it\n\n"
			. "```\npython3 verify.py\n```\n\n"
			. "It redoes every hash, Merkle path, seal and chain link, checks each timestamp file is for its seal, and checks the brain's and the passkeys' signatures when the Python package `cryptography` is installed (`pip install cryptography`). When `openssl` and the OpenTimestamps client (`pip install opentimestamps-client`) are installed it runs them too. `python3 verify.py --offline` skips those two.\n\n"
			. "By hand, for batch `<n>` with seal `<seal>` (in `batches/<n>.json`):\n\n"
			. "```\nopenssl ts -verify -digest <seal> -in batches/<n>.tsr -CAfile <the timestamp authority's CA certificates>\nots upgrade batches/<n>.ots\nots verify -d <seal> batches/<n>.ots\n```\n\n"
			. "The hashes:\n\n"
			. "- content = SHA-256(\"tomatio-ledger-content-v1\" 0x00 || salt (32 bytes) || data_json)\n"
			. "- leaf = SHA-256(0x00 || leaf_input), where leaf_input is the header plus {\"content\": content} as canonical JSON (keys sorted, no spaces)\n"
			. "- batch root = the RFC 6962 Merkle tree of the batch's leaves; each entry carries its audit path (RFC 9162 section 2.1.3.2)\n"
			. "- seal = SHA-256(0x02 || batch header), and each batch header names the previous seal\n"
			. "- the brain signs \"tomatio-ledger-seal-v1\" 0x00 || seal (32 bytes) with Ed25519, and \"tomatio-ledger-evidence-v1\" 0x00 || SHA-256(manifest.json) for manifest.sig\n"
			. "- a passkey sign-off signs authenticator_data || SHA-256(client_data_json), whose challenge is SHA-256(\"tomatio-ledger-signoff-v1\" 0x00 || the Merkle root of the leaves signed)\n\n"
			. "An erased entry keeps its header, content hash and leaf hash; its data and salt were deleted on request, so its content cannot be recovered or confirmed.\n";
	}

	/**
	 * @param array<string, mixed> $header
	 */
	private static function what(array $header): string {
		$event  = (string) ($header['event'] ?? '');
		$object = trim((string) ($header['object_type'] ?? '') . ' ' . (string) ($header['object_id'] ?? ''));
		$status = (string) ($header['status'] ?? 'ok');

		$what = $event;
		if ($object !== '' && $object !== 'ability ' . $event) {
			$what .= ' (' . $object . ')';
		}

		return $status !== 'ok' && $status !== '' ? $what . ', ' . $status : $what;
	}

	/**
	 * @param array<mixed> $users
	 */
	private static function person(array $users, int $id): string {
		if ($id <= 0) {
			return 'the system';
		}

		$user = is_array($users[ $id ] ?? null) ? $users[ $id ] : null;
		if ($user === null) {
			return 'user ' . $id;
		}

		$name = (string) ($user['name'] ?? ('user ' . $id));

		return ! empty($user['fqdn']) ? $name . ' (' . (string) $user['fqdn'] . ')' : $name;
	}

	private static function e(string $text): string {
		return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
	}
}
