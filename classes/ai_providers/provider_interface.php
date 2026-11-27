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
 * AI Provider interface.
 *
 * @package    local_essay_ai_grader
 * @copyright  2026 Mihail Croitor <mcroitor@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_essay_ai_grader\ai_providers;

defined('MOODLE_INTERNAL') || die();

interface provider_interface {

    /**
     * Generate text from the AI model.
     *
     * @param string $prompt The prompt to send to the model.
     * @param int $contextid Optional Moodle context ID for the AI action.
     * @param int $userid Optional Moodle user ID triggering the AI action.
     * @return string The generated text response.
     */
    public function generate(string $prompt, int $contextid = 0, int $userid = 0): string;

    /**
     * List available AI providers/models.
     *
     * @return array List of available provider/model information.
     */
    public function list_models(): array;

    /**
     * Check if the provider is available.
     *
     * @return bool
     */
    public function is_available(): bool;
}
