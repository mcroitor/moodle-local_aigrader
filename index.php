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
 * Audit log viewer and exporter for local_essay_ai_grader.
 *
 * @package    local_essay_ai_grader
 * @copyright  2026 Mihail Croitor <mcroitor@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

require_login();

$context = context_system::instance();
require_capability('local/essay_ai_grader:viewlogs', $context);

$download = optional_param('download', '', PARAM_ALPHA);
$status = optional_param('status', '', PARAM_ALPHANUMEXT);
$actiontype = optional_param('actiontype', '', PARAM_ALPHANUMEXT);
$datefromraw = optional_param('datefrom', '', PARAM_TEXT);
$datetoraw = optional_param('dateto', '', PARAM_TEXT);
$perpage = max(10, min(200, optional_param('perpage', 25, PARAM_INT)));

$datefrom = 0;
if ($datefromraw !== '') {
    if (ctype_digit($datefromraw)) {
        $datefrom = (int) $datefromraw;
    } else {
        $parsed = strtotime($datefromraw . ' 00:00:00');
        if ($parsed !== false) {
            $datefrom = $parsed;
        }
    }
}

$dateto = 0;
if ($datetoraw !== '') {
    if (ctype_digit($datetoraw)) {
        $dateto = (int) $datetoraw;
    } else {
        $parsed = strtotime($datetoraw . ' 23:59:59');
        if ($parsed !== false) {
            $dateto = $parsed;
        }
    }
}

$urlparams = [];
if ($status !== '') {
    $urlparams['status'] = $status;
}
if ($actiontype !== '') {
    $urlparams['actiontype'] = $actiontype;
}
if ($datefromraw !== '') {
    $urlparams['datefrom'] = $datefromraw;
}
if ($datetoraw !== '') {
    $urlparams['dateto'] = $datetoraw;
}

$baseurl = new moodle_url('/local/essay_ai_grader/index.php', $urlparams);

$PAGE->set_url($baseurl);
$PAGE->set_context($context);
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('logs_page_title', 'local_essay_ai_grader'));
$PAGE->set_heading(get_string('logs_page_title', 'local_essay_ai_grader'));

$filters = [
    'status' => $status,
    'actiontype' => $actiontype,
    'datefrom' => $datefrom,
    'dateto' => $dateto,
];

$table = new \local_essay_ai_grader\output\logs_table('local_essay_ai_grader_logs', $filters);
$table->define_baseurl($baseurl);
$table->is_downloading(
    $download,
    'essay_ai_grader_logs_' . date('Ymd_His'),
    get_string('logs_page_title', 'local_essay_ai_grader')
);

if (!$table->is_downloading()) {
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('logs_page_title', 'local_essay_ai_grader'));

    $formurl = new moodle_url('/local/essay_ai_grader/index.php');
    $statusoptions = [
        '' => get_string('logs_filter_all', 'local_essay_ai_grader'),
        'success' => get_string('logs_status_success', 'local_essay_ai_grader'),
        'error' => get_string('logs_status_error', 'local_essay_ai_grader'),
    ];
    $actionoptions = [
        '' => get_string('logs_filter_all', 'local_essay_ai_grader'),
        'grade_essay' => get_string('logs_action_grade_essay', 'local_essay_ai_grader'),
        'suggest_rubric' => get_string('logs_action_suggest_rubric', 'local_essay_ai_grader'),
        'bulk_grade' => get_string('logs_action_bulk_grade', 'local_essay_ai_grader'),
    ];

    echo html_writer::start_tag('form', [
        'method' => 'get',
        'action' => $formurl->out_omit_querystring(),
        'class' => 'row g-3 align-items-end mb-4',
    ]);

    echo html_writer::start_div('col-md-2');
    echo html_writer::label(get_string('logs_filter_status', 'local_essay_ai_grader'), 'id_filter_status', false, [
        'class' => 'form-label',
    ]);
    echo html_writer::select($statusoptions, 'status', $status, false, [
        'id' => 'id_filter_status',
        'class' => 'form-select',
    ]);
    echo html_writer::end_div();

    echo html_writer::start_div('col-md-3');
    echo html_writer::label(get_string('logs_filter_actiontype', 'local_essay_ai_grader'), 'id_filter_actiontype', false, [
        'class' => 'form-label',
    ]);
    echo html_writer::select($actionoptions, 'actiontype', $actiontype, false, [
        'id' => 'id_filter_actiontype',
        'class' => 'form-select',
    ]);
    echo html_writer::end_div();

    echo html_writer::start_div('col-md-2');
    echo html_writer::label(get_string('logs_filter_datefrom', 'local_essay_ai_grader'), 'id_filter_datefrom', false, [
        'class' => 'form-label',
    ]);
    echo html_writer::empty_tag('input', [
        'type' => 'date',
        'name' => 'datefrom',
        'id' => 'id_filter_datefrom',
        'value' => $datefromraw,
        'class' => 'form-control',
    ]);
    echo html_writer::end_div();

    echo html_writer::start_div('col-md-2');
    echo html_writer::label(get_string('logs_filter_dateto', 'local_essay_ai_grader'), 'id_filter_dateto', false, [
        'class' => 'form-label',
    ]);
    echo html_writer::empty_tag('input', [
        'type' => 'date',
        'name' => 'dateto',
        'id' => 'id_filter_dateto',
        'value' => $datetoraw,
        'class' => 'form-control',
    ]);
    echo html_writer::end_div();

    echo html_writer::start_div('col-md-3 d-flex gap-2');
    echo html_writer::empty_tag('input', [
        'type' => 'submit',
        'value' => get_string('logs_filter_submit', 'local_essay_ai_grader'),
        'class' => 'btn btn-primary',
    ]);
    echo html_writer::link($formurl, get_string('logs_filter_reset', 'local_essay_ai_grader'), [
        'class' => 'btn btn-outline-secondary',
    ]);
    echo html_writer::end_div();

    echo html_writer::end_tag('form');

    $table->out($perpage, true);
    echo $OUTPUT->footer();
} else {
    $table->out($perpage, true);
}
