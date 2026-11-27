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
 * Audit logger and AI grading lifecycle status manager.
 *
 * @package    local_essay_ai_grader
 * @copyright  2026 Mihail Croitor <mcroitor@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_essay_ai_grader;

defined('MOODLE_INTERNAL') || die();

/**
 * Handles recording AI audit logs and attempt-slot lifecycle status.
 */
class logger {

    /** @var string Essay awaiting teacher or AI review. */
    public const STATUS_AWAITING_REVIEW = 'awaiting_review';

    /** @var string Essay queued for asynchronous bulk AI grading. */
    public const STATUS_QUEUED = 'queued';

    /** @var string AI generated feedback draft and suggested score hint. */
    public const STATUS_AI_DRAFTED = 'ai_drafted';

    /** @var string Teacher saved a manual grade on the essay. */
    public const STATUS_TEACHER_FINALIZED = 'teacher_finalized';

    /** @var string AI processing failed. */
    public const STATUS_FAILED = 'failed';

    /** @var string Audit log success status. */
    public const LOG_STATUS_SUCCESS = 'success';

    /** @var string Audit log error status. */
    public const LOG_STATUS_ERROR = 'error';

    /**
     * Insert an audit log entry into local_essay_ai_logs.
     *
     * @param array $data Associative array of log attributes. Supported keys:
     *   - userid (int)
     *   - contextid (int)
     *   - qubaid (?int)
     *   - slot (?int)
     *   - questionid (?int)
     *   - actiontype (string)
     *   - prompt (string, optional; hashed into prompt_hash and truncated into prompt_preview)
     *   - prompt_hash (string, optional)
     *   - prompt_preview (?string, optional)
     *   - raw_response (?string)
     *   - suggested_score (?float)
     *   - max_score (?float)
     *   - status (string: 'success'|'error')
     *   - errormessage (?string)
     *   - duration_ms (int)
     *   - sandbox (bool|int)
     *   - timecreated (int)
     * @return int Inserted log record ID.
     */
    public static function log(array $data): int {
        global $DB, $USER;

        $prompt = isset($data['prompt']) ? (string) $data['prompt'] : '';
        if (!empty($data['prompt_hash'])) {
            $prompthash = substr((string) $data['prompt_hash'], 0, 64);
        } else {
            $prompthash = hash('sha256', $prompt);
        }

        $promptpreview = null;
        if (array_key_exists('prompt_preview', $data) && $data['prompt_preview'] !== null) {
            $promptpreview = self::truncate_text((string) $data['prompt_preview'], 500);
        } else if ($prompt !== '') {
            $promptpreview = self::truncate_text($prompt, 500);
        }

        $record = new \stdClass();
        $record->userid = isset($data['userid']) ? (int) $data['userid'] : (int) ($USER->id ?? 0);
        $record->contextid = isset($data['contextid'])
            ? (int) $data['contextid']
            : (int) \context_system::instance()->id;
        $record->qubaid = isset($data['qubaid']) ? (int) $data['qubaid'] : null;
        $record->slot = isset($data['slot']) ? (int) $data['slot'] : null;
        $record->questionid = isset($data['questionid']) ? (int) $data['questionid'] : null;
        $record->actiontype = substr((string) ($data['actiontype'] ?? 'grade_essay'), 0, 30);
        $record->prompt_hash = $prompthash;
        $record->prompt_preview = $promptpreview;
        $record->raw_response = isset($data['raw_response']) ? (string) $data['raw_response'] : null;
        $record->suggested_score = isset($data['suggested_score']) ? round((float) $data['suggested_score'], 2) : null;
        $record->max_score = isset($data['max_score']) ? round((float) $data['max_score'], 2) : null;
        $record->status = substr((string) ($data['status'] ?? self::LOG_STATUS_SUCCESS), 0, 20);
        $record->errormessage = isset($data['errormessage']) ? (string) $data['errormessage'] : null;
        $record->duration_ms = max(0, (int) ($data['duration_ms'] ?? 0));
        $record->sandbox = !empty($data['sandbox']) ? 1 : 0;
        $record->timecreated = isset($data['timecreated']) ? (int) $data['timecreated'] : time();

        return (int) $DB->insert_record('local_essay_ai_logs', $record);
    }

