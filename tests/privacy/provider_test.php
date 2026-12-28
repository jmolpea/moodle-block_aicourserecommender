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

namespace block_aicourserecommender\privacy;

use block_aicourserecommender\local\activity_logger;
use block_aicourserecommender\local\answers_manager;
use block_aicourserecommender\local\feedback_manager;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use core_privacy\tests\provider_testcase;

#[\PHPUnit\Framework\Attributes\CoversClass(\block_aicourserecommender\privacy\provider::class)]
/**
 * Tests of the privacy provider.
 *
 * @package    block_aicourserecommender
 * @category   test
 * @copyright  2026 Pluginia <https://pluginia.es>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_aicourserecommender\privacy\provider
 */
final class provider_test extends provider_testcase {
    /**
     * Creates data for a user in every table.
     *
     * @param \stdClass $user User.
     * @return void
     */
    protected function create_user_data(\stdClass $user): void {
        global $DB;
        $this->setUser($user);
        answers_manager::save_consent((int) $user->id);
        answers_manager::save_answers((int) $user->id, [1 => 'Nurse', 3 => 'Leadership']);
        feedback_manager::save((int) $user->id, 'course', 5, -1, 'Too long');
        activity_logger::log((int) $user->id, activity_logger::ACTION_CLICK, 'course', 5, 1);
        $DB->insert_record('block_aicourserecommender_ranking', ['userid' => $user->id, 'hash' => sha1('a'),
            'userhash' => sha1('b'), 'lang' => 'en', 'courses' => '[{"id":5,"score":80,"reason":"R"}]', 'paths' => '[]',
            'timecreated' => time(), 'timemodified' => time(), 'timeexpires' => time() + 100]);
        $DB->insert_record('block_aicourserecommender_ailog', ['userid' => $user->id, 'calltype' => 'ranking',
            'success' => 1, 'duration' => 10, 'tokens' => 5, 'timecreated' => time()]);
    }

    public function test_metadata(): void {
        $collection = provider::get_metadata(new \core_privacy\local\metadata\collection('block_aicourserecommender'));
        $names = array_map(static fn($item) => $item->get_name(), $collection->get_collection());
        foreach (provider::USER_TABLES as $table) {
            $this->assertContains($table, $names);
        }
        $this->assertContains('core_ai', $names);
    }

    /**
     * Every column of the learner tables is declared, field by field against install.xml, with an existing string.
     */
    public function test_metadata_declares_every_field_of_the_user_tables(): void {
        global $CFG;
        $collection = provider::get_metadata(new \core_privacy\local\metadata\collection('block_aicourserecommender'));
        $declared = [];
        foreach ($collection->get_collection() as $item) {
            if ($item instanceof \core_privacy\local\metadata\types\database_table) {
                $declared[$item->get_name()] = $item->get_privacy_fields();
            }
        }
        $xml = simplexml_load_file($CFG->dirroot . '/blocks/aicourserecommender/db/install.xml');
        $checked = 0;
        foreach ($xml->TABLES->TABLE as $table) {
            $name = (string) $table['NAME'];
            if (!in_array($name, provider::USER_TABLES, true)) {
                continue;
            }
            foreach ($table->FIELDS->FIELD as $field) {
                $fieldname = (string) $field['NAME'];
                if ($fieldname === 'id') {
                    continue;
                }
                $this->assertArrayHasKey($fieldname, $declared[$name], "{$name}.{$fieldname} is not declared");
                $this->assertTrue(
                    get_string_manager()->string_exists($declared[$name][$fieldname], 'block_aicourserecommender'),
                    "{$name}.{$fieldname} has no string"
                );
                $checked++;
            }
        }
        $this->assertGreaterThan(30, $checked);
    }

