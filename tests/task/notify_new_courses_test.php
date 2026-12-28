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

namespace block_aicourserecommender\task;

use block_aicourserecommender\local\ai_client;
use block_aicourserecommender\local\ranking_manager;
use block_aicourserecommender\tests\fake_ai_client;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/blocks/aicourserecommender/tests/fixtures/fake_ai_client.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\block_aicourserecommender\task\notify_new_courses::class)]
/**
 * Tests of the daily task that ranks new courses and notifies learners.
 *
 * @package    block_aicourserecommender
 * @category   test
 * @copyright  2026 Pluginia <https://pluginia.es>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_aicourserecommender\task\notify_new_courses
 */
final class notify_new_courses_test extends \advanced_testcase {
    public function test_new_course_is_ranked_and_notified(): void {
        global $DB;
        $this->resetAfterTest();
        $ai = new fake_ai_client();
        $ai->policyaccepted = true;
        \core\di::set(ai_client::class, $ai);
        $generator = $this->getDataGenerator()->get_plugin_generator('block_aicourserecommender');

        $user = $this->getDataGenerator()->create_user(['lastaccess' => time()]);
        $inactive = $this->getDataGenerator()->create_user(['lastaccess' => time() - 200 * DAYSECS]);
        \core_ai\manager::user_policy_accepted((int) $user->id, \context_system::instance()->id);
        \core_ai\manager::user_policy_accepted((int) $inactive->id, \context_system::instance()->id);
        $generator->create_candidate_course(['fullname' => 'Old course']);
        foreach ([$user, $inactive] as $learner) {
            $generator->create_answers((int) $learner->id);
            $this->setUser($learner);
            (new ranking_manager())->get_recommendations((int) $learner->id);
        }
        $this->setAdminUser();
        $DB->set_field(ranking_manager::TABLE, 'timemodified', time() - DAYSECS, []);

        $new = $generator->create_candidate_course(['fullname' => 'New course']);
        $ai->responses[] = json_encode(['courses' => [['id' => (int) $new->id, 'score' => 85, 'reason' => 'It fits.']]]);

        $sink = $this->redirectMessages();
        $task = new notify_new_courses();
        $this->expectOutputRegex('/Learners processed: 1/');
        $task->execute();

        $messages = $sink->get_messages();
        $this->assertCount(1, $messages);
        $this->assertEquals($user->id, $messages[0]->useridto);
        $this->assertStringContainsString('New course', $messages[0]->subject);

        $ranked = json_decode(ranking_manager::get_stored((int) $user->id)->courses, true);
        $this->assertContains((int) $new->id, array_column($ranked, 'id'));
        $this->assertSame(1, $DB->count_records(ai_client::LOG_TABLE, ['calltype' => ai_client::CALL_INCREMENTAL]));
        $this->assertSame(1, ai_client::count_user_calls_today((int) $user->id), 'The task call does not count.');

        // Checked learners are not processed again the same day.
        $this->assertSame([], $task->get_users());
    }

    public function test_below_threshold_or_disabled_no_notification(): void {
        global $DB;
        $this->resetAfterTest();
        $ai = new fake_ai_client();
        \core\di::set(ai_client::class, $ai);
        $generator = $this->getDataGenerator()->get_plugin_generator('block_aicourserecommender');
        $user = $this->getDataGenerator()->create_user(['lastaccess' => time()]);
        \core_ai\manager::user_policy_accepted((int) $user->id, \context_system::instance()->id);
        $generator->create_candidate_course();
        $generator->create_answers((int) $user->id);
        $this->setUser($user);
        (new ranking_manager())->get_recommendations((int) $user->id);
        $this->setAdminUser();
        $DB->set_field(ranking_manager::TABLE, 'timemodified', time() - DAYSECS, []);

        $new = $generator->create_candidate_course();
        $ai->responses[] = json_encode(['courses' => [['id' => (int) $new->id, 'score' => 50, 'reason' => 'Meh']]]);
        $sink = $this->redirectMessages();
        $this->expectOutputRegex('/Learners processed/');
        (new notify_new_courses())->execute();
        $this->assertCount(0, $sink->get_messages());
    }

    public function test_stops_at_the_provider_rate_limit(): void {
        global $DB;
        $this->resetAfterTest();
        $ai = new fake_ai_client();
        \core\di::set(ai_client::class, $ai);
        $generator = $this->getDataGenerator()->get_plugin_generator('block_aicourserecommender');
        $generator->create_candidate_course();
        foreach ([1, 2] as $unused) {
            $user = $this->getDataGenerator()->create_user(['lastaccess' => time()]);
            \core_ai\manager::user_policy_accepted((int) $user->id, \context_system::instance()->id);
            $generator->create_answers((int) $user->id);
            $this->setUser($user);
            (new ranking_manager())->get_recommendations((int) $user->id);
        }
        $this->setAdminUser();
        $DB->set_field(ranking_manager::TABLE, 'timemodified', time() - DAYSECS, []);

        $generator->create_candidate_course();
        $ai->responses[] = fake_ai_client::RATE_LIMITED;
        $this->expectOutputRegex('/rate limit was reached.*Learners processed: 1/s');
        (new notify_new_courses())->execute();

        // The second learner is not sent to the provider in this run.
        $this->assertSame(1, $DB->count_records(ai_client::LOG_TABLE, ['calltype' => ai_client::CALL_INCREMENTAL]));
    }