    /**
     * Insert or update the current AI review lifecycle status for a (qubaid, slot) pair.
     *
     * Existing non-null metadata (questionid, suggested_score, max_score, logid) is preserved
     * when null is passed for those optional arguments (e.g., when transitioning to teacher_finalized).
     *
     * @param int $qubaid Question usage by activity ID.
     * @param int $slot Question slot number.
     * @param int|null $questionid Question ID.
     * @param string $status Lifecycle status constant.
     * @param float|null $suggestedscore Suggested AI score.
     * @param float|null $maxscore Maximum possible score.
     * @param int|null $logid Related audit log ID.
     */
    public static function upsert_status(
        int $qubaid,
        int $slot,
        ?int $questionid,
        string $status,
        ?float $suggestedscore = null,
        ?float $maxscore = null,
        ?int $logid = null
    ): void {
        global $DB;

        $now = time();
        $status = substr($status, 0, 30);

        $existing = $DB->get_record('local_essay_ai_status', [
            'qubaid' => $qubaid,
            'slot' => $slot,
        ]);

        if ($existing) {
            $existing->status = $status;
            if ($questionid !== null) {
                $existing->questionid = $questionid;
            }
            if ($suggestedscore !== null) {
                $existing->suggested_score = round($suggestedscore, 2);
            }
            if ($maxscore !== null) {
                $existing->max_score = round($maxscore, 2);
            }
            if ($logid !== null) {
                $existing->logid = $logid;
            }
            $existing->timemodified = $now;

            $DB->update_record('local_essay_ai_status', $existing);
            return;
        }

        $record = new \stdClass();
        $record->qubaid = $qubaid;
        $record->slot = $slot;
        $record->questionid = $questionid;
        $record->status = $status;
        $record->suggested_score = $suggestedscore !== null ? round($suggestedscore, 2) : null;
        $record->max_score = $maxscore !== null ? round($maxscore, 2) : null;
        $record->logid = $logid;
        $record->timemodified = $now;

        $DB->insert_record('local_essay_ai_status', $record);
    }

    /**
     * Get the current AI status record for a specific (qubaid, slot) pair.
     *
     * @param int $qubaid Question usage by activity ID.
     * @param int $slot Question slot number.
     * @return \stdClass|null
     */
    public static function get_status(int $qubaid, int $slot): ?\stdClass {
        global $DB;

        $record = $DB->get_record('local_essay_ai_status', [
            'qubaid' => $qubaid,
            'slot' => $slot,
        ]);

        return $record ?: null;
    }

    /**
     * Fetch AI status records for multiple question usage IDs.
     *
     * @param int[] $qubaids List of question_usages IDs.
     * @return \stdClass[] Associative array keyed by "{qubaid}:{slot}".
     */
    public static function get_statuses_for_qubas(array $qubaids): array {
        global $DB;

        $cleanids = array_values(array_unique(array_filter(array_map('intval', $qubaids), static fn(int $id): bool => $id > 0)));
        if (empty($cleanids)) {
            return [];
        }

        [$insql, $params] = $DB->get_in_or_equal($cleanids, SQL_PARAMS_NAMED);
        $records = $DB->get_records_select('local_essay_ai_status', "qubaid $insql", $params);

        $result = [];
        foreach ($records as $record) {
            $result[$record->qubaid . ':' . $record->slot] = $record;
        }

        return $result;
    }

    /**
     * Truncate text cleanly in UTF-8.
     *
     * @param string $text Input text.
     * @param int $length Maximum length in characters.
     * @return string
     */
    private static function truncate_text(string $text, int $length): string {
        if (class_exists('\core_text')) {
            return \core_text::substr($text, 0, $length);
        }
        return mb_substr($text, 0, $length, 'UTF-8');
    }
}
