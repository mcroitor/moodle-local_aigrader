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
 * AI Provider implementation using Moodle core_ai subsystem.
 *
 * Configure AI providers (Ollama, OpenAI, Azure AI, etc.) in
 * Site Administration > AI > Providers.
 *
 * @package    local_essay_ai_grader
 * @copyright  2026 Mihail Croitor <mcroitor@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_essay_ai_grader\ai_providers;

defined('MOODLE_INTERNAL') || die();

class core_ai_provider implements provider_interface {

    /** @var int */
    private int $contextid;

    /** @var int */
    private int $userid;

    /**
     * Constructor.
     *
     * @param int $contextid Context ID for the AI action.
     * @param int $userid User ID making the request.
     */
    public function __construct(int $contextid = 0, int $userid = 0) {
        $this->contextid = $contextid;
        $this->userid = $userid;
    }

    /**
     * {@inheritdoc}
     *
     * @throws \moodle_exception When the AI subsystem returns an unsuccessful response.
     */
    public function generate(string $prompt, int $contextid = 0, int $userid = 0): string {
        global $USER;

        $resolvedcontextid = $contextid > 0
            ? $contextid
            : ($this->contextid > 0 ? $this->contextid : \context_system::instance()->id);

        $resolveduserid = $userid > 0
            ? $userid
            : ($this->userid > 0 ? $this->userid : (int)$USER->id);

        $aimanager = \core\di::get(\core_ai\manager::class);

        $action = new \core_ai\aiactions\generate_text(
            contextid: $resolvedcontextid,
            userid: $resolveduserid,
            prompttext: $prompt
        );

        $response = $aimanager->process_action($action);

        if (!$response->get_success()) {
            throw new \moodle_exception(
                'ai_provider_error',
                'local_essay_ai_grader',
                '',
                $response->get_errormessage()
            );
        }

        return (string)($response->get_response_data()['generatedcontent'] ?? '');
    }

    /**
     * {@inheritdoc}
     */
    public function list_models(): array {
        $aimanager = \core\di::get(\core_ai\manager::class);

        $providers = [];
        if (method_exists($aimanager, 'get_provider_instances')) {
            $providers = $aimanager->get_provider_instances();
        } else if (method_exists($aimanager, 'get_sorted_providers')) {
            $providers = $aimanager->get_sorted_providers();
        }

        $models = [];
        if (!is_iterable($providers)) {
            return $models;
        }

        foreach ($providers as $provider) {
            if (method_exists($provider, 'get_name')) {
                $name = $provider->get_name();
            } else {
                $name = $provider->name ?? '';
            }

            if (method_exists($provider, 'is_enabled')) {
                $enabled = $provider->is_enabled();
            } else {
                $enabled = $provider->enabled ?? true;
            }

            $models[] = [
                'name' => (string)$name,
                'enabled' => (bool)$enabled,
            ];
        }

        return $models;
    }

    /**
     * {@inheritdoc}
     */
    public function is_available(): bool {
        $aimanager = \core\di::get(\core_ai\manager::class);
        return $aimanager->is_action_available(\core_ai\aiactions\generate_text::class);
    }
}
