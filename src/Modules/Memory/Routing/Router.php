<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Memory\Routing;

use AgentBrain\Core\Hooks;

/**
 * Memory routing (#1365): asks the backend the admin chose three questions
 * about a memory before it is saved, and reads the answers.
 *
 *  - project: which of the writer's projects is it about?
 *  - sensitive: is it about pay, money between people, contracts, legal
 *    matters, health or family?
 *  - personal: is it about the person's own life, or this brain's work?
 *
 * It only suggests. memory-write uses the answers in three ways: a project
 * left out with a confident answer is used and the answer says so; sensitive
 * text aimed at a shared scope is held for review with a private copy kept
 * (holds());
 * an unsure answer leaves the memory private and the answer asks.
 *
 * When the classifier service or Jev fails or times out, Rules answers
 * instead and an audit line records it.
 */
final class Router {

	public const Q_PROJECT   = 'project';
	public const Q_SENSITIVE = 'sensitive';
	public const Q_PERSONAL  = 'personal';

	/*
	 * Default cut-offs; the admin can change them in Settings (#1368's eval:
	 * the services rank well, but where 0.5 falls depends on wording, so a
	 * cut-off is used, never the higher of two options).
	 */
	/** A project answer at least this likely ... */
	public const CONFIDENT = 0.6;
	/** ... and this far ahead of the next one is used. */
	public const MARGIN = 0.2;
	/** "sensitive: yes" at least this likely holds a shared write. */
	public const SENSITIVE_AT = 0.6;
	/** This far below the sensitive cut-off the answer asks instead. */
	public const UNSURE_BAND = 0.2;
	/** Default: below 0.4 nothing is asked. */
	public const SENSITIVE_UNSURE = 0.4;
	/** "personal" at least this likely counts as the person's own life. */
	public const PERSONAL_AT = 0.6;

	public const EVENT_FALLBACK  = 'memory.routing_fallback';
	public const EVENT_ROUTED    = 'memory.routing_project';
	public const EVENT_SENSITIVE = 'memory.routing_sensitive_hold';

	/** At most this many projects are offered to the classifier. */
	public const MAX_PROJECTS = 50;

	/**
	 * The questions for one memory. Projects are the writer's own, each
	 * {id, name, description}; with none, the project question is left out.
	 *
	 * @param array<int, array<string, mixed>> $projects
	 * @return array<int, array{id: string, options: array<int, array{id: string, label: string, description?: string}>}>
	 */
	public static function questions(array $projects): array {
		$questions = [];
		$options   = [];
		foreach (array_slice($projects, 0, self::MAX_PROJECTS) as $project) {
			$option = [ 'id' => (string) (int) $project['id'], 'label' => (string) $project['name'] ];
			$desc   = trim((string) ( $project['description'] ?? '' ));
			if ($desc !== '') {
				$option['description'] = function_exists('mb_substr') ? mb_substr($desc, 0, 300) : substr($desc, 0, 300);
			}
			$options[] = $option;
		}
		if ($options !== []) {
			$questions[] = [ 'id' => self::Q_PROJECT, 'options' => $options ];
		}
		$questions[] = [ 'id' => self::Q_SENSITIVE, 'options' => [
			[ 'id' => 'yes', 'label' => 'Sensitive: health, money, bank details, salaries, money owed between people, passwords, legal or contract terms, private family matters' ],
			[ 'id' => 'no', 'label' => 'Ordinary: routine plans, places, hobbies, technical work and everyday facts' ],
		] ];
		$questions[] = [ 'id' => self::Q_PERSONAL, 'options' => [
			[ 'id' => 'personal', 'label' => 'Personal life: family, friends, home, health, hobbies and own money' ],
			[ 'id' => 'work', 'label' => 'Work: the job: projects, software, releases, website, clients, invoices, colleagues and meetings' ],
		] ];

		return $questions;
	}