    /**
     * More new courses than fit in one request: the rest is ranked in the next runs, each course once.
     */
    public function test_new_courses_over_the_request_size_are_ranked_in_the_next_runs(): void {
        global $DB;
        $this->resetAfterTest();
        $ai = new fake_ai_client();
        \core\di::set(ai_client::class, $ai);
        $generator = $this->getDataGenerator()->get_plugin_generator('block_aicourserecommender');
        set_config('maxcoursesperprompt', 2, 'block_aicourserecommender');
        set_config('notifythreshold', 0, 'block_aicourserecommender');

        $user = $this->getDataGenerator()->create_user(['lastaccess' => time()]);
        \core_ai\manager::user_policy_accepted((int) $user->id, \context_system::instance()->id);
        $generator->create_candidate_course(['fullname' => 'Old course']);
        $generator->create_answers((int) $user->id);
        $this->setUser($user);
        (new ranking_manager())->get_recommendations((int) $user->id);
        $this->setAdminUser();
        $checked = time() - DAYSECS;
        $DB->set_field(ranking_manager::TABLE, 'timemodified', $checked, []);

        $new = [];
        foreach (['New A', 'New B', 'New C'] as $name) {
            $new[] = (int) $generator->create_candidate_course(['fullname' => $name])->id;
        }
        $clock = $this->mock_clock_with_frozen(time() + 10);
        $sink = $this->redirectMessages();
        $task = new notify_new_courses();
        $this->expectOutputRegex('/1 new course\(s\) wait for the next run.*Learners processed: 1.*Learners processed: 1/s');

        // First run: the first two courses. The learner is not marked as checked.
        $task->execute();
        $stored = ranking_manager::get_stored((int) $user->id);
        $known = array_map('intval', array_keys(json_decode($stored->candidates, true)));
        $this->assertContains($new[0], $known);
        $this->assertContains($new[1], $known);
        $this->assertNotContains($new[2], $known);
        $this->assertEquals($checked, $stored->timemodified);
        $this->assertCount(2, $sink->get_messages());

        // Next day, nothing changed in the catalogue: the third course is ranked now.
        $clock->bump(DAYSECS);
        $task->execute();
        $stored = ranking_manager::get_stored((int) $user->id);
        $this->assertContains($new[2], array_map('intval', array_keys(json_decode($stored->candidates, true))));
        $this->assertContains($new[2], array_column(json_decode($stored->courses, true), 'id'));
        $this->assertEquals($clock->time(), $stored->timemodified);
        $this->assertSame(2, $DB->count_records(ai_client::LOG_TABLE, ['calltype' => ai_client::CALL_INCREMENTAL]));

        // One notification per course, none repeated.
        $subjects = array_map(static fn($message) => $message->subject, $sink->get_messages());
        $this->assertCount(3, $subjects);
        $this->assertCount(3, array_unique($subjects));

        // A third run has nothing to do.
        $clock->bump(DAYSECS);
        $this->assertSame([], $task->get_new_candidates((int) $user->id, ranking_manager::get_stored((int) $user->id)));
    }

    /**
     * A failed request does not move the cut-off date: the same courses are tried again in the next run.
     */
    public function test_failed_request_keeps_the_new_courses_for_the_next_run(): void {
        global $DB;
        $this->resetAfterTest();
        $ai = new fake_ai_client();
        \core\di::set(ai_client::class, $ai);
        $generator = $this->getDataGenerator()->get_plugin_generator('block_aicourserecommender');
        $user = $this->getDataGenerator()->create_user(['lastaccess' => time()]);
        \core_ai\manager::user_policy_accepted((int) $user->id, \context_system::instance()->id);
        $generator->create_candidate_course();
        $generator->create_answers((int) $user->id);
        $this->setUser($user);
        (new ranking_manager())->get_recommendations((int) $user->id);
        $this->setAdminUser();
        $checked = time() - DAYSECS;
        $DB->set_field(ranking_manager::TABLE, 'timemodified', $checked, []);
        $new = (int) $generator->create_candidate_course()->id;

        $ai->responses[] = false;
        $task = new notify_new_courses();
        $this->expectOutputRegex('/Learners processed: 1/');
        $task->execute();
        $stored = ranking_manager::get_stored((int) $user->id);
        $this->assertEquals($checked, $stored->timemodified);
        $this->assertSame([$new], $task->get_new_candidates((int) $user->id, $stored));
    }

    /**
     * A course the learner rated as not useful is not sent again as new while it is hidden.
     */
    public function test_courses_rated_down_are_not_new_candidates(): void {
        global $DB;
        $this->resetAfterTest();
        $ai = new fake_ai_client();
        \core\di::set(ai_client::class, $ai);
        $generator = $this->getDataGenerator()->get_plugin_generator('block_aicourserecommender');
        $user = $this->getDataGenerator()->create_user(['lastaccess' => time()]);
        $generator->create_candidate_course();
        $generator->create_answers((int) $user->id);
        $this->setUser($user);
        (new ranking_manager())->get_recommendations((int) $user->id);
        $DB->set_field(ranking_manager::TABLE, 'timemodified', time() - DAYSECS, []);
        $new = (int) $generator->create_candidate_course()->id;
        $task = new notify_new_courses();
        $stored = ranking_manager::get_stored((int) $user->id);
        $this->assertSame([$new], $task->get_new_candidates((int) $user->id, $stored));

        \block_aicourserecommender\local\feedback_manager::save((int) $user->id, 'course', $new, -1, 'No');
        $this->assertSame([], $task->get_new_candidates((int) $user->id, $stored));
    }
}
