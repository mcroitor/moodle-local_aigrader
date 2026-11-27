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
 * AI Provider manager.
 *
 * Uses Moodle core_ai subsystem for AI capabilities.
 * Configure AI providers in Site Administration > AI > Providers.
 *
 * @package    local_essay_ai_grader
 * @copyright  2026 Mihail Croitor <mcroitor@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_essay_ai_grader\ai_providers;

defined('MOODLE_INTERNAL') || die();

class manager {

    /** @var provider_interface|null */
    private static ?provider_interface $provider = null;

    /** @var int */
    private static int $contextid = 0;

    /** @var int */
    private static int $userid = 0;

    /**
     * Set default context and user ID for AI actions.
     *
     * @param int $contextid Context ID.
     * @param int $userid User ID.
     */
    public static function set_context(int $contextid, int $userid): void {
        self::$contextid = $contextid;
        self::$userid = $userid;
    }

    /**
     * Get the current AI provider instance.
     *
     * Returns an injected provider (e.g. during unit tests) if set,
     * otherwise instantiates a core_ai_provider bound to the given context and user.
     *
     * @param int $contextid Optional context ID override.
     * @param int $userid Optional user ID override.
     * @return provider_interface
     */
    public static function get_provider(int $contextid = 0, int $userid = 0): provider_interface {
        if (self::$provider !== null) {
            return self::$provider;
        }

        return new core_ai_provider(
            $contextid ?: self::$contextid,
            $userid ?: self::$userid
        );
    }

    /**
     * Set a custom provider (for testing).
     *
     * @param provider_interface $provider
     */
    public static function set_provider(provider_interface $provider): void {
        self::$provider = $provider;
    }

    /**
     * Reset the provider and stored context/user state (for testing).
     */
    public static function reset(): void {
        self::$provider = null;
        self::$contextid = 0;
        self::$userid = 0;
    }
}
