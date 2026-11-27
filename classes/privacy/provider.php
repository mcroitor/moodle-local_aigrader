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
 * Privacy Subsystem implementation for local_essay_ai_grader.
 *
 * @package    local_essay_ai_grader
 * @copyright  2026 Mihail Croitor <mcroitor@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_essay_ai_grader\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

defined('MOODLE_INTERNAL') || die();

/**
 * Privacy provider for local_essay_ai_grader.
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\plugin\provider,
    \core_privacy\local\request\core_userlist_provider {

    /**
     * Returns meta data about this system.
     *
     * @param collection $collection The initialised collection to add items to.
     * @return collection A listing of user data stored through this system.
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_subsystem_link('core_ai', [], 'privacy:metadata:core_ai');

        $collection->add_database_table(
            'local_essay_ai_logs',
            [
                'userid' => 'privacy:metadata:local_essay_ai_logs:userid',
                'contextid' => 'privacy:metadata:local_essay_ai_logs:contextid',
                'qubaid' => 'privacy:metadata:local_essay_ai_logs:qubaid',
                'slot' => 'privacy:metadata:local_essay_ai_logs:slot',
                'questionid' => 'privacy:metadata:local_essay_ai_logs:questionid',
                'actiontype' => 'privacy:metadata:local_essay_ai_logs:actiontype',
                'prompt_hash' => 'privacy:metadata:local_essay_ai_logs:prompt_hash',
                'suggested_score' => 'privacy:metadata:local_essay_ai_logs:suggested_score',
                'status' => 'privacy:metadata:local_essay_ai_logs:status',
                'timecreated' => 'privacy:metadata:local_essay_ai_logs:timecreated',
            ],
            'privacy:metadata:local_essay_ai_logs'
        );

        return $collection;
    }

    /**
     * Get the list of contexts that contain user information for the specified user.
     *
     * @param int $userid The user to search.
     * @return contextlist The contextlist containing the list of contexts used in this plugin.
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $contextlist = new contextlist();

        $sql = "SELECT DISTINCT l.contextid
                  FROM {local_essay_ai_logs} l
                 WHERE l.userid = :userid";
        $contextlist->add_from_sql($sql, ['userid' => $userid]);

        return $contextlist;
    }

    /**
     * Get the list of users who have data within a context.
     *
     * @param userlist $userlist The userlist containing the list of users who have data in this context/plugin combination.
     */
    public static function get_users_in_context(userlist $userlist): void {
        $context = $userlist->get_context();

        $sql = "SELECT l.userid
                  FROM {local_essay_ai_logs} l
                 WHERE l.contextid = :contextid";
        $userlist->add_from_sql('userid', $sql, ['contextid' => $context->id]);
    }

    /**
     * Export all user data for the specified user, in the specified contexts.
     *
     * @param approved_contextlist $contextlist The approved contexts to export information for.
     */
    public static function export_user_data(approved_contextlist $contextlist): void {
        global $DB;

        if (empty($contextlist->count())) {
            return;
        }

        $userid = $contextlist->get_user()->id;
        $contexts = [];
        foreach ($contextlist->get_contexts() as $context) {
            $contexts[$context->id] = $context;
        }

        [$insql, $inparams] = $DB->get_in_or_equal(array_keys($contexts), SQL_PARAMS_NAMED);
        $params = array_merge(['userid' => $userid], $inparams);

        $records = $DB->get_records_select(
            'local_essay_ai_logs',
            "userid = :userid AND contextid $insql",
            $params,
            'timecreated ASC, id ASC'
        );

        $grouped = [];
        foreach ($records as $record) {
            $grouped[$record->contextid][] = (object) [
                'actiontype' => $record->actiontype,
                'qubaid' => $record->qubaid,
                'slot' => $record->slot,
                'questionid' => $record->questionid,
                'prompt_hash' => $record->prompt_hash,
                'suggested_score' => $record->suggested_score,
                'max_score' => $record->max_score,
                'status' => $record->status,
                'errormessage' => $record->errormessage,
                'duration_ms' => $record->duration_ms,
                'sandbox' => transform::yesno(!empty($record->sandbox)),
                'timecreated' => transform::datetime((int) $record->timecreated),
            ];
        }

        $subcontext = [
            get_string('pluginname', 'local_essay_ai_grader'),
            get_string('privacy:logs_path', 'local_essay_ai_grader'),
        ];

        foreach ($grouped as $contextid => $logs) {
            if (!isset($contexts[$contextid])) {
                continue;
            }
            writer::with_context($contexts[$contextid])->export_data($subcontext, (object) [
                'logs' => $logs,
            ]);
        }
    }

    /**
     * Delete all data for all users in the specified context.
     *
     * @param \context $context The specific context to delete data for.
     */
    public static function delete_data_for_all_users_in_context(\context $context): void {
        global $DB;

        $logids = $DB->get_fieldset_select('local_essay_ai_logs', 'id', 'contextid = :contextid', [
            'contextid' => $context->id,
        ]);

        if (!empty($logids)) {
            self::clear_status_log_references($logids);
            $DB->delete_records('local_essay_ai_logs', ['contextid' => $context->id]);
        }
    }

    /**
     * Delete all user data for the specified user, in the specified contexts.
     *
     * @param approved_contextlist $contextlist The approved contexts and user information to delete information for.
     */
    public static function delete_data_for_user(approved_contextlist $contextlist): void {
        global $DB;

        if (empty($contextlist->count())) {
            return;
        }

        $userid = $contextlist->get_user()->id;
        [$insql, $inparams] = $DB->get_in_or_equal($contextlist->get_contextids(), SQL_PARAMS_NAMED);
        $params = array_merge(['userid' => $userid], $inparams);

        $logids = $DB->get_fieldset_select(
            'local_essay_ai_logs',
            'id',
            "userid = :userid AND contextid $insql",
            $params
        );

        if (!empty($logids)) {
            self::clear_status_log_references($logids);
            $DB->delete_records_select('local_essay_ai_logs', "userid = :userid AND contextid $insql", $params);
        }
    }

    /**
     * Delete multiple users within a single context.
     *
     * @param approved_userlist $userlist The approved context and user information to delete information for.
     */
    public static function delete_data_for_users(approved_userlist $userlist): void {
        global $DB;

        $userids = $userlist->get_userids();
        if (empty($userids)) {
            return;
        }

        $context = $userlist->get_context();
        [$insql, $inparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
        $params = array_merge(['contextid' => $context->id], $inparams);

        $logids = $DB->get_fieldset_select(
            'local_essay_ai_logs',
            'id',
            "contextid = :contextid AND userid $insql",
            $params
        );

        if (!empty($logids)) {
            self::clear_status_log_references($logids);
            $DB->delete_records_select('local_essay_ai_logs', "contextid = :contextid AND userid $insql", $params);
        }
    }

    /**
     * Nullify foreign key references in local_essay_ai_status before deleting log records.
     *
     * @param int[] $logids List of log record IDs being deleted.
     */
    private static function clear_status_log_references(array $logids): void {
        global $DB;

        if (empty($logids)) {
            return;
        }

        [$insql, $inparams] = $DB->get_in_or_equal($logids, SQL_PARAMS_NAMED);
        $DB->set_field_select('local_essay_ai_status', 'logid', null, "logid $insql", $inparams);
    }
}
