<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Guests;

use AgentBrain\Core\Untrusted;
use AgentBrain\Modules\AskBrain\Asker;
use AgentBrain\Modules\AskBrain\Selector;
use AgentBrain\Modules\AskBrain\Spend;
use AgentBrain\Modules\Identity\Scopes;

/**
 * #1197: what `ask` does for a guest. The guest gate (Gate::guardArgs())
 * sends a guest's call here instead of the members' run.
 *
 *  - The scope is the invite's, read from the guest's row. Nothing in the
 *    input can change it: only `question` is read; artifact_id, scope_id or
 *    anything else a client sends is ignored. The question goes to the
 *    model as the question, and the context the model sees comes only from
 *    the invite's scope (Asker builds the prompt from BrainRead\Search with
 *    that one scope), so no wording can pull in another scope's notes.
 *  - One answer is debited from the allowance before the model is called,
 *    in this request (Repository::debit(), exact under concurrent calls),
 *    and given back when no answer comes (the provider failed, or the
 *    owner's site-wide daily cost cap stopped it).
 *  - Out of answers (the total, today's limit, or the end date) is a normal
 *    tool result that says so and how to ask the owner for more, not an error.
 *  - Citations carry a number, a kind, a title and a short excerpt: never a
 *    whole page and no id to open (a guest cannot read anything anyway).
 *  - Each answer is audited as `guest.ask` with the guest as the actor and
 *    the question, citations and token counts in its meta: the owner's page
 *    reads cost from it, and Forget clears the question (Questions).
 */
final class GuestAsk {

	public const EVENT = 'guest.ask';

	/** Audit rows of guest answers: object_type, object_id is the guest row id. */
	public const OBJECT_TYPE = 'ab_guest';

