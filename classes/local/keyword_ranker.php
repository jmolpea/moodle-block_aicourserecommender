<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace block_aicourserecommender\local;

/**
 * Orders courses by the words they share with the answers of a learner, without AI.
 *
 * It is the list shown while the AI cannot make one (setting "List without AI when the AI is not available"). It
 * compares words, not meanings: it knows nothing about synonyms, levels or goals.
 *
 * Rules:
 *  - A word is a run of letters or digits of at least MIN_WORD_LENGTH characters.
 *  - Case, accents and a final "s" (longer words) are ignored: "Gestión", "gestion" and "gestiones" start the same.
 *  - Very common words of English, Spanish and Portuguese do not count (STOPWORDS). Other languages have no list.
 *  - A course counts each different word once, wherever it is: name, category, tags, description or AI summary.
 *  - Courses that share no word are left out. Order: more shared words first; on a tie, the newest course first.
 *
 * @package    block_aicourserecommender
 * @copyright  2026 Pluginia <https://pluginia.es>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class keyword_ranker {
    /** @var int Shortest word that counts. */
    public const MIN_WORD_LENGTH = 3;

    /** @var int Shared words shown to the learner as the reason of each course. */
    public const MAX_REASON_WORDS = 5;

    /** @var int Courses read from the database at a time. */
    protected const CHUNK = 500;

    /** @var string[] Words that say nothing about a topic, in English, Spanish and Portuguese (accents optional). */
    public const STOPWORDS = [
        // English.
        'the', 'and', 'for', 'with', 'that', 'this', 'these', 'those', 'from', 'have', 'has', 'had', 'are', 'was',
        'were', 'will', 'would', 'can', 'could', 'should', 'about', 'into', 'your', 'you', 'our', 'their', 'them',
        'they', 'not', 'but', 'what', 'which', 'who', 'how', 'when', 'where', 'why', 'more', 'most', 'some', 'any',
        'all', 'also', 'very', 'than', 'then', 'its', 'his', 'her', 'want', 'like', 'need', 'been', 'being', 'one',
        'two', 'there', 'here', 'just', 'only', 'other', 'such', 'per', 'each', 'get', 'out', 'new', 'work',
        // Spanish.
        'que', 'los', 'las', 'del', 'una', 'uno', 'unos', 'unas', 'con', 'por', 'para', 'como', 'más', 'pero', 'sus',
        'este', 'esta', 'estos', 'estas', 'ese', 'esa', 'eso', 'esto', 'hay', 'ser', 'son', 'soy', 'está', 'están',
        'estoy', 'tengo', 'tiene', 'tienen', 'quiero', 'quiere', 'sobre', 'entre', 'desde', 'hasta', 'muy', 'también',
        'cuando', 'donde', 'porque', 'qué', 'cómo', 'mis', 'nos', 'sin', 'todo', 'toda', 'todos', 'todas', 'cada',
        'otro', 'otra', 'otros', 'otras', 'algo', 'poco', 'mucho', 'mucha', 'puedo', 'poder', 'hacer', 'ella',
        'ellos', 'nosotros', 'usted', 'han', 'sea', 'fue', 'era', 'les', 'ejemplo', 'trabajo',
        // Portuguese.
        'não', 'uma', 'uns', 'umas', 'com', 'mais', 'mas', 'seu', 'sua', 'seus', 'suas', 'estes', 'esse', 'essa',
        'isso', 'isto', 'são', 'sou', 'estão', 'estou', 'tenho', 'tem', 'têm', 'quero', 'quer', 'até', 'muito',
        'muita', 'também', 'quando', 'onde', 'meu', 'minha', 'meus', 'minhas', 'sem', 'outro', 'outra', 'outros',
        'outras', 'pouco', 'posso', 'fazer', 'ela', 'eles', 'nós', 'você', 'foi', 'dos', 'das', 'nas', 'aos', 'pelo',
        'pela', 'num', 'numa', 'exemplo', 'trabalho',
        // Words of the questionnaire itself, in the three languages.
        'course', 'courses', 'learn', 'learning', 'hour', 'hours', 'week', 'weeks', 'time', 'year', 'years', 'curso',
        'cursos', 'aprender', 'hora', 'horas', 'semana', 'semanas', 'tiempo', 'tempo', 'año', 'años', 'ano', 'anos',
    ];

    /** @var array<string, true>|null Normalised stop words, built once per request. */
    protected static ?array $stopwords = null;

    /**
     * Courses that share words with the answers of a learner, the ones with more shared words first.
     *
     * @param int[] $courseids Courses that can be recommended to the learner.
     * @param string[] $answers Answers of the learner.
     * @param int $max Maximum number of courses returned.
     * @return array<int, string[]> Shared words, as the learner wrote them, keyed by course id and already in order.
     */
    public static function rank(array $courseids, array $answers, int $max): array {
        global $DB;
        $wanted = self::get_words(implode(' ', $answers));
        if (!$wanted || !$courseids || $max <= 0) {
            return [];
        }
        $categories = $DB->get_records_menu('course_categories', null, '', 'id, name');
        $found = [];
        foreach (array_chunk($courseids, self::CHUNK) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED);
            $courses = $DB->get_records_select('course', "id $insql", $params, '', 'id, fullname, summary, category');
            $summaries = summary_manager::get_summaries($chunk);
            $tags = \core_tag_tag::get_items_tags('core', 'course', $chunk);
            foreach ($courses as $course) {
                $texts = [
                    $course->fullname,
                    $categories[$course->category] ?? '',
                    (string) $course->summary,
                    (string) ($summaries[$course->id]->summary ?? ''),
                ];
                foreach ($tags[$course->id] ?? [] as $tag) {
                    $texts[] = $tag->rawname;
                }
                $shared = array_intersect_key($wanted, self::get_words(implode(' ', $texts)));
                if ($shared) {
                    $found[(int) $course->id] = array_values($shared);
                }
            }
        }
        // Stable order: more shared words first, then the newest course (highest id).
        uksort($found, static fn(int $a, int $b): int => [count($found[$b]), $b] <=> [count($found[$a]), $a]);
        return array_slice($found, 0, $max, true);
    }

    /**
     * The different words of a text that count for the comparison.
     *
     * @param string $text Text, plain or HTML.
     * @return array<string, string> The word as it was written, keyed by its normalised form, in order of appearance.
     */
    public static function get_words(string $text): array {
        if (self::$stopwords === null) {
            self::$stopwords = array_fill_keys(array_map([self::class, 'normalise'], self::STOPWORDS), true);
        }
        $parts = preg_split('/[^\p{L}\p{N}]+/u', html_to_text($text, 0, false), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $words = [];
        foreach ($parts as $part) {
            $key = self::normalise($part);
            if (\core_text::strlen($key) < self::MIN_WORD_LENGTH || isset(self::$stopwords[$key]) || isset($words[$key])) {
                continue;
            }
            $words[$key] = $part;
        }
        return $words;
    }

    /**
     * Form of a word used to compare: lower case, without accents and without a final "s" when it is long enough to
     * be a plural ("equipos" and "equipo", "courses" and "course").
     *
     * @param string $word Word.
     * @return string
     */
    protected static function normalise(string $word): string {
        $word = \core_text::strtolower($word);
        $decomposed = \Normalizer::normalize($word, \Normalizer::FORM_D);
        if (is_string($decomposed)) {
            $word = (string) preg_replace('/\p{Mn}+/u', '', $decomposed);
        }
        if (\core_text::strlen($word) > 4 && str_ends_with($word, 's')) {
            $word = \core_text::substr($word, 0, -1);
        }
        return $word;
    }
}
