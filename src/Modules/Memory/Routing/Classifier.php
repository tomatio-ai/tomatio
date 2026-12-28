<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Memory\Routing;

/**
 * One backend that answers the routing questions about a memory (#1365).
 *
 * A question is {id, options: [{id, label, description?}]}. The answer maps
 * each question id to option id => probability (0 to 1). A backend may leave
 * a question out when it has no view on it. null means the backend failed
 * (network, timeout, a bad answer): the router then falls back to Rules.
 */
interface Classifier {

	/** rules, service or jev. */
	public function id(): string;

	/**
	 * @param array<int, array{id: string, options: array<int, array{id: string, label: string, description?: string}>}> $questions
	 * @return array<string, array<string, float>>|null
	 */
	public function classify(string $text, array $questions): ?array;
}
