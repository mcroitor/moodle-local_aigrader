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
 * Event observer callbacks for local_essay_ai_grader.
 *
 * @package    local_essay_ai_grader
 * @copyright  2026 Mihail Croitor <mcroitor@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_essay_ai_grader;

defined('MOODLE_INTERNAL') || die();

/**
 * Handles Moodle events to keep AI review lifecycle statuses synchronized.
 */
class observer {

    /**
     * Mark an essay attempt slot as teacher_finalized when a manual grade is saved.
     *
     * @param \mod_quiz\event\question_manually_graded $event Manual grading event.
     */
    public static function question_manually_graded(\mod_quiz\event\question_manually_graded $event): void {
        global $DB;

        $other = $event->other ?? [];
        $slot = isset($other['slot']) ? (int) $other['slot'] : null;
        $qubaid = isset($other['qubaid']) ? (int) $other['qubaid'] : null;

        if (($qubaid === null || $qubaid <= 0) && !empty($other['attemptid'])) {
            $attempt = $DB->get_record('quiz_attempts', ['id' => (int) $other['attemptid']], 'uniqueid');
            if ($attempt && !empty($attempt->uniqueid)) {
                $qubaid = (int) $attempt->uniqueid;
            }
        }

        if ($qubaid === null || $qubaid <= 0 || $slot === null || $slot <= 0) {
            return;
        }

        $questionid = !empty($event->objectid)
            ? (int) $event->objectid
            : (isset($other['questionid']) ? (int) $other['questionid'] : null);

        logger::upsert_status($qubaid, $slot, $questionid, logger::STATUS_TEACHER_FINALIZED);
    }
}
