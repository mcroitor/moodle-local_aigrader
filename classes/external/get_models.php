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
 * Web service for getting available AI providers/models.
 *
 * @package    local_essay_ai_grader
 * @copyright  2026 Mihail Croitor <mcroitor@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_essay_ai_grader\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use local_essay_ai_grader\ai_providers\manager;

class get_models extends external_api {

    /**
     * Returns description of parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'contextid' => new external_value(PARAM_INT, 'Context ID', VALUE_DEFAULT, 0),
        ]);
    }

    /**
     * Returns description of return values.
     *
     * @return external_multiple_structure
     */
    public static function execute_returns(): external_multiple_structure {
        return new external_multiple_structure(
            new external_single_structure([
                'name' => new external_value(PARAM_TEXT, 'Provider or model name'),
                'enabled' => new external_value(PARAM_BOOL, 'Whether the provider is enabled'),
            ])
        );
    }

    /**
     * Get list of available AI providers/models.
     *
     * @param int $contextid Optional context ID.
     * @return array
     */
    public static function execute(int $contextid = 0): array {
        global $USER;

        $params = self::validate_parameters(self::execute_parameters(), [
            'contextid' => $contextid,
        ]);

        $context = $params['contextid'] > 0
            ? \context::instance_by_id($params['contextid'])
            : \context_system::instance();

        self::validate_context($context);
        require_capability('local/essay_ai_grader:grade', $context);

        try {
            $provider = manager::get_provider($context->id, (int)$USER->id);
            $models = $provider->list_models();

            $result = [];
            foreach ($models as $model) {
                $result[] = [
                    'name' => clean_param((string)($model['name'] ?? ''), PARAM_TEXT),
                    'enabled' => (bool)($model['enabled'] ?? false),
                ];
            }

            return $result;
        } catch (\Throwable $e) {
            return [];
        }
    }
}