	/**
	 * @param mixed $input
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function run($input) {
		$userId = (int) get_current_user_id();
		$guest  = Repository::findByUser($userId);
		if (! Enabled::on() || $guest === null || $guest['status'] !== Repository::STATUS_ACTIVE) {
			$refused = Gate::askPermission();

			return $refused instanceof \WP_Error ? $refused : new \WP_Error(Gate::CODE_REVOKED, __('The owner has withdrawn this guest access.', 'tomatio'), ['status' => 403]);
		}

		$question = is_array($input) && isset($input['question']) && is_string($input['question']) ? trim($input['question']) : '';
		if ($question === '' || mb_strlen($question) > Asker::QUESTION_MAX) {
			return new \WP_Error('invalid_question', sprintf('The question must be 1-%d characters long.', Asker::QUESTION_MAX), ['status' => 400]);
		}

		$scopeId = (int) $guest['scope_id'];
		$term    = $scopeId > 0 ? get_term($scopeId, Scopes::TAXONOMY) : null;
		if (! $term instanceof \WP_Term) {
			return new \WP_Error('tomatio_guest_scope_gone', __('What the owner shared is no longer on this brain.', 'tomatio'), ['status' => 410]);
		}

		if (! Invites::mayShare((int) $guest['owner_id'], $scopeId)) {
			return new \WP_Error(Gate::CODE_OWNER_GONE, __('The owner can no longer share this, so this guest connection cannot ask anything.', 'tomatio'), ['status' => 403]);
		}

		$now = time();
		if (! Repository::debit((int) $guest['id'], $now)) {
			$fresh  = Repository::find((int) $guest['id']) ?? $guest;
			$reason = Repository::reasonFor($fresh, $now) ?? Repository::OUT_TOTAL;
			if ($reason === Repository::OUT_INACTIVE) {
				return new \WP_Error(Gate::CODE_REVOKED, __('The owner has withdrawn this guest access.', 'tomatio'), ['status' => 403]);
			}

			self::audit($userId, $guest, 'denied', ['reason' => 'out_of_answers_' . $reason]);

			return self::outOfAnswers($fresh, $reason, $now);
		}

		$result = (new Asker(Selector::select()))->ask($question, [$scopeId], 0, true);
		if ($result instanceof \WP_Error) {
			Repository::refund((int) $guest['id'], $now);
			self::audit($userId, $guest, 'error', ['error' => $result->get_error_code()]);
			if (in_array($result->get_error_code(), [Spend::REASON_SITE_CAP, Spend::REASON_GUEST_CAP], true)) {
				return self::unavailable(Repository::find((int) $guest['id']) ?? $guest, $now);
			}

			return $result;
		}

		$usage = $result['usage'];
		self::audit(
			$userId,
			$guest,
			'ok',
			[
				'question'          => $question,
				'scope_id'          => $scopeId,
				'citations'         => array_map(
					static fn (array $item): array => ['kind' => (string) ($item['kind'] ?? ''), 'id' => (int) ($item['id'] ?? 0)],
					$result['citations']
				),
				'provider'          => (string) ($usage['provider'] ?? ''),
				'prompt_tokens'     => (int) ($usage['prompt_tokens'] ?? 0),
				'completion_tokens' => (int) ($usage['completion_tokens'] ?? 0),
				'total_tokens'      => (int) ($usage['total_tokens'] ?? 0),
			]
		);

		$after = Repository::find((int) $guest['id']) ?? $guest;

		return [
			'answer'         => [
				'text'       => (string) $result['answer']['text'],
				'data'       => $result['answer']['data'],
				'provenance' => [
					'source'   => 'ai_answer',
					'from'     => sprintf(
						/* translators: 1: brain name, 2: scope name */
						__('The notes %1$s shared in %2$s. Not advice.', 'tomatio'),
						self::brainName(),
						$term->name
					),
				],
			],
			'citations'      => self::citations($result['citations']),
			'usage'          => self::allowance($after, $now),
			'out_of_answers' => false,
		];
	}

	/**
	 * Citations a guest may see: n, kind, title and a short excerpt.
	 *
	 * @param array<int, array<string, mixed>> $items
	 * @return array<int, array{n:int, kind:string, title:string, excerpt:string}>
	 */
	public static function citations(array $items): array {
		$out = [];
		foreach (array_values($items) as $i => $item) {
			$out[] = [
				'n'       => $i + 1,
				'kind'    => (string) ($item['kind'] ?? ''),
				'title'   => mb_substr((string) ($item['title'] ?? ''), 0, 120),
				'excerpt' => mb_substr((string) ($item['excerpt'] ?? ''), 0, 240),
			];
		}

		return $out;
	}

	/**
	 * The allowance as the guest's AI sees it after a call.
	 *
	 * @param array<string, mixed> $guest
	 * @return array<string, mixed>
	 */
	public static function allowance(array $guest, ?int $now = null): array {
		$left = Repository::left($guest, $now);

		return [
			'answers_left'       => $left['left'],
			'answers_left_today' => $left['today'],
			'answers_total'      => (int) $guest['answers_total'],
			'daily_limit'        => (int) $guest['answers_daily'],
			'ends'               => $guest['ends_at'] !== null ? gmdate('c', (int) strtotime($guest['ends_at'] . ' UTC')) : null,
		];
	}

	/**
	 * The clean "out of answers" result.
	 *
	 * @param array<string, mixed> $guest
	 * @return array<string, mixed>
	 */
	public static function outOfAnswers(array $guest, string $reason, ?int $now = null): array {
		$more = Invites::moreUrl((int) $guest['id']);
		if ($reason === Repository::OUT_DAILY) {
			$text = sprintf(
				/* translators: 1: answers a day, 2: the address to ask the owner for more */
				__('Out of answers for today: this guest access allows %1$d answers a day. More can be asked tomorrow (UTC). To ask the owner for more, open %2$s', 'tomatio'),
				(int) $guest['answers_daily'],
				$more
			);
		} elseif ($reason === Repository::OUT_ENDED) {
			$text = sprintf(
				/* translators: %s: the address to ask the owner for more */
				__('This guest access has ended, so there are no more answers. To ask the owner for more, open %s', 'tomatio'),
				$more
			);
		} else {
			$text = sprintf(
				/* translators: 1: answers in all, 2: the address to ask the owner for more */
				__('Out of answers: all %1$d answers of this guest access are used. To ask the owner for more, open %2$s', 'tomatio'),
				(int) $guest['answers_total'],
				$more
			);
		}

		return [
			'answer'         => [
				'text'       => $text,
				'data'       => Untrusted::wrap($text, ['source' => 'system', 'agent_id' => 0, 'memory_id' => 0, 'agent_written' => false]),
				'provenance' => ['source' => 'system'],
			],
			'citations'      => [],
			'usage'          => self::allowance($guest, $now),
			'out_of_answers' => true,
			'reason'         => $reason,
			'request_more'   => $more,
		];
	}

	/**
	 * The owner's site-wide daily cost cap stopped the answer. The answer
	 * was given back; the guest can try again tomorrow.
	 *
	 * @param array<string, mixed> $guest
	 * @return array<string, mixed>
	 */
	private static function unavailable(array $guest, int $now): array {
		$text = __('No answer right now: this brain has reached its daily limit for answers. Nothing was counted. Try again tomorrow (UTC).', 'tomatio');

		return [
			'answer'         => [
				'text'       => $text,
				'data'       => Untrusted::wrap($text, ['source' => 'system', 'agent_id' => 0, 'memory_id' => 0, 'agent_written' => false]),
				'provenance' => ['source' => 'system'],
			],
			'citations'      => [],
			'usage'          => self::allowance($guest, $now),
			'out_of_answers' => false,
			'reason'         => 'site_daily_cap',
		];
	}

	/**
	 * @param array<string, mixed> $guest
	 * @param array<string, mixed> $meta
	 */
	private static function audit(int $userId, array $guest, string $status, array $meta): void {
		\AgentBrain\Core\Hooks::action(
			'audit',
			[
				'actor_id'    => $userId,
				'event'       => self::EVENT,
				'status'      => $status,
				'object_type' => self::OBJECT_TYPE,
				'object_id'   => (string) $guest['id'],
				'meta'        => $meta,
			]
		);
	}

	/**
	 * The MCP server instructions for a guest's connection (members' ones
	 * say to call context-briefing and memory-search, which a guest has
	 * not got). Empty when $userId has no guest row.
	 */
	public static function instructions(int $userId): string {
		$guest = Repository::findByUser($userId);
		if ($guest === null) {
			return '';
		}
		$term  = get_term((int) $guest['scope_id'], Scopes::TAXONOMY);
		$scope = $term instanceof \WP_Term ? $term->name : '';
		$owner = get_userdata((int) $guest['owner_id']);
		$left  = Repository::left($guest);

		return sprintf(
			/* translators: 1: the owner's name, 2: the brain's name, 3: the scope name, 4: answers left, 5: answers left today */
			__('This is a guest connection. %1$s shares the notes in %2$s: %3$s with you. It has one tool, tomatio-ask: send it a question (the question argument alone) and it answers from those notes, with numbered sources. You cannot search, list or open notes, and the answers are not advice. Answers left: %4$d in all, %5$d today. When they run out the tool says so and gives an address to ask the owner for more.', 'tomatio'),
			$owner instanceof \WP_User ? $owner->display_name : self::brainName(),
			self::brainName(),
			$scope,
			$left['left'],
			$left['today']
		);
	}

	private static function brainName(): string {
		return trim(wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES));
	}
}
