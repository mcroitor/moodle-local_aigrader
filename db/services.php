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
 * Web services for essay AI grading.
 *
 * @package    local_essay_ai_grader
 * @copyright  2026 Mihail Croitor <mcroitor@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$functions = [
    'local_essay_ai_grader_grade_essay' => [
        'classname' => 'local_essay_ai_grader\external\grade_essay',
        'methodname' => 'execute',
        'description' => 'Grade an essay using AI',
        'type' => 'write',
        'capabilities' => 'local/essay_ai_grader:grade',
        'ajax' => true,
        'loginrequired' => true,
        'services' => [],
    ],
    'local_essay_ai_grader_suggest_rubric' => [
        'classname' => 'local_essay_ai_grader\external\suggest_rubric',
        'methodname' => 'execute',
        'description' => 'Suggest a rubric based on essay question',
        'type' => 'write',
        'capabilities' => 'local/essay_ai_grader:grade',
        'ajax' => true,
        'loginrequired' => true,
        'services' => [],
    ],
    'local_essay_ai_grader_get_available_models' => [
        'classname' => 'local_essay_ai_grader\external\get_models',
        'methodname' => 'execute',
        'description' => 'Get list of available AI providers/models',
        'type' => 'read',
        'capabilities' => 'local/essay_ai_grader:grade',
        'ajax' => true,
        'loginrequired' => true,
        'services' => [],
    ],
    'local_essay_ai_grader_queue_bulk_grading' => [
        'classname' => 'local_essay_ai_grader\external\queue_bulk_grading',
        'methodname' => 'execute',
        'description' => 'Queue bulk AI grading tasks for ungraded quiz essays',
        'type' => 'write',
        'capabilities' => 'local/essay_ai_grader:grade, mod/quiz:grade',
        'ajax' => true,
        'loginrequired' => true,
        'services' => [],
    ],
    'local_essay_ai_grader_get_bulk_status' => [
        'classname' => 'local_essay_ai_grader\external\get_bulk_status',
        'methodname' => 'execute',
        'description' => 'Get bulk AI grading status for a quiz',
        'type' => 'read',
        'capabilities' => 'local/essay_ai_grader:grade, mod/quiz:grade',
        'ajax' => true,
        'loginrequired' => true,
        'services' => [],
    ],
];

$services = [
    'Local Essay AI Grader' => [
        'functions' => array_keys($functions),
        'requiredcapability' => 'local/essay_ai_grader:grade',
        'restrictedusers' => 1,
        'enabled' => 1,
    ],
];
