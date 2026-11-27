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
 * Web service for grading essays with AI.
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
use local_essay_ai_grader\response_parser;

class grade_essay extends external_api {

    /**
     * Returns description of parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'qubaid' => new external_value(PARAM_INT, 'Question usage by activity ID'),
            'slot' => new external_value(PARAM_INT, 'Question attempt slot number'),
            'rubric' => new external_value(PARAM_RAW, 'Optional rubric override', VALUE_DEFAULT, null),
        ]);
    }

    /**
     * Returns description of return values.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'success' => new external_value(PARAM_BOOL, 'Whether AI feedback generation succeeded'),
            'feedback' => new external_value(PARAM_RAW, 'AI-generated feedback HTML'),
            'score' => new external_value(PARAM_TEXT, 'Suggested score (X/Y)'),
            'score_earned' => new external_value(PARAM_FLOAT, 'Suggested earned points'),
            'score_max' => new external_value(PARAM_FLOAT, 'Maximum points'),
            'status' => new external_value(PARAM_ALPHANUMEXT, 'AI review status'),
            'sandbox' => new external_value(PARAM_BOOL, 'Whether sandbox mode is enabled'),
            'error' => new external_value(PARAM_TEXT, 'Error message if failed', VALUE_OPTIONAL),
        ]);
    }

    /**
     * Generate AI feedback draft and non-binding score suggestion for a student essay attempt.
     *
     * @param int $qubaid Question usage by activity ID.
     * @param int $slot Slot number in the question usage.
     * @param string|null $rubric Optional rubric override.
     * @return array
     */
    public static function execute(int $qubaid, int $slot, ?string $rubric = null): array {
        global $CFG, $USER;

        require_once($CFG->dirroot . '/question/engine/lib.php');

        $params = self::validate_parameters(self::execute_parameters(), [
            'qubaid' => $qubaid,
            'slot' => $slot,
            'rubric' => $rubric,
        ]);

        $quba = \question_engine::load_questions_usage_by_activity($params['qubaid']);
        $qa = $quba->get_question_attempt($params['slot']);
        $question = $qa->get_question();
        $context = $quba->get_owning_context();

        self::validate_context($context);
        require_capability('local/essay_ai_grader:grade', $context);

        quota_manager::check_and_throw((int)$USER->id);

        $maxscore = (float)$qa->get_max_mark();
        if ($maxscore <= 0) {
            $maxscore = (float)($question->defaultmark ?? 10.0);
        }

        $answer = (string)$qa->get_last_qt_var('answer', '');
        if (trim($answer) === '') {
            $answer = (string)$qa->get_response_summary();
        }

        $rubrictext = prompt_builder::resolve_rubric($params['rubric'], $question->graderinfo ?? '');
        $questiontext = (string)($question->questiontext ?? '');
        $prompt = prompt_builder::build($questiontext, $rubrictext, $answer, $maxscore);

        $sandbox = plugin::is_sandbox_mode();
        $starttime = microtime(true);

        try {
            $provider = manager::get_provider($context->id, (int)$USER->id);
            $rawresponse = $provider->generate($prompt, $context->id, (int)$USER->id);
            $durationms = (int)round((microtime(true) - $starttime) * 1000);

            $parsed = response_parser::parse($rawresponse, $maxscore);

            $logid = logger::log([
                'userid' => (int)$USER->id,
                'contextid' => $context->id,
                'qubaid' => $params['qubaid'],
                'slot' => $params['slot'],
                'questionid' => (int)$question->id,
                'actiontype' => 'grade_essay',
                'prompt' => $prompt,
                'raw_response' => $rawresponse,
                'suggested_score' => (float)$parsed['score_earned'],
                'max_score' => (float)$parsed['score_max'],
                'status' => 'success',
                'errormessage' => null,
                'duration_ms' => $durationms,
                'sandbox' => $sandbox ? 1 : 0,
            ]);

            if (!$sandbox) {
                logger::upsert_status(
                    $params['qubaid'],
                    $params['slot'],
                    (int)$question->id,
                    'ai_drafted',
                    (float)$parsed['score_earned'],
                    (float)$parsed['score_max'],
                    $logid
                );
            }

            return [
                'success' => true,
                'feedback' => (string)$parsed['feedback'],
                'score' => clean_param((string)$parsed['score'], PARAM_TEXT),
                'score_earned' => (float)$parsed['score_earned'],
                'score_max' => (float)$parsed['score_max'],
                'status' => $sandbox ? 'sandbox' : 'ai_drafted',
                'sandbox' => $sandbox,
            ];
        } catch (\Throwable $e) {
            $durationms = (int)round((microtime(true) - $starttime) * 1000);

            logger::log([
                'userid' => (int)$USER->id,
                'contextid' => $context->id,
                'qubaid' => $params['qubaid'],
                'slot' => $params['slot'],
                'questionid' => (int)$question->id,
                'actiontype' => 'grade_essay',
                'prompt' => $prompt,
                'raw_response' => '',
                'suggested_score' => null,
                'max_score' => $maxscore,
                'status' => 'error',
                'errormessage' => $e->getMessage(),
                'duration_ms' => $durationms,
                'sandbox' => $sandbox ? 1 : 0,
            ]);

            if (!$sandbox) {
                logger::upsert_status(
                    $params['qubaid'],
                    $params['slot'],
                    (int)$question->id,
                    'failed',
                    null,
                    $maxscore,
                    null
                );
            }

            return [
                'success' => false,
                'feedback' => '',
                'score' => "0/{$maxscore}",
                'score_earned' => 0.0,
                'score_max' => $maxscore,
                'status' => 'failed',
                'sandbox' => $sandbox,
                'error' => clean_param($e->getMessage(), PARAM_TEXT),
            ];
        }
    }
}
