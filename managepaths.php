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

/**
 * Learning paths management.
 *
 * @package    block_aicourserecommender
 * @copyright  2026 Pluginia <https://pluginia.es>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use block_aicourserecommender\local\path_checker;
use block_aicourserecommender\local\path_manager;

require_once(__DIR__ . '/../../config.php');

$action = optional_param('action', '', PARAM_ALPHA);
$id = optional_param('id', 0, PARAM_INT);

require_login(null, false);
$context = context_system::instance();
require_capability('block/aicourserecommender:managepaths', $context);

$component = 'block_aicourserecommender';
$url = new moodle_url('/blocks/aicourserecommender/managepaths.php');
$title = get_string('managepaths', $component);

$PAGE->set_context($context);
$PAGE->set_url($url);
$PAGE->set_pagelayout('admin');
$PAGE->set_title($title);
$PAGE->set_heading(format_string($SITE->fullname, true, ['context' => $context]));
$PAGE->navbar->add($title, $url);

if ($action && $id) {
    $path = path_manager::get_path($id, MUST_EXIST);
    if ($action === 'delete') {
        if (optional_param('confirm', 0, PARAM_BOOL) && confirm_sesskey()) {
            path_manager::delete_path($id);
            redirect($url, get_string('pathdeleted', $component), null, \core\output\notification::NOTIFY_SUCCESS);
        }
        echo $OUTPUT->header();
        echo $OUTPUT->confirm(
            get_string('confirmdeletepath', $component, path_manager::format_name($path)),
            new moodle_url($url, ['action' => 'delete', 'id' => $id, 'confirm' => 1, 'sesskey' => sesskey()]),
            $url
        );
        echo $OUTPUT->footer();
        die();
    }
    require_sesskey();
    switch ($action) {
        case 'hide':
            path_manager::set_visible($id, false);
            break;
        case 'show':
            path_manager::set_visible($id, true);
            // Optional check: the path is published anyway; the editor is told what learners will find.
            if (path_checker::is_enabled()) {
                $warning = path_checker::get_warning(path_manager::get_path($id, MUST_EXIST), path_checker::check_path($id));
                if ($warning !== '') {
                    \core\notification::warning($warning);
                }
            }
            break;
        case 'up':
            path_manager::move($id, -1);
            break;
        case 'down':
            path_manager::move($id, 1);
            break;
    }
    redirect($url);
}

$paths = array_values(path_manager::get_paths());
$pathids = array_map(static fn($p) => (int) $p->id, $paths);
$courses = path_manager::get_courses_of_paths($pathids);
// Optional check, off by default: each path shows the courses in which learners cannot enrol from it.
$problems = path_checker::is_enabled() ? path_checker::check_paths($pathids) : [];
$rows = [];
foreach ($paths as $index => $path) {
    $actionurl = static fn(string $name): string =>
        (new moodle_url($url, ['action' => $name, 'id' => $path->id, 'sesskey' => sesskey()]))->out(false);
    $name = path_manager::format_name($path);
    // Each action link says what it does and to which path: a list of identical "Edit" links cannot be told apart.
    $plainname = html_entity_decode(strip_tags($name), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $rows[] = [
        'id' => (int) $path->id,
        'name' => $name,
        'editlabel' => get_string('editpath_a', $component, $plainname),
        'hidelabel' => get_string('hidepath_a', $component, $plainname),
        'showlabel' => get_string('showpath_a', $component, $plainname),
        'deletelabel' => get_string('deletepath_a', $component, $plainname),
        'uplabel' => get_string('moveup_a', $component, $plainname),
        'downlabel' => get_string('movedown_a', $component, $plainname),
        'visible' => (bool) $path->visible,
        'coursecount' => count($courses[$path->id] ?? []),
        'hasproblems' => !empty($problems[$path->id]),
        'problemsummary' => get_string('pathcheck_summary', $component, count($problems[$path->id] ?? [])),
        'problems' => array_column($problems[$path->id] ?? [], 'text'),
        'viewurl' => (new moodle_url('/blocks/aicourserecommender/path.php', ['id' => $path->id]))->out(false),
        'editurl' => (new moodle_url('/blocks/aicourserecommender/editpath.php', ['id' => $path->id]))->out(false),
        'hideurl' => $actionurl('hide'),
        'showurl' => $actionurl('show'),
        'deleteurl' => (new moodle_url($url, ['action' => 'delete', 'id' => $path->id]))->out(false),
        'upurl' => $index > 0 ? $actionurl('up') : '',
        'downurl' => $index < count($paths) - 1 ? $actionurl('down') : '',
    ];
}

echo $OUTPUT->header();
echo $OUTPUT->heading($title);
echo $OUTPUT->render_from_template('block_aicourserecommender/managepaths', [
    'paths' => $rows,
    'haspaths' => !empty($rows),
    'addurl' => (new moodle_url('/blocks/aicourserecommender/editpath.php'))->out(false),
    'reporturl' => (new moodle_url('/blocks/aicourserecommender/report.php'))->out(false),
    'canreport' => has_capability('block/aicourserecommender:viewreports', $context),
    'settingsurl' => (new moodle_url('/admin/settings.php', ['section' => 'blocksettingaicourserecommender']))->out(false),
    'cansettings' => has_capability('moodle/site:config', $context),
    'manualurl' => \block_aicourserecommender\local\config::MANUAL_URL,
]);
echo $OUTPUT->footer();
