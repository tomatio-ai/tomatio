<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Memory\Routing;

/**
 * The built-in backend (#1365): no network, no model.
 *
 *  - project: an explicit hint ("project Apollo", "proyecto Apollo",
 *    "#apollo") counts most, then the project's name as a whole word, then
 *    words its description shares with the text.
 *  - sensitive: a bilingual (English and Spanish) list of words about pay
 *    and money between people, contracts and legal matters, health and
 *    family.
 *  - personal: words about the person's own life against words about work.
 *
 * Pure PHP, no WordPress, so unit tests cover it directly.
 */
final class RulesClassifier implements Classifier {

	/** Words that make a memory sensitive. Accents are folded before matching. */
	public const SENSITIVE = [
		// Pay and money between people.
		'salary', 'salaries', 'payroll', 'pay rise', 'bonus', 'wage', 'wages', 'loan', 'debt', 'owe', 'owes', 'mortgage', 'bank account', 'iban', 'tax return', 'net worth', 'inheritance',
		'sueldo', 'salario', 'nomina', 'nominas', 'prestamo', 'deuda', 'hipoteca', 'cuenta bancaria', 'declaracion de la renta', 'herencia', 'subida de sueldo',
		// Contracts and legal matters.
		'contract', 'lawsuit', 'lawyer', 'attorney', 'nda', 'divorce', 'custody', 'severance', 'dismissal', 'fired', 'settlement',
		'contrato', 'demanda', 'abogado', 'abogada', 'divorcio', 'custodia', 'despido', 'finiquito', 'juicio', 'denuncia',
		// Health.
		'diagnosis', 'diagnosed', 'doctor', 'hospital', 'surgery', 'therapy', 'therapist', 'medication', 'pregnant', 'pregnancy', 'illness', 'sick leave', 'cancer', 'depression', 'anxiety',
		'diagnostico', 'medico', 'medica', 'cirugia', 'operacion', 'terapia', 'medicacion', 'medicamento', 'embarazada', 'embarazo', 'enfermedad', 'baja medica', 'ansiedad', 'depresion',
		// Family.
		'my wife', 'my husband', 'my partner', 'my kids', 'my children', 'my son', 'my daughter', 'my mother', 'my father', 'my family',
		'mi mujer', 'mi esposa', 'mi marido', 'mi pareja', 'mis hijos', 'mi hijo', 'mi hija', 'mi madre', 'mi padre', 'mi familia',
	];

	/** Words about the person's own life. */
	public const PERSONAL = [
		'my wife', 'my husband', 'my partner', 'my kids', 'my children', 'my son', 'my daughter', 'my mother', 'my father', 'my family', 'my birthday', 'my doctor', 'my house', 'my flat', 'my car',
		'birthday', 'anniversary', 'vacation', 'holiday', 'weekend', 'hobby', 'gym', 'dentist', 'groceries', 'school run', 'wedding', 'dinner with',
		'mi mujer', 'mi esposa', 'mi marido', 'mi pareja', 'mis hijos', 'mi hijo', 'mi hija', 'mi madre', 'mi padre', 'mi familia', 'mi casa', 'mi piso', 'mi coche', 'mi medico',
		'cumpleanos', 'aniversario', 'vacaciones', 'fin de semana', 'gimnasio', 'dentista', 'compra del super', 'boda', 'cena con',
	];

	/** Words about work in a team brain. */
	public const WORK = [
		'project', 'release', 'deploy', 'pull request', 'pr', 'issue', 'bug', 'roadmap', 'client', 'customer', 'meeting', 'sprint', 'backlog', 'invoice', 'team', 'repo', 'branch', 'merge', 'launch', 'deadline',
		'proyecto', 'version', 'despliegue', 'incidencia', 'cliente', 'reunion', 'equipo', 'factura', 'entrega', 'lanzamiento', 'plazo',
	];

	/** Words too common to say anything about a project. */
	private const STOP = [
		'about', 'after', 'also', 'and', 'are', 'for', 'from', 'have', 'into', 'its', 'more', 'not', 'our', 'that', 'the', 'their', 'this', 'with', 'what', 'when', 'where', 'which', 'will', 'your',
		'para', 'pero', 'como', 'esta', 'este', 'esto', 'sobre', 'todo', 'todos', 'nuestro', 'nuestra', 'donde', 'cuando', 'desde', 'hasta', 'entre', 'tambien', 'project', 'proyecto', 'team', 'equipo',
	];

