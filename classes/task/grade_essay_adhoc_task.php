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
 * Ad-hoc task for asynchronous AI draft generation on essay attempts.
 *
 * @package    local_essay_ai_grader
 * @copyright  2026 Mihail Croitor <mcroitor@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_essay_ai_grader\task;

defined('MOODLE_INTERNAL') || die();

use local_essay_ai_grader\ai_providers\manager;
use local_essay_ai_grader\logger;
use local_essay_ai_grader\plugin;
use local_essay_ai_grader\prompt_builder;
use local_essay_ai_grader\response_parser;

class grade_essay_adhoc_task extends \core\task\adhoc_task {

    /**
     * Execute background AI draft generation for one essay attempt slot.
     *
     * Never assigns a numerical mark automatically; saves only the draft feedback
     * comment and non-binding score hint while preserving the needsgrading state.
     *
     * @throws \Throwable Re-thrown to allow Moodle ad-hoc task retry with backoff.
     */
    public function execute(): void {
        global $CFG;

        require_once($CFG->dirroot . '/question/engine/lib.php');

        $data = $this->get_custom_data();
        $qubaid = (int)($data->qubaid ?? 0);
        $slot = (int)($data->slot ?? 0);
        $contextid = (int)($data->contextid ?? 0);
        $userid = (int)($data->userid ?? $this->get_userid() ?? 0);

        if ($qubaid <= 0 || $slot <= 0) {
            return;
        }

        $quba = \question_engine::load_questions_usage_by_activity($qubaid);
        $qa = $quba->get_question_attempt($slot);
        $question = $qa->get_question();

        if ($question->get_type_name() !== 'essay' || $qa->get_state() != \question_state::$needsgrading) {
            // Already graded by a teacher or no longer awaiting grading.
            return;
        }

        if ($contextid <= 0) {
            $contextid = $quba->get_owning_context()->id;
        }

        $maxscore = (float)$qa->get_max_mark();
        if ($maxscore <= 0) {
            $maxscore = (float)($question->defaultmark ?? 10.0);
        }

        $answer = (string)$qa->get_last_qt_var('answer', '');
        if (trim($answer) === '') {
            $answer = (string)$qa->get_response_summary();
        }

        $rubric = prompt_builder::resolve_rubric(null, $question->graderinfo ?? '');
        $questiontext = (string)($question->questiontext ?? '');
        $prompt = prompt_builder::build($questiontext, $rubric, $answer, $maxscore);

        $sandbox = plugin::is_sandbox_mode();
        $starttime = microtime(true);

        try {
            $provider = manager::get_provider($contextid, $userid);
            $rawresponse = $provider->generate($prompt, $contextid, $userid);
            $durationms = (int)round((microtime(true) - $starttime) * 1000);

            $parsed = response_parser::parse($rawresponse, $maxscore);

            $logid = logger::log([
                'userid' => $userid,
                'contextid' => $contextid,
                'qubaid' => $qubaid,
                'slot' => $slot,
                'questionid' => (int)$question->id,
                'actiontype' => 'bulk_grade',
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
                $footer = get_string('ai_draft_score_footer', 'local_essay_ai_grader', s($parsed['score']));
                $commenthtml = $parsed['feedback'] . '<hr><p><strong>' . $footer . '</strong></p>';

                // Save ONLY the draft comment (mark = null) so human-in-the-loop grading is preserved.
                $quba->manual_grade($slot, $commenthtml, null, FORMAT_HTML);
                \question_engine::save_questions_usage_by_activity($quba);

                logger::upsert_status(
                    $qubaid,
                    $slot,
                    (int)$question->id,
                    'ai_drafted',
                    (float)$parsed['score_earned'],
                    (float)$parsed['score_max'],
                    $logid
                );
            }
        } catch (\Throwable $e) {
            $durationms = (int)round((microtime(true) - $starttime) * 1000);

            logger::log([
                'userid' => $userid,
                'contextid' => $contextid,
                'qubaid' => $qubaid,
                'slot' => $slot,
                'questionid' => (int)$question->id,
                'actiontype' => 'bulk_grade',
                'prompt' => $prompt,
                'raw_response' => '',
                'suggested_score' => null,
                'max_score' => $maxscore,
                'status' => 'error',
                'errormessage' => $e->getMessage(),
                'duration_ms' => $durationms,
                'sandbox' => $sandbox ? 1 : 0,
            ]);

            if (!$sandbox && $this->get_attempts_available() <= 1) {
                logger::upsert_status(
                    $qubaid,
                    $slot,
                    (int)$question->id,
                    'failed',
                    null,
                    $maxscore,
                    null
                );
            }

            throw $e;
        }
    }
}