    /**
     * The export tells the first date from the last change, says what the ranking date means and never copies the
     * technical error text of the provider.
     */
    public function test_export_dates_candidates_and_error_type(): void {
        global $DB;
        $this->resetAfterTest();
        $clock = $this->mock_clock_with_frozen(1766000000);
        $t0 = $clock->time();
        $u1 = $this->getDataGenerator()->create_user();
        $u2 = $this->getDataGenerator()->create_user();

        $this->setUser($u1);
        answers_manager::save_consent((int) $u1->id);
        answers_manager::save_answers((int) $u1->id, [1 => 'Nurse']);
        feedback_manager::save((int) $u1->id, 'course', 5, 1);
        $this->setUser($u2);
        answers_manager::save_answers((int) $u2->id, [1 => 'Answer of the other learner']);
        feedback_manager::save((int) $u2->id, 'course', 5, -1, 'Reason of the other learner');

        // One hour later the first learner changes the answers and the rating.
        $clock->bump(HOURSECS);
        $t1 = $clock->time();
        $this->setUser($u1);
        answers_manager::save_answers((int) $u1->id, [1 => 'Head nurse']);
        feedback_manager::save((int) $u1->id, 'course', 5, -1, 'Too long');

        // The ranking was generated at t0 and only checked by the daily task two days later.
        $t2 = $t0 + 2 * DAYSECS;
        $DB->insert_record('block_aicourserecommender_ranking', ['userid' => $u1->id, 'hash' => sha1('a'),
            'userhash' => sha1('b'), 'lang' => 'en', 'courses' => '[{"id":5,"score":80,"reason":"R"}]', 'paths' => '[]',
            'candidates' => '{"5":"aaa","7":"bbb"}', 'pathcandidates' => '{"3":"ccc"}',
            'timecreated' => $t0, 'timemodified' => $t2, 'timeexpires' => $t0 + DAYSECS]);
        foreach ([[1, ''], [0, 'Incorrect API key provided: sk-secret-123'], [0, 'User rate limit exceeded']] as $i => $call) {
            $DB->insert_record('block_aicourserecommender_ailog', ['userid' => $u1->id, 'calltype' => 'ranking',
                'success' => $call[0], 'error' => $call[1], 'duration' => 10, 'tokens' => 5, 'timecreated' => $t0 + $i]);
        }

        $context = \context_user::instance($u1->id);
        $this->export_context_data_for_user((int) $u1->id, $context, 'block_aicourserecommender');
        $writer = writer::with_context($context);
        $component = 'block_aicourserecommender';
        $pluginname = get_string('pluginname', $component);
        $date = static fn(int $time): string => \core_privacy\local\request\transform::datetime($time);

        $answers = $writer->get_data([$pluginname, get_string('privacy:answers', $component)]);
        $this->assertSame('Head nurse', $answers->answers[1]);
        $this->assertSame($date($t0), $answers->timecreated);
        $this->assertSame($date($t1), $answers->timemodified);

        $ratings = $writer->get_data([$pluginname, get_string('privacy:feedback', $component)]);
        $this->assertCount(1, $ratings->ratings);
        $this->assertSame($date($t0), $ratings->ratings[0]['timecreated']);
        $this->assertSame($date($t1), $ratings->ratings[0]['timemodified']);

        $ranking = $writer->get_data([$pluginname, get_string('privacy:ranking', $component)]);
        $this->assertSame($date($t0), $ranking->timecreated);
        $this->assertSame($date($t2), $ranking->timemodified);
        $this->assertSame([5, 7], $ranking->candidatecourseids);
        $this->assertSame([3], $ranking->candidatepathids);

        $calls = $writer->get_data([$pluginname, get_string('privacy:ailog', $component)])->calls;
        $this->assertSame('', $calls[0]['errortype']);
        $this->assertSame(get_string('privacy:errortype_failed', $component), $calls[1]['errortype']);
        $this->assertSame(get_string('privacy:errortype_ratelimit', $component), $calls[2]['errortype']);

        // Nothing of the provider message, the fingerprints or the other learner leaves in this export.
        $everything = json_encode([$answers, $ratings, $ranking, $calls,
            $writer->get_data([$pluginname, get_string('privacy:history', $component)])]);
        $this->assertStringNotContainsString('sk-secret', $everything);
        $this->assertStringNotContainsString('aaa', $everything);
        $this->assertStringNotContainsString('other learner', $everything);
    }

