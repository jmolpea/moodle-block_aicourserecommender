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

namespace block_aicourserecommender\output;

use block_aicourserecommender\tests\fake_ai_client;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/blocks/aicourserecommender/tests/fixtures/fake_ai_client.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\block_aicourserecommender\output\main::class)]
/**
 * Tests of the block content shown to the learner.
 *
 * @package    block_aicourserecommender
 * @category   test
 * @copyright  2026 Pluginia <https://pluginia.es>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_aicourserecommender\output\main
 */
final class main_test extends \advanced_testcase {
    /**
     * Renders the block for a user.
     *
     * @param \stdClass $user User.
     * @return array [template data, html]
     */
    protected function render_block(\stdClass $user): array {
        global $PAGE;
        $PAGE->set_url('/my/index.php');
        $PAGE->set_context(\context_system::instance());
        $renderer = $PAGE->get_renderer('block_aicourserecommender');
        $main = new main((int) $user->id, new fake_ai_client());
        return [$main->export_for_template($renderer), $renderer->render($main)];
    }

    /**
     * Before the first answer the learner is told which data is sent: the names of the fields, never their values.
     */
    public function test_data_used_is_listed_before_the_first_answer(): void {
        global $CFG;
        require_once($CFG->dirroot . '/user/profile/lib.php');
        $this->resetAfterTest();
        $this->getDataGenerator()->create_custom_profile_field(['shortname' => 'jobarea', 'name' => 'Job area',
            'datatype' => 'text']);
        $this->getDataGenerator()->create_custom_profile_field(['shortname' => 'union', 'name' => 'Trade union',
            'datatype' => 'text']);
        set_config('profilefields', 'city,country', 'block_aicourserecommender');
        set_config('customprofilefields', 'jobarea', 'block_aicourserecommender');
        $user = $this->getDataGenerator()->create_user(['city' => 'Zaragozatown', 'institution' => 'Acme School']);
        profile_save_custom_fields($user->id, ['jobarea' => 'Paediatric nursing', 'union' => 'Secret union']);
        $this->setUser($user);

        [$data, $html] = $this->render_block($user);
        $lines = implode("\n", $data['datause']);
        $this->assertStringContainsString('City/town, Country, Job area', $lines);
        $this->assertStringNotContainsString('Institution', $lines);
        $this->assertStringNotContainsString('Trade union', $lines);
        $this->assertStringContainsString(get_string('datause_answers', 'block_aicourserecommender'), $lines);
        $this->assertStringContainsString(get_string('datause_ratings', 'block_aicourserecommender'), $lines);
        foreach (['Zaragozatown', 'Paediatric nursing', 'Secret union', 'Acme School'] as $value) {
            $this->assertStringNotContainsString($value, $html, 'No profile value is printed.');
        }

        // The note comes before the first question and the first answer field is described by it.
        $note = strpos($html, get_string('datanote', 'block_aicourserecommender'));
        $this->assertNotFalse($note);
        $this->assertLessThan(strpos($html, '<textarea'), $note);
        $this->assertMatchesRegularExpression('/<textarea[^>]+name="q1"[^>]+aria-describedby="[^"]*-datanote /', $html);
        $this->assertSame(1, preg_match_all('/aria-describedby="[^"]*-datanote /', $html));
        $this->assertSame(2, substr_count($html, 'data-action="show-conditions"'));
    }

    /**
     * With no profile field enabled the list says so by leaving the profile line out.
     */
    public function test_data_used_without_profile_fields(): void {
        $this->resetAfterTest();
        set_config('profilefields', '', 'block_aicourserecommender');
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        [$data] = $this->render_block($user);
        $this->assertCount(3, $data['datause']);
        $this->assertSame(get_string('datause_language', 'block_aicourserecommender'), $data['datause'][0]);
    }

    /**
     * The error state offers the catalogue, and the outcome regions can take the focus.
     */
    public function test_error_state_offers_the_catalogue(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        [, $html] = $this->render_block($user);
        $error = substr($html, strpos($html, 'data-region="error"'));
        $this->assertStringContainsString('data-action="retry"', $error);
        $this->assertStringContainsString('/course/index.php', $error);
        $this->assertStringContainsString('tabindex="-1" data-region="error-message"', $error);
        $this->assertStringNotContainsString('role="alert" data-region="error-message"', $html);
    }
}
