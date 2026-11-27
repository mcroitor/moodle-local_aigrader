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

/**
 * Global plugin settings.
 *
 * AI providers (Ollama, OpenAI, Azure AI) are configured in
 * Site Administration > General > AI > AI providers.
 *
 * @package    local_essay_ai_grader
 * @copyright  2026 Mihail Croitor <mcroitor@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig) {
    $settings = new admin_settingpage(
        'local_essay_ai_grader',
        get_string('pluginname', 'local_essay_ai_grader'),
        'moodle/site:config'
    );

    $ADMIN->add('localplugins', $settings);

    $aiurl = new \moodle_url('/admin/settings.php', ['section' => 'aiprovider']);
    $settings->add(new admin_setting_description(
        'local_essay_ai_grader/ai_info',
        get_string('settings_ai_info', 'local_essay_ai_grader'),
        get_string('settings_ai_info_desc', 'local_essay_ai_grader', $aiurl->out())
    ));

    $settings->add(new admin_setting_configtextarea(
        'local_essay_ai_grader/default_rubric',
        get_string('settings_default_rubric', 'local_essay_ai_grader'),
        get_string('settings_default_rubric_desc', 'local_essay_ai_grader'),
        get_string('default_rubric_text', 'local_essay_ai_grader'),
        PARAM_TEXT
    ));

    $settings->add(new admin_setting_configtextarea(
        'local_essay_ai_grader/system_prompt_template',
        get_string('settings_system_prompt_template', 'local_essay_ai_grader'),
        get_string('settings_system_prompt_template_desc', 'local_essay_ai_grader'),
        get_string('default_prompt_template', 'local_essay_ai_grader'),
        PARAM_TEXT
    ));

    $settings->add(new admin_setting_configtextarea(
        'local_essay_ai_grader/rubric_prompt_template',
        get_string('settings_rubric_prompt_template', 'local_essay_ai_grader'),
        get_string('settings_rubric_prompt_template_desc', 'local_essay_ai_grader'),
        get_string('default_rubric_prompt_template', 'local_essay_ai_grader'),
        PARAM_TEXT
    ));

    $settings->add(new admin_setting_configcheckbox(
        'local_essay_ai_grader/enable_pii_stripping',
        get_string('settings_enable_pii_stripping', 'local_essay_ai_grader'),
        get_string('settings_enable_pii_stripping_desc', 'local_essay_ai_grader'),
        1
    ));

    $settings->add(new admin_setting_configcheckbox(
        'local_essay_ai_grader/sandbox_mode',
        get_string('settings_sandbox_mode', 'local_essay_ai_grader'),
        get_string('settings_sandbox_mode_desc', 'local_essay_ai_grader'),
        0
    ));

    $settings->add(new admin_setting_configtext(
        'local_essay_ai_grader/max_requests_per_hour',
        get_string('settings_max_requests_per_hour', 'local_essay_ai_grader'),
        get_string('settings_max_requests_per_hour_desc', 'local_essay_ai_grader'),
        '0',
        PARAM_INT
    ));
}

$ADMIN->add('localplugins', new admin_externalpage(
    'local_essay_ai_grader_logs',
    get_string('logs_page_title', 'local_essay_ai_grader'),
    new \moodle_url('/local/essay_ai_grader/index.php'),
    'local/essay_ai_grader:viewlogs'
));
