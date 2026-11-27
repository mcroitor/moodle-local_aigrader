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

namespace local_essay_ai_grader;

use local_essay_ai_grader\ai_providers\core_ai_provider;
use local_essay_ai_grader\ai_providers\manager;
use local_essay_ai_grader\ai_providers\ollama_provider;
use local_essay_ai_grader\ai_providers\provider_interface;

use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Unit tests for AI provider manager and Moodle core_ai provider wrapper.
 *
 * @package    local_essay_ai_grader
 * @category   test
 * @copyright  2026 Mihail Croitor <mcroitor@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(manager::class)]
#[CoversClass(core_ai_provider::class)]
final class ai_provider_test extends \advanced_testcase {

    protected function tearDown(): void {
        manager::reset();
        \core\di::reset_container();
        parent::tearDown();
    }

    public function test_manager_set_provider_and_reset(): void {
        $mock = new class implements provider_interface {
            public function generate(string $prompt, int $contextid = 0, int $userid = 0): string {
                return '{"feedback":"Mocked","score":"9/10"}';
            }

            public function list_models(): array {
                return [['name' => 'mock-llm', 'enabled' => true]];
            }

            public function is_available(): bool {
                return true;
            }
        };

        manager::set_provider($mock);
        $this->assertSame($mock, manager::get_provider());
        $this->assertSame('{"feedback":"Mocked","score":"9/10"}', manager::get_provider()->generate('Hello'));

        manager::reset();
        $default = manager::get_provider();
        $this->assertInstanceOf(core_ai_provider::class, $default);
        $this->assertNotSame($mock, $default);
    }

    public function test_ollama_provider_alias_extends_core_ai_provider(): void {
        $alias = new ollama_provider();
        $this->assertInstanceOf(core_ai_provider::class, $alias);
        $this->assertInstanceOf(provider_interface::class, $alias);
    }

    public function test_core_ai_provider_generate_success_and_error_handling(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $systemcontext = \context_system::instance();

        // 1. Successful generation via Moodle core_ai\manager DI container.
        $successresponse = new \core_ai\aiactions\responses\response_generate_text(success: true);
        $successresponse->set_response_data(['generatedcontent' => '{"feedback":"Great essay","score":"8/10"}']);

        $mockaimanager = $this->createMock(\core_ai\manager::class);
        $mockaimanager->expects($this->once())
            ->method('process_action')
            ->with($this->callback(function ($action) use ($systemcontext): bool {
                if (!($action instanceof \core_ai\aiactions\generate_text)) {
                    return false;
                }
                $prop = new \ReflectionProperty(\core_ai\aiactions\generate_text::class, 'contextid');
                return (int)$prop->getValue($action) === (int)$systemcontext->id;
            }))
            ->willReturn($successresponse);
        $mockaimanager->method('is_action_available')
            ->with(\core_ai\aiactions\generate_text::class)
            ->willReturn(true);

        $fakeprovider = new class {
            public bool $enabled = true;
            public function get_name(): string {
                return 'Ollama Test Instance';
            }
        };
        $mockaimanager->method('get_provider_instances')->willReturn([$fakeprovider]);

        \core\di::set(\core_ai\manager::class, $mockaimanager);

        $provider = new core_ai_provider($systemcontext->id, 2);
        $this->assertTrue($provider->is_available());
        $this->assertSame('{"feedback":"Great essay","score":"8/10"}', $provider->generate('Test prompt'));
        $this->assertSame([['name' => 'Ollama Test Instance', 'enabled' => true]], $provider->list_models());

        // 2. Failed response throws moodle_exception with provider error message.
        $failresponse = new \core_ai\aiactions\responses\response_generate_text(
            success: false,
            errorcode: 503,
            error: 'service_unavailable',
            errormessage: 'Provider unavailable'
        );

        $failingmanager = $this->createMock(\core_ai\manager::class);
        $failingmanager->expects($this->once())
            ->method('process_action')
            ->willReturn($failresponse);
        \core\di::set(\core_ai\manager::class, $failingmanager);

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage('Provider unavailable');
        $provider->generate('Test prompt');
    }
}
