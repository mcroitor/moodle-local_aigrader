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
 * Hook callbacks for local_essay_ai_grader.
 *
 * @package    local_essay_ai_grader
 * @copyright  2026 Mihail Croitor <mcroitor@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_essay_ai_grader;

defined('MOODLE_INTERNAL') || die();

/**
 * Output hook callbacks for injecting AI essay grading AMD modules.
 */
class hook_callbacks {

    /**
     * Inject AMD modules onto essay grading, quiz report, and essay question edit pages.
     *
     * @param \core\hook\output\before_footer_html_generation $hook
     */
    public static function before_footer_html_generation(\core\hook\output\before_footer_html_generation $hook): void {
        global $PAGE, $DB;

        if (during_initial_install() || !isloggedin() || isguestuser()) {
            return;
        }

        if (!$PAGE->has_set_url()) {
            return;
        }

        $context = $PAGE->context;
        if (!$context) {
            return;
        }

        if (!has_capability('local/essay_ai_grader:grade', $context)) {
            return;
        }

        try {
            if (!\local_essay_ai_grader\ai_providers\manager::get_provider()->is_available()) {
                return;
            }
        } catch (\Throwable $e) {
            return;
        }

        $url = $PAGE->url;
        $cm = $PAGE->cm;
        $path = $url->get_path();
        $pagetype = (string) $PAGE->pagetype;
        $mode = (string) ($url->get_param('mode') ?? optional_param('mode', '', PARAM_ALPHA));

        // 1. Manual essay grading pages.
        $ismanualgrading = str_ends_with($path, '/question/type/essay/comment.php')
            || str_ends_with($path, '/mod/quiz/comment.php')
            || (str_ends_with($path, '/mod/quiz/report.php') && $mode === 'grading');

        if ($ismanualgrading) {
            $sandbox = method_exists(plugin::class, 'is_sandbox_mode')
                ? (bool) plugin::is_sandbox_mode()
                : (bool) plugin::get_config('sandbox_mode', false);

            $quizid = ($cm && $cm->modname === 'quiz') ? (int) $cm->instance : 0;
            $statuses = self::load_statuses($quizid);

            $config = [
                'sandbox' => $sandbox,
                'isgradingreport' => ($mode === 'grading'),
                'contextid' => (int) $context->id,
                'statuses' => $statuses,
            ];

            $PAGE->requires->js_call_amd('local_essay_ai_grader/grade_essay', 'init', [$config]);
        }

        // 2. Bulk grading on Quiz reports.
        $effectivemode = $mode !== '' ? $mode : 'overview';
        $isbulkreport = str_ends_with($path, '/mod/quiz/report.php')
            && in_array($effectivemode, ['overview', 'grading'], true)
            && $cm
            && $cm->modname === 'quiz'
            && has_capability('mod/quiz:grade', $context);

        if ($isbulkreport) {
            $PAGE->requires->js_call_amd(
                'local_essay_ai_grader/bulk_grade',
                'init',
                [(int) $cm->instance, (int) $context->id]
            );
        }

        // 3. Essay question editing form.
        $isessayedit = str_starts_with($pagetype, 'question-type-essay');
        if (!$isessayedit && str_ends_with($path, '/question/bank/editquestion/question.php')) {
            $qtype = (string) ($url->get_param('qtype') ?? optional_param('qtype', '', PARAM_ALPHA));
            if ($qtype === 'essay') {
                $isessayedit = true;
            } else {
                $questionid = (int) ($url->get_param('id') ?? optional_param('id', 0, PARAM_INT));
                if ($questionid > 0 && $DB->get_field('question', 'qtype', ['id' => $questionid]) === 'essay') {
                    $isessayedit = true;
                }
            }
        }

        if ($isessayedit) {
            $PAGE->requires->js_call_amd(
                'local_essay_ai_grader/suggest_rubric',
                'init',
                [(int) $context->id]
            );
        }
    }

    /**
     * Load existing AI review statuses keyed by "{qubaid}:{slot}" when available.
     *
     * @param int $quizid Quiz instance ID, or 0 if not on a quiz activity page.
     * @return array<string, array<string, mixed>>
     */
    private static function load_statuses(int $quizid): array {
        global $DB;

        $dbman = $DB->get_manager();
        if (!$dbman->table_exists('local_essay_ai_status')) {
            return [];
        }

        $statuses = [];

        if ($quizid > 0) {
            $sql = "SELECT s.qubaid, s.slot, s.status, s.suggested_score, s.max_score
                      FROM {local_essay_ai_status} s
                      JOIN {quiz_attempts} qa ON qa.uniqueid = s.qubaid
                     WHERE qa.quiz = :quizid";
            $records = $DB->get_records_sql($sql, ['quizid' => $quizid]);
        } else {
            $qubaid = optional_param('qubaid', 0, PARAM_INT);
            if ($qubaid <= 0) {
                $attemptid = optional_param('attempt', 0, PARAM_INT);
                if ($attemptid > 0) {
                    $qubaid = (int) $DB->get_field('quiz_attempts', 'uniqueid', ['id' => $attemptid]);
                }
            }
            if ($qubaid <= 0) {
                return [];
            }
            $records = $DB->get_records(
                'local_essay_ai_status',
                ['qubaid' => $qubaid],
                '',
                'id, qubaid, slot, status, suggested_score, max_score'
            );
        }

        foreach ($records as $record) {
            $key = $record->qubaid . ':' . $record->slot;
            $statuses[$key] = [
                'status' => $record->status,
                'suggested_score' => $record->suggested_score !== null ? (float) $record->suggested_score : null,
                'max_score' => $record->max_score !== null ? (float) $record->max_score : null,
            ];
        }

        return $statuses;
    }
}