    public function test_contexts_users_export_and_delete(): void {
        global $DB;
        $this->resetAfterTest();
        $u1 = $this->getDataGenerator()->create_user();
        $u2 = $this->getDataGenerator()->create_user();
        $this->create_user_data($u1);
        $this->create_user_data($u2);
        $context = \context_user::instance($u1->id);

        $contextlist = provider::get_contexts_for_userid((int) $u1->id);
        $this->assertContains((int) $context->id, array_map('intval', $contextlist->get_contextids()));

        $userlist = new userlist($context, 'block_aicourserecommender');
        provider::get_users_in_context($userlist);
        $this->assertSame([(int) $u1->id], array_map('intval', $userlist->get_userids()));

        $this->export_context_data_for_user((int) $u1->id, $context, 'block_aicourserecommender');
        $writer = writer::with_context($context);
        $this->assertTrue($writer->has_any_data());
        $pluginname = get_string('pluginname', 'block_aicourserecommender');
        $answers = $writer->get_data([$pluginname, get_string('privacy:answers', 'block_aicourserecommender')]);
        $this->assertSame('Nurse', $answers->answers[1]);
        $ratings = $writer->get_data([$pluginname, get_string('privacy:feedback', 'block_aicourserecommender')]);
        $this->assertSame('Too long', $ratings->ratings[0]['reason']);

        provider::delete_data_for_user(new approved_contextlist($u1, 'block_aicourserecommender', [$context->id]));
        foreach (provider::USER_TABLES as $table) {
            $this->assertFalse($DB->record_exists($table, ['userid' => $u1->id]), $table);
            $this->assertTrue($DB->record_exists($table, ['userid' => $u2->id]), $table);
        }

        $context2 = \context_user::instance($u2->id);
        provider::delete_data_for_users(new approved_userlist($context2, 'block_aicourserecommender', [$u2->id]));
        foreach (provider::USER_TABLES as $table) {
            $this->assertFalse($DB->record_exists($table, ['userid' => $u2->id]), $table);
        }
    }

    public function test_delete_all_in_context_and_paths(): void {
        global $DB;
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $this->create_user_data($user);
        $course = $this->getDataGenerator()->create_course();
        $this->setUser($user);
        $path = $this->getDataGenerator()->get_plugin_generator('block_aicourserecommender')
            ->create_path(['courses' => [$course->id]]);

        $system = \context_system::instance();
        $contextids = array_map('intval', provider::get_contexts_for_userid((int) $user->id)->get_contextids());
        $this->assertContains((int) $system->id, $contextids);

        $userlist = new userlist($system, 'block_aicourserecommender');
        provider::get_users_in_context($userlist);
        $this->assertContains((int) $user->id, array_map('intval', $userlist->get_userids()));

        provider::delete_data_for_all_users_in_context(\context_user::instance($user->id));
        $this->assertFalse($DB->record_exists('block_aicourserecommender_answers', ['userid' => $user->id]));

        provider::delete_data_for_user(new approved_contextlist($user, 'block_aicourserecommender', [$system->id]));
        $this->assertEquals(0, $DB->get_field('block_aicourserecommender_paths', 'usermodified', ['id' => $path->id]));
    }

    public function test_user_deleted_observer(): void {
        global $DB;
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $this->create_user_data($user);
        $this->setAdminUser();
        delete_user($user);
        foreach (provider::USER_TABLES as $table) {
            $this->assertFalse($DB->record_exists($table, ['userid' => $user->id]), $table);
        }
    }
}
