<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Guide;

/**
 * Finds the passages of the manual that answer a question (tomatio-help,
 * the hosted setup helper and TomaTío > Help all search through here).
 *
 * The first search (#861) counted how often the question's words appear in
 * each h2 section and returned that section's first 3,000 characters. On
 * real questions it answered poorly: common words (scope, project, new)
 * outweighed the telling ones, long sections and the changelog won on
 * sheer length, a question in three parts got one answer, and the sentence
 * that answers could sit past the cut. What this does instead:
 *
 *  - Passages are the h2 and h3 sections, so "Tools" in For AIs is twenty
 *    passages and not one.
 *  - Words are weighted by how rare they are across the manual and by
 *    passage length (BM25), with more for a word in the passage's heading,
 *    its parent heading or the page title.
 *  - Words are compared by stem, with everyday synonyms ("make", "create"
 *    and "add" find each other) and one typo forgiven in a word the manual
 *    never uses.
 *  - A run of the person's own words found as written ("add a scope")
 *    counts for a lot: that is usually a button or a field they saw.
 *  - A question in several parts is searched part by part, so each part
 *    gets its best passage before the rest fill up.
 *  - The changelog, the contents page and the website's pages rank lower
 *    unless the question is about them.
 *  - A long passage is cut to the paragraphs, list items and table rows
 *    that match, in their order, so the answering sentence is in the text.
 *
 * Nothing is stored: the index is built from the manual once per request.
 */
final class ManualSearch {

	public const LIMIT       = 5;
	public const LIMIT_PARTS = 7;
	public const PER_PART    = 2;
	public const MAX_TEXT    = 1500;
	public const MORE        = 5;

	/** A result scores at least this share of the best one's score. */
	public const FLOOR = 0.3;

	private const K1 = 1.2;
	private const B  = 0.75;

	/** Words that say nothing about the topic. */
	private const STOP = [
		'the', 'and', 'for', 'how', 'what', 'does', 'did', 'with', 'this', 'that', 'these', 'those', 'are', 'was', 'were', 'can', 'could', 'should', 'would', 'will',
		'you', 'your', 'from', 'into', 'about', 'when', 'where', 'which', 'why', 'who', 'its', 'our', 'use', 'get', 'set', 'tomatio', 'not', 'but', 'have', 'has',
		'had', 'there', 'their', 'them', 'they', 'then', 'than', 'any', 'all', 'now', 'out', 'one', 'own', 'just', 'still', 'also', 'more', 'some', 'each', 'yet',
		'want', 'need', 'please', 'tell', 'know', 'way', 'thing', 'something', 'anything', 'keep', 'keeps', 'being', 'been', 'doing', 'able', 'it', 'is', 'in',
		'on', 'of', 'to', 'do', 'my', 'me', 'we', 'an', 'or', 'if', 'so', 'at', 'as', 'by', 'be', 'up', 'no', 'am', 'us',
	];

	/** Everyday words people use for one another. Each line is one group. */
	private const SYNONYMS = [
		['create', 'make', 'add'],
		['delete', 'remove', 'erase', 'forget'],
		['connect', 'link', 'hook', 'attach'],
		['move', 'migrate', 'transfer', 'migration'],
		['install', 'setup', 'installation'],
		['export', 'download', 'backup'],
		['import', 'restore', 'upload'],
		['permission', 'access', 'right', 'grant'],
		['signin', 'password', 'sso'],
		['person', 'people', 'user', 'member', 'teammate', 'colleague'],
		['leave', 'quit', 'offboard', 'depart'],
		['approve', 'approval', 'review', 'accept'],
		['page', 'document', 'artifact', 'doc'],
		['task', 'todo'],
		['ai', 'assistant', 'agent', 'llm', 'bot'],
		['price', 'cost', 'pricing', 'pay', 'free'],
		['host', 'hosting', 'hosted', 'server'],
		['private', 'personal', 'confidential', 'secret'],
		['public', 'outside', 'anyone'],
		['change', 'edit', 'update', 'rename', 'fix'],
		['stop', 'disable', 'off', 'turn'],
		['expire', 'expiry', 'lifetime', 'valid'],
		['error', 'fail', 'broken', 'refuse', 'wrong'],
		['list', 'show', 'see', 'find', 'view'],
		['address', 'url', 'link'],
		['key', 'token', 'credential'],
		['backlog', 'board', 'roadmap'],
		['approve', 'signoff', 'publish', 'live'],
		['shrink', 'smaller', 'small'],
		['memory', 'note'],
		['rank', 'priority', 'score'],
		['model', 'llm'],
		['undo', 'revert', 'rollback'],
		['limit', 'cap', 'maximum', 'most'],
		['procedure', 'playbook', 'howto', 'runbook'],
		['alias', 'nickname'],
	];

