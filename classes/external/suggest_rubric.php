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
 * Web service for suggesting rubrics based on questions.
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
use local_essay_ai_grader\ai_providers\manager;
use local_essay_ai_grader\logger;
use local_essay_ai_grader\plugin;
use local_essay_ai_grader\prompt_builder;
use local_essay_ai_grader\quota_manager;

class suggest_rubric extends external_api {

    /**
     * Returns description of parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'contextid' => new external_value(PARAM_INT, 'Context ID'),
            'questiontext' => new external_value(PARAM_RAW, 'The essay question text'),
            'defaultmark' => new external_value(PARAM_FLOAT, 'Default maximum mark', VALUE_DEFAULT, 10.0),
        ]);
    }

    /**
     * Returns description of return values.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'success' => new external_value(PARAM_BOOL, 'Whether rubric suggestion succeeded'),
            'rubric' => new external_value(PARAM_RAW, 'Suggested rubric HTML'),
            'error' => new external_value(PARAM_TEXT, 'Error message if failed', VALUE_OPTIONAL),
        ]);
    }

    /**
     * Suggest a grading rubric based on the essay question.
     *
     * @param int $contextid Context ID.
     * @param string $questiontext Essay question text.
     * @param float $defaultmark Maximum score for the question.
     * @return array
     */
    public static function execute(int $contextid, string $questiontext, float $defaultmark = 10.0): array {
        global $USER;

        $params = self::validate_parameters(self::execute_parameters(), [
            'contextid' => $contextid,
            'questiontext' => $questiontext,
            'defaultmark' => $defaultmark,
        ]);

        $context = \context::instance_by_id($params['contextid']);
        self::validate_context($context);
        require_capability('local/essay_ai_grader:grade', $context);

        quota_manager::check_and_throw((int)$USER->id);

        $maxscore = (float)$params['defaultmark'];
        $prompt = prompt_builder::build_rubric_prompt((string)$params['questiontext'], $maxscore);
        $sandbox = plugin::is_sandbox_mode();
        $starttime = microtime(true);

        try {
            $provider = manager::get_provider($context->id, (int)$USER->id);
            $response = $provider->generate($prompt, $context->id, (int)$USER->id);
            $durationms = (int)round((microtime(true) - $starttime) * 1000);

            $sanitizedrubric = clean_text(nl2br(s(trim($response)), false), FORMAT_HTML);

            logger::log([
                'userid' => (int)$USER->id,
                'contextid' => $context->id,
                'qubaid' => null,
                'slot' => null,
                'questionid' => null,
                'actiontype' => 'suggest_rubric',
                'prompt' => $prompt,
                'raw_response' => $response,
                'suggested_score' => null,
                'max_score' => $maxscore,
                'status' => 'success',
                'errormessage' => null,
                'duration_ms' => $durationms,
                'sandbox' => $sandbox ? 1 : 0,
            ]);

            return [
                'success' => true,
                'rubric' => $sanitizedrubric,
            ];
        } catch (\Throwable $e) {
            $durationms = (int)round((microtime(true) - $starttime) * 1000);

            logger::log([
                'userid' => (int)$USER->id,
                'contextid' => $context->id,
                'qubaid' => null,
                'slot' => null,
                'questionid' => null,
                'actiontype' => 'suggest_rubric',
                'prompt' => $prompt,
                'raw_response' => '',
                'suggested_score' => null,
                'max_score' => $maxscore,
                'status' => 'error',
                'errormessage' => $e->getMessage(),
                'duration_ms' => $durationms,
                'sandbox' => $sandbox ? 1 : 0,
            ]);

            return [
                'success' => false,
                'rubric' => '',
                'error' => clean_param($e->getMessage(), PARAM_TEXT),
            ];
        }
    }
}
