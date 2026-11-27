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
 * Upgrade steps for local_essay_ai_grader.
 *
 * @package    local_essay_ai_grader
 * @copyright  2026 Mihail Croitor <mcroitor@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Execute local_essay_ai_grader upgrade from the given old version.
 *
 * @param int $oldversion Old plugin version.
 * @return bool
 */
function xmldb_local_essay_ai_grader_upgrade($oldversion): bool {
    global $DB;

    $dbman = $DB->get_manager();

    if ($oldversion < 2026111900) {
        // Define table local_essay_ai_logs to be created.
        $logstable = new xmldb_table('local_essay_ai_logs');
        $logstable->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $logstable->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $logstable->add_field('contextid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $logstable->add_field('qubaid', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $logstable->add_field('slot', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $logstable->add_field('questionid', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $logstable->add_field('actiontype', XMLDB_TYPE_CHAR, '30', null, XMLDB_NOTNULL, null, null);
        $logstable->add_field('prompt_hash', XMLDB_TYPE_CHAR, '64', null, XMLDB_NOTNULL, null, null);
        $logstable->add_field('prompt_preview', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $logstable->add_field('raw_response', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $logstable->add_field('suggested_score', XMLDB_TYPE_NUMBER, '10, 2', null, null, null, null);
        $logstable->add_field('max_score', XMLDB_TYPE_NUMBER, '10, 2', null, null, null, null);
        $logstable->add_field('status', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, null);
        $logstable->add_field('errormessage', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $logstable->add_field('duration_ms', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $logstable->add_field('sandbox', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0');
        $logstable->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);

        $logstable->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $logstable->add_key('userid', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);

        $logstable->add_index('contextid', XMLDB_INDEX_NOTUNIQUE, ['contextid']);
        $logstable->add_index('qubaid_slot', XMLDB_INDEX_NOTUNIQUE, ['qubaid', 'slot']);
        $logstable->add_index('timecreated', XMLDB_INDEX_NOTUNIQUE, ['timecreated']);

        if (!$dbman->table_exists($logstable)) {
            $dbman->create_table($logstable);
        }

        // Define table local_essay_ai_status to be created.
        $statustable = new xmldb_table('local_essay_ai_status');
        $statustable->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $statustable->add_field('qubaid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $statustable->add_field('slot', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $statustable->add_field('questionid', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $statustable->add_field('status', XMLDB_TYPE_CHAR, '30', null, XMLDB_NOTNULL, null, null);
        $statustable->add_field('suggested_score', XMLDB_TYPE_NUMBER, '10, 2', null, null, null, null);
        $statustable->add_field('max_score', XMLDB_TYPE_NUMBER, '10, 2', null, null, null, null);
        $statustable->add_field('logid', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $statustable->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);

        $statustable->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $statustable->add_key('logid', XMLDB_KEY_FOREIGN, ['logid'], 'local_essay_ai_logs', ['id']);

        $statustable->add_index('qubaid_slot', XMLDB_INDEX_UNIQUE, ['qubaid', 'slot']);
        $statustable->add_index('status', XMLDB_INDEX_NOTUNIQUE, ['status']);

        if (!$dbman->table_exists($statustable)) {
            $dbman->create_table($statustable);
        }

        upgrade_plugin_savepoint(true, 2026111900, 'local', 'essay_ai_grader');
    }

    return true;
}