	public function id(): string {
		return 'rules';
	}

	public function classify(string $text, array $questions): ?array {
		$folded = self::fold($text);
		$out    = [];
		foreach ($questions as $question) {
			$id = $question['id'];
			if ($id === Router::Q_PROJECT) {
				$probs = self::project($folded, $question['options']);
				if ($probs !== []) {
					$out[ $id ] = $probs;
				}
			} elseif ($id === Router::Q_SENSITIVE) {
				$hits       = self::hits($folded, self::SENSITIVE);
				$yes        = $hits === 0 ? 0.1 : ( $hits === 1 ? 0.75 : 0.9 );
				$out[ $id ] = ['yes' => $yes, 'no' => round(1 - $yes, 4)];
			} elseif ($id === Router::Q_PERSONAL) {
				$personal   = self::hits($folded, self::PERSONAL);
				$work       = self::hits($folded, self::WORK);
				$p          = $personal === 0 ? 0.1 : round(( $personal + 0.2 ) / ( $personal + $work + 0.4 ), 4);
				$out[ $id ] = ['personal' => $p, 'work' => round(1 - $p, 4)];
			}
		}

		return $out;
	}

	/**
	 * @param array<int, mixed> $options
	 * @return array<string, float>
	 */
	private static function project(string $folded, array $options): array {
		$scores = [];
		$words  = array_flip(self::words($folded));
		foreach ($options as $option) {
			if (! is_array($option) || ! isset($option['id'], $option['label'])) {
				continue;
			}
			$name  = self::fold((string) $option['label']);
			$score = 0.0;
			if ($name !== '') {
				$quoted = preg_quote($name, '/');
				if (preg_match('/(?:\bproject|\bproyecto|#)\s*:?\s*' . $quoted . '\b/u', $folded) === 1) {
					$score += 5;
				} elseif (preg_match('/\b' . $quoted . '\b/u', $folded) === 1) {
					$score += 3;
				}
			}
			$shared = 0;
			foreach (array_unique(self::words(self::fold((string) ( $option['description'] ?? '' )))) as $word) {
				if (isset($words[ $word ])) {
					++$shared;
				}
			}
			$score += min(2.0, $shared * 0.5);
			if ($score > 0) {
				$scores[ (string) $option['id'] ] = $score;
			}
		}
		if ($scores === []) {
			return [];
		}

		// One more unit of "none of these" keeps a single weak match unsure.
		$total = array_sum($scores) + 1;
		$out   = [];
		foreach ($scores as $id => $score) {
			$out[ (string) $id ] = round($score / $total, 4);
		}
		arsort($out);

		return $out;
	}

	/** @param string[] $list */
	private static function hits(string $folded, array $list): int {
		$hits = 0;
		foreach ($list as $phrase) {
			if (preg_match('/\b' . preg_quote($phrase, '/') . '\b/u', $folded) === 1) {
				++$hits;
			}
		}

		return $hits;
	}

	/** @return string[] words of four letters or more, without stop words. */
	private static function words(string $folded): array {
		$parts = preg_split('/[^a-z0-9]+/', $folded) ?: [];
		$stop  = array_flip(self::STOP);

		return array_values(array_filter($parts, static fn (string $w): bool => strlen($w) >= 4 && ! isset($stop[ $w ])));
	}

	/** Lower case, accents and ñ folded to plain letters, so "nómina" matches "nomina". */
	public static function fold(string $text): string {
		$text = function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);

		return strtr($text, [
			'á' => 'a', 'à' => 'a', 'ä' => 'a', 'â' => 'a', 'é' => 'e', 'è' => 'e', 'ë' => 'e', 'ê' => 'e',
			'í' => 'i', 'ì' => 'i', 'ï' => 'i', 'î' => 'i', 'ó' => 'o', 'ò' => 'o', 'ö' => 'o', 'ô' => 'o',
			'ú' => 'u', 'ù' => 'u', 'ü' => 'u', 'û' => 'u', 'ñ' => 'n', 'ç' => 'c',
		]);
	}
}
