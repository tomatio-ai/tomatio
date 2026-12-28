<?php

declare(strict_types=1);

namespace AgentBrain\Modules\MailIn;

use AgentBrain\Core\RestNamespaces;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * POST /wp-json/tomatio/v1/mail-in (#1547): where the brain owner's own
 * mail provider hands over a message. TomaTío runs no mail service: any
 * provider or mail server that can send the raw message to a URL with a
 * secret header works.
 *
 * The request carries the brain's mail key in X-Tomatio-Mail-Key. The
 * body is the raw message (any content type but JSON), with what the
 * provider knows in headers:
 *
 * - X-Tomatio-To: the address the message was delivered to (the envelope
 *   recipient), when the message's own headers do not name it;
 * - X-Tomatio-From: the envelope sender;
 * - X-Tomatio-Auth: the provider's verdicts, such as
 *   "spf=pass smtp.mailfrom=sam@example.com; dkim=pass header.d=example.com".
 *
 * Or a JSON object: raw (or raw_base64), to, envelope_from, auth.
 *
 * A message that was handled answers 200 with its outcome, dropped ones
 * included, so a provider does not send it again. A second delivery of a
 * saved message is a duplicate and writes nothing, so a replayed request
 * does no harm.
 */
final class Route {

	public const PATH       = '/mail-in';
	public const KEY_HEADER = 'x_tomatio_mail_key';

	public static function register(): void {
		foreach (RestNamespaces::all() as $namespace) {
			register_rest_route(
				$namespace,
				self::PATH,
				[
					'methods'             => 'POST',
					'callback'            => [self::class, 'handle'],
					// The mail key is the permission; it is checked in handle() so every refusal reads the same.
					'permission_callback' => '__return_true',
				]
			);
		}
	}

	public static function url(): string {
		return rest_url(RestNamespaces::ADVERTISED . self::PATH);
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle(WP_REST_Request $request) {
		if (! Store::hasKey()) {
			return new WP_Error('mail_in_off', __('Mail-in is not set up on this brain.', 'tomatio'), ['status' => 404]);
		}
		if (! Store::keyMatches((string) $request->get_header(self::KEY_HEADER))) {
			return new WP_Error('mail_in_key', __('The mail key is missing or wrong.', 'tomatio'), ['status' => 401]);
		}

		$meta = [
			'to'            => Mime::addresses((string) $request->get_header('x_tomatio_to')),
			'envelope_from' => Mime::address((string) $request->get_header('x_tomatio_from')),
			'auth'          => (string) $request->get_header('x_tomatio_auth'),
		];

		$raw = (string) $request->get_body();
		if (str_contains(strtolower((string) $request->get_header('content_type')), 'json')) {
			$json = (array) $request->get_json_params();
			$raw  = is_string($json['raw'] ?? null) ? $json['raw'] : (is_string($json['raw_base64'] ?? null) ? (string) base64_decode($json['raw_base64'], true) : '');
			$to   = $json['to'] ?? [];
			$to   = is_array($to) ? implode(', ', array_filter($to, 'is_string')) : (is_string($to) ? $to : '');
			if ($to !== '') {
				$meta['to'] = Mime::addresses($to);
			}
			if (is_string($json['envelope_from'] ?? null)) {
				$meta['envelope_from'] = Mime::address($json['envelope_from']);
			}
			if (is_string($json['auth'] ?? null)) {
				$meta['auth'] = $json['auth'];
			}
		}

		if (trim($raw) === '') {
			return new WP_Error('mail_in_empty', __('No message was sent. Send the raw email as the request body.', 'tomatio'), ['status' => 400]);
		}
		if (strlen($raw) > Intake::maxMessageBytes()) {
			return new WP_Error('mail_in_too_large', __('The message is too large.', 'tomatio'), ['status' => 413]);
		}

		$result = Intake::receive($raw, $meta);

		return new WP_REST_Response(['outcome' => $result['outcome'], 'reason' => $result['reason']], 200);
	}
}
