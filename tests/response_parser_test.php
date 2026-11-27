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

/**
 * Unit tests for {@see \local_essay_ai_grader\response_parser}.
 *
 * @package    local_essay_ai_grader
 * @category   test
 * @copyright  2026 Mihail Croitor <mcroitor@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(response_parser::class)]
final class response_parser_test extends \advanced_testcase {

    public function test_parse_raw_json_with_strengths_and_improvements(): void {
        $raw = json_encode([
            'feedback' => "Strong thesis statement.\n\nExpand the conclusion.",
            'score' => '8/10',
            'strengths' => ['Clear structure', 'Relevant evidence'],
            'areas_for_improvement' => ['Deeper counterargument'],
        ]);

        $parsed = response_parser::parse($raw, 10.0);

        $this->assertSame('8/10', $parsed['score']);
        $this->assertSame(8.0, $parsed['score_earned']);
        $this->assertSame(10.0, $parsed['score_max']);
        $this->assertSame(['Clear structure', 'Relevant evidence'], $parsed['strengths']);
        $this->assertSame(['Deeper counterargument'], $parsed['areas_for_improvement']);
        $this->assertStringContainsString('<p>Strong thesis statement.</p>', $parsed['feedback']);
        $this->assertStringContainsString('<p>Expand the conclusion.</p>', $parsed['feedback']);
        $this->assertStringContainsString('<ul><li>Clear structure</li><li>Relevant evidence</li></ul>', $parsed['feedback']);
        $this->assertStringContainsString('<ul><li>Deeper counterargument</li></ul>', $parsed['feedback']);
    }

    public function test_parse_markdown_fenced_json(): void {
        $raw = "```json\n"
            . '{"feedback": "Well argued.", "score": "4.5/5", "strengths": ["Concise"], "areas_for_improvement": []}'
            . "\n```";

        $parsed = response_parser::parse($raw, 5.0);

        $this->assertSame('4.5/5', $parsed['score']);
        $this->assertSame(4.5, $parsed['score_earned']);
        $this->assertSame(5.0, $parsed['score_max']);
        $this->assertSame('Well argued.', $parsed['feedback_raw']);
        $this->assertStringContainsString('<p>Well argued.</p>', $parsed['feedback']);
    }

    public function test_parse_prose_wrapped_json_with_stray_braces(): void {
        $raw = 'Assistant note {internal: v1} — here is your grading JSON: '
            . '{"feedback": "Good analysis with {brackets} inside.", "score": "7.5/10", '
            . '"strengths": ["Cohesion"], "areas_for_improvement": ["Citations"]} '
            . 'End of message {done}.';

        $parsed = response_parser::parse($raw, 10.0);

        $this->assertSame('7.5/10', $parsed['score']);
        $this->assertSame(7.5, $parsed['score_earned']);
        $this->assertSame('Good analysis with {brackets} inside.', $parsed['feedback_raw']);
        $this->assertSame(['Cohesion'], $parsed['strengths']);
        $this->assertSame(['Citations'], $parsed['areas_for_improvement']);
    }

    public function test_parse_scales_and_clamps_scores(): void {
        // 8/10 scaled onto a 5-point question -> 4/5.
        $scaled = response_parser::parse('{"feedback": "Nice", "score": "8/10"}', 5.0);
        $this->assertSame('4/5', $scaled['score']);
        $this->assertSame(4.0, $scaled['score_earned']);
        $this->assertSame(5.0, $scaled['score_max']);

        // Overflow clamped to maxScore.
        $overflow = response_parser::parse('{"feedback": "Great", "score": "15/10"}', 10.0);
        $this->assertSame('10/10', $overflow['score']);
        $this->assertSame(10.0, $overflow['score_earned']);

        // Negative numeric score clamped to 0.
        $negative = response_parser::parse(json_encode(['feedback' => 'Weak', 'score' => -3]), 10.0);
        $this->assertSame('0/10', $negative['score']);
        $this->assertSame(0.0, $negative['score_earned']);

        // Zero denominator safely handled without division by zero.
        $zerodenom = response_parser::parse('{"feedback": "Zero", "score": "5/0"}', 10.0);
        $this->assertSame('0/10', $zerodenom['score']);
        $this->assertSame(0.0, $zerodenom['score_earned']);
    }

    public function test_parse_fallback_for_non_json_and_malformed_json(): void {
        $text = "The essay addresses the prompt clearly.\nScore: 6.5 / 10";
        $parsed = response_parser::parse($text, 10.0);

        $this->assertSame('6.5/10', $parsed['score']);
        $this->assertSame(6.5, $parsed['score_earned']);
        $this->assertSame('The essay addresses the prompt clearly.', $parsed['feedback_raw']);
        $this->assertSame([], $parsed['strengths']);
        $this->assertSame([], $parsed['areas_for_improvement']);

        // Malformed JSON should fall back cleanly without errors.
        $malformed = '{"feedback": "Broken JSON, "score": "3/5"';
        $fallback = response_parser::parse($malformed, 5.0);
        $this->assertSame('3/5', $fallback['score']);
        $this->assertSame(3.0, $fallback['score_earned']);
    }

    public function test_parse_sanitizes_xss_payloads(): void {
        $raw = json_encode([
            'feedback' => 'Good job <script>alert("xss")</script><img src="x" onerror="alert(1)">',
            'score' => '9/10',
            'strengths' => ['<script>stealCookies()</script>Clear focus'],
            'areas_for_improvement' => ['<iframe src="javascript:alert(1)"></iframe>More detail'],
        ]);

        $parsed = response_parser::parse($raw, 10.0);

        $this->assertStringNotContainsString('<script>', $parsed['feedback']);
        $this->assertStringNotContainsString('<img', $parsed['feedback']);
        $this->assertStringNotContainsString('<iframe', $parsed['feedback']);
        $this->assertStringContainsString('&lt;script&gt;', $parsed['feedback']);
        $this->assertStringContainsString('&lt;img', $parsed['feedback']);
    }
}
