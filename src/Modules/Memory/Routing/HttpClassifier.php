<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Memory\Routing;

use AgentBrain\Core\Outbound;

/**
 * A classifier reached over the network (#1365): the classifier service
 * (#1368) or Jev (TypeSafe AI). Both take the same request:
 *
 *   POST {url}/v1/classify
 *   Authorization: Bearer <key>
 *   {"text": "...", "questions": [{"id": "project", "options": [{"id": "12", "label": "Nautilus", "description": "..."}]}, ...]}
 *
 * and answer {"answers": [{"id": "project", "probs": {"12": 0.81}}], "model": "...", "ms": 42}.
 *
 * Every call goes through Core\Outbound: https only, public addresses only,
 * no redirects, a short timeout, an audit line. The memory text and the
 * option labels are the only content sent; never the scope, the writer or
 * other memories.
 */
final class HttpClassifier implements Classifier {

	public const TIMEOUT = 3;

	private string $id;
	private string $url;
	private string $key;

	/** The last failure, for the fallback audit line: a short code, never a body. */
	public string $error = '';

	/** @var callable(string, string, string, array<string, mixed>): array<string, mixed> */
	private $post;

	/**
	 * @param callable(string, string, string, array<string, mixed>): array<string, mixed>|null $post Tests replace Outbound::post.
	 */
	public function __construct(string $id, string $url, string $key, ?callable $post = null) {
		$this->id   = $id;
		$this->url  = rtrim(trim($url), '/');
		$this->key  = $key;
		$this->post = $post ?? static fn (string $url, string $purpose, string $body, array $options): array => Outbound::post($url, $purpose, $body, $options);
	}

	public function id(): string {
		return $this->id;
	}

	public function classify(string $text, array $questions): ?array {
		$this->error = '';
		if ($this->url === '' || $this->key === '') {
			$this->error = 'not_configured';

			return null;
		}

		$body = function_exists('wp_json_encode') ? wp_json_encode(['text' => $text, 'questions' => $questions]) : json_encode(['text' => $text, 'questions' => $questions]);
		if (! is_string($body)) {
			$this->error = 'encode';

			return null;
		}

		$result = ( $this->post )($this->url . '/v1/classify', 'routing.' . $this->id, $body, [
			'headers'   => ['Authorization' => 'Bearer ' . $this->key, 'Content-Type' => 'application/json', 'Accept' => 'application/json'],
			'timeout'   => self::TIMEOUT,
			'max_bytes' => 65536,
		]);
		if (empty($result['ok']) || (int) ( $result['status'] ?? 0 ) !== 200) {
			$this->error = (string) ( $result['refused'] ?? '' ) !== '' ? (string) $result['refused'] : 'http_' . (int) ( $result['status'] ?? 0 );

			return null;
		}

		$answers = self::parse((string) ( $result['body'] ?? '' ), $questions);
		if ($answers === null) {
			$this->error = 'bad_answer';
		}

		return $answers;
	}

	/**
	 * The answers in a service reply, kept to the questions and options that
	 * were asked, probabilities clamped to 0..1. null for anything that is
	 * not the contract's shape.
	 *
	 * @param array<int, array{id: string, options: array<int, array{id: string, label: string, description?: string}>}> $questions
	 * @return array<string, array<string, float>>|null
	 */
	public static function parse(string $body, array $questions): ?array {
		$data = json_decode($body, true);
		if (! is_array($data) || ! isset($data['answers']) || ! is_array($data['answers'])) {
			return null;
		}

		$asked = [];
		foreach ($questions as $question) {
			$asked[ (string) $question['id'] ] = array_flip(array_map(static fn (array $o): string => (string) $o['id'], $question['options']));
		}

		$out = [];
		foreach ($data['answers'] as $answer) {
			if (! is_array($answer) || ! isset($answer['id'], $answer['probs']) || ! is_array($answer['probs'])) {
				return null;
			}
			$qid = (string) $answer['id'];
			if (! isset($asked[ $qid ])) {
				continue;
			}
			$probs = [];
			foreach ($answer['probs'] as $optionId => $p) {
				if (! is_int($p) && ! is_float($p)) {
					return null;
				}
				if (isset($asked[ $qid ][ (string) $optionId ])) {
					$probs[ (string) $optionId ] = max(0.0, min(1.0, (float) $p));
				}
			}
			arsort($probs);
			$out[ $qid ] = $probs;
		}

		return $out;
	}
}
