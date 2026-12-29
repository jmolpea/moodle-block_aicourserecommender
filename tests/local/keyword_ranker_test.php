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

#[\PHPUnit\Framework\Attributes\CoversClass(\block_aicourserecommender\local\keyword_ranker::class)]
/**
 * Tests of the word match used for the list without AI.
 *
 * @package    block_aicourserecommender
 * @category   test
 * @copyright  2026 Pluginia <https://pluginia.es>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_aicourserecommender\local\keyword_ranker
 */
final class keyword_ranker_test extends \advanced_testcase {
    /**
     * Words are compared without case, accents or a final "s"; short and very common words do not count.
     */
    public function test_words(): void {
        $words = keyword_ranker::get_words('<p>Quiero la GESTIÓN de equipos, y más gestion con SQL en el curso.</p>');
        $this->assertSame(['gestion' => 'GESTIÓN', 'equipo' => 'equipos', 'sql' => 'SQL'], $words);
        // Only a final "s" is ignored: other plurals and endings are different words.
        $this->assertSame(['gestione'], array_keys(keyword_ranker::get_words('gestiones')));
        $this->assertSame(
            array_keys(keyword_ranker::get_words('gestión equipo')),
            array_keys(keyword_ranker::get_words('Gestion EQUIPOS'))
        );
        $this->assertSame([], keyword_ranker::get_words('I want the course for you and me, 3 hours per week'));
        $this->assertSame([], keyword_ranker::get_words('Quero um curso para as minhas horas, não mais'));
        // Other scripts are kept as they are.
        $this->assertSame(['управление' => 'Управление'], keyword_ranker::get_words('Управление'));
    }

    /**
     * Courses are ordered by the number of different shared words, wherever they are, and the newest wins a tie.
     */
    public function test_rank(): void {
        global $DB;
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $category = $generator->create_category(['name' => 'Health management']);
        $bytitle = $generator->create_course(['fullname' => 'Team leadership', 'summary' => 'Nothing else.']);
        $bycategory = $generator->create_course(['fullname' => 'First aid', 'category' => $category->id]);
        $bytag = $generator->create_course(['fullname' => 'Meetings', 'tags' => ['leadership']]);
        $bysummary = $generator->create_course(['fullname' => 'Module 7',
            'summary' => '<p>Leadership of a <b>team</b> in health services, with team management.</p>']);
        $none = $generator->create_course(['fullname' => 'Spreadsheets']);
        $DB->insert_record('block_aicourserecommender_coursesum', ['courseid' => $none->id,
            'summary' => 'A practical course about budgets.', 'datahash' => sha1('x'), 'timemodified' => time()]);
        $ids = [(int) $bytitle->id, (int) $bycategory->id, (int) $bytag->id, (int) $bysummary->id, (int) $none->id];
        $answers = ['I lead a team', 'Leadership, health and management'];

        $ranked = keyword_ranker::rank($ids, $answers, 10);

        $this->assertSame(
            [(int) $bysummary->id, (int) $bycategory->id, (int) $bytitle->id, (int) $bytag->id],
            array_keys($ranked)
        );
        $this->assertSame(['team', 'Leadership', 'health', 'management'], $ranked[(int) $bysummary->id]);
        $this->assertSame(['health', 'management'], $ranked[(int) $bycategory->id]);
        $this->assertSame(['Leadership'], $ranked[(int) $bytag->id]);
        $this->assertArrayNotHasKey((int) $none->id, $ranked);

        // The AI summary of a course counts too, and the list is cut to the maximum.
        $this->assertSame([(int) $none->id], array_keys(keyword_ranker::rank($ids, ['Budgets'], 10)));
        $this->assertSame([(int) $bysummary->id, (int) $bycategory->id], array_keys(keyword_ranker::rank($ids, $answers, 2)));
        $this->assertSame([], keyword_ranker::rank($ids, ['the and for'], 10));
        $this->assertSame([], keyword_ranker::rank([], $answers, 10));
    }
}
