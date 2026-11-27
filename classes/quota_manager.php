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
 * Request quota manager for local_essay_ai_grader.
 *
 * @package    local_essay_ai_grader
 * @copyright  2026 Mihail Croitor <mcroitor@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_essay_ai_grader;

defined('MOODLE_INTERNAL') || die();

/**
 * Enforces configurable per-teacher hourly AI request quotas.
 */
class quota_manager {

    /**
     * Count AI requests triggered by a user within the trailing time window.
     *
     * @param int $userid User ID.
     * @param int $windowseconds Lookback window in seconds (default: 3600 = 1 hour).
     * @return int Request count.
     */
    public static function get_usage_count(int $userid, int $windowseconds = 3600): int {
        global $DB;

        $since = time() - max(1, $windowseconds);
        return (int) $DB->count_records_select(
            'local_essay_ai_logs',
            'userid = :userid AND timecreated >= :since',
            [
                'userid' => $userid,
                'since' => $since,
            ]
        );
    }

    /**
     * Check whether the user is still within the configured hourly request quota.
     *
     * @param int $userid User ID.
     * @return bool True if unlimited or usage is strictly below limit.
     */
    public static function is_within_quota(int $userid): bool {
        $limit = plugin::get_max_requests_per_hour();
        if ($limit <= 0) {
            return true;
        }

        return self::get_usage_count($userid, 3600) < $limit;
    }

    /**
     * Enforce the hourly request quota and throw a Moodle exception if exceeded.
     *
     * @param int $userid User ID.
     * @throws \moodle_exception When hourly quota is configured (> 0) and reached/exceeded.
     */
    public static function check_and_throw(int $userid): void {
        $limit = plugin::get_max_requests_per_hour();
        if ($limit > 0 && self::get_usage_count($userid, 3600) >= $limit) {
            throw new \moodle_exception('quota_exceeded', 'local_essay_ai_grader', '', $limit);
        }
    }
}
