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

namespace block_aicourserecommender;

use block_aicourserecommender\local\ranking_manager;

#[\PHPUnit\Framework\Attributes\CoversFunction('xmldb_block_aicourserecommender_upgrade')]
/**
 * Tests of the upgrade steps.
 *
 * @package    block_aicourserecommender
 * @category   test
 * @copyright  2026 Pluginia <https://pluginia.es>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     ::xmldb_block_aicourserecommender_upgrade
 */
final class upgrade_test extends \advanced_testcase {
    /**
     * The step of 2026122900 adds the source of the stored lists and marks every list stored before as made by the
     * AI, with the same definition a new installation gets from install.xml.
     */
    public function test_upgrade_adds_the_source_of_the_stored_lists(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/upgradelib.php');
        require_once($CFG->dirroot . '/blocks/aicourserecommender/db/upgrade.php');
        // Changes of structure cannot be undone with a transaction in every database.
        $this->preventResetByRollback();
        $this->resetAfterTest();
        $component = 'block_aicourserecommender';
        $dbman = $DB->get_manager();
        $table = new \xmldb_table(ranking_manager::TABLE);
        $field = new \xmldb_field('source');
        $version = \core_plugin_manager::instance()->get_plugin_info($component)->versiondisk;
        // A run that was stopped half way may have left the test database without the column: start from install.xml.
        $this->restore_source_field();
        $new = $DB->get_columns(ranking_manager::TABLE, false)['source'];

        try {
            // A site on the previous version: no such column, and a learner with a stored ranking.
            $dbman->drop_field($table, $field);
            $this->assertFalse($dbman->field_exists($table, $field));
            $user = $this->getDataGenerator()->create_user();
            $DB->insert_record(ranking_manager::TABLE, ['userid' => $user->id, 'hash' => sha1('a'),
                'userhash' => sha1('b'), 'lang' => 'en', 'courses' => '[{"id":5,"score":80,"reason":"R"}]',
                'paths' => '[]', 'candidates' => '{}', 'pathcandidates' => '{}', 'timecreated' => 1,
                'timemodified' => 1, 'timeexpires' => 2]);
            set_config('version', 2026122800, $component);

            $this->assertTrue(xmldb_block_aicourserecommender_upgrade(2026122800));

            $this->assertTrue($dbman->field_exists($table, $field));
            $stored = ranking_manager::get_stored((int) $user->id);
            $this->assertSame(ranking_manager::SOURCE_AI, $stored->source);
            $this->assertFalse(ranking_manager::is_local($stored));
            $this->assertSame('[{"id":5,"score":80,"reason":"R"}]', $stored->courses);
            $this->assertEquals(2026122900, get_config($component, 'version'));
            $upgraded = $DB->get_columns(ranking_manager::TABLE, false)['source'];
            foreach (['meta_type', 'max_length', 'not_null', 'has_default', 'default_value'] as $property) {
                $this->assertSame($new->$property, $upgraded->$property, $property);
            }
            $this->assertSame('ai', $upgraded->default_value);

            // Running it again changes nothing.
            $this->assertTrue(xmldb_block_aicourserecommender_upgrade(2026122900));
            $this->assertSame(
                ranking_manager::SOURCE_AI,
                $DB->get_field(ranking_manager::TABLE, 'source', ['userid' => $user->id])
            );
        } finally {
            // Whatever happens, the other tests get the structure and the version of a new installation.
            $this->restore_source_field();
            set_config('version', $version, $component);
        }
    }

    /**
     * Adds the column back with the definition of install.xml when the table does not have it.
     */
    protected function restore_source_field(): void {
        global $CFG, $DB;
        $dbman = $DB->get_manager();
        $table = new \xmldb_table(ranking_manager::TABLE);
        if ($dbman->field_exists($table, new \xmldb_field('source'))) {
            return;
        }
        $file = new \xmldb_file($CFG->dirroot . '/blocks/aicourserecommender/db/install.xml');
        $file->loadXMLStructure();
        $dbman->add_field($table, $file->getStructure()->getTable(ranking_manager::TABLE)->getField('source'));
    }
}
