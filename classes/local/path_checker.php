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
 * Checks the courses of a learning path for whoever edits it (setting "Check the courses of a path").
 *
 * It tells the courses in which learners will not be able to enrol from the path. It is a warning, never a block:
 * the path is saved and published anyway.
 *
 * It looks at the course and its enrolment methods as they are now, the same rules {@see candidate_finder} applies to
 * every learner. What depends on each learner is not checked: permissions, enrolments they already have, whether
 * they can see the course information and cohort membership (a method limited to a cohort is reported as such).
 *
 * One problem is reported per course, the first one found in this order: the course no longer exists, it is hidden,
 * it has finished, it is left out of the catalogue of the recommender, or no enrolment method lets a learner enrol
 * from the path.
 *
 * @package    block_aicourserecommender
 * @copyright  2026 Pluginia <https://pluginia.es>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class path_checker {
    /** @var string The path has no courses. */
    public const NOCOURSES = 'nocourses';
    /** @var string The course no longer exists. */
    public const MISSING = 'missing';
    /** @var string The course is hidden. */
    public const HIDDEN = 'hidden';
    /** @var string The course has finished. */
    public const ENDED = 'ended';
    /** @var string The category filter or the "do not recommend" field leave the course out of the catalogue. */
    public const CATALOGUE = 'catalogue';
    /** @var string No enrolment method used by the recommender is open now. */
    public const NOMETHOD = 'nomethod';
    /** @var string Self enrolment is open, but every such method has reached its maximum of enrolled users. */
    public const FULL = 'full';
    /** @var string An open method other than self enrolment: the learner has to open the course. */
    public const OTHERMETHOD = 'othermethod';
    /** @var string Self enrolment asks for an enrolment key: the learner has to open the course. */
    public const KEY = 'key';
    /** @var string Self enrolment without key is only open to the members of a cohort. */
    public const COHORT = 'cohort';

    /** @var string[] Enrolment problems, from the one closest to a direct enrolment to the furthest. */
    protected const ENROLMENT_ORDER = [self::COHORT, self::KEY, self::OTHERMETHOD, self::FULL, self::NOMETHOD];

    /**
     * Whether the check is switched on. It is off by default.
     *
     * @return bool
     */
    public static function is_enabled(): bool {
        return (bool) config::get_int('pathcheck');
    }

    /**
     * Problems of the courses of several paths.
     *
     * @param int[] $pathids Path ids.
     * @return array<int, array[]> Keyed by path id, in path order: each problem has courseid (0 when the path has no
     *                             courses), problem (one of the constants) and text (HTML safe, for the editor).
     */
    public static function check_paths(array $pathids): array {
        global $DB;
        $result = array_fill_keys(array_map('intval', $pathids), []);
        if (!$pathids) {
            return $result;
        }
        [$insql, $params] = $DB->get_in_or_equal($pathids, SQL_PARAMS_NAMED);
        $sql = "SELECT pc.id AS rowid, pc.pathid, pc.courseid, c.id, c.fullname, c.visible, c.enddate, c.category
                  FROM {" . path_manager::COURSES_TABLE . "} pc
             LEFT JOIN {course} c ON c.id = pc.courseid
                 WHERE pc.pathid $insql
              ORDER BY pc.pathid, pc.sortorder, pc.id";
        $rows = $DB->get_records_sql($sql, $params);

        $existing = [];
        foreach ($rows as $row) {
            if ($row->id !== null) {
                $existing[(int) $row->courseid] = $row;
            }
        }
        $problems = self::get_course_problems($existing);

        $haspaths = [];
        foreach ($rows as $row) {
            $pathid = (int) $row->pathid;
            $courseid = (int) $row->courseid;
            $haspaths[$pathid] = true;
            $problem = $row->id === null ? self::MISSING : ($problems[$courseid] ?? '');
            if ($problem === '') {
                continue;
            }
            $name = $row->id === null
                ? (string) $courseid
                : format_string($row->fullname, true, ['context' => \context_course::instance($courseid)]);
            $result[$pathid][] = [
                'courseid' => $courseid,
                'problem' => $problem,
                'text' => get_string('pathcheck_' . $problem, 'block_aicourserecommender', $name),
            ];
        }
        foreach (array_keys($result) as $pathid) {
            if (!isset($haspaths[$pathid])) {
                $result[$pathid][] = [
                    'courseid' => 0,
                    'problem' => self::NOCOURSES,
                    'text' => get_string('pathcheck_nocourses', 'block_aicourserecommender'),
                ];
            }
        }
        return $result;
    }

    /**
     * Problems of the courses of one path.
     *
     * @param int $pathid Path id.
     * @return array[] See {@see check_paths()}.
     */
    public static function check_path(int $pathid): array {
        return self::check_paths([$pathid])[$pathid];
    }

    /**
     * Problems that are about a course of the path. A path without courses is a problem too, but not a course.
     *
     * @param array[] $problems Problems of a path, from {@see check_paths()}.
     * @return array[]
     */
    protected static function get_course_problems_of(array $problems): array {
        return array_values(array_filter(
            $problems,
            static fn(array $problem): bool => $problem['problem'] !== self::NOCOURSES
        ));
    }

    /**
     * Heading of the problems of a path in the list of paths: how many of its courses have one.
     *
     * @param array[] $problems Problems of the path, from {@see check_paths()}.
     * @return string Empty when no problem is about a course (no problems, or a path without courses).
     */
    public static function get_summary(array $problems): string {
        $count = count(self::get_course_problems_of($problems));
        return $count ? get_string('pathcheck_summary', 'block_aicourserecommender', $count) : '';
    }

    /**
     * Warning for the editor of a path with problems, as HTML: one sentence and the list of courses.
     *
     * @param \stdClass $path Path record.
     * @param array[] $problems Problems of the path, from {@see check_paths()}.
     * @return string HTML, empty when there are no problems.
     */
    public static function get_warning(\stdClass $path, array $problems): string {
        if (!$problems) {
            return '';
        }
        if (!self::get_course_problems_of($problems)) {
            // A path without courses: there is no list of courses to give.
            return \html_writer::tag(
                'p',
                get_string('pathcheck_warningempty', 'block_aicourserecommender', path_manager::format_name($path))
            );
        }
        $key = empty($path->visible) ? 'pathcheck_warninghidden' : 'pathcheck_warning';
        $items = array_map(static fn(array $problem): string => \html_writer::tag('li', $problem['text']), $problems);
        return \html_writer::tag('p', get_string($key, 'block_aicourserecommender', path_manager::format_name($path)))
            . \html_writer::tag('ul', implode('', $items));
    }

    /**
     * The first problem of each course, for the courses that have one.
     *
     * @param \stdClass[] $courses Course records (id, visible, enddate, category) keyed by id.
     * @return array<int, string> Problem keyed by course id.
     */
    protected static function get_course_problems(array $courses): array {
        $now = \core\di::get(\core\clock::class)->time();
        $problems = [];
        $open = [];
        foreach ($courses as $courseid => $course) {
            if (empty($course->visible)) {
                $problems[$courseid] = self::HIDDEN;
            } else if (!empty($course->enddate) && $course->enddate <= $now) {
                $problems[$courseid] = self::ENDED;
            } else {
                $open[$courseid] = $course;
            }
        }
        foreach (self::get_out_of_catalogue($open) as $courseid) {
            $problems[$courseid] = self::CATALOGUE;
            unset($open[$courseid]);
        }
        return $problems + self::get_enrolment_problems(array_keys($open), $now);
    }

    /**
     * Courses that the catalogue settings leave out: the category filter and the "do not recommend" course field.
     *
     * @param \stdClass[] $courses Course records (id, category) keyed by id.
     * @return int[] Course ids.
     */
    protected static function get_out_of_catalogue(array $courses): array {
        global $DB;
        if (!$courses) {
            return [];
        }
        $out = [];
        $categories = (new candidate_finder())->get_category_ids();
        if ($categories !== null) {
            foreach ($courses as $courseid => $course) {
                if (!in_array((int) $course->category, $categories, true)) {
                    $out[] = $courseid;
                }
            }
        }
        $excludefield = config::get_int('excludefield');
        if ($excludefield && $DB->record_exists('customfield_field', ['id' => $excludefield, 'type' => 'checkbox'])) {
            [$insql, $params] = $DB->get_in_or_equal(array_keys($courses), SQL_PARAMS_NAMED);
            $params['fieldid'] = $excludefield;
            $marked = $DB->get_fieldset_select(
                'customfield_data',
                'instanceid',
                "fieldid = :fieldid AND intvalue = 1 AND instanceid $insql",
                $params
            );
            $out = array_merge($out, array_map('intval', $marked));
        }
        return array_values(array_unique($out));
    }

    /**
     * Courses in which no enrolment method lets a learner enrol from the path, with the closest reason.
     *
     * A learner is enrolled from the path only through a self enrolment method that is enabled, open now, accepts
     * new enrolments, has seats left and asks for no key (the rules of {@see candidate_finder} and
     * {@see enrolment_helper::get_direct_instance()}).
     *
     * @param int[] $courseids Visible, unfinished courses of the catalogue.
     * @param int $now Current time.
     * @return array<int, string> Problem keyed by course id; courses with a direct enrolment are not included.
     */
    protected static function get_enrolment_problems(array $courseids, int $now): array {
        global $DB;
        if (!$courseids) {
            return [];
        }
        $methods = array_values(array_intersect(
            config::get_enrol_methods(),
            explode(',', (string) get_config('core', 'enrol_plugins_enabled'))
        ));
        $found = array_fill_keys($courseids, []);
        if ($methods) {
            [$coursesql, $params] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'course');
            [$methodsql, $methodparams] = $DB->get_in_or_equal($methods, SQL_PARAMS_NAMED, 'method');
            $params += $methodparams + ['enabled' => ENROL_INSTANCE_ENABLED, 'now1' => $now, 'now2' => $now];
            $sql = "SELECT e.id, e.courseid, e.enrol, e.password, e.customint3, e.customint5, e.customint6,
                           (SELECT COUNT(1) FROM {user_enrolments} ue WHERE ue.enrolid = e.id) AS enrolled
                      FROM {enrol} e
                     WHERE e.courseid $coursesql AND e.enrol $methodsql AND e.status = :enabled
                       AND (e.enrolstartdate = 0 OR e.enrolstartdate <= :now1)
                       AND (e.enrolenddate = 0 OR e.enrolenddate > :now2)";
            foreach ($DB->get_records_sql($sql, $params) as $instance) {
                $found[(int) $instance->courseid][self::classify($instance)] = true;
            }
        }
        $problems = [];
        foreach ($found as $courseid => $kinds) {
            if (isset($kinds[''])) {
                continue;
            }
            foreach (self::ENROLMENT_ORDER as $problem) {
                if (isset($kinds[$problem]) || $problem === self::NOMETHOD) {
                    $problems[$courseid] = $problem;
                    break;
                }
            }
        }
        return $problems;
    }

    /**
     * What an enabled and open enrolment method allows.
     *
     * @param \stdClass $instance Enrolment method with the number of users enrolled through it.
     * @return string Empty when any learner can be enrolled from the path, or the problem.
     */
    protected static function classify(\stdClass $instance): string {
        if ($instance->enrol !== 'self') {
            return self::OTHERMETHOD;
        }
        if (empty($instance->customint6)) {
            // New enrolments are switched off in this method.
            return self::NOMETHOD;
        }
        if (!empty($instance->customint3) && $instance->enrolled >= $instance->customint3) {
            return self::FULL;
        }
        if ((string) $instance->password !== '') {
            return self::KEY;
        }
        return empty($instance->customint5) ? '' : self::COHORT;
    }
}
