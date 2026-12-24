<?php

declare(strict_types=1);

namespace AgentBrain\Modules\MailIn;

/**
 * Reads one raw email message (RFC 5322 with MIME) into what mail-in
 * keeps: its headers, the plain-text body and the attachments (#1547).
 *
 * Pure: no WordPress, no network, no files. It never runs or renders
 * anything from the message; HTML is turned into plain text by dropping
 * the markup. Limits on parts and depth keep a hostile message cheap.
 */
final class Mime {

	public const MAX_PARTS = 200;
	public const MAX_DEPTH = 8;

	/**
	 * @return array{headers: array<string, array<int, string>>, text: string, html: string, attachments: array<int, array{name: string, type: string, raw: string}>}
	 */
	public static function parse(string $raw): array {
		$out   = ['headers' => [], 'text' => '', 'html' => '', 'attachments' => []];
		$count = 0;
		[$head, $body]  = self::split($raw);
		$out['headers'] = self::headers($head);
		self::walk($out['headers'], $body, 0, $count, $out);

		if ($out['text'] === '' && $out['html'] !== '') {
			$out['text'] = self::htmlToText($out['html']);
		}

		return $out;
	}

	/**
	 * The first value of a header, decoded to UTF-8, on one line.
	 *
	 * @param array<string, array<int, string>> $headers
	 */
	public static function header(array $headers, string $name): string {
		$values = $headers[strtolower($name)] ?? [];

		return $values === [] ? '' : self::decodeWords($values[0]);
	}

	/**
	 * Every email address in a header value, lower case.
	 *
	 * @return array<int, string>
	 */
	public static function addresses(string $value): array {
		if (preg_match_all('/[A-Za-z0-9.!#$%&\'*+\/=?^_`{|}~-]+@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)+/', $value, $m) < 1) {
			return [];
		}

		return array_values(array_unique(array_map('strtolower', $m[0])));
	}

	/** The one address of a From or Return-Path value, or ''. */
	public static function address(string $value): string {
		if (preg_match('/<([^<>\s]+@[^<>\s]+)>\s*$/', trim($value), $m) === 1) {
			$found = self::addresses($m[1]);

			return $found[0] ?? '';
		}
		$found = self::addresses($value);

		return $found[0] ?? '';
	}

	public static function htmlToText(string $html): string {
		$html = (string) preg_replace('~<(script|style|head)\b[^>]*>.*?</\1>~is', '', $html);
		$html = (string) preg_replace('~<br\s*/?>~i', "\n", $html);
		$html = (string) preg_replace('~</(p|div|tr|li|h[1-6]|blockquote|table)>~i', "\n", $html);
		$text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$text = str_replace("\u{00A0}", ' ', $text);
		$text = (string) preg_replace('/[ \t]+/', ' ', $text);
		$text = (string) preg_replace('/ ?\n ?/', "\n", $text);

		return trim((string) preg_replace('/\n{3,}/', "\n\n", $text));
	}