	/** Everyday phrases as the one word the manual's wording stems to. */
	private const PHRASES = [
		'/\blog(ged|ging|s)? (in|into|on)\b/' => 'signin',
		'/\blog(ged|ging|s)? out\b/'         => 'signin',
		'/\blogin\b/'                        => 'signin',
		'/\bsign(ed|ing|s)?[ -](in|into|on)\b/' => 'signin',
		'/\bsign(ed|ing|s)?[ -]off\b/'       => 'approve',
		'/\b(make|made|making|go|goes|went) (it |them )?live\b/' => 'approve live',
		'/\bset(ting|s)?[ -]up\b/'           => 'setup',
		'/\bhook(ed|ing|s)?[ -]up\b/'        => 'connect',
		'/\blast day\b/'                     => 'leave',
		'/\btak(e|es|ing) (it |them |that )?back\b/' => 'undo',
		'/\btim(e|es|ed|ing)[ -]out\b/'      => 'expire',
		'/\bhow[ -]to\b/'                    => 'howto',
		'/\bto[ -]do\b/'                     => 'todo',
		'/\broll(ed|ing|s)?[ -]back\b/'      => 'rollback',
		'/\bcost(s|ing)?\b/'                 => 'price',
	];

	/** @var array<string, array<string, mixed>> */
	private static array $indexes = [];

	/**
	 * The passages that answer $question, best first, and where else to look.
	 *
	 * @param array<int, array{name:string, title:string, url:string, html:string}> $pages
	 * @return array{results: array<int, array{page:string, title:string, section:string, url:string, text:string}>, more: array<int, array{page:string, title:string, section:string, url:string}>, weak: bool}
	 */
	public static function find(array $pages, string $question, int $limit = self::LIMIT, int $maxText = self::MAX_TEXT): array {
		$empty = ['results' => [], 'more' => [], 'weak' => false];
		$index = self::index($pages);
		$whole = self::query($question, $index);
		if ($whole['terms'] === [] || $index['passages'] === []) {
			return $empty;
		}

		$ranked = self::rank($whole, $index);
		if ($ranked === []) {
			return $empty;
		}

		// Each part of a question in several parts gets its best passage first.
		$picked = [];
		$parts  = self::parts($question);
		if (count($parts) > 1) {
			$limit = max($limit, min(self::LIMIT_PARTS, self::PER_PART * count($parts) + 1));
			foreach ($parts as $part) {
				$query = self::query($part, $index);
				if ($query['terms'] === []) {
					continue;
				}
				foreach (array_slice(array_keys(self::rank($query, $index)), 0, self::PER_PART) as $id) {
					$picked[$id] ??= $query;
				}
			}
		}
		// Then the best of the whole question, leaving out what barely matches:
		// a passage that shares one common word is a distraction, not an answer.
		$floor = self::FLOOR * (float) reset($ranked);
		foreach ($ranked as $id => $score) {
			if (count($picked) >= max(1, $limit) || $score < $floor) {
				break;
			}
			$picked[$id] ??= $whole;
		}
		$picked = array_slice($picked, 0, max(1, $limit), true);
		// Best for the whole question first, whichever part picked it.
		uksort($picked, static fn (int $x, int $y): int => ($ranked[$y] ?? 0.0) <=> ($ranked[$x] ?? 0.0));

		$results = [];
		foreach ($picked as $id => $query) {
			$passage   = $index['passages'][$id];
			$results[] = [
				'page'    => $passage['page'],
				'title'   => $passage['title'],
				'section' => $passage['section'],
				'url'     => $passage['url'],
				'text'    => self::focus($passage['text'], $query, $index, $results === [] ? 2 * $maxText : $maxText),
			];
		}

		$more = [];
		foreach ($ranked as $id => $score) {
			if (isset($picked[$id])) {
				continue;
			}
			if ($score < $floor / 2) {
				break;
			}
			$passage = $index['passages'][$id];
			$more[]  = ['page' => $passage['page'], 'title' => $passage['title'], 'section' => $passage['section'], 'url' => $passage['url']];
			if (count($more) >= self::MORE) {
				break;
			}
		}

		// Weak: the results together have under half of what the question asks about.
		$asked = array_sum($whole['idf']);
		$have  = 0.0;
		foreach ($whole['terms'] as $word => $variants) {
			foreach (array_keys($picked) as $id) {
				foreach ($variants as $variant => $weight) {
					if (isset($index['passages'][$id]['tf'][$variant]) || isset($index['passages'][$id]['head'][$variant])) {
						$have += $whole['idf'][$word];
						continue 3;
					}
				}
			}
		}

		return ['results' => $results, 'more' => $more, 'weak' => $asked > 0.0 && $have / $asked < 0.5];
	}

