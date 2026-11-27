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
 * Web service to queue bulk AI grading for ungraded quiz essays.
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
use local_essay_ai_grader\quota_manager;

class queue_bulk_grading extends external_api {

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
            'queued' => new external_value(PARAM_INT, 'Number of newly queued essays'),
            'skipped' => new external_value(PARAM_INT, 'Number of already queued essays skipped'),
            'total_ungraded' => new external_value(PARAM_INT, 'Total ungraded essay attempts found'),
        ]);
    }

    /**
     * Queue bulk AI grading tasks for all ungraded essays in a quiz.
     *
     * @param int $quizid Quiz ID.
     * @param int $contextid Context ID.
     * @return array
     */
    public static function execute(int $quizid, int $contextid): array {
        global $DB, $USER;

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

        quota_manager::check_and_throw((int)$USER->id);

        return bulk_grader::queue_quiz_essays($params['quizid'], $context->id, (int)$USER->id);
    }
}
