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
 * Audit logs table for local_essay_ai_grader.
 *
 * @package    local_essay_ai_grader
 * @copyright  2026 Mihail Croitor <mcroitor@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_essay_ai_grader\output;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/tablelib.php');

/**
 * Paginated, filterable, and downloadable table of AI grading audit logs.
 */
class logs_table extends \table_sql {

    /**
     * Constructor.
     *
     * @param string $uniqueid Unique table identifier.
     * @param array $filters Optional filters: status, actiontype, datefrom, dateto.
     */
    public function __construct(string $uniqueid, array $filters = []) {
        parent::__construct($uniqueid);

        $columns = [
            'id',
            'timecreated',
            'userid',
            'actiontype',
            'status',
            'suggested_score',
            'duration_ms',
            'sandbox',
            'prompt_hash',
            'errormessage',
        ];
        $this->define_columns($columns);

        $headers = [
            get_string('logs_col_id', 'local_essay_ai_grader'),
            get_string('logs_col_timecreated', 'local_essay_ai_grader'),
            get_string('logs_col_userid', 'local_essay_ai_grader'),
            get_string('logs_col_actiontype', 'local_essay_ai_grader'),
            get_string('logs_col_status', 'local_essay_ai_grader'),
            get_string('logs_col_suggested_score', 'local_essay_ai_grader'),
            get_string('logs_col_duration_ms', 'local_essay_ai_grader'),
            get_string('logs_col_sandbox', 'local_essay_ai_grader'),
            get_string('logs_col_prompt_hash', 'local_essay_ai_grader'),
            get_string('logs_col_errormessage', 'local_essay_ai_grader'),
        ];
        $this->define_headers($headers);

        $userfields = \core_user\fields::for_name()->get_sql('u', false, '', '', false);
        $fields = 'l.id, l.userid, l.contextid, l.qubaid, l.slot, l.questionid, '
            . 'l.actiontype, l.prompt_hash, l.suggested_score, l.max_score, '
            . 'l.status, l.errormessage, l.duration_ms, l.sandbox, l.timecreated, '
            . $userfields->selects;

        $from = '{local_essay_ai_logs} l LEFT JOIN {user} u ON u.id = l.userid';

        $whereclauses = ['1 = 1'];
        $params = [];

        if (!empty($filters['status'])) {
            $whereclauses[] = 'l.status = :status';
            $params['status'] = (string) $filters['status'];
        }

        if (!empty($filters['actiontype'])) {
            $whereclauses[] = 'l.actiontype = :actiontype';
            $params['actiontype'] = (string) $filters['actiontype'];
        }

        if (!empty($filters['datefrom']) && (int) $filters['datefrom'] > 0) {
            $whereclauses[] = 'l.timecreated >= :datefrom';
            $params['datefrom'] = (int) $filters['datefrom'];
        }

        if (!empty($filters['dateto']) && (int) $filters['dateto'] > 0) {
            $whereclauses[] = 'l.timecreated <= :dateto';
            $params['dateto'] = (int) $filters['dateto'];
        }

        $where = implode(' AND ', $whereclauses);
        $this->set_sql($fields, $from, $where, $params);

        $this->sortable(true, 'timecreated', SORT_DESC);
        $this->no_sorting('prompt_hash');
        $this->no_sorting('errormessage');
        $this->collapsible(false);
    }

    /**
     * Format timestamp column.
     *
     * @param \stdClass $row Database row.
     * @return string
     */
    public function col_timecreated(\stdClass $row): string {
        return userdate((int) $row->timecreated, get_string('strftimedatetimeshort', 'langconfig'));
    }

    /**
     * Format user column.
     *
     * @param \stdClass $row Database row.
     * @return string
     */
    public function col_userid(\stdClass $row): string {
        $name = (!empty($row->firstname) || !empty($row->lastname))
            ? fullname($row)
            : (string) $row->userid;

        if ($this->is_downloading()) {
            return $name;
        }

        $url = new \moodle_url('/user/profile.php', ['id' => $row->userid]);
        return \html_writer::link($url, s($name));
    }

    /**
     * Format actiontype column.
     *
     * @param \stdClass $row Database row.
     * @return string
     */
    public function col_actiontype(\stdClass $row): string {
        return s($row->actiontype);
    }

    /**
     * Format status column.
     *
     * @param \stdClass $row Database row.
     * @return string
     */
    public function col_status(\stdClass $row): string {
        if ($this->is_downloading()) {
            return (string) $row->status;
        }

        $class = match ($row->status) {
            'success' => 'badge bg-success',
            'error' => 'badge bg-danger',
            default => 'badge bg-secondary',
        };

        return \html_writer::span(s($row->status), $class);
    }

    /**
     * Format suggested score column.
     *
     * @param \stdClass $row Database row.
     * @return string
     */
    public function col_suggested_score(\stdClass $row): string {
        if ($row->suggested_score === null) {
            return '-';
        }

        $earned = self::format_number((float) $row->suggested_score);
        if ($row->max_score !== null) {
            return $earned . '/' . self::format_number((float) $row->max_score);
        }

        return $earned;
    }

    /**
     * Format duration column.
     *
     * @param \stdClass $row Database row.
     * @return string
     */
    public function col_duration_ms(\stdClass $row): string {
        return ((int) $row->duration_ms) . ' ms';
    }

    /**
     * Format sandbox flag column.
     *
     * @param \stdClass $row Database row.
     * @return string
     */
    public function col_sandbox(\stdClass $row): string {
        $label = !empty($row->sandbox) ? get_string('yes') : get_string('no');
        if ($this->is_downloading() || empty($row->sandbox)) {
            return $label;
        }

        return \html_writer::span($label, 'badge bg-warning text-dark');
    }

    /**
     * Format prompt hash column.
     *
     * @param \stdClass $row Database row.
     * @return string
     */
    public function col_prompt_hash(\stdClass $row): string {
        if ($this->is_downloading()) {
            return (string) $row->prompt_hash;
        }

        $short = \core_text::substr((string) $row->prompt_hash, 0, 12) . '...';
        return \html_writer::tag('code', s($short), ['title' => (string) $row->prompt_hash]);
    }

    /**
     * Format error message column.
     *
     * @param \stdClass $row Database row.
     * @return string
     */
    public function col_errormessage(\stdClass $row): string {
        if ($row->errormessage === null || $row->errormessage === '') {
            return '-';
        }

        if ($this->is_downloading()) {
            return (string) $row->errormessage;
        }

        return s(\core_text::substr((string) $row->errormessage, 0, 120));
    }

    /**
     * Format numeric values cleanly without trailing zeroes.
     *
     * @param float $value Numeric value.
     * @return string
     */
    private static function format_number(float $value): string {
        $formatted = rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
        return ($formatted === '-0' || $formatted === '') ? '0' : $formatted;
    }
}