	/**
	 * One section of a page as its whole text: by its anchor or its heading.
	 *
	 * @param array{name:string, title:string, url:string, html:string} $page
	 * @return array{page:string, title:string, section:string, url:string, text:string}|null
	 */
	public static function section(array $page, string $name): ?array {
		$want = self::fold(trim($name, " #\t\n"));
		if ($want === '') {
			return null;
		}
		foreach (self::passages($page) as $passage) {
			$last = (string) array_slice(explode(' › ', $passage['section']), -1)[0];
			if ($passage['anchor'] === $want || self::fold($passage['section']) === $want || self::fold($last) === $want) {
				return ['page' => $passage['page'], 'title' => $passage['title'], 'section' => $passage['section'], 'url' => $passage['url'], 'text' => $passage['text']];
			}
		}

		return null;
	}

	/**
	 * A page as passages: its introduction, then every h2 and h3 section.
	 * An h3 passage is named "h2 heading › h3 heading".
	 *
	 * @param array{name:string, title:string, url:string, html:string} $page
	 * @return array<int, array{page:string, title:string, section:string, parent:string, anchor:string, url:string, text:string}>
	 */
	public static function passages(array $page): array {
		$parts = preg_split('/(<h[23]\b[^>]*>.*?<\/h[23]>)/is', $page['html'], -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$page['html']];
		$intro = (string) preg_replace('/<h1\b[^>]*>.*?<\/h1>/is', '', (string) array_shift($parts));
		$out   = [];
		$add   = static function (string $section, string $parent, string $anchor, string $html) use (&$out, $page): void {
			$text = Manual::text($html);
			if ($text === '') {
				return;
			}
			$out[] = [
				'page'    => $page['name'],
				'title'   => $page['title'],
				'section' => $section,
				'parent'  => $parent,
				'anchor'  => $anchor,
				'url'     => $page['url'] . ($anchor !== '' ? '#' . $anchor : ''),
				'text'    => $text,
			];
		};
		$add('', '', '', $intro);

		$h2       = '';
		$h2Anchor = '';
		while ($parts !== []) {
			$head = (string) array_shift($parts);
			$body = (string) array_shift($parts);
			preg_match('/\bid="([^"]*)"/i', $head, $id);
			$title  = trim(html_entity_decode(wp_strip_all_tags($head), ENT_QUOTES, 'UTF-8'));
			$anchor = (string) ($id[1] ?? '');
			if (stripos($head, '<h2') === 0) {
				$h2       = $title;
				$h2Anchor = $anchor;
				$add($title, '', $anchor, $body);
			} else {
				$add($h2 !== '' ? $h2 . ' › ' . $title : $title, $h2, $anchor !== '' ? $anchor : $h2Anchor, $body);
			}
		}

		return $out;
	}

	/**
	 * The index of a manual: its passages with their word counts, and how
	 * many passages each word is in.
	 *
	 * @param array<int, array{name:string, title:string, url:string, html:string}> $pages
	 * @return array<string, mixed>
	 */
	private static function index(array $pages): array {
		$key = md5(implode('|', array_map(static fn (array $p): string => $p['name'] . ':' . strlen($p['html']), $pages)));
		if (isset(self::$indexes[$key])) {
			return self::$indexes[$key];
		}

		$passages = [];
		$df       = [];
		$length   = 0;
		foreach ($pages as $page) {
			$titleWords = array_flip(self::words($page['title']));
			foreach (self::passages($page) as $passage) {
				$words = self::words($passage['text']);
				$tf    = array_count_values($words);
				foreach ($tf as $word => $count) {
					$df[$word] = ($df[$word] ?? 0) + 1;
				}
				$own  = (string) array_slice(explode(' › ', $passage['section']), -1)[0];
				// A page's introduction is headed by the page's title.
				$head = $passage['section'] === '' ? $titleWords : array_flip(self::words($own));
				foreach ($head as $word => $i) {
					if (! isset($tf[$word])) {
						$df[$word] = ($df[$word] ?? 0) + 1; // A word only the heading has still finds the passage.
					}
				}
				$length    += count($words);
				$passages[] = $passage + [
					'tf'     => $tf,
					'len'    => count($words),
					'head'   => $head,
					'parent' => $passage['parent'],
					'up'     => array_flip(self::words($passage['parent'])),
					'top'    => $titleWords,
					'plain'  => ' ' . self::plain($own . ' ' . $passage['text']) . ' ',
				];
			}
		}

		self::$indexes = [$key => ['passages' => $passages, 'df' => $df, 'n' => count($passages), 'avg' => max(1.0, $length / max(1, count($passages)))]];

		return self::$indexes[$key];
	}

