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

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Unit tests for {@see \local_essay_ai_grader\prompt_builder}.
 *
 * @package    local_essay_ai_grader
 * @category   test
 * @copyright  2026 Mihail Croitor <mcroitor@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(prompt_builder::class)]
final class prompt_builder_test extends \advanced_testcase {

    public function test_build_substitutes_all_placeholders(): void {
        $this->resetAfterTest();

        set_config(
            'system_prompt_template',
            'Q={{question}}|R={{rubric}}|A={{answer}}|M={{maxscore}}',
            'local_essay_ai_grader'
        );

        $prompt = prompt_builder::build(
            '<p>Explain photosynthesis.</p>',
            '<p>Check chlorophyll and light reactions.</p>',
            '<p>Plants convert sunlight into chemical energy.</p>',
            7.5,
            false
        );

        $this->assertSame(
            'Q=Explain photosynthesis.|R=Check chlorophyll and light reactions.|A=Plants convert sunlight into chemical energy.|M=7.5',
            $prompt
        );
    }

    public function test_build_formats_integer_and_zero_maxscore(): void {
        $this->resetAfterTest();

        set_config('system_prompt_template', 'Max={{maxscore}}', 'local_essay_ai_grader');

        $this->assertSame('Max=10', prompt_builder::build('Q', 'R', 'A', 10.0, false));
        $this->assertSame('Max=0', prompt_builder::build('Q', 'R', 'A', -3.0, false));
    }

    #[DataProvider('empty_graderinfo_provider')]
    public function test_resolve_rubric_falls_back_to_default_on_empty_graderinfo(?string $graderinfo): void {
        $this->resetAfterTest();

        set_config('default_rubric', 'Default Fallback Rubric', 'local_essay_ai_grader');

        $resolved = prompt_builder::resolve_rubric(null, $graderinfo);
        $this->assertSame('Default Fallback Rubric', $resolved);
    }

    public static function empty_graderinfo_provider(): array {
        return [
            'null' => [null],
            'empty string' => [''],
            'whitespace' => ["   \n\t  "],
            'empty paragraph br' => ['<p><br></p>'],
            'empty paragraph nbsp' => ['<p>&nbsp;</p>'],
            'empty div with self closing br' => ['<div>  <br/>  </div>'],
        ];
    }

    public function test_resolve_rubric_precedence_and_html_stripping(): void {
        $this->resetAfterTest();

        set_config('default_rubric', 'Default Rubric', 'local_essay_ai_grader');

        $this->assertSame(
            'Teacher Override',
            prompt_builder::resolve_rubric('<p>Teacher Override</p>', '<p>Question Grader Info</p>')
        );

        $this->assertSame(
            'Question Grader Info',
            prompt_builder::resolve_rubric('<p><br></p>', '<p>Question Grader Info</p>')
        );
    }

    public function test_sanitize_text_strips_html_scripts_and_styles(): void {
        $raw = '<style>body{color:red}</style><p>Hello&nbsp;world</p><script>alert("xss")</script><ul><li>Point A</li></ul>';
        $clean = prompt_builder::sanitize_text($raw, false);

        $this->assertStringContainsString('Hello world', $clean);
        $this->assertStringContainsString('Point A', $clean);
        $this->assertStringNotContainsString('<script>', $clean);
        $this->assertStringNotContainsString('alert', $clean);
        $this->assertStringNotContainsString('color:red', $clean);
        $this->assertStringNotContainsString('<p>', $clean);
    }

    public function test_sanitize_text_redacts_pii_while_preserving_dates_years_and_scores(): void {
        $essay = '<p>Submitted by student.name+1@university.edu, phone +373 69 123 456 or (555) 123-4567 or 069123456. '
            . 'Student ID: STU-2026-01, Matricol nr: M98765, IDNP: 2001234567890. '
            . 'In 1999 and 2026-11-19 (also 19-11-2026), the score was 8/10 or 4.5/5.</p>';

        $redacted = prompt_builder::sanitize_text($essay, true);

        $this->assertStringNotContainsString('student.name+1@university.edu', $redacted);
        $this->assertStringNotContainsString('+373 69 123 456', $redacted);
        $this->assertStringNotContainsString('(555) 123-4567', $redacted);
        $this->assertStringNotContainsString('069123456', $redacted);
        $this->assertStringNotContainsString('STU-2026-01', $redacted);
        $this->assertStringNotContainsString('M98765', $redacted);
        $this->assertStringNotContainsString('2001234567890', $redacted);
        $this->assertStringContainsString('[REDACTED]', $redacted);

        // Years, dates, and scores must remain intact.
        $this->assertStringContainsString('1999', $redacted);
        $this->assertStringContainsString('2026-11-19', $redacted);
        $this->assertStringContainsString('19-11-2026', $redacted);
        $this->assertStringContainsString('8/10', $redacted);
        $this->assertStringContainsString('4.5/5', $redacted);
    }

    public function test_sanitize_text_does_not_redact_when_disabled(): void {
        $essay = '<p>Contact me at student@example.com or +373 69 123 456.</p>';
        $unredacted = prompt_builder::sanitize_text($essay, false);

        $this->assertStringContainsString('student@example.com', $unredacted);
        $this->assertStringContainsString('+373 69 123 456', $unredacted);
        $this->assertStringNotContainsString('[REDACTED]', $unredacted);
    }

    public function test_build_rubric_prompt_substitutes_placeholders(): void {
        $this->resetAfterTest();

        set_config(
            'rubric_prompt_template',
            'Design rubric for: {{question}} (Total: {{maxscore}} pts)',
            'local_essay_ai_grader'
        );

        $prompt = prompt_builder::build_rubric_prompt('<p>Discuss <strong>climate change</strong>.</p>', 15.0);
        $this->assertSame('Design rubric for: Discuss CLIMATE CHANGE. (Total: 15 pts)', $prompt);
    }
}