	/**
	 * Asks the backend in force. null when routing is off.
	 *
	 * @param array<int, array<string, mixed>> $projects
	 * @return array{answers: array<string, array<string, float>>, backend: string, fallback_from: string}|null
	 */
	public static function run(string $text, array $projects, int $actorId, ?Classifier $classifier = null): ?array {
		$classifier = $classifier ?? Settings::classifier();
		if ($classifier === null) {
			return null;
		}

		$questions = self::questions($projects);
		$answers   = $classifier->classify($text, $questions);
		$fallback  = '';
		if ($answers === null) {
			$fallback = $classifier->id();
			Hooks::action('audit', [
				'actor_id'    => $actorId,
				'event'       => self::EVENT_FALLBACK,
				'status'      => 'error',
				'object_type' => 'ab_memory',
				'object_id'   => '',
				'meta'        => [ 'backend' => $fallback, 'reason' => $classifier instanceof HttpClassifier ? $classifier->error : '' ],
			]);
			$classifier = new RulesClassifier();
			$answers    = (array) $classifier->classify($text, $questions);
		}

		return [ 'answers' => $answers, 'backend' => $classifier->id(), 'fallback_from' => $fallback ];
	}

	/**
	 * The most likely option of one answer.
	 *
	 * @param array<string, float> $probs
	 * @return array{id: string, score: float, confident: bool}
	 */
	public static function top(array $probs): array {
		if ($probs === []) {
			return [ 'id' => '', 'score' => 0.0, 'confident' => false ];
		}
		arsort($probs);
		$ids    = array_keys($probs);
		$first  = (float) $probs[ $ids[0] ];
		$second = isset($ids[1]) ? (float) $probs[ $ids[1] ] : 0.0;

		return [ 'id' => (string) $ids[0], 'score' => round($first, 4), 'confident' => $first >= self::cut(self::Q_PROJECT) && $first - $second >= self::MARGIN ];
	}

	/** The cut-off in force for a question: the admin's, else the default. */
	public static function cut(string $question): float {
		return Settings::cutoffs()[ $question ] ?? self::CONFIDENT;
	}

	/** Below the sensitive cut-off but this likely: the answer asks. */
	public static function unsureFrom(): float {
		return max(0.0, self::cut(self::Q_SENSITIVE) - self::UNSURE_BAND);
	}

	/** @param array{answers: array<string, array<string, float>>} $result */
	public static function sensitive(array $result): float {
		return (float) ( $result['answers'][ self::Q_SENSITIVE ]['yes'] ?? 0.0 );
	}

	/**
	 * Whether a shared write of $text is held as sensitive: the answer is at
	 * the cut-off and, when the word rules gave it, the text also says
	 * something about someone (#1570). A topic word alone ("a lawyer still
	 * decides") is not enough to hold; the write then asks instead.
	 *
	 * @param array{answers: array<string, array<string, float>>, backend: string} $result
	 */
	public static function holds(array $result, string $text): bool {
		return self::sensitive($result) >= self::cut(self::Q_SENSITIVE)
			&& ( $result['backend'] !== RulesClassifier::ID || RulesClassifier::aboutSomeone($text) );
	}

	/** @param array{answers: array<string, array<string, float>>} $result */
	public static function personal(array $result): float {
		return (float) ( $result['answers'][ self::Q_PERSONAL ]['personal'] ?? 0.0 );
	}

	/**
	 * What the classifier said, for the write answer.
	 *
	 * @param array{answers: array<string, array<string, float>>, backend: string, fallback_from: string} $result
	 * @return array<string, mixed>
	 */
	public static function summary(array $result): array {
		$out = [
			'backend'   => $result['backend'],
			'sensitive' => round(self::sensitive($result), 4),
			'personal'  => round(self::personal($result), 4),
		];
		if ($result['fallback_from'] !== '') {
			$out['fallback_from'] = $result['fallback_from'];
		}

		return $out;
	}
}
