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

namespace block_aicourserecommender\task;

use block_aicourserecommender\local\ai_client;
use block_aicourserecommender\privacy\provider;
use block_aicourserecommender\table\ailog_table;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\writer;

#[\PHPUnit\Framework\Attributes\CoversClass(\block_aicourserecommender\task\cleanup::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\block_aicourserecommender\table\ailog_table::class)]
/**
 * Tests of the daily clean-up task: the error text of the AI provider is cleared after 30 days.
 *
 * @package    block_aicourserecommender
 * @category   test
 * @copyright  2026 Pluginia <https://pluginia.es>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_aicourserecommender\task\cleanup
 * @covers     \block_aicourserecommender\table\ailog_table
 */
final class cleanup_test extends \advanced_testcase {
    /** @var int Frozen time of the tests. */
    protected const NOW = 1766000000;

    /**
     * Adds a request to the AI log.
     *
     * @param int $userid User id.
     * @param int $daysago Age of the request in days.
     * @param string $error Error text; empty for a request that worked.
     * @return int Record id.
     */
    protected function add_request(int $userid, int $daysago, string $error): int {
        global $DB;
        return (int) $DB->insert_record(ai_client::LOG_TABLE, (object) [
            'userid' => $userid,
            'calltype' => ai_client::CALL_RANKING,
            'success' => $error === '' ? 1 : 0,
            'error' => $error,
            'duration' => 1234,
            'tokens' => 56,
            'timecreated' => self::NOW - $daysago * DAYSECS - 60,
        ]);
    }

    /**
     * Runs the scheduled task and returns what it printed.
     *
     * @return string
     */
    protected function run_task(): string {
        ob_start();
        (new cleanup())->execute();
        return (string) ob_get_clean();
    }

    /**
     * The text of the provider is cleared after 30 days and the rest of the row stays, also when the retention
     * setting says that nothing is deleted.
     */
    public function test_error_text_is_cleared_after_thirty_days(): void {
        global $DB;
        $this->resetAfterTest();
        $this->mock_clock_with_frozen(self::NOW);
        set_config('retentiondays', 0, 'block_aicourserecommender');
        $user = $this->getDataGenerator()->create_user();
        $old = $this->add_request((int) $user->id, 30, 'OpenAI: invalid key sk-abc for deployment eu-west');
        $veryold = $this->add_request((int) $user->id, 400, 'User rate limit exceeded');
        $recent = $this->add_request((int) $user->id, 29, 'Recent provider error');
        $worked = $this->add_request((int) $user->id, 90, '');

        $output = $this->run_task();

        $this->assertStringContainsString('cleared: 2', $output);
        $this->assertSame('', $DB->get_field(ai_client::LOG_TABLE, 'error', ['id' => $old]));
        $this->assertSame('', $DB->get_field(ai_client::LOG_TABLE, 'error', ['id' => $veryold]));
        $this->assertSame('Recent provider error', $DB->get_field(ai_client::LOG_TABLE, 'error', ['id' => $recent]));
        // Nothing else changes: with retention 0 every row is still there, with its date, type, result and cost.
        $this->assertSame(4, $DB->count_records(ai_client::LOG_TABLE));
        $row = $DB->get_record(ai_client::LOG_TABLE, ['id' => $old]);
        $this->assertSame(ai_client::CALL_RANKING, $row->calltype);
        $this->assertEquals(0, $row->success);
        $this->assertEquals(1234, $row->duration);
        $this->assertEquals(56, $row->tokens);
        $this->assertEquals(self::NOW - 30 * DAYSECS - 60, $row->timecreated);
        $this->assertEquals(1, $DB->get_field(ai_client::LOG_TABLE, 'success', ['id' => $worked]));

        // A second run finds nothing to clear.
        $this->assertSame(0, cleanup::clear_error_texts());
    }

    /**
     * The retention period keeps deciding when the whole row is deleted.
     */
    public function test_retention_still_deletes_the_rows(): void {
        global $DB;
        $this->resetAfterTest();
        $this->mock_clock_with_frozen(self::NOW);
        set_config('retentiondays', 365, 'block_aicourserecommender');
        $user = $this->getDataGenerator()->create_user();
        $old = $this->add_request((int) $user->id, 31, 'Provider error');
        $veryold = $this->add_request((int) $user->id, 400, 'Provider error');

        $this->run_task();

        $this->assertFalse($DB->record_exists(ai_client::LOG_TABLE, ['id' => $veryold]));
        $this->assertSame('', $DB->get_field(ai_client::LOG_TABLE, 'error', ['id' => $old]));
    }

    /**
     * The report and the data export say that the request failed and that the text is no longer kept, instead of
     * showing a failure with no cause or a kind of failure that is not known any more.
     */
    public function test_report_and_export_tell_that_the_text_was_cleared(): void {
        global $DB;
        $this->resetAfterTest();
        $this->mock_clock_with_frozen(self::NOW);
        $component = 'block_aicourserecommender';
        $user = $this->getDataGenerator()->create_user();
        $old = $this->add_request((int) $user->id, 31, 'User rate limit exceeded');
        $recent = $this->add_request((int) $user->id, 1, 'User rate limit exceeded');
        $worked = $this->add_request((int) $user->id, 60, '');
        cleanup::clear_error_texts();

        $table = new ailog_table(0, self::NOW, new \moodle_url('/blocks/aicourserecommender/report.php'), false);
        $cleared = get_string('report_errorcleared', $component, 30);
        $this->assertSame($cleared, $table->col_error($DB->get_record(ai_client::LOG_TABLE, ['id' => $old])));
        $this->assertSame(
            'User rate limit exceeded',
            $table->col_error($DB->get_record(ai_client::LOG_TABLE, ['id' => $recent]))
        );
        $this->assertSame('', $table->col_error($DB->get_record(ai_client::LOG_TABLE, ['id' => $worked])));

        $context = \context_user::instance($user->id);
        provider::export_user_data(new approved_contextlist($user, $component, [$context->id]));
        $calls = writer::with_context($context)
            ->get_data([get_string('pluginname', $component), get_string('privacy:ailog', $component)])->calls;
        $types = array_column($calls, 'errortype');
        sort($types);
        $expected = ['', get_string('privacy:errortype_cleared', $component),
            get_string('privacy:errortype_ratelimit', $component)];
        sort($expected);
        $this->assertSame($expected, $types);
    }
}
