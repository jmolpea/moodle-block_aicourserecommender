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

use block_aicourserecommender\external\get_more;
use block_aicourserecommender\external\get_recommendations;
use block_aicourserecommender\external\submit_feedback;
use block_aicourserecommender\privacy\provider;
use block_aicourserecommender\task\notify_new_courses;
use block_aicourserecommender\tests\fake_ai_client;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\writer;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/blocks/aicourserecommender/tests/fixtures/fake_ai_client.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\block_aicourserecommender\local\ranking_manager::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\block_aicourserecommender\external\get_recommendations::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\block_aicourserecommender\task\notify_new_courses::class)]
/**
 * Tests of the optional list without AI, shown while the AI cannot make the recommendations.
 *
 * @package    block_aicourserecommender
 * @category   test
 * @copyright  2026 Pluginia <https://pluginia.es>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_aicourserecommender\local\ranking_manager
 * @covers     \block_aicourserecommender\external\get_recommendations
 * @covers     \block_aicourserecommender\task\notify_new_courses
 */
final class local_fallback_test extends \advanced_testcase {
    /** @var string Plugin component. */
    protected const COMPONENT = 'block_aicourserecommender';

    /** @var fake_ai_client Fake AI. */
    protected fake_ai_client $ai;

    /** @var \block_aicourserecommender_generator Plugin generator. */
    protected $plugingenerator;

    /** @var \stdClass Learner. */
    protected \stdClass $user;