	/**
	 * A question as weighted words: each of its own words with the words
	 * that stand in for it (synonyms, or the nearest word of the manual
	 * when the manual never uses it), and the runs of words to look for
	 * as written.
	 *
	 * @param array<string, mixed> $index
	 * @return array{terms: array<string, array<string, float>>, idf: array<string, float>, runs: array<int, array{0:string, 1:int}>, raw: string}
	 */
	private static function query(string $question, array $index): array {
		$terms = [];
		foreach (array_slice(array_values(array_unique(self::words($question))), 0, 16) as $word) {
			$variants = [$word => 1.0];
			foreach (self::synonyms($word) as $other) {
				$variants[$other] ??= 0.3;
			}
			$known = array_filter(array_keys($variants), static fn (string $w): bool => isset($index['df'][$w]));
			if ($known === [] && mb_strlen($word) >= 5) {
				$near = self::nearest($word, $index['df']);
				if ($near !== '') {
					$variants[$near] = 0.7;
				}
			}
			$terms[$word] = $variants;
		}

		$idf = [];
		foreach ($terms as $word => $variants) {
			$best = 0.0;
			foreach ($variants as $variant => $weight) {
				if (isset($index['df'][$variant])) {
					$best = max($best, $weight * self::idf($index, $variant));
				}
			}
			// A word the manual has nowhere still counts as something asked about.
			$idf[$word] = $best > 0.0 ? $best : self::idf($index, '') * 0.25;
		}

		// Runs of the person's own words, longest first: "add a scope".
		$raw  = array_values(array_filter(preg_split('/[^\p{L}\p{N}]+/u', self::fold($question)) ?: [], static fn (string $w): bool => $w !== ''));
		$runs = [];
		for ($n = min(5, count($raw)); $n >= 2; $n--) {
			for ($i = 0; $i + $n <= count($raw); $i++) {
				$run     = array_slice($raw, $i, $n);
				$content = array_filter($run, static fn (string $w): bool => mb_strlen($w) >= 3 && ! in_array($w, self::STOP, true));
				// A run counts when at least two of its words say something.
				if (count($content) < 2) {
					continue;
				}
				$runs[] = [' ' . implode(' ', $run) . ' ', $n];
			}
		}

		return ['terms' => $terms, 'idf' => $idf, 'runs' => $runs, 'raw' => self::fold($question)];
	}

	/**
	 * Passage ids by score, best first; only passages that match.
	 *
	 * @param array{terms: array<string, array<string, float>>, idf: array<string, float>, runs: array<int, array{0:string, 1:int}>, raw: string} $query
	 * @param array<string, mixed>                                                                                                       $index
	 * @return array<int, float>
	 */
	private static function rank(array $query, array $index): array {
		$asked  = array_sum($query['idf']);
		$scores = [];
		foreach ($index['passages'] as $id => $passage) {
			$score   = 0.0;
			$matched = 0.0;
			foreach ($query['terms'] as $word => $variants) {
				$best = 0.0;
				foreach ($variants as $variant => $weight) {
					$tf    = (int) ($passage['tf'][$variant] ?? 0);
					$boost = (isset($passage['head'][$variant]) ? 1.2 : 0.0) + (isset($passage['up'][$variant]) ? 0.8 : 0.0) + (isset($passage['top'][$variant]) ? 0.6 : 0.0);
					if ($tf === 0 && $boost === 0.0) {
						continue;
					}
					$norm = $tf > 0 ? $tf * (self::K1 + 1) / ($tf + self::K1 * (1 - self::B + self::B * $passage['len'] / $index['avg'])) : 0.0;
					$best = max($best, $weight * self::idf($index, $variant) * ($norm + $boost));
				}
				if ($best > 0.0) {
					$score   += $best;
					$matched += $query['idf'][$word];
				}
			}
			if ($score <= 0.0) {
				continue;
			}
			// A passage with everything asked about beats one that repeats one word.
			$scores[$id] = $score * (0.35 + 0.65 * ($asked > 0.0 ? $matched / $asked : 0.0)) * self::prior($passage['page'], $query['raw']);
		}
		arsort($scores);

		// The person's own words, as written: only worth checking near the top.
		if ($query['runs'] !== []) {
			$mean = $asked / max(1, count($query['idf']));
			foreach (array_slice(array_keys($scores), 0, 80) as $id) {
				$found = [];
				foreach ($query['runs'] as [$run, $n]) {
					foreach ($found as $longer) {
						if (str_contains($longer, $run)) {
							continue 2; // Part of a longer run already counted.
						}
					}
					if (str_contains($index['passages'][$id]['plain'], $run)) {
						$found[]      = $run;
						$scores[$id] += $n * $mean * 0.9 * self::prior($index['passages'][$id]['page'], $query['raw']);
					}
				}
			}
			arsort($scores);
		}

		return $scores;
	}

