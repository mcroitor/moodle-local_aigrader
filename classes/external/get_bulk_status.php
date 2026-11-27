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
 * Web service to get bulk AI grading status for a quiz.
 *
 * @package    local_essay_ai_grader
 * @copyright  2026 Mihail Croitor <mcroitor@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_essay_ai_grader\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use local_essay_ai_grader\bulk_grader;

class get_bulk_status extends external_api {

    /**
     * Returns description of parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'quizid' => new external_value(PARAM_INT, 'Quiz ID'),
            'contextid' => new external_value(PARAM_INT, 'Quiz module or course context ID'),
        ]);
    }

    /**
     * Returns description of return values.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'total' => new external_value(PARAM_INT, 'Total essay attempts'),
            'queued' => new external_value(PARAM_INT, 'Queued for AI grading'),
            'ai_drafted' => new external_value(PARAM_INT, 'AI draft generated'),
            'teacher_finalized' => new external_value(PARAM_INT, 'Finalized by teacher'),
            'failed' => new external_value(PARAM_INT, 'Failed AI grading'),
            'awaiting_review' => new external_value(PARAM_INT, 'Awaiting review'),
            'completed' => new external_value(PARAM_INT, 'Completed AI processing'),
        ]);
    }

    /**
     * Get bulk AI grading status counts for a quiz.
     *
     * @param int $quizid Quiz ID.
     * @param int $contextid Context ID.
     * @return array
     */
    public static function execute(int $quizid, int $contextid): array {
        global $DB;

        $params = self::validate_parameters(self::execute_parameters(), [
            'quizid' => $quizid,
            'contextid' => $contextid,
        ]);

        $context = \context::instance_by_id($params['contextid']);
        self::validate_context($context);
        require_capability('local/essay_ai_grader:grade', $context);
        require_capability('mod/quiz:grade', $context);

        if ($context->contextlevel === CONTEXT_MODULE) {
            $cm = get_coursemodule_from_id('quiz', $context->instanceid, 0, false, MUST_EXIST);
            if ((int)$cm->instance !== $params['quizid']) {
                throw new \invalid_parameter_exception('Quiz ID does not match module context.');
            }
        } else if ($context->contextlevel === CONTEXT_COURSE) {
            if (!$DB->record_exists('quiz', ['id' => $params['quizid'], 'course' => $context->instanceid])) {
                throw new \invalid_parameter_exception('Quiz ID does not belong to course context.');
            }
        }

        return bulk_grader::get_quiz_bulk_status($params['quizid']);
    }
}
