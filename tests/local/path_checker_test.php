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

#[\PHPUnit\Framework\Attributes\CoversClass(\block_aicourserecommender\local\path_checker::class)]
/**
 * Tests of the optional check of the courses of a learning path.
 *
 * @package    block_aicourserecommender
 * @category   test
 * @copyright  2026 Pluginia <https://pluginia.es>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_aicourserecommender\local\path_checker
 */
final class path_checker_test extends \advanced_testcase {
    /** @var string Plugin component. */
    protected const COMPONENT = 'block_aicourserecommender';

    /** @var \block_aicourserecommender_generator Plugin generator. */
    protected $plugingenerator;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->plugingenerator = $this->getDataGenerator()->get_plugin_generator(self::COMPONENT);
    }

    /**
     * Problems of a path as "course id => problem", in path order.
     *
     * @param \stdClass $path Path record.
     * @return array<int, string>
     */
    protected function problems(\stdClass $path): array {
        return array_column(path_checker::check_path((int) $path->id), 'problem', 'courseid');
    }

    /**
     * The check is an optional setting and it is off on a new or upgraded site.
     */
    public function test_off_by_default(): void {
        global $PAGE;
        $this->assertFalse(path_checker::is_enabled());
        $this->assertSame(0, config::INT_DEFAULTS['pathcheck']);
        set_config('pathcheck', 1, self::COMPONENT);
        $this->assertTrue(path_checker::is_enabled());

        // Without problems to show, the list of paths is the same as before.
        $row = ['id' => 1, 'name' => 'Leadership', 'visible' => true, 'coursecount' => 2, 'viewurl' => 'v', 'editurl' => 'e',
            'hideurl' => 'h', 'showurl' => 's', 'deleteurl' => 'd', 'upurl' => '', 'downurl' => ''];
        $PAGE->set_url('/blocks/aicourserecommender/managepaths.php');
        $PAGE->set_context(\context_system::instance());
        $renderer = $PAGE->get_renderer('core');
        $render = static fn(array $extra): string => $renderer->render_from_template(
            'block_aicourserecommender/managepaths',
            ['haspaths' => true, 'paths' => [$row + $extra]]
        );
        $this->assertStringNotContainsString('aicr-pathcheck', $render(['hasproblems' => false, 'problems' => []]));
        $html = $render(['hasproblems' => true, 'problemsummary' => 'Summary of problems', 'problems' => ['First &amp; only']]);
        $this->assertStringContainsString('aicr-pathcheck', $html);
        $this->assertStringContainsString('Summary of problems', $html);
        $this->assertStringContainsString('<li>First &amp; only</li>', $html);
    }

    /**
     * A path whose courses are all open to any learner has nothing to report.
     */
    public function test_open_courses_have_no_problems(): void {
        $open = $this->plugingenerator->create_candidate_course();
        $dated = $this->plugingenerator->create_candidate_course(['enddate' => time() + 30 * DAYSECS], [
            'enrolstartdate' => time() - DAYSECS, 'enrolenddate' => time() + DAYSECS, 'customint3' => 5]);
        $path = $this->plugingenerator->create_path(['courses' => [$open->id, $dated->id]]);

        $this->assertSame([], path_checker::check_path((int) $path->id));
        $this->assertSame('', path_checker::get_warning($path, []));
    }

    /**
     * Each course that learners cannot enrol in from the path is reported once, in path order, with its cause.
     */
    public function test_each_problem_is_reported_in_path_order(): void {
        global $DB;
        $generator = $this->plugingenerator;
        $cohort = $this->getDataGenerator()->create_cohort();
        $open = $generator->create_candidate_course();
        $hidden = $generator->create_candidate_course(['visible' => 0], ['customint6' => 0]);
        $ended = $generator->create_candidate_course(['startdate' => time() - 60 * DAYSECS, 'enddate' => time() - DAYSECS]);
        $key = $generator->create_candidate_course([], ['password' => 'secret']);
        $full = $generator->create_candidate_course([], ['customint3' => 1]);
        $this->getDataGenerator()->enrol_user($this->getDataGenerator()->create_user()->id, $full->id, null, 'self');
        $members = $generator->create_candidate_course([], ['customint5' => $cohort->id]);
        $nonew = $generator->create_candidate_course([], ['customint6' => 0]);
        $notyet = $generator->create_candidate_course([], ['enrolstartdate' => time() + DAYSECS]);
        $closed = $generator->create_candidate_course([], ['enrolenddate' => time() - DAYSECS]);
        $disabled = $generator->create_candidate_course([], ['status' => ENROL_INSTANCE_DISABLED]);
        $path = $generator->create_path(['courses' => [$key->id, $open->id, $hidden->id, $ended->id, $full->id,
            $members->id, $nonew->id, $notyet->id, $closed->id, $disabled->id]]);
        // A course that disappeared without the usual event (the observer removes deleted courses from the paths).
        $DB->insert_record(path_manager::COURSES_TABLE, ['pathid' => $path->id, 'courseid' => 987654, 'sortorder' => 99]);

        $this->assertSame([
            (int) $key->id => path_checker::KEY,
            (int) $hidden->id => path_checker::HIDDEN,
            (int) $ended->id => path_checker::ENDED,
            (int) $full->id => path_checker::FULL,
            (int) $members->id => path_checker::COHORT,
            (int) $nonew->id => path_checker::NOMETHOD,
            (int) $notyet->id => path_checker::NOMETHOD,
            (int) $closed->id => path_checker::NOMETHOD,
            (int) $disabled->id => path_checker::NOMETHOD,
            987654 => path_checker::MISSING,
        ], $this->problems($path));

        // A second self enrolment method that anybody can use solves the course.
        $plugin = enrol_get_plugin('self');
        $plugin->add_instance($key, ['status' => ENROL_INSTANCE_ENABLED, 'customint6' => 1] + $plugin->get_instance_defaults());
        $this->assertArrayNotHasKey((int) $key->id, $this->problems($path));
    }

    /**
     * Courses left out by the catalogue settings and methods other than self enrolment.
     */
    public function test_catalogue_settings_and_other_methods(): void {
        $generator = $this->plugingenerator;
        $allowed = $this->getDataGenerator()->create_category();
        $child = $this->getDataGenerator()->create_category(['parent' => $allowed->id]);
        $fieldcategory = $this->getDataGenerator()->create_custom_field_category(
            ['component' => 'core_course', 'area' => 'course']
        );
        $field = $this->getDataGenerator()->create_custom_field(['categoryid' => $fieldcategory->get('id'),
            'type' => 'checkbox', 'shortname' => 'norecommend']);
        $inside = $generator->create_candidate_course(['category' => $child->id]);
        $outside = $generator->create_candidate_course();
        $marked = $generator->create_candidate_course(['category' => $allowed->id, 'customfield_norecommend' => 1]);
        $manual = $this->getDataGenerator()->create_course(['category' => $allowed->id]);
        $path = $generator->create_path(['courses' => [$inside->id, $outside->id, $marked->id, $manual->id]]);

        // Without filters only the course with no self enrolment is reported.
        $this->assertSame([(int) $manual->id => path_checker::NOMETHOD], $this->problems($path));

        set_config('categoryfilter', 1, self::COMPONENT);
        set_config('categories', (string) $allowed->id, self::COMPONENT);
        set_config('excludefield', $field->get('id'), self::COMPONENT);
        $this->assertSame([
            (int) $outside->id => path_checker::CATALOGUE,
            (int) $marked->id => path_checker::CATALOGUE,
            (int) $manual->id => path_checker::NOMETHOD,
        ], $this->problems($path));

        // Manual enrolment counted as a method of the recommender: the course is recommended, but nobody is enrolled
        // in it from the path.
        set_config('enrolmethods', 'self,manual', self::COMPONENT);
        $this->assertSame(path_checker::OTHERMETHOD, $this->problems($path)[(int) $manual->id]);
        $this->assertArrayNotHasKey((int) $inside->id, $this->problems($path));
    }

    /**
     * Several paths at once, a path without courses, and the warning shown to the editor.
     */
    public function test_several_paths_and_warning_text(): void {
        $open = $this->plugingenerator->create_candidate_course();
        $hidden = $this->plugingenerator->create_candidate_course(['fullname' => 'Risk & <b>audit</b>', 'visible' => 0]);
        $good = $this->plugingenerator->create_path(['name' => 'Good path', 'courses' => [$open->id]]);
        $bad = $this->plugingenerator->create_path(['name' => 'Bad path', 'courses' => [$open->id, $hidden->id]]);
        $empty = $this->plugingenerator->create_path(['name' => 'Empty path', 'visible' => 0, 'courses' => []]);

        $all = path_checker::check_paths([(int) $good->id, (int) $bad->id, (int) $empty->id]);

        $this->assertSame([(int) $good->id, (int) $bad->id, (int) $empty->id], array_keys($all));
        $this->assertSame([], $all[(int) $good->id]);
        $this->assertCount(1, $all[(int) $bad->id]);
        $this->assertSame(path_checker::NOCOURSES, $all[(int) $empty->id][0]['problem']);
        $this->assertSame([], path_checker::check_paths([]));

        // The name of the course is shown as text, never as HTML of its own.
        $text = $all[(int) $bad->id][0]['text'];
        $this->assertStringContainsString('Risk &amp; audit', $text);
        $this->assertStringNotContainsString('<b>', $text);

        $warning = path_checker::get_warning($bad, $all[(int) $bad->id]);
        $this->assertStringContainsString(get_string('pathcheck_warning', self::COMPONENT, 'Bad path'), $warning);
        $this->assertStringContainsString('<li>' . $text . '</li>', $warning);
        $hide = (object) (['visible' => 0] + (array) $bad);
        $this->assertStringContainsString(
            get_string('pathcheck_warninghidden', self::COMPONENT, 'Bad path'),
            path_checker::get_warning($hide, $all[(int) $bad->id])
        );
    }

    /**
     * A path without courses is reported, but it is not counted as a course in which learners cannot enrol.
     */
    public function test_a_path_without_courses_is_not_counted_as_a_course(): void {
        global $PAGE;
        $hidden = $this->plugingenerator->create_candidate_course(['visible' => 0]);
        $bad = $this->plugingenerator->create_path(['name' => 'Bad path', 'courses' => [$hidden->id]]);
        $empty = $this->plugingenerator->create_path(['name' => 'Empty path', 'courses' => []]);
        $all = path_checker::check_paths([(int) $bad->id, (int) $empty->id]);
        $problems = $all[(int) $empty->id];
        $this->assertSame([path_checker::NOCOURSES], array_column($problems, 'problem'));

        // In the list of paths: the count is only shown for courses.
        $this->assertSame(get_string('pathcheck_summary', self::COMPONENT, 1), path_checker::get_summary($all[(int) $bad->id]));
        $this->assertSame('', path_checker::get_summary($problems));
        $this->assertSame('', path_checker::get_summary([]));
        $PAGE->set_url('/blocks/aicourserecommender/managepaths.php');
        $PAGE->set_context(\context_system::instance());
        $html = $PAGE->get_renderer('core')->render_from_template('block_aicourserecommender/managepaths', [
            'haspaths' => true,
            'paths' => [['id' => $empty->id, 'name' => 'Empty path', 'visible' => true, 'coursecount' => 0,
                'hasproblems' => true, 'problemsummary' => path_checker::get_summary($problems),
                'problems' => array_column($problems, 'text')]],
        ]);
        $this->assertStringContainsString('<li>' . get_string('pathcheck_nocourses', self::COMPONENT) . '</li>', $html);
        $this->assertStringNotContainsString('<strong>', $html);
        $this->assertStringNotContainsString(
            strstr(get_string('pathcheck_summary', self::COMPONENT, 1), ':', true),
            $html
        );

        // In the notice after saving or showing the path: one sentence, without "courses in which...".
        $warning = path_checker::get_warning($empty, $problems);
        $this->assertSame('<p>' . get_string('pathcheck_warningempty', self::COMPONENT, 'Empty path') . '</p>', $warning);
        $this->assertStringNotContainsString('<li>', $warning);
    }
}
