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
 * Main plugin helper class.
 *
 * AI providers (Ollama, OpenAI, Azure AI) are configured via
 * Site Administration > General > AI > AI providers using Moodle core_ai subsystem.
 *
 * @package    local_essay_ai_grader
 * @copyright  2026 Mihail Croitor <mcroitor@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_essay_ai_grader;

defined('MOODLE_INTERNAL') || die();

/**
 * Configuration and helper facade for local_essay_ai_grader.
 */
class plugin {

    /** @var string Component frankenstyle name. */
    public const COMPONENT = 'local_essay_ai_grader';

    /**
     * Get a plugin configuration value.
     *
     * Moodle's get_config() returns false when a key is unset, so this helper
     * strictly checks against false rather than null.
     *
     * @param string $name Configuration name.
     * @param mixed $default Default value if unset.
     * @return mixed
     */
    public static function get_config(string $name, mixed $default = null): mixed {
        $value = get_config(self::COMPONENT, $name);
        return ($value !== false) ? $value : $default;
    }

    /**
     * Get the default grading rubric.
     *
     * @return string
     */
    public static function get_default_rubric(): string {
        $value = (string) self::get_config('default_rubric', '');
        if (trim($value) === '') {
            return get_string('default_rubric_text', self::COMPONENT);
        }
        return $value;
    }

    /**
     * Get the system prompt template for essay grading.
     *
     * @return string
     */
    public static function get_system_prompt_template(): string {
        $value = (string) self::get_config('system_prompt_template', '');
        if (trim($value) === '') {
            return get_string('default_prompt_template', self::COMPONENT);
        }
        return $value;
    }

    /**
     * Get the prompt template for rubric suggestion.
     *
     * @return string
     */
    public static function get_rubric_prompt_template(): string {
        $value = (string) self::get_config('rubric_prompt_template', '');
        if (trim($value) === '') {
            return get_string('default_rubric_prompt_template', self::COMPONENT);
        }
        return $value;
    }

    /**
     * Whether student PII stripping is enabled before sending answers to AI.
     *
     * @return bool
     */
    public static function is_pii_stripping_enabled(): bool {
        return (bool) self::get_config('enable_pii_stripping', 1);
    }

    /**
     * Whether sandbox mode is enabled.
     *
     * @return bool
     */
    public static function is_sandbox_mode(): bool {
        return (bool) self::get_config('sandbox_mode', 0);
    }

    /**
     * Get maximum AI requests allowed per user per hour (0 = unlimited).
     *
     * @return int
     */
    public static function get_max_requests_per_hour(): int {
        return max(0, (int) self::get_config('max_requests_per_hour', 0));
    }
}
