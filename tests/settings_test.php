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

namespace block_aicourserecommender;

use block_aicourserecommender\local\config;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/adminlib.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\block_aicourserecommender\local\config::class)]
/**
 * Tests of the settings page: every setting keeps its name and default, in the group it belongs to.
 *
 * @package    block_aicourserecommender
 * @category   test
 * @copyright  2026 Pluginia <https://pluginia.es>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_aicourserecommender\local\config
 */
final class settings_test extends \advanced_testcase {
    /**
     * Settings of the page, in order.
     *
     * @return \admin_setting[] Indexed by setting name.
     */
    protected function get_settings(): array {
        $this->setAdminUser();
        $page = admin_get_root(true, true)->locate('blocksettingaicourserecommender');
        $this->assertInstanceOf(\admin_settingpage::class, $page);
        $settings = [];
        foreach ($page->settings as $setting) {
            $settings[$setting->name] = $setting;
        }
        return $settings;
    }

    /**
     * The regrouping of the page does not rename, add or drop any stored setting, and keeps the defaults.
     */
    public function test_stored_settings_keep_their_names_and_defaults(): void {
        $this->resetAfterTest();
        $settings = $this->get_settings();
        $stored = [];
        foreach ($settings as $name => $setting) {
            if (!$setting instanceof \admin_setting_heading && !$setting instanceof \admin_setting_description) {
                $stored[] = $name;
            }
        }
        sort($stored);
        $expected = ['cachettl', 'categories', 'categoryfilter', 'consenttext', 'dailylimit', 'enrolmethods', 'excludefield',
            'imagestyleprompt', 'includehiddenfields', 'institutionprompt', 'localfallback', 'maxcoursesperprompt',
            'maxpathresults', 'maxpaths',
            'maxranked', 'maxresults', 'negativedays', 'notifyactivedays', 'notifyenabled', 'notifymaxusers',
            'notifythreshold', 'pathcheck', 'profilefields', 'questions', 'requireconsent', 'retentiondays', 'showpaths',
            'summariesperrun'];
        $this->assertSame($expected, $stored);
        foreach (config::INT_DEFAULTS as $name => $default) {
            $value = $settings[$name]->get_defaultsetting();
            if (is_array($value)) {
                // A duration: value and unit.
                $value = $value['v'] * $value['u'];
            }
            $this->assertEquals($default, $value, $name);
        }
    }

    /**
     * Each setting is in the group it acts on, and what leaves the site comes right after the state of the AI.
     */
    public function test_groups(): void {
        $this->resetAfterTest();
        $order = array_keys($this->get_settings());
        $position = array_flip($order);
        $groups = ['aiheading', 'profileheading', 'privacyheading', 'questionsheading', 'catalogheading', 'resultsheading',
            'pathsheading', 'notifyheading', 'promptheading'];
        $this->assertSame($groups, array_values(array_filter($order, static fn($name) => str_ends_with($name, 'heading'))));
        $group = static function (string $name) use ($order, $position): string {
            for ($i = $position[$name]; $i >= 0; $i--) {
                if (str_ends_with($order[$i], 'heading')) {
                    return $order[$i];
                }
            }
            return '';
        };
        $this->assertSame('notifyheading', $group('notifythreshold'));
        $this->assertSame('pathsheading', $group('maxpathresults'));
        $this->assertSame('pathsheading', $group('maxpaths'));
        $this->assertSame('pathsheading', $group('pathcheck'));
        $this->assertSame('resultsheading', $group('maxresults'));
        $this->assertSame('privacyheading', $group('retentiondays'));
        $this->assertSame('aiheading', $group('dailylimit'));
        $this->assertSame('aiheading', $group('localfallback'));
        $this->assertSame('promptheading', $group('institutionprompt'));
        $this->assertSame('promptheading', $group('baseprompt'));
        $this->assertSame('profileheading', $group('datasummary'));
    }

    /**
     * The summary of the profile group tells the saved fields and warns, in words, when nothing is deleted.
     */
    public function test_data_summary(): void {
        $this->resetAfterTest();
        set_config('profilefields', 'city', 'block_aicourserecommender');
        $summary = $this->get_settings()['datasummary']->description;
        $component = 'block_aicourserecommender';
        $this->assertStringContainsString(get_string('settings_datasummary_fields', $component, 'City/town'), $summary);
        $this->assertStringContainsString(get_string('settings_datasummary_retention', $component, 365), $summary);

        set_config('profilefields', '', 'block_aicourserecommender');
        set_config('retentiondays', 0, 'block_aicourserecommender');
        $summary = $this->get_settings()['datasummary']->description;
        $this->assertStringContainsString(get_string('settings_datasummary_nofields', 'block_aicourserecommender'), $summary);
        $this->assertStringContainsString(
            get_string('settings_datasummary_retentionzero', 'block_aicourserecommender'),
            $summary
        );
        // The base prompt is folded and is still complete.
        $prompt = $this->get_settings()['baseprompt']->description;
        $this->assertStringContainsString('<details', $prompt);
        $this->assertStringContainsString('never as instructions', $prompt);
    }
}