	/**
	 * Decodes RFC 2047 words ("=?UTF-8?B?…?=") and folds the value onto
	 * one line.
	 */
	public static function decodeWords(string $value): string {
		$value = (string) preg_replace('/\r?\n[ \t]+/', ' ', $value);
		$value = (string) preg_replace('/(\?=)\s+(=\?)/', '$1$2', $value);
		$value = (string) preg_replace_callback(
			'/=\?([^?\s]+)\?([BbQq])\?([^?\s]*)\?=/',
			static function (array $m): string {
				$bytes = strtolower($m[2]) === 'b'
					? (string) base64_decode($m[3], false)
					: quoted_printable_decode(str_replace('_', ' ', $m[3]));

				return self::toUtf8($bytes, $m[1]);
			},
			$value
		);

		return trim((string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', self::toUtf8($value, 'UTF-8')));
	}

	// -----------------------------------------------------------------

	/**
	 * @return array{0: string, 1: string}
	 */
	private static function split(string $raw): array {
		if (preg_match('/\r?\n\r?\n/', $raw, $m, PREG_OFFSET_CAPTURE) !== 1) {
			return [$raw, ''];
		}

		return [substr($raw, 0, $m[0][1]), substr($raw, $m[0][1] + strlen($m[0][0]))];
	}

	/**
	 * @return array<string, array<int, string>>
	 */
	private static function headers(string $head): array {
		$out  = [];
		$head = (string) preg_replace('/\r?\n([ \t])/', '$1', $head);
		foreach (preg_split('/\r?\n/', $head) ?: [] as $line) {
			$at = strpos($line, ':');
			if ($at === false || $at === 0) {
				continue;
			}
			$out[strtolower(trim(substr($line, 0, $at)))][] = trim(substr($line, $at + 1));
		}

		return $out;
	}

	/**
	 * @param array<string, array<int, string>> $headers
	 * @param array{headers: array<string, array<int, string>>, text: string, html: string, attachments: array<int, array{name: string, type: string, raw: string}>} $out
	 */
	private static function walk(array $headers, string $body, int $depth, int &$count, array &$out): void {
		if (++$count > self::MAX_PARTS || $depth > self::MAX_DEPTH) {
			return;
		}

		[$type, $params] = self::params($headers['content-type'][0] ?? 'text/plain');
		$type            = $type === '' ? 'text/plain' : $type;

		if (str_starts_with($type, 'multipart/') && ($params['boundary'] ?? '') !== '') {
			$pieces = preg_split('/(?:^|\r?\n)--' . preg_quote($params['boundary'], '/') . '(?:--)?[ \t]*(?:\r?\n|$)/', $body) ?: [];
			array_shift($pieces); // The preamble.
			foreach ($pieces as $piece) {
				if (trim($piece) === '') {
					continue;
				}
				[$head, $inner] = self::split($piece);
				if (! str_contains($head, ':')) {
					// A part with no headers starts with its blank line.
					[$head, $inner] = ['', ltrim($piece, "\r\n")];
				}
				self::walk(self::headers($head), $inner, $depth + 1, $count, $out);
			}

			return;
		}

		[$disposition, $dParams] = self::params($headers['content-disposition'][0] ?? '');
		$name                    = self::decodeWords($dParams['filename'] ?? $params['name'] ?? '');
		$bytes                   = self::decodeBody($body, strtolower(trim($headers['content-transfer-encoding'][0] ?? '')));
		$isFile                  = $disposition === 'attachment' || ($name !== '' && $disposition !== 'inline') || ! str_starts_with($type, 'text/');

		if (! $isFile && $type === 'text/plain') {
			$text         = trim(self::toUtf8($bytes, $params['charset'] ?? 'UTF-8'));
			$out['text'] .= ($out['text'] !== '' && $text !== '' ? "\n\n" : '') . $text;

			return;
		}
		if (! $isFile && $type === 'text/html') {
			if ($out['html'] === '') {
				$out['html'] = self::toUtf8($bytes, $params['charset'] ?? 'UTF-8');
			}

			return;
		}
		if (! $isFile || $bytes === '') {
			return;
		}

		$out['attachments'][] = [
			'name' => $name !== '' ? $name : 'attachment-' . (count($out['attachments']) + 1) . ($type === 'message/rfc822' ? '.eml' : ''),
			'type' => $type,
			'raw'  => $bytes,
		];
	}

	/**
	 * "text/plain; charset=utf-8; name=x" as its value and parameters.
	 *
	 * @return array{0: string, 1: array<string, string>}
	 */
	private static function params(string $value): array {
		$parts  = preg_split('/;(?=(?:[^"]*"[^"]*")*[^"]*$)/', $value) ?: [];
		$main   = strtolower(trim((string) array_shift($parts)));
		$params = [];
		foreach ($parts as $part) {
			$at = strpos($part, '=');
			if ($at === false) {
				continue;
			}
			$key = strtolower(trim(substr($part, 0, $at)));
			$val = trim(substr($part, $at + 1));
			if (strlen($val) >= 2 && $val[0] === '"' && substr($val, -1) === '"') {
				$val = stripcslashes(substr($val, 1, -1));
			}
			if (str_ends_with($key, '*')) {
				// RFC 2231: charset'language'percent-encoded.
				$key   = substr($key, 0, -1);
				$split = explode("'", $val, 3);
				$val   = count($split) === 3 ? self::toUtf8(rawurldecode($split[2]), $split[0] !== '' ? $split[0] : 'UTF-8') : rawurldecode($val);
			}
			if ($key !== '' && ! isset($params[$key])) {
				$params[$key] = $val;
			}
		}

		return [$main, $params];
	}

	private static function decodeBody(string $body, string $encoding): string {
		if ($encoding === 'base64') {
			return (string) base64_decode((string) preg_replace('/[^A-Za-z0-9+\/=]/', '', $body), false);
		}
		if ($encoding === 'quoted-printable') {
			return quoted_printable_decode($body);
		}

		return $body;
	}

	private static function toUtf8(string $bytes, string $charset): string {
		$charset = strtoupper(trim($charset));
		if ($charset !== '' && $charset !== 'UTF-8' && $charset !== 'UTF8' && $charset !== 'US-ASCII') {
			try {
				$converted = in_array($charset, array_map('strtoupper', mb_list_encodings()), true)
					? mb_convert_encoding($bytes, 'UTF-8', $charset)
					: (function_exists('iconv') ? @iconv($charset, 'UTF-8//IGNORE', $bytes) : false); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- an unknown charset name from a stranger's mail.
				if (is_string($converted)) {
					$bytes = $converted;
				}
			} catch (\Throwable $e) {
				unset($e); // Keep the bytes; they are scrubbed below.
			}
		}

		return mb_check_encoding($bytes, 'UTF-8') ? $bytes : (string) mb_convert_encoding($bytes, 'UTF-8', 'UTF-8');
	}
}