	/**
	 * A passage's text, whole when it fits; else the heading lines and the
	 * paragraphs, list items and table rows that match, in their order.
	 *
	 * @param array{terms: array<string, array<string, float>>, idf: array<string, float>, runs: array<int, array{0:string, 1:int}>, raw: string} $query
	 * @param array<string, mixed>                                                                                                       $index
	 */
	private static function focus(string $text, array $query, array $index, int $max): string {
		if (mb_strlen($text) <= $max) {
			return $text;
		}

		$blocks = self::blocks($text);

		$scores = [];
		foreach ($blocks as $i => $block) {
			$words = array_flip(self::words($block));
			$plain = ' ' . self::plain($block) . ' ';
			$score = 0.0;
			foreach ($query['terms'] as $word => $variants) {
				foreach ($variants as $variant => $weight) {
					if (isset($words[$variant])) {
						$score += $weight * self::idf($index, $variant);
						break;
					}
				}
			}
			foreach ($query['runs'] as [$run, $n]) {
				if (str_contains($plain, $run)) {
					$score += $n * 3.0;
				}
			}
			$scores[$i] = $score;
		}

		$order = $scores;
		arsort($order);
		$keep = [];
		$used = 0;
		$take = static function (int $i) use (&$keep, &$used, $blocks, $max): bool {
			$size = mb_strlen($blocks[$i]) + 2;
			if (isset($keep[$i]) || $used + $size > $max) {
				return false;
			}
			$keep[$i] = true;
			$used    += $size;

			return true;
		};
		// The opening lines say what the passage is about.
		if (isset($blocks[0]) && mb_strlen($blocks[0]) <= 320) {
			$take(0);
		}
		foreach ($order as $i => $score) {
			if ($score <= 0.0) {
				break;
			}
			if (mb_strlen($blocks[$i]) > $max && $keep === []) {
				return Manual::clip($blocks[$i], $max); // One block longer than the room there is.
			}
			$take($i);
		}
		// Then what follows each match, for context, while there is room.
		foreach (array_keys($keep) as $i) {
			if (isset($blocks[$i + 1])) {
				$take($i + 1);
			}
		}
		if ($keep === []) {
			return Manual::clip($text, $max);
		}

		ksort($keep);
		$out  = '';
		$last = -1;
		foreach (array_keys($keep) as $i) {
			$item  = str_starts_with($blocks[$i], '- ') || str_starts_with($blocks[$i], '| ');
			$out  .= ($out === '' ? '' : ($i !== $last + 1 ? "\n\n…\n\n" : ($item ? "\n" : "\n\n"))) . $blocks[$i];
			$last  = $i;
		}

		return $out . ($last < count($blocks) - 1 ? "\n\n…" : '');
	}

	/**
	 * A passage's text as blocks: paragraphs, and one per list item or table row.
	 *
	 * @return array<int, string>
	 */
	private static function blocks(string $text): array {
		$blocks = [];
		foreach (preg_split('/\n{2,}/', $text) ?: [] as $paragraph) {
			foreach (preg_split('/\n(?=- |\| )/', $paragraph) ?: [$paragraph] as $line) {
				if (trim($line) !== '') {
					$blocks[] = trim($line);
				}
			}
		}

		return $blocks;
	}

	/**
	 * The questions inside one message, when there are several.
	 *
	 * @return array<int, string>
	 */
	private static function parts(string $question): array {
		$parts = [];
		foreach (preg_split('/[?!;\n]+|\.\s+/u', $question) ?: [] as $part) {
			if (count(array_unique(self::words($part))) >= 1) {
				$parts[] = trim($part);
			}
		}

		return count($parts) > 1 ? array_slice($parts, 0, 4) : [];
	}

