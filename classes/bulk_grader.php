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
 * Bulk AI grading coordinator for quiz essay questions.
 *
 * @package    local_essay_ai_grader
 * @copyright  2026 Mihail Croitor <mcroitor@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_essay_ai_grader;

defined('MOODLE_INTERNAL') || die();

class bulk_grader {

    /**
     * Find all ungraded essay question attempts for a quiz.
     *
     * Discovers non-preview submitted/inprogress quiz attempts with essay slots
     * currently in the Question Engine needsgrading state.
     *
     * @param int $quizid Quiz ID.
     * @return array List of ['attemptid' => int, 'qubaid' => int, 'slot' => int, 'questionid' => int].
     */
    public static function find_ungraded_essays(int $quizid): array {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/question/engine/lib.php');

        $sql = "SELECT qatt.id AS qattid,
                       qa.id AS attemptid,
                       qa.uniqueid AS qubaid,
                       qatt.slot,
                       qatt.questionid
                  FROM {quiz_attempts} qa
                  JOIN {question_attempts} qatt ON qatt.questionusageid = qa.uniqueid
                  JOIN {question} q ON q.id = qatt.questionid
                 WHERE qa.quiz = :quizid
                   AND qa.preview = 0
                   AND qa.state IN ('finished', 'inprogress')
                   AND q.qtype = 'essay'
              ORDER BY qa.id ASC, qatt.slot ASC";

        $rows = $DB->get_records_sql($sql, ['quizid' => $quizid]);
        if (empty($rows)) {
            return [];
        }

        $qubacache = [];
        $ungraded = [];

        foreach ($rows as $row) {
            $qubaid = (int)$row->qubaid;
            $slot = (int)$row->slot;

            if (!isset($qubacache[$qubaid])) {
                $qubacache[$qubaid] = \question_engine::load_questions_usage_by_activity($qubaid);
            }

            $quba = $qubacache[$qubaid];
            $qa = $quba->get_question_attempt($slot);
            $question = $qa->get_question();

            if ($question->get_type_name() === 'essay' && $qa->get_state() == \question_state::$needsgrading) {
                $ungraded[] = [
                    'attemptid' => (int)$row->attemptid,
                    'qubaid' => $qubaid,
                    'slot' => $slot,
                    'questionid' => (int)$question->id,
                ];
            }
        }

        return $ungraded;
    }

    /**
     * Queue ad-hoc AI grading tasks for all ungraded essays in a quiz.
     *
     * @param int $quizid Quiz ID.
     * @param int $contextid Context ID (quiz module or course).
     * @param int $userid User ID requesting bulk grading.
     * @return array ['queued' => int, 'skipped' => int, 'total_ungraded' => int].
     */
    public static function queue_quiz_essays(int $quizid, int $contextid, int $userid): array {
        global $DB;

        $items = self::find_ungraded_essays($quizid);
        $totalungraded = count($items);

        if ($totalungraded === 0) {
            return [
                'queued' => 0,
                'skipped' => 0,
                'total_ungraded' => 0,
            ];
        }

        $pendingkeys = [];
        $pendingtasks = \core\task\manager::get_adhoc_tasks(\local_essay_ai_grader\task\grade_essay_adhoc_task::class);
        foreach ($pendingtasks as $pendingtask) {
            $data = $pendingtask->get_custom_data();
            if (!empty($data->qubaid) && !empty($data->slot)) {
                $pendingkeys[(int)$data->qubaid . ':' . (int)$data->slot] = true;
            }
        }

        $qubaids = array_values(array_unique(array_column($items, 'qubaid')));
        [$insql, $inparams] = $DB->get_in_or_equal($qubaids, SQL_PARAMS_NAMED);
        $queuedrecords = $DB->get_records_select(
            'local_essay_ai_status',
            "qubaid {$insql} AND status = :queuedstatus",
            array_merge($inparams, ['queuedstatus' => 'queued'])
        );

        $queuedkeys = [];
        foreach ($queuedrecords as $record) {
            $queuedkeys[(int)$record->qubaid . ':' . (int)$record->slot] = true;
        }

        $queued = 0;
        $skipped = 0;

        foreach ($items as $item) {
            $key = $item['qubaid'] . ':' . $item['slot'];
            if (isset($pendingkeys[$key]) || isset($queuedkeys[$key])) {
                $skipped++;
                continue;
            }

            $task = new \local_essay_ai_grader\task\grade_essay_adhoc_task();
            $task->set_custom_data([
                'qubaid' => $item['qubaid'],
                'slot' => $item['slot'],
                'quizid' => $quizid,
                'contextid' => $contextid,
                'userid' => $userid,
            ]);
            $task->set_userid($userid);
            if (method_exists($task, 'set_attempts_available')) {
                $task->set_attempts_available(3);
            }

            if (\core\task\manager::queue_adhoc_task($task, true)) {
                logger::upsert_status(
                    $item['qubaid'],
                    $item['slot'],
                    $item['questionid'],
                    'queued'
                );
                $pendingkeys[$key] = true;
                $queued++;
            } else {
                $skipped++;
            }
        }

        return [
            'queued' => $queued,
            'skipped' => $skipped,
            'total_ungraded' => $totalungraded,
        ];
    }

    /**
     * Get aggregated AI grading status counts for a quiz's essay attempts.
     *
     * @param int $quizid Quiz ID.
     * @return array Counts by status plus total and completed.
     */
    public static function get_quiz_bulk_status(int $quizid): array {
        global $DB;

        $sql = "SELECT qatt.id AS qattid,
                       qatt.questionusageid AS qubaid,
                       qatt.slot,
                       st.status
                  FROM {quiz_attempts} qa
                  JOIN {question_attempts} qatt ON qatt.questionusageid = qa.uniqueid
                  JOIN {question} q ON q.id = qatt.questionid
             LEFT JOIN {local_essay_ai_status} st ON st.qubaid = qatt.questionusageid AND st.slot = qatt.slot
                 WHERE qa.quiz = :quizid
                   AND qa.preview = 0
                   AND qa.state IN ('finished', 'inprogress')
                   AND q.qtype = 'essay'";

        $records = $DB->get_records_sql($sql, ['quizid' => $quizid]);

        $total = 0;
        $queued = 0;
        $aidrafted = 0;
        $teacherfinalized = 0;
        $failed = 0;
        $awaitingreview = 0;

        foreach ($records as $record) {
            $total++;
            switch ($record->status) {
                case 'queued':
                    $queued++;
                    break;
                case 'ai_drafted':
                    $aidrafted++;
                    break;
                case 'teacher_finalized':
                    $teacherfinalized++;
                    break;
                case 'failed':
                    $failed++;
                    break;
                case 'awaiting_review':
                default:
                    $awaitingreview++;
                    break;
            }
        }

        return [
            'total' => $total,
            'queued' => $queued,
            'ai_drafted' => $aidrafted,
            'teacher_finalized' => $teacherfinalized,
            'failed' => $failed,
            'awaiting_review' => $awaitingreview,
            'completed' => $aidrafted + $teacherfinalized + $failed,
        ];
    }
}
