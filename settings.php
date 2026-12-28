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
 * Site settings of block_aicourserecommender.
 *
 * @package    block_aicourserecommender
 * @copyright  2026 Pluginia <https://pluginia.es>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use block_aicourserecommender\admin\setting_int_range;
use block_aicourserecommender\local\ai_client;
use block_aicourserecommender\local\config;
use block_aicourserecommender\local\prompt_builder;
use block_aicourserecommender\task\cleanup;

defined('MOODLE_INTERNAL') || die();

$component = 'block_aicourserecommender';
$ADMIN->add('blocksettings', new admin_category(
    'block_aicourserecommender_category',
    new lang_string('pluginname', $component),
    $block->is_enabled() === false
));

$settings = new admin_settingpage(
    $section,
    new lang_string('settings', $component),
    'moodle/site:config',
    $block->is_enabled() === false
);

if ($ADMIN->fulltree) {
    // Configuration manual.
    $settings->add(new admin_setting_description(
        'block_aicourserecommender/manuallink',
        new lang_string('manuallink', $component),
        html_writer::link(
            config::MANUAL_URL,
            get_string('manuallink_desc', $component),
            ['target' => '_blank', 'rel' => 'noopener']
        )
    ));

    // AI: state of the providers and usage limits.
    $settings->add(new admin_setting_heading(
        'block_aicourserecommender/aiheading',
        new lang_string('settings_ai', $component),
        ''
    ));

    $client = \core\di::get(ai_client::class);
    $providerurl = new moodle_url('/admin/settings.php', ['section' => 'aiprovider']);
    $status = html_writer::tag('p', get_string($client->is_text_available() ? 'aistatus_textyes' : 'aistatus_textno', $component));
    $status .= html_writer::tag('p', get_string(
        $client->is_image_available() ? 'aistatus_imageyes' : 'aistatus_imageno',
        $component
    ));
    $status .= html_writer::link($providerurl, get_string('aistatus_link', $component));
    $settings->add(new admin_setting_description(
        'block_aicourserecommender/aistatus',
        new lang_string('aistatus', $component),
        $status
    ));

    $settings->add(new admin_setting_configduration(
        'block_aicourserecommender/cachettl',
        new lang_string('cachettl', $component),
        new lang_string('cachettl_desc', $component),
        DAYSECS,
        HOURSECS
    ));

    $settings->add(new setting_int_range(
        'block_aicourserecommender/dailylimit',
        new lang_string('dailylimit', $component),
        new lang_string('dailylimit_desc', $component),
        5,
        1
    ));

    // Optional and off by default: what a learner without previous recommendations sees while the AI cannot answer.
    $settings->add(new admin_setting_configcheckbox(
        'block_aicourserecommender/localfallback',
        new lang_string('localfallback', $component),
        new lang_string('localfallback_desc', $component),
        0
    ));

    $settings->add(new setting_int_range(
        'block_aicourserecommender/maxcoursesperprompt',
        new lang_string('maxcoursesperprompt', $component),
        new lang_string('maxcoursesperprompt_desc', $component),
        120,
        1
    ));

    $settings->add(new setting_int_range(
        'block_aicourserecommender/summariesperrun',
        new lang_string('summariesperrun', $component),
        new lang_string('summariesperrun_desc', $component),
        50,
        0
    ));

    // Profile data and privacy go right after the state of the AI: they decide what leaves the site.
    $settings->add(new admin_setting_heading(
        'block_aicourserecommender/profileheading',
        new lang_string('settings_profile', $component),
        new lang_string('settings_profile_desc', $component)
    ));
    $customfields = [];
    foreach ($DB->get_records('user_info_field', null, 'sortorder', 'id, shortname, name') as $field) {
        $customfields[$field->shortname] = format_string($field->name, true, ['context' => context_system::instance()]);
    }
    // What the saved settings mean together: fields that leave the site and how long the records are kept.
    $sent = [];
    foreach (config::get_profile_fields() as $field) {
        $sent[] = get_string('profilefield_' . $field, $component);
    }
    foreach (config::get_custom_profile_fields() as $shortname) {
        if (isset($customfields[$shortname])) {
            $sent[] = $customfields[$shortname];
        }
    }
    $retention = config::get_int('retentiondays');
    $datasummary = html_writer::tag('p', $sent
        ? get_string('settings_datasummary_fields', $component, implode(', ', $sent))
        : get_string('settings_datasummary_nofields', $component));
    $datasummary .= html_writer::tag('p', $retention > 0
        ? get_string('settings_datasummary_retention', $component, max(cleanup::MIN_DAYS, $retention))
        : get_string('settings_datasummary_retentionzero', $component));
    $settings->add(new admin_setting_description(
        'block_aicourserecommender/datasummary',
        new lang_string('settings_datasummary', $component),
        $datasummary
    ));

    $standard = [];
    foreach (config::STANDARD_PROFILE_FIELDS as $field) {
        $standard[$field] = new lang_string('profilefield_' . $field, $component);
    }
    $settings->add(new admin_setting_configmulticheckbox(
        'block_aicourserecommender/profilefields',
        new lang_string('profilefields', $component),
        new lang_string('profilefields_desc', $component),
        array_fill_keys(array_keys($standard), 1),
        $standard
    ));

    if ($customfields) {
        $settings->add(new admin_setting_configmulticheckbox(
            'block_aicourserecommender/customprofilefields',
            new lang_string('customprofilefields', $component),
            new lang_string('customprofilefields_desc', $component),
            [],
            $customfields
        ));
    }

    // Privacy.
    $settings->add(new admin_setting_heading(
        'block_aicourserecommender/privacyheading',
        new lang_string('settings_privacy', $component),
        ''
    ));
    $settings->add(new admin_setting_configcheckbox(
        'block_aicourserecommender/requireconsent',
        new lang_string('requireconsent', $component),
        new lang_string('requireconsent_desc', $component),
        1
    ));
    $settings->add(new admin_setting_confightmleditor(
        'block_aicourserecommender/consenttext',
        new lang_string('consenttext', $component),
        new lang_string('consenttext_desc', $component, get_string('consenttextdefault', $component)),
        ''
    ));
    $settings->add(new setting_int_range(
        'block_aicourserecommender/retentiondays',
        new lang_string('retentiondays', $component),
        new lang_string('retentiondays_desc', $component),
        365,
        0
    ));

    // Questions.
    $settings->add(new admin_setting_heading(
        'block_aicourserecommender/questionsheading',
        new lang_string('settings_questions', $component),
        ''
    ));
    $settings->add(new \block_aicourserecommender\admin\setting_questions());

    // Catalogue.
    $settings->add(new admin_setting_heading(
        'block_aicourserecommender/catalogheading',
        new lang_string('settings_catalog', $component),
        ''
    ));
    $settings->add(new admin_setting_configcheckbox(
        'block_aicourserecommender/categoryfilter',
        new lang_string('categoryfilter', $component),
        new lang_string('categoryfilter_desc', $component),
        0
    ));
    $settings->add(new admin_setting_configmultiselect(
        'block_aicourserecommender/categories',
        new lang_string('categories', $component),
        new lang_string('categories_desc', $component),
        [],
        core_course_category::make_categories_list()
    ));
    $settings->hide_if('block_aicourserecommender/categories', 'block_aicourserecommender/categoryfilter');

    $enrolmethods = [];
    foreach (array_keys(core_component::get_plugin_list('enrol')) as $plugin) {
        if (
            in_array($plugin, ['manual', 'guest', 'meta', 'cohort', 'category', 'database', 'flatfile', 'imsenterprise',
                'ldap', 'lti', 'mnet'], true)
        ) {
            continue;
        }
        $enrolmethods[$plugin] = get_string('pluginname', 'enrol_' . $plugin);
    }
    $settings->add(new admin_setting_configmulticheckbox(
        'block_aicourserecommender/enrolmethods',
        new lang_string('enrolmethods', $component),
        new lang_string('enrolmethods_desc', $component),
        ['self' => 1],
        $enrolmethods
    ));

    $checkboxfields = [0 => get_string('none')];
    $sql = "SELECT f.id, f.name
              FROM {customfield_field} f
              JOIN {customfield_category} c ON c.id = f.categoryid
             WHERE c.component = :component AND c.area = :area AND f.type = :type
          ORDER BY c.sortorder, f.sortorder";
    foreach ($DB->get_records_sql($sql, ['component' => 'core_course', 'area' => 'course', 'type' => 'checkbox']) as $field) {
        $checkboxfields[$field->id] = format_string($field->name, true, ['context' => context_system::instance()]);
    }
    $settings->add(new admin_setting_configselect(
        'block_aicourserecommender/excludefield',
        new lang_string('excludefield', $component),
        new lang_string('excludefield_desc', $component),
        0,
        $checkboxfields
    ));

    $settings->add(new admin_setting_configcheckbox(
        'block_aicourserecommender/includehiddenfields',
        new lang_string('includehiddenfields', $component),
        new lang_string('includehiddenfields_desc', $component),
        0
    ));

    // Results.
    $settings->add(new admin_setting_heading(
        'block_aicourserecommender/resultsheading',
        new lang_string('settings_results', $component),
        ''
    ));
    // Default, minimum and maximum (null for no upper limit) of each setting.
    foreach (
        ['maxresults' => [4, 1, null], 'maxranked' => [24, 1, null], 'negativedays' => [90, 0, null]] as $name => $range
    ) {
        $settings->add(new setting_int_range(
            'block_aicourserecommender/' . $name,
            new lang_string($name, $component),
            new lang_string($name . '_desc', $component),
            $range[0],
            $range[1],
            $range[2]
        ));
    }

    // Learning paths.
    $settings->add(new admin_setting_heading(
        'block_aicourserecommender/pathsheading',
        new lang_string('settings_paths', $component),
        html_writer::link(
            new moodle_url('/blocks/aicourserecommender/managepaths.php'),
            get_string('managepaths', $component)
        )
    ));
    $settings->add(new admin_setting_configcheckbox(
        'block_aicourserecommender/showpaths',
        new lang_string('showpaths', $component),
        new lang_string('showpaths_desc', $component),
        1
    ));
    foreach (['maxpathresults' => 2, 'maxpaths' => 6] as $name => $default) {
        $settings->add(new setting_int_range(
            'block_aicourserecommender/' . $name,
            new lang_string($name, $component),
            new lang_string($name . '_desc', $component),
            $default,
            1
        ));
    }
    // Optional and off by default: a warning for whoever edits a path, never a block.
    $settings->add(new admin_setting_configcheckbox(
        'block_aicourserecommender/pathcheck',
        new lang_string('pathcheck', $component),
        new lang_string('pathcheck_desc', $component),
        0
    ));
    $settings->add(new admin_setting_configtextarea(
        'block_aicourserecommender/imagestyleprompt',
        new lang_string('imagestyleprompt', $component),
        new lang_string('imagestyleprompt_desc', $component, prompt_builder::DEFAULT_IMAGE_STYLE),
        '',
        PARAM_TEXT,
        60,
        4
    ));

    // Notifications.
    $settings->add(new admin_setting_heading(
        'block_aicourserecommender/notifyheading',
        new lang_string('settings_notifications', $component),
        ''
    ));
    $settings->add(new admin_setting_configcheckbox(
        'block_aicourserecommender/notifyenabled',
        new lang_string('notifyenabled', $component),
        new lang_string('notifyenabled_desc', $component),
        1
    ));
    $settings->add(new setting_int_range(
        'block_aicourserecommender/notifythreshold',
        new lang_string('notifythreshold', $component),
        new lang_string('notifythreshold_desc', $component),
        70,
        0,
        100
    ));
    $settings->add(new setting_int_range(
        'block_aicourserecommender/notifyactivedays',
        new lang_string('notifyactivedays', $component),
        new lang_string('notifyactivedays_desc', $component),
        90,
        1
    ));
    $settings->add(new setting_int_range(
        'block_aicourserecommender/notifymaxusers',
        new lang_string('notifymaxusers', $component),
        new lang_string('notifymaxusers_desc', $component),
        200,
        1
    ));

    // AI instructions: the fixed prompt, folded, and the institution prompt.
    $settings->add(new admin_setting_heading(
        'block_aicourserecommender/promptheading',
        new lang_string('settings_prompt', $component),
        ''
    ));

    $baseprompt = prompt_builder::BASE_PROMPT . "\n\n[INSTITUTION INSTRUCTIONS, LEARNER DATA, CANDIDATES]\n\n" .
        prompt_builder::OUTPUT_FORMAT;
    $settings->add(new admin_setting_description(
        'block_aicourserecommender/baseprompt',
        new lang_string('baseprompt', $component),
        get_string('baseprompt_desc', $component, prompt_builder::PROMPT_VERSION) .
        html_writer::tag(
            'details',
            html_writer::tag('summary', get_string('baseprompt_show', $component)) .
            html_writer::tag('pre', s($baseprompt), ['class' => 'border p-2 small', 'style' => 'white-space: pre-wrap;']),
            ['class' => 'aicr-baseprompt']
        )
    ));

    $settings->add(new admin_setting_configtextarea(
        'block_aicourserecommender/institutionprompt',
        new lang_string('institutionprompt', $component),
        new lang_string('institutionprompt_desc', $component),
        '',
        PARAM_RAW,
        60,
        6
    ));
}

$ADMIN->add('block_aicourserecommender_category', $settings);
$ADMIN->add('block_aicourserecommender_category', new admin_externalpage(
    'block_aicourserecommender_managepaths',
    new lang_string('managepaths', $component),
    new moodle_url('/blocks/aicourserecommender/managepaths.php'),
    'block/aicourserecommender:managepaths',
    $block->is_enabled() === false
));
$ADMIN->add('block_aicourserecommender_category', new admin_externalpage(
    'block_aicourserecommender_report',
    new lang_string('report', $component),
    new moodle_url('/blocks/aicourserecommender/report.php'),
    'block/aicourserecommender:viewreports',
    $block->is_enabled() === false
));

// The settings page is added to the tree above, inside the plugin category.
$settings = null;