    /** @var \stdClass[] Candidate courses by key: both (two shared words), one (one shared word) and none. */
    protected array $courses;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->ai = new fake_ai_client();
        \core\di::set(ai_client::class, $this->ai);
        $this->plugingenerator = $this->getDataGenerator()->get_plugin_generator(self::COMPONENT);
        $this->user = $this->getDataGenerator()->create_user(['lastaccess' => time()]);
        $this->setUser($this->user);
        $this->plugingenerator->create_answers((int) $this->user->id, [
            1 => 'Nurse in a public hospital',
            2 => 'I want to lead a team',
            3 => 'Leadership and communication',
            4 => '3 hours per week',
        ]);
        $this->courses = [
            'one' => $this->plugingenerator->create_candidate_course(['fullname' => 'Communication skills',
                'summary' => 'Speak in public with confidence.']),
            'none' => $this->plugingenerator->create_candidate_course(['fullname' => 'Spreadsheets for accounting',
                'summary' => 'Formulas and charts.']),
            'both' => $this->plugingenerator->create_candidate_course(['fullname' => 'Leadership for nurses',
                'summary' => 'How to lead a hospital team.']),
        ];
    }

    /**
     * Fills the daily limit of the learner, so that no AI request can be made.
     *
     * @return void
     */
    protected function reach_the_daily_limit(): void {
        global $DB;
        set_config('dailylimit', 1, self::COMPONENT);
        $DB->insert_record(ai_client::LOG_TABLE, ['userid' => $this->user->id, 'calltype' => ai_client::CALL_RANKING,
            'success' => 1, 'timecreated' => time()]);
    }

    /**
     * Ids of the course cards of a result, in order.
     *
     * @param array $result Result of get_recommendations().
     * @return int[]
     */
    protected function ids(array $result): array {
        return array_map(static fn(array $card): int => (int) $card['id'], $result['courses']);
    }

    /**
     * With the setting off (factory value) nothing changes: the three causes are an error and nothing is stored.
     */
    public function test_off_by_default_nothing_changes(): void {
        global $DB;
        $this->assertSame(0, config::get_int('localfallback'));
        $manager = new ranking_manager();

        $this->ai->responses = [false];
        $result = $manager->get_recommendations((int) $this->user->id);
        $this->assertSame(ranking_manager::STATUS_ERROR, $result['status']);
        $this->assertSame(ranking_manager::ERROR_AIFAILED, $result['errorcode']);
        $this->assertSame(get_string('erroraifailed', self::COMPONENT), $result['error']);

        $this->ai->available = false;
        $result = $manager->get_recommendations((int) $this->user->id);
        $this->assertSame(ranking_manager::ERROR_NOAI, $result['errorcode']);
        $this->assertSame(get_string('errornoai', self::COMPONENT), $result['error']);

        $this->ai->available = true;
        set_config('dailylimit', 1, self::COMPONENT);
        $result = $manager->get_recommendations((int) $this->user->id);
        $this->assertSame(ranking_manager::ERROR_LIMIT, $result['errorcode']);
        $this->assertSame(get_string('errorlimitnoranking', self::COMPONENT), $result['error']);
        $this->assertSame([], $result['courses']);
        $this->assertSame('', $result['source']);
        $this->assertSame(0, $DB->count_records(ranking_manager::TABLE));
    }

    /**
     * Daily limit reached and no previous list: courses that share words with the answers, more shared words first,
     * with a notice and a reason that say the AI did not make the list. No AI request is made.
     */
    public function test_limit_without_previous_list_shows_the_word_match(): void {
        global $DB;
        set_config('localfallback', 1, self::COMPONENT);
        $this->reach_the_daily_limit();

        $result = get_recommendations::clean_returnvalue(
            get_recommendations::execute_returns(),
            get_recommendations::execute()
        );

        $this->assertSame(ranking_manager::STATUS_OK, $result['status']);
        $this->assertSame(ranking_manager::SOURCE_LOCAL, $result['source']);
        $this->assertSame(get_string('localnotice_limit', self::COMPONENT), $result['notice']);
        $this->assertSame('', $result['errorcode']);
        $this->assertSame([(int) $this->courses['both']->id, (int) $this->courses['one']->id], $this->ids($result));
        $this->assertSame([], $result['paths']);
        $this->assertSame([], $this->ai->prompts, 'No AI request.');
        $this->assertSame(1, $DB->count_records(ai_client::LOG_TABLE), 'Only the request that filled the limit.');

        // The reason of each course names the shared words, as the learner wrote them, and says "not the AI".
        $reason = $result['courses'][0]['reason'];
        $this->assertSame(get_string('localreason', self::COMPONENT, 'Nurse, hospital, lead, team, Leadership'), $reason);
        $this->assertStringContainsString('Not chosen by the AI', $reason);
        $this->assertSame(get_string('localreason', self::COMPONENT, 'public, communication'), $result['courses'][1]['reason']);

        $stored = ranking_manager::get_stored((int) $this->user->id);
        $this->assertSame(ranking_manager::SOURCE_LOCAL, $stored->source);
        $this->assertEquals(0, $stored->timeexpires);
        $this->assertTrue(ranking_manager::is_local($stored));
    }

    /**
     * The same list when the AI fails, with the notice of that cause. A site without any AI provider is another
     * matter: the block is not shown there, and a request made anyway gets the same error as before.
     */
    public function test_ai_failure_shows_the_word_match_and_no_provider_stays_an_error(): void {
        set_config('localfallback', 1, self::COMPONENT);
        $manager = new ranking_manager();

        $this->ai->responses = [false];
        $result = $manager->get_recommendations((int) $this->user->id);
        $this->assertSame(ranking_manager::STATUS_OK, $result['status']);
        $this->assertSame(ranking_manager::SOURCE_LOCAL, $result['source']);
        $this->assertSame(get_string('localnotice_failed', self::COMPONENT), $result['notice']);
        $this->assertCount(1, $this->ai->prompts, 'The AI was asked first.');
        $this->assertCount(2, $result['courses']);

        $this->ai->available = false;
        $result = $manager->get_recommendations((int) $this->user->id);
        $this->assertSame(ranking_manager::STATUS_ERROR, $result['status']);
        $this->assertSame(ranking_manager::ERROR_NOAI, $result['errorcode']);
        $this->assertSame([], $result['courses']);
        $this->assertCount(1, $this->ai->prompts);
    }

    /**
     * A previous ranking of the AI is always preferred, with the notice of the previous version.
     */
    public function test_a_previous_ranking_of_the_ai_is_shown_instead(): void {
        set_config('localfallback', 1, self::COMPONENT);
        $manager = new ranking_manager();
        $first = $manager->get_recommendations((int) $this->user->id);
        $this->assertSame(ranking_manager::SOURCE_AI, $first['source']);
        $this->assertCount(3, $first['courses']);

        $this->ai->responses = [false];
        $result = $manager->get_recommendations((int) $this->user->id, true);
        $this->assertSame(ranking_manager::SOURCE_AI, $result['source']);
        $this->assertSame(get_string('updatefailed', self::COMPONENT), $result['notice']);
        $this->assertCount(3, $result['courses']);

        $this->assertSame(ranking_manager::SOURCE_AI, ranking_manager::get_stored((int) $this->user->id)->source);
    }

    /**
     * A previous ranking of the AI in which nothing can be shown any more (every course was rated as not useful, or
     * the learner cannot get them now) is no better than having none: with the setting on, the courses that share
     * words with the answers are shown. With the setting off, or when no course shares a word, nothing changes.
     */
    public function test_a_previous_ranking_with_nothing_left_gives_way_to_the_word_match(): void {
        set_config('localfallback', 1, self::COMPONENT);
        $manager = new ranking_manager();
        $userid = (int) $this->user->id;
        $this->assertCount(3, $manager->get_recommendations($userid)['courses']);
        foreach ($this->courses as $course) {
            submit_feedback::execute('course', (int) $course->id, -1, 'Not for me');
        }
        $this->reach_the_daily_limit();

        // A new course that shares no word with the answers: there is still nothing to show, as before.
        $this->plugingenerator->create_candidate_course(['fullname' => 'Welding']);
        $result = $manager->get_recommendations($userid);
        $this->assertSame(ranking_manager::STATUS_NORESULTS, $result['status']);
        $this->assertSame(get_string('limitreached', self::COMPONENT), $result['notice']);
        $this->assertSame(ranking_manager::SOURCE_AI, ranking_manager::get_stored($userid)->source);

        // A new course that shares words with the answers, and the setting off: nothing changes either.
        $match = $this->plugingenerator->create_candidate_course(['fullname' => 'Leadership of a hospital team']);
        set_config('localfallback', 0, self::COMPONENT);
        $result = $manager->get_recommendations($userid);
        $this->assertSame(ranking_manager::STATUS_NORESULTS, $result['status']);
        $this->assertSame(get_string('limitreached', self::COMPONENT), $result['notice']);
        $this->assertSame(ranking_manager::SOURCE_AI, ranking_manager::get_stored($userid)->source);

        // With the setting on the learner gets that course, and is told that the AI did not choose it.
        set_config('localfallback', 1, self::COMPONENT);
        $result = $manager->get_recommendations($userid);
        $this->assertSame(ranking_manager::STATUS_OK, $result['status']);
        $this->assertSame(ranking_manager::SOURCE_LOCAL, $result['source']);
        $this->assertSame(get_string('localnotice_limit', self::COMPONENT), $result['notice']);
        $this->assertSame([(int) $match->id], $this->ids($result));
        $this->assertCount(1, $this->ai->prompts, 'Only the first ranking asked the AI.');
    }

    /**
     * The markers that replace personal identifiers in the answers are not words of the learner: a course is not
     * listed, nor explained, because of them.
     */
    public function test_markers_of_removed_identifiers_are_not_shared_words(): void {
        global $DB;
        set_config('localfallback', 1, self::COMPONENT);
        $userid = (int) $this->user->id;
        $DB->set_field('user', 'firstname', 'Marisol', ['id' => $userid]);
        $this->plugingenerator->create_answers($userid, [
            1 => 'I am Marisol, mail marisol@example.com, see https://example.com/cv or phone 612 345 678',
        ]);
        $bymarkers = $this->plugingenerator->create_candidate_course(['fullname' => 'Email, link, number and name',
            'summary' => 'Name your number: email and link.']);
        $byword = $this->plugingenerator->create_candidate_course(['fullname' => 'Phone support']);
        $this->reach_the_daily_limit();
        $this->assertSame(
            'I am [name], mail [email], see [link] or phone [number]',
            (new ranking_manager())->build_inputs($userid)['answers'][0]['answer']
        );
        $this->assertSame('I am , mail , see or phone', profile_collector::strip_placeholders(
            'I am [name], mail [email], see [link] or phone [number]'
        ));

        $result = (new ranking_manager())->get_recommendations($userid);

        $this->assertSame([(int) $byword->id], $this->ids($result));
        $this->assertNotContains((int) $bymarkers->id, $this->ids($result));
        $this->assertSame(get_string('localreason', self::COMPONENT, 'phone'), $result['courses'][0]['reason']);
    }

    /**
     * When no course shares a word with the answers there is nothing honest to show: the error stays.
     */
    public function test_no_shared_word_keeps_the_error(): void {
        global $DB;
        set_config('localfallback', 1, self::COMPONENT);
        $this->plugingenerator->create_answers((int) $this->user->id, [1 => 'Astronomy and the telescopes']);
        $this->reach_the_daily_limit();

        $result = (new ranking_manager())->get_recommendations((int) $this->user->id);

        $this->assertSame(ranking_manager::STATUS_ERROR, $result['status']);
        $this->assertSame(ranking_manager::ERROR_LIMIT, $result['errorcode']);
        $this->assertSame(0, $DB->count_records(ranking_manager::TABLE));
    }

    /**
     * The list is made again with the current answers and ratings, and the AI replaces it as soon as it answers.
     */
    public function test_the_list_follows_the_answers_and_is_replaced_by_the_ai(): void {
        global $DB;
        set_config('localfallback', 1, self::COMPONENT);
        $this->reach_the_daily_limit();
        $manager = new ranking_manager();
        $userid = (int) $this->user->id;
        $this->assertSame([(int) $this->courses['both']->id, (int) $this->courses['one']->id], $this->ids(
            $manager->get_recommendations($userid)
        ));

        // A course rated as not useful leaves the list, like in any ranking.
        submit_feedback::execute('course', (int) $this->courses['both']->id, -1, 'Not for me');
        $this->assertSame([(int) $this->courses['one']->id], $this->ids($manager->get_recommendations($userid)));

        // New answers: the stored list is not shown as "previous recommendations", it is made again.
        answers_manager::save_answers($userid, [1 => 'Accounting with spreadsheets']);
        $result = $manager->get_recommendations($userid);
        $this->assertSame([(int) $this->courses['none']->id], $this->ids($result));
        $this->assertSame(get_string('localnotice_limit', self::COMPONENT), $result['notice']);
        $this->assertSame(1, $DB->count_records(ranking_manager::TABLE));

        // The next day the limit allows a request: the AI ranks and the list without AI is gone.
        $DB->delete_records(ai_client::LOG_TABLE);
        $result = $manager->get_recommendations($userid);
        $this->assertSame(ranking_manager::SOURCE_AI, $result['source']);
        $this->assertSame('', $result['notice']);
        $this->assertCount(1, $this->ai->prompts);
        $stored = ranking_manager::get_stored($userid);
        $this->assertSame(ranking_manager::SOURCE_AI, $stored->source);
        $this->assertGreaterThan(time(), (int) $stored->timeexpires);
    }

    /**
     * While nothing changes, the stored list is shown as it is: the texts of the catalogue are not read and the list
     * is not written again on every page load. Any change in what it depends on makes it again.
     */
    public function test_the_stored_list_is_not_made_again_while_nothing_changes(): void {
        global $DB;
        $clock = $this->mock_clock_with_frozen(usergetmidnight(time()) + 12 * HOURSECS);
        set_config('localfallback', 1, self::COMPONENT);
        $this->reach_the_daily_limit();
        $manager = new ranking_manager();
        $userid = (int) $this->user->id;
        $expected = [(int) $this->courses['both']->id, (int) $this->courses['one']->id];
        $this->assertSame($expected, $this->ids($manager->get_recommendations($userid)));
        $first = ranking_manager::get_stored($userid);
        $this->assertEquals($clock->time(), $first->timemodified);

        $clock->bump(MINSECS);
        $result = $manager->get_recommendations($userid);
        $this->assertSame($expected, $this->ids($result));
        $this->assertSame(ranking_manager::SOURCE_LOCAL, $result['source']);
        $this->assertSame(get_string('localnotice_limit', self::COMPONENT), $result['notice']);
        $this->assertEquals($first, ranking_manager::get_stored($userid), 'The stored list was not written again.');

        // A new course the learner can get: the list is made again.
        $clock->bump(MINSECS);
        $new = $this->plugingenerator->create_candidate_course(['fullname' => 'Leadership of a hospital team']);
        $this->assertContains((int) $new->id, $this->ids($manager->get_recommendations($userid)));
        $second = ranking_manager::get_stored($userid);
        $this->assertEquals($clock->time(), $second->timemodified);
        $this->assertNotSame($first->hash, $second->hash);

        // So does a change in the text of a course.
        $clock->bump(MINSECS);
        $DB->set_field('course', 'fullname', 'Welding', ['id' => $new->id]);
        $this->assertNotContains((int) $new->id, $this->ids($manager->get_recommendations($userid)));
        $this->assertEquals($clock->time(), ranking_manager::get_stored($userid)->timemodified);
    }

    /**
     * The courses of the list can be paged and rated like any recommendation, and the list is cut to "Courses in the
     * ranking".
     */
    public function test_paging_rating_and_size(): void {
        set_config('localfallback', 1, self::COMPONENT);
        set_config('maxresults', 1, self::COMPONENT);
        $this->reach_the_daily_limit();
        $result = (new ranking_manager())->get_recommendations((int) $this->user->id);
        $this->assertSame([(int) $this->courses['both']->id], $this->ids($result));
        $this->assertTrue($result['hasmorecourses']);
        $more = get_more::execute('course', 1);
        $this->assertSame((int) $this->courses['one']->id, (int) $more['courses'][0]['id']);
        $this->assertFalse($more['hasmore']);
        $this->assertTrue(submit_feedback::execute('course', (int) $this->courses['one']->id, 1, '')['success']);

        set_config('maxranked', 1, self::COMPONENT);
        $result = (new ranking_manager())->get_recommendations((int) $this->user->id);
        $this->assertSame([(int) $this->courses['both']->id], $this->ids($result));
        $this->assertFalse($result['hasmorecourses']);
    }

    /**
     * A stored list without AI is not shown when the setting is switched off again, and the daily task neither
     * selects that learner nor adds new courses to that list.
     */
    public function test_stored_list_is_ignored_when_off_and_by_the_daily_task(): void {
        global $DB;
        set_config('localfallback', 1, self::COMPONENT);
        $this->reach_the_daily_limit();
        $manager = new ranking_manager();
        $userid = (int) $this->user->id;
        $this->assertSame(ranking_manager::SOURCE_LOCAL, $manager->get_recommendations($userid)['source']);

        $DB->set_field(ranking_manager::TABLE, 'timemodified', time() - DAYSECS, ['userid' => $userid]);
        $this->assertSame([], (new notify_new_courses())->get_users());
        $new = $this->plugingenerator->create_candidate_course(['fullname' => 'Team leadership']);
        $this->assertSame([], $manager->rank_new_courses($userid, [(int) $new->id]));
        $this->assertSame([], $this->ai->prompts);

        set_config('localfallback', 0, self::COMPONENT);
        $result = $manager->get_recommendations($userid);
        $this->assertSame(ranking_manager::STATUS_ERROR, $result['status']);
        $this->assertSame(ranking_manager::ERROR_LIMIT, $result['errorcode']);
        $this->assertSame([], $result['courses']);
    }

    /**
     * The data export says who made the stored list.
     */
    public function test_export_says_who_made_the_list(): void {
        global $DB;
        set_config('localfallback', 1, self::COMPONENT);
        $this->reach_the_daily_limit();
        $userid = (int) $this->user->id;
        (new ranking_manager())->get_recommendations($userid);
        $context = \context_user::instance($userid);
        $subcontext = [get_string('pluginname', self::COMPONENT), get_string('privacy:ranking', self::COMPONENT)];

        provider::export_user_data(new approved_contextlist($this->user, self::COMPONENT, [$context->id]));
        $this->assertSame(
            get_string('privacy:source_local', self::COMPONENT),
            writer::with_context($context)->get_data($subcontext)->source
        );

        writer::reset();
        $DB->delete_records(ai_client::LOG_TABLE);
        (new ranking_manager())->get_recommendations($userid);
        provider::export_user_data(new approved_contextlist($this->user, self::COMPONENT, [$context->id]));
        $this->assertSame(
            get_string('privacy:source_ai', self::COMPONENT),
            writer::with_context($context)->get_data($subcontext)->source
        );
    }
}
