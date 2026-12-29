<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace block_aicourserecommender\local;

use block_aicourserecommender\event\recommendations_viewed;
use block_aicourserecommender\output\card_exporter;

/**
 * Builds, stores and pages the AI ranking of each learner.
 *
 * @package    block_aicourserecommender
 * @copyright  2026 Pluginia <https://pluginia.es>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class ranking_manager {
    /** @var string Ranking table. */
    public const TABLE = 'block_aicourserecommender_ranking';

    /** @var string Result status: recommendations available. */
    public const STATUS_OK = 'ok';
    /** @var string Result status: nothing to recommend now. */
    public const STATUS_NORESULTS = 'noresults';
    /** @var string Result status: the AI failed or is not available. */
    public const STATUS_ERROR = 'error';
    /** @var string Result status: the learner has not answered the questionnaire. */
    public const STATUS_QUESTIONNAIRE = 'questionnaire';
    /** @var string Result status: the learner has not accepted the AI usage policy of the site. */
    public const STATUS_AIPOLICY = 'aipolicy';

    /** @var int Seconds to wait for the ranking lock of a learner. */
    public const LOCK_TIMEOUT = 60;

    /** @var string Error code: the daily limit of the learner is reached and there is no ranking to show. */
    public const ERROR_LIMIT = 'limit';
    /** @var string Error code: no AI provider offers text generation. */
    public const ERROR_NOAI = 'noai';
    /** @var string Error code: the AI failed or its answer could not be used. Trying again later may work. */
    public const ERROR_AIFAILED = 'aifailed';
    /** @var string Error code: another ranking of the same learner is being prepared. */
    public const ERROR_BUSY = 'busy';

    /** @var string Source of a stored list: the AI ranked it. */
    public const SOURCE_AI = 'ai';
    /** @var string Source of a stored list: word match without AI, shown while the AI cannot make one. */
    public const SOURCE_LOCAL = 'local';

    /** @var candidate_finder Candidate finder. */
    protected candidate_finder $finder;

    /** @var ai_client AI client. */
    protected ai_client $client;

    /** @var bool Whether the last ranking call stopped at the daily limit of the learner before the correction request. */
    protected bool $limitreached = false;

    /**
     * Constructor.
     *
     * @param candidate_finder|null $finder Candidate finder.
     * @param ai_client|null $client AI client, from the DI container by default.
     */
    public function __construct(?candidate_finder $finder = null, ?ai_client $client = null) {
        $this->finder = $finder ?? new candidate_finder();
        $this->client = $client ?? \core\di::get(ai_client::class);
    }

    /**
     * Marks the stored ranking of a user as expired. It is kept as fallback when the daily limit is reached.
     *
     * @param int $userid User id.
     * @return void
     */
    public static function invalidate(int $userid): void {
        global $DB;
        $DB->set_field(self::TABLE, 'timeexpires', 0, ['userid' => $userid]);
    }

    /**
     * Stored ranking of a user.
     *
     * @param int $userid User id.
     * @return \stdClass|null
     */
    public static function get_stored(int $userid): ?\stdClass {
        global $DB;
        return $DB->get_record(self::TABLE, ['userid' => $userid]) ?: null;
    }

    /**
     * Whether a stored list was made without AI (setting "List without AI when the AI is not available").
     *
     * Such a list is never a ranking of the AI: it is not reused as a valid ranking, it is not shown as "your
     * previous recommendations" and the daily task does not add new courses to it.
     *
     * @param \stdClass|null $stored Stored ranking record.
     * @return bool
     */
    public static function is_local(?\stdClass $stored): bool {
        return $stored !== null && ($stored->source ?? self::SOURCE_AI) === self::SOURCE_LOCAL;
    }

    /**
     * First page of recommendations for a user. Calls the AI only when the stored ranking cannot be reused.
     *
     * @param int $userid User id.
     * @param bool $forcerefresh Ignore the stored ranking (still subject to the daily limit).
     * @return array Result with status, notice, error, errorcode, source, courses, paths, hasmorecourses, hasmorepaths.
     */
    public function get_recommendations(int $userid, bool $forcerefresh = false): array {
        $result = [
            'status' => self::STATUS_OK,
            'notice' => '',
            'error' => '',
            'errorcode' => '',
            'source' => '',
            'courses' => [],
            'paths' => [],
            'hasmorecourses' => false,
            'hasmorepaths' => false,
        ];
        if (!answers_manager::has_answers($userid)) {
            $result['status'] = self::STATUS_QUESTIONNAIRE;
            return $result;
        }
        // The AI usage policy of the site is enforced here, not only in the interface.
        if (!$this->client->has_accepted_policy($userid)) {
            $result['status'] = self::STATUS_AIPOLICY;
            return $result;
        }

        // One ranking at a time per learner: parallel requests must not bypass the daily limit or pay twice.
        $lock = \core\lock\lock_config::get_lock_factory('block_aicourserecommender')
            ->get_lock('ranking_' . $userid, self::LOCK_TIMEOUT);
        if (!$lock) {
            $result['status'] = self::STATUS_ERROR;
            $result['error'] = get_string('errorbusy', 'block_aicourserecommender');
            $result['errorcode'] = self::ERROR_BUSY;
            return $result;
        }
        try {
            $inputs = $this->build_inputs($userid);
            $ranking = $this->resolve_ranking($userid, $inputs, $forcerefresh, $result);
        } finally {
            $lock->release();
        }
        if (!$ranking) {
            return $result;
        }
        $result['source'] = self::is_local($ranking) ? self::SOURCE_LOCAL : self::SOURCE_AI;

        $courses = $this->filter_items(
            json_decode((string) $ranking->courses, true) ?: [],
            $inputs['candidateids'],
            $inputs['excludedcourses']
        );
        $paths = $this->filter_items(
            json_decode((string) $ranking->paths, true) ?: [],
            array_keys($inputs['candidatepaths']),
            $inputs['excludedpaths']
        );

        if (!$courses && !$paths) {
            $result['status'] = self::STATUS_NORESULTS;
            return $result;
        }
        $pagecourses = array_slice($courses, 0, config::get_int('maxresults'));
        $pagepaths = array_slice($paths, 0, config::get_int('maxpathresults'));
        $result['courses'] = card_exporter::export_courses($pagecourses, $userid, 0);
        $result['paths'] = card_exporter::export_paths($pagepaths, $inputs['candidatepaths'], $userid, 0);
        $result['hasmorecourses'] = count($courses) > count($pagecourses);
        $result['hasmorepaths'] = count($paths) > count($pagepaths);
        $this->log_shown($userid, $result['courses'], $result['paths']);
        return $result;
    }

    /**
     * Returns the ranking to show: the stored one when it can be reused, or a new one from the AI.
     *
     * @param int $userid User id.
     * @param array $inputs Output of {@see build_inputs()}.
     * @param bool $forcerefresh Ignore the stored ranking.
     * @param array $result Result being built; status, notice and error are set here.
     * @return \stdClass|null Ranking record, or null when there is nothing to show.
     */
    protected function resolve_ranking(int $userid, array $inputs, bool $forcerefresh, array &$result): ?\stdClass {
        $stored = self::get_stored($userid);
        $now = \core\di::get(\core\clock::class)->time();

        if (!$forcerefresh && $stored && $this->can_reuse($stored, $inputs, $now)) {
            return $stored;
        }
        if (!$inputs['courses'] && !$inputs['paths']) {
            $result['status'] = self::STATUS_NORESULTS;
            return null;
        }
        if (ai_client::count_user_calls_today($userid) >= config::get_int('dailylimit')) {
            return $this->fallback($userid, $inputs, $stored, self::ERROR_LIMIT, $result);
        }
        if (!$this->client->is_text_available()) {
            // Without a provider the block is not even shown: this only happens when it disappears meanwhile.
            $result['status'] = self::STATUS_ERROR;
            $result['error'] = get_string('errornoai', 'block_aicourserecommender');
            $result['errorcode'] = self::ERROR_NOAI;
            return null;
        }
        $ranking = $this->generate($userid, $inputs, ai_client::CALL_RANKING);
        if (!$ranking) {
            // The learner is not left without recommendations: the previous ranking is shown with a notice.
            $cause = $this->limitreached ? self::ERROR_LIMIT : self::ERROR_AIFAILED;
            return $this->fallback($userid, $inputs, $stored, $cause, $result);
        }
        return $ranking;
    }

    /**
     * What to show when a new ranking could not be generated.
     *
     * In this order: the previous ranking of the AI with a notice; when there is none and the setting is on, a list
     * made without AI with a notice that says so; otherwise the error. With the setting on, a previous ranking in
     * which nothing can be shown any more counts as none, as long as the list without AI has something to show.
     *
     * @param int $userid User id.
     * @param array $inputs Output of {@see build_inputs()}.
     * @param \stdClass|null $stored Stored ranking of the learner, if any.
     * @param string $cause ERROR_LIMIT (daily limit of the learner) or ERROR_AIFAILED.
     * @param array $result Result being built; status, notice, error and errorcode are set here.
     * @return \stdClass|null The ranking to show, or null when there is none.
     */
    protected function fallback(int $userid, array $inputs, ?\stdClass $stored, string $cause, array &$result): ?\stdClass {
        $component = 'block_aicourserecommender';
        $limit = $cause === self::ERROR_LIMIT;
        $uselocal = (bool) config::get_int('localfallback');
        // A list made without AI is not "your previous recommendations": it is made again or not shown at all.
        $previous = $stored && !self::is_local($stored) ? $stored : null;
        if ($previous && (!$uselocal || $this->has_items_to_show($previous, $inputs))) {
            $result['notice'] = get_string($limit ? 'limitreached' : 'updatefailed', $component);
            return $previous;
        }
        if ($uselocal) {
            $local = $this->store_local($userid, $inputs, $stored);
            if ($local) {
                $result['notice'] = get_string($limit ? 'localnotice_limit' : 'localnotice_failed', $component);
                return $local;
            }
        }
        if ($previous) {
            // Nothing to show in the previous ranking and no course shares a word: as before, "no results".
            $result['notice'] = get_string($limit ? 'limitreached' : 'updatefailed', $component);
            return $previous;
        }
        $result['status'] = self::STATUS_ERROR;
        $result['error'] = get_string($limit ? 'errorlimitnoranking' : 'erroraifailed', $component);
        $result['errorcode'] = $cause;
        return null;
    }

    /**
     * Whether a stored ranking still has a course or a path that can be shown to the learner now.
     *
     * @param \stdClass $ranking Stored ranking record.
     * @param array $inputs Output of {@see build_inputs()}.
     * @return bool
     */
    protected function has_items_to_show(\stdClass $ranking, array $inputs): bool {
        $courses = json_decode((string) $ranking->courses, true) ?: [];
        if ($this->filter_items($courses, $inputs['candidateids'], $inputs['excludedcourses'])) {
            return true;
        }
        $paths = json_decode((string) $ranking->paths, true) ?: [];
        return (bool) $this->filter_items($paths, array_keys($inputs['candidatepaths']), $inputs['excludedpaths']);
    }

    /**
     * Makes and stores a list without AI: the candidate courses that share words with the answers of the learner,
     * the ones with more shared words first. No AI request is made.
     *
     * The list is stored like a ranking so that it can be paged, rated and used to enrol, marked with its source
     * and already expired: the next request asks the AI again. Learning paths are not included.
     *
     * While nothing it depends on changes, the stored list is returned as it is: reading the texts of every
     * candidate course on each page load would cost more than the list is worth.
     *
     * @param int $userid User id.
     * @param array $inputs Output of {@see build_inputs()}.
     * @param \stdClass|null $stored Stored list of the learner, which the new one replaces: a list made without
     *                                AI, or a ranking of the AI in which nothing can be shown any more.
     * @return \stdClass|null Stored record, or null when no course shares a word with the answers.
     */
    protected function store_local(int $userid, array $inputs, ?\stdClass $stored): ?\stdClass {
        global $DB;
        $courseids = array_values(array_diff($inputs['candidateids'], $inputs['excludedcourses']));
        $fingerprint = self::local_fingerprint($inputs, $courseids);
        if (self::is_local($stored) && $stored->hash === $fingerprint) {
            return $stored;
        }
        // The answers come without personal identifiers; the markers left in their place are not words of the learner.
        $answers = array_map(
            [profile_collector::class, 'strip_placeholders'],
            array_column($inputs['answers'], 'answer')
        );
        $matches = keyword_ranker::rank($courseids, $answers, config::get_int('maxranked'));
        if (!$matches) {
            return null;
        }
        $items = [];
        foreach ($matches as $courseid => $words) {
            $shown = implode(', ', array_slice($words, 0, keyword_ranker::MAX_REASON_WORDS));
            $items[] = [
                'id' => $courseid,
                'score' => 0,
                'reason' => get_string('localreason', 'block_aicourserecommender', $shown),
            ];
        }
        $now = \core\di::get(\core\clock::class)->time();
        $record = $stored ?: (object) ['userid' => $userid];
        $record->source = self::SOURCE_LOCAL;
        $record->hash = $fingerprint;
        $record->userhash = $inputs['userhash'];
        $record->lang = $inputs['lang'];
        $record->courses = json_encode($items, JSON_UNESCAPED_UNICODE);
        $record->paths = json_encode([]);
        $record->candidates = json_encode((object) []);
        $record->pathcandidates = json_encode((object) []);
        $record->timecreated = $now;
        $record->timemodified = $now;
        $record->timeexpires = 0;
        if (!empty($record->id)) {
            $DB->update_record(self::TABLE, $record);
        } else {
            $record->id = $DB->insert_record(self::TABLE, $record);
        }
        return $record;
    }

    /**
     * Fingerprint of what a list made without AI depends on, without reading the texts of the courses again.
     *
     * It covers the answers, the language, the courses the learner can get, the ones they rated as not useful, the
     * size of the list and the data of the courses that would be sent to the AI. In a catalogue with more candidate
     * courses than "Maximum courses per request", a change in the text of one of the others is only seen when
     * something else changes too; the list lasts until the AI answers again.
     *
     * @param array $inputs Output of {@see build_inputs()}.
     * @param int[] $courseids Courses compared with the answers.
     * @return string
     */
    protected static function local_fingerprint(array $inputs, array $courseids): string {
        sort($courseids);
        return sha1(json_encode([$inputs['hash'], $courseids, config::get_int('maxranked')]));
    }

    /**
     * Whether an item is part of the stored ranking of a user (it was recommended to them).
     *
     * @param int $userid User id.
     * @param string $itemtype "course" or "path".
     * @param int $itemid Item id.
     * @return bool
     */
    public static function is_ranked(int $userid, string $itemtype, int $itemid): bool {
        $stored = self::get_stored($userid);
        if (!$stored) {
            return false;
        }
        $items = json_decode((string) ($itemtype === 'path' ? $stored->paths : $stored->courses), true) ?: [];
        return in_array($itemid, array_map(static fn($item) => (int) ($item['id'] ?? 0), $items), true);
    }

    /**
     * Next page of the stored ranking. Never calls the AI.
     *
     * @param int $userid User id.
     * @param string $type "course" or "path".
     * @param int $offset Number of items already shown.
     * @return array ['items' => card data, 'hasmore' => bool]
     */
    public function get_more(int $userid, string $type, int $offset): array {
        $stored = self::get_stored($userid);
        if (!$stored) {
            return ['items' => [], 'hasmore' => false];
        }
        if ($type === 'path') {
            $ranked = json_decode((string) $stored->paths, true) ?: [];
            $candidateids = array_keys($this->finder->get_candidates($userid));
            $candidatepaths = path_manager::get_candidate_paths($candidateids);
            $items = $this->filter_items($ranked, array_keys($candidatepaths), feedback_manager::get_excluded_ids($userid, 'path'));
            $pagesize = config::get_int('maxpathresults');
            $page = array_slice($items, $offset, $pagesize);
            $cards = card_exporter::export_paths($page, $candidatepaths, $userid, $offset);
            $this->log_shown($userid, [], $cards);
        } else {
            $ranked = json_decode((string) $stored->courses, true) ?: [];
            $ids = array_map(static fn($item) => (int) $item['id'], $ranked);
            $candidateids = array_keys($this->finder->get_candidates($userid, $ids));
            $items = $this->filter_items($ranked, $candidateids, feedback_manager::get_excluded_ids($userid, 'course'));
            $pagesize = config::get_int('maxresults');
            $page = array_slice($items, $offset, $pagesize);
            $cards = card_exporter::export_courses($page, $userid, $offset);
            $this->log_shown($userid, $cards, []);
        }
        return ['items' => $cards, 'hasmore' => count($items) > $offset + count($page)];
    }

    /**
     * Keeps only ranked items that are still valid, in ranking order.
     *
     * @param array $ranked Ranked items (id, score, reason).
     * @param int[] $validids Ids that are currently candidates.
     * @param int[] $excludedids Ids excluded by negative ratings.
     * @return array[]
     */
    public function filter_items(array $ranked, array $validids, array $excludedids): array {
        $valid = array_flip($validids);
        $excluded = array_flip($excludedids);
        $result = [];
        foreach ($ranked as $item) {
            $id = (int) ($item['id'] ?? 0);
            if (isset($valid[$id]) && !isset($excluded[$id])) {
                $result[] = $item;
            }
        }
        return $result;
    }

    /**
     * Collects everything needed to build or validate a ranking.
     *
     * @param int $userid User id.
     * @param int[]|null $onlycourseids Restrict the course candidates (incremental ranking).
     * @return array
     */
    public function build_inputs(int $userid, ?array $onlycourseids = null): array {
        $lang = current_language();
        $user = \core_user::get_user($userid, '*', MUST_EXIST);
        $answers = answers_manager::get_answers($userid);
        $answerlist = [];
        foreach (questions::get_active() as $question) {
            $answerlist[] = [
                'question' => html_to_text($question['text'], 0, false),
                'answer' => profile_collector::redact($answers[$question['slot']] ?? '', $user),
            ];
        }
        $profile = profile_collector::collect($userid);
        $negative = array_map(
            static fn($line) => profile_collector::redact($line, $user),
            feedback_manager::get_negative_for_prompt($userid)
        );

        $candidates = $this->finder->get_candidates($userid, $onlycourseids);
        $candidateids = array_keys($candidates);
        $excludedcourses = feedback_manager::get_excluded_ids($userid, 'course');
        $excludedpaths = feedback_manager::get_excluded_ids($userid, 'path');

        $courseids = array_values(array_diff($candidateids, $excludedcourses));
        $max = config::get_int('maxcoursesperprompt');
        if (count($courseids) > $max) {
            $courseids = $this->prefilter($courseids, $answerlist, $profile, $max);
        }
        [$courses, $coursehashes] = $this->get_course_prompt_data($courseids);

        $candidatepaths = [];
        $pathdata = ['items' => [], 'hashes' => []];
        if ($onlycourseids === null) {
            $candidatepaths = path_manager::get_candidate_paths($candidateids);
            $rankable = array_diff_key($candidatepaths, array_flip($excludedpaths));
            $pathdata = path_manager::get_prompt_data($rankable, $candidateids);
        }

        $userhash = sha1(json_encode([
            $answerlist,
            $profile,
            $lang,
            config::get_string('institutionprompt'),
            prompt_builder::PROMPT_VERSION,
        ]));
        ksort($coursehashes);
        $pathhashes = $pathdata['hashes'];
        ksort($pathhashes);

        return [
            'lang' => $lang,
            'answers' => $answerlist,
            'profile' => $profile,
            'negative' => $negative,
            'candidateids' => $candidateids,
            'excludedcourses' => $excludedcourses,
            'excludedpaths' => $excludedpaths,
            'candidatepaths' => $candidatepaths,
            'courses' => $courses,
            'coursehashes' => $coursehashes,
            'paths' => $pathdata['items'],
            'pathhashes' => $pathhashes,
            'userhash' => $userhash,
            'hash' => sha1($userhash . json_encode($coursehashes) . json_encode($pathhashes)),
        ];
    }

    /**
     * Whether a stored ranking can be reused for the current inputs.
     *
     * It can when it has not expired, the learner data, language and prompts did not change, and no new candidate
     * appeared. Candidates that disappeared (closed, finished, enrolled) do not force a new call: they are filtered out.
     *
     * @param \stdClass $stored Stored ranking.
     * @param array $inputs Output of {@see build_inputs()}.
     * @param int $now Current time.
     * @return bool
     */
    public function can_reuse(\stdClass $stored, array $inputs, int $now): bool {
        if (self::is_local($stored) || (int) $stored->timeexpires <= $now || $stored->userhash !== $inputs['userhash']) {
            return false;
        }
        if ($stored->hash === $inputs['hash']) {
            return true;
        }
        $oldcourses = json_decode((string) $stored->candidates, true) ?: [];
        foreach ($inputs['coursehashes'] as $id => $hash) {
            if (!isset($oldcourses[$id]) || $oldcourses[$id] !== $hash) {
                return false;
            }
        }
        $oldpaths = json_decode((string) $stored->pathcandidates, true) ?: [];
        foreach ($inputs['pathhashes'] as $id => $hash) {
            if (!isset($oldpaths[$id]) || $oldpaths[$id] !== $hash) {
                return false;
            }
        }
        return true;
    }

    /**
     * Calls the AI and stores the new ranking.
     *
     * @param int $userid User id.
     * @param array $inputs Output of {@see build_inputs()}.
     * @param string $calltype Call type for the log.
     * @return \stdClass|null Stored ranking or null when the AI failed.
     */
    protected function generate(int $userid, array $inputs, string $calltype): ?\stdClass {
        global $DB;
        $parsed = $this->call_ranking($userid, $inputs, $calltype);
        if ($parsed === null) {
            return null;
        }
        $now = \core\di::get(\core\clock::class)->time();
        $record = self::get_stored($userid) ?: (object) ['userid' => $userid, 'timecreated' => $now];
        $record->source = self::SOURCE_AI;
        $record->hash = $inputs['hash'];
        $record->userhash = $inputs['userhash'];
        $record->lang = $inputs['lang'];
        $record->courses = json_encode($parsed['courses'], JSON_UNESCAPED_UNICODE);
        $record->paths = json_encode($parsed['paths'], JSON_UNESCAPED_UNICODE);
        $record->candidates = json_encode((object) $inputs['coursehashes']);
        $record->pathcandidates = json_encode((object) $inputs['pathhashes']);
        $record->timecreated = $now;
        $record->timemodified = $now;
        $record->timeexpires = $now + max(60, config::get_int('cachettl'));
        if (!empty($record->id)) {
            $DB->update_record(self::TABLE, $record);
        } else {
            $record->id = $DB->insert_record(self::TABLE, $record);
        }
        return $record;
    }

    /**
     * Sends the ranking prompt and validates the answer, retrying once with a correction prompt.
     *
     * The correction is a second request of the same type: for a ranking asked by the learner it is only sent while
     * the daily limit allows it, so a day never costs more requests than the limit says.
     *
     * @param int $userid User id.
     * @param array $inputs Output of {@see build_inputs()}.
     * @param string $calltype Call type for the log.
     * @return array|null Parsed ranking.
     */
    public function call_ranking(int $userid, array $inputs, string $calltype): ?array {
        $prompt = prompt_builder::build_ranking_prompt(
            $inputs['profile'],
            $inputs['answers'],
            $inputs['negative'],
            $inputs['courses'],
            $inputs['paths'],
            $inputs['lang']
        );
        $courseids = array_map(static fn($c) => (int) $c['id'], $inputs['courses']);
        $pathids = array_map(static fn($p) => (int) $p['id'], $inputs['paths']);
        $maxcourses = config::get_int('maxranked');
        $maxpaths = config::get_int('maxpaths');
        $this->limitreached = false;

        $response = $this->client->generate_text($prompt, $userid, $calltype);
        if (!$response['success']) {
            return null;
        }
        $parsed = response_parser::parse_ranking($response['text'], $courseids, $pathids, $maxcourses, $maxpaths);
        if ($parsed !== null) {
            return $parsed;
        }
        if (
            $calltype === ai_client::CALL_RANKING
                && ai_client::count_user_calls_today($userid) >= config::get_int('dailylimit')
        ) {
            $this->limitreached = true;
            return null;
        }
        $retry = $this->client->generate_text(
            prompt_builder::build_correction_prompt($prompt, $response['text']),
            $userid,
            $calltype
        );
        if (!$retry['success']) {
            return null;
        }
        return response_parser::parse_ranking($retry['text'], $courseids, $pathids, $maxcourses, $maxpaths);
    }

    /**
     * Ranks new candidate courses for a learner and merges them into the stored ranking (scheduled task).
     *
     * The courses that were sent become known candidates, so they are not sent again. The check time of the ranking
     * is the cut-off date used to find new courses: it only moves forward when no more new courses are waiting,
     * otherwise the ones that did not fit in this request would never be ranked.
     *
     * @param int $userid User id.
     * @param int[] $newcourseids New candidate course ids.
     * @param bool $morewaiting Whether more new courses are waiting for the next run.
     * @return array[] New ranked items (id, score, reason) that were merged.
     */
    public function rank_new_courses(int $userid, array $newcourseids, bool $morewaiting = false): array {
        global $DB;
        $stored = self::get_stored($userid);
        // New courses are only added to a ranking of the AI: a list made without AI is replaced on the next visit.
        if (!$stored || self::is_local($stored) || !$newcourseids || !$this->client->is_text_available()) {
            return [];
        }
        // Never run at the same time as a ranking requested by the learner.
        $lock = \core\lock\lock_config::get_lock_factory('block_aicourserecommender')->get_lock('ranking_' . $userid, 0);
        if (!$lock) {
            return [];
        }
        try {
            $inputs = $this->build_inputs($userid, $newcourseids);
            $parsed = $inputs['courses'] ? $this->call_ranking($userid, $inputs, ai_client::CALL_INCREMENTAL) : null;
            // Reload: the stored ranking may have changed while waiting for the AI.
            $stored = self::get_stored($userid);
            if ($parsed === null || !$stored) {
                return [];
            }
            $ranked = json_decode((string) $stored->courses, true) ?: [];
            $newids = array_flip(array_map(static fn($i) => $i['id'], $parsed['courses']));
            $ranked = array_values(array_filter($ranked, static fn($i) => !isset($newids[(int) $i['id']])));
            $ranked = array_merge($ranked, $parsed['courses']);
            usort($ranked, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);

            $candidates = json_decode((string) $stored->candidates, true) ?: [];
            $progress = count(array_diff_key($inputs['coursehashes'], $candidates));
            foreach ($inputs['coursehashes'] as $id => $hash) {
                $candidates[$id] = $hash;
            }
            ksort($candidates);
            $stored->courses = json_encode(array_slice($ranked, 0, config::get_int('maxranked')), JSON_UNESCAPED_UNICODE);
            $stored->candidates = json_encode((object) $candidates);
            // Without progress the cut-off moves anyway: a batch that cannot be ranked must not block the learner.
            if (!$morewaiting || $progress === 0) {
                $stored->timemodified = \core\di::get(\core\clock::class)->time();
            }
            $DB->update_record(self::TABLE, $stored);
            return $parsed['courses'];
        } finally {
            $lock->release();
        }
    }

    /**
     * Compact course data for the prompt and a hash per course.
     *
     * Courses with an AI summary are sent with the summary; the others with their description cut to 600 characters.
     *
     * @param int[] $courseids Course ids.
     * @return array{0: array[], 1: array<int, string>}
     */
    public function get_course_prompt_data(array $courseids): array {
        if (!$courseids) {
            return [[], []];
        }
        $metadata = course_data::get_metadata($courseids, course_data::FALLBACK_DESCRIPTION_LENGTH);
        $summaries = summary_manager::get_summaries($courseids);
        $items = [];
        $hashes = [];
        foreach ($courseids as $courseid) {
            if (!isset($metadata[$courseid])) {
                continue;
            }
            $item = $metadata[$courseid];
            unset($item['shortname'], $item['lang']);
            if (isset($summaries[$courseid]) && trim((string) $summaries[$courseid]->summary) !== '') {
                unset($item['description']);
                $item['summary'] = $summaries[$courseid]->summary;
                $hashes[$courseid] = $summaries[$courseid]->datahash;
            } else {
                $hashes[$courseid] = course_data::hash($metadata[$courseid]);
            }
            $items[] = $item;
        }
        return [$items, $hashes];
    }

    /**
     * Local pre-filter for large catalogues: keeps the courses whose name, tags, summary and category share the most
     * words with the learner answers and profile. The markers that replace personal identifiers in those texts are
     * not words of the learner and do not count.
     *
     * @param int[] $courseids Candidate ids.
     * @param array $answers Answers list.
     * @param array $profile Profile data.
     * @param int $max Number of courses to keep.
     * @return int[]
     */
    public function prefilter(array $courseids, array $answers, array $profile, int $max): array {
        global $DB;
        $learnertext = implode(' ', array_column($answers, 'answer')) . ' ' . implode(' ', $profile);
        $words = self::tokenize(profile_collector::strip_placeholders($learnertext));
        if (!$words) {
            return array_slice($courseids, 0, $max);
        }
        $scores = [];
        $categories = \core_course_category::make_categories_list();
        foreach (array_chunk($courseids, 500) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED);
            $courses = $DB->get_records_select('course', "id $insql", $params, '', 'id, fullname, category');
            $summaries = summary_manager::get_summaries($chunk);
            $tags = \core_tag_tag::get_items_tags('core', 'course', $chunk);
            foreach ($courses as $course) {
                $text = $course->fullname . ' ' . ($categories[$course->category] ?? '') . ' ' .
                    ($summaries[$course->id]->summary ?? '');
                foreach ($tags[$course->id] ?? [] as $tag) {
                    $text .= ' ' . $tag->rawname;
                }
                $scores[(int) $course->id] = count(array_intersect_key($words, self::tokenize($text)));
            }
        }
        // Stable order: score desc, then course id desc (newer courses first).
        uksort($scores, static fn($a, $b) => [$scores[$b], $b] <=> [$scores[$a], $a]);
        return array_slice(array_keys($scores), 0, $max);
    }

    /**
     * Lower case words of at least 3 characters, as a set.
     *
     * @param string $text Text.
     * @return array<string, true>
     */
    public static function tokenize(string $text): array {
        $text = \core_text::strtolower(html_to_text($text, 0, false));
        $words = preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY);
        $set = [];
        foreach ($words as $word) {
            if (\core_text::strlen($word) >= 3) {
                $set[$word] = true;
            }
        }
        return $set;
    }

    /**
     * Records impressions and triggers the viewed event.
     *
     * @param int $userid User id.
     * @param array[] $courses Course cards shown.
     * @param array[] $paths Path cards shown.
     * @return void
     */
    protected function log_shown(int $userid, array $courses, array $paths): void {
        if (!$courses && !$paths) {
            return;
        }
        activity_logger::log_shown($userid, 'course', $courses);
        activity_logger::log_shown($userid, 'path', $paths);
        recommendations_viewed::create([
            'context' => \context_system::instance(),
            'relateduserid' => $userid,
            'other' => [
                'courseids' => array_map(static fn($c) => (int) $c['id'], $courses),
                'pathids' => array_map(static fn($p) => (int) $p['id'], $paths),
            ],
        ])->trigger();
    }
}