	/** How much a page counts for this question: the changelog and the website's pages rank lower unless asked about. */
	private static function prior(string $page, string $question): float {
		if ($page === 'changelog') {
			return preg_match('/changelog|release note|what.?s new|new in|changed in|since when|which version|\d+\.\d+/', $question) === 1 ? 1.0 : 0.3;
		}
		if ($page === 'README') {
			return 0.5;
		}
		if (str_starts_with($page, 'compare') || $page === 'how-tomatio-compares') {
			return preg_match('/compar|versus|\bvs\b|alternative|differen|instead of|better than|notion|mem0|obsidian|confluence|zep|letta/', $question) === 1 ? 1.0 : 0.6;
		}
		if (str_starts_with($page, 'site-')) {
			return 0.85;
		}

		return 1.0;
	}

	/** @param array<string, mixed> $index */
	private static function idf(array $index, string $word): float {
		$df = (int) ($index['df'][$word] ?? 0);

		return log(1 + ($index['n'] - $df + 0.5) / ($df + 0.5));
	}

	/**
	 * The other words of $word's groups, as stems.
	 *
	 * @return array<int, string>
	 */
	private static function synonyms(string $word): array {
		static $map = null;
		if ($map === null) {
			$map = [];
			foreach (self::SYNONYMS as $group) {
				$stems = array_values(array_unique(array_map([self::class, 'stem'], $group)));
				foreach ($stems as $stem) {
					$map[$stem] = array_values(array_unique(array_merge($map[$stem] ?? [], array_diff($stems, [$stem]))));
				}
			}
		}

		return $map[$word] ?? [];
	}

	/**
	 * The word of the manual nearest to one it never uses: one letter off
	 * (two for a long word), the most used when several are. '' when none.
	 *
	 * @param array<string, int> $df
	 */
	private static function nearest(string $word, array $df): string {
		$allow = mb_strlen($word) >= 8 ? 2 : 1;
		$best  = '';
		$bestD = $allow + 1;
		foreach ($df as $known => $count) {
			$known = (string) $known;
			if (abs(strlen($known) - strlen($word)) > $allow || $known[0] !== $word[0]) {
				continue;
			}
			$d = levenshtein($word, $known);
			if ($d < $bestD || ($d === $bestD && $best !== '' && $count > $df[$best])) {
				$best  = $known;
				$bestD = $d;
			}
		}

		return $bestD <= $allow ? $best : '';
	}

	/**
	 * The words of a text that say something, as stems.
	 *
	 * @return array<int, string>
	 */
	private static function words(string $text): array {
		$out = [];
		$text = (string) preg_replace(array_keys(self::PHRASES), array_values(self::PHRASES), self::fold($text));
		// A version number is one word: "1.11.5" finds its release notes.
		$text = (string) preg_replace('/\b(\d+)\.(\d+)(?:\.(\d+))?\b/', 'v$1x$2x$3', $text);
		foreach (preg_split('/[^\p{L}\p{N}]+/u', $text) ?: [] as $word) {
			if ($word === '' || in_array($word, self::STOP, true) || (mb_strlen($word) < 3 && $word !== 'ai')) {
				continue;
			}
			$out[] = self::stem($word);
		}

		return $out;
	}

	/** A light stem: "scopes", "scoped" and "scoping" are "scop". */
	private static function stem(string $word): string {
		$n = strlen($word);
		if ($n > 4 && str_ends_with($word, 'ies')) {
			$word = substr($word, 0, -3) . 'y';
		} elseif ($n > 5 && str_ends_with($word, 'ing')) {
			$word = substr($word, 0, -3);
		} elseif ($n > 4 && str_ends_with($word, 'ed')) {
			$word = substr($word, 0, -2);
		} elseif ($n > 3 && str_ends_with($word, 's') && ! str_ends_with($word, 'ss')) {
			$word = substr($word, 0, -1);
		}
		if (strlen($word) > 4 && str_ends_with($word, 'e')) {
			$word = substr($word, 0, -1);
		}

		return $word;
	}

	/** Text as lower-case words with one space between, for finding a run of words. */
	private static function plain(string $text): string {
		return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', self::fold($text)));
	}

	private static function fold(string $text): string {
		return mb_strtolower(remove_accents(html_entity_decode($text, ENT_QUOTES, 'UTF-8')));
	}
}
