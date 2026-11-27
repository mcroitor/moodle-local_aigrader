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
 * Prompt builder for essay grading and rubric suggestion.
 *
 * @package    local_essay_ai_grader
 * @copyright  2026 Mihail Croitor <mcroitor@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_essay_ai_grader;

defined('MOODLE_INTERNAL') || die();

/**
 * Constructs sanitized prompts for AI grading and rubric generation.
 */
class prompt_builder {

    /**
     * Convert HTML input to clean plain text and optionally strip PII.
     *
     * @param string $html Raw HTML or plain text input.
     * @param bool $strippii Whether to redact emails, phone numbers, and student ID markers.
     * @return string Cleaned plain text.
     */
    public static function sanitize_text(string $html, bool $strippii = false): string {
        if ($html === '') {
            return '';
        }

        // Remove script and style blocks completely before converting HTML to text.
        $text = preg_replace('/<script\b[^>]*>.*?<\/script>/is', ' ', $html) ?? $html;
        $text = preg_replace('/<style\b[^>]*>.*?<\/style>/is', ' ', $text) ?? $text;

        if (function_exists('html_to_text')) {
            $text = html_to_text($text, 0, false);
        } else {
            $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        // Normalize line endings, non-breaking spaces, and excessive whitespace.
        $text = str_replace(["\r\n", "\r", "\xc2\xa0"], ["\n", "\n", ' '], $text);
        $text = preg_replace('/[ \t]+/u', ' ', $text) ?? $text;
        $text = preg_replace('/ *\n */u', "\n", $text) ?? $text;
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;
        $text = trim($text);

        if ($strippii && $text !== '') {
            $text = self::redact_pii($text);
        }

        return $text;
    }

    /**
     * Resolve the effective grading rubric from override, question graderinfo, or default setting.
     *
     * @param string|null $override Optional rubric override supplied by teacher.
     * @param string|null $graderinfo Question graderinfo (may be empty HTML like "<p><br></p>").
     * @return string Sanitized rubric text.
     */
    public static function resolve_rubric(?string $override, ?string $graderinfo): string {
        if ($override !== null) {
            $cleanoverride = self::sanitize_text($override, false);
            if ($cleanoverride !== '') {
                return $cleanoverride;
            }
        }

        if ($graderinfo !== null) {
            $cleangraderinfo = self::sanitize_text($graderinfo, false);
            if ($cleangraderinfo !== '') {
                return $cleangraderinfo;
            }
        }

        return self::sanitize_text(plugin::get_default_rubric(), false);
    }

    /**
     * Build a grading prompt from question, rubric, student answer, and max score.
     *
     * @param string $question The essay question text.
     * @param string $rubric The grading rubric.
     * @param string $answer The student's answer.
     * @param float $maxscore Maximum achievable score for the question.
     * @param bool|null $strippii Override PII stripping setting (null uses plugin config).
     * @return string The constructed prompt.
     */
    public static function build(
        string $question,
        string $rubric,
        string $answer,
        float $maxscore = 10.0,
        ?bool $strippii = null
    ): string {
        $strippii = $strippii ?? plugin::is_pii_stripping_enabled();

        $cleanquestion = self::sanitize_text($question, false);
        $cleanrubric = self::sanitize_text($rubric, false);
        $cleananswer = self::sanitize_text($answer, $strippii);
        $maxscorestr = self::format_maxscore($maxscore);

        $template = plugin::get_system_prompt_template();

        return strtr($template, [
            '{{question}}' => $cleanquestion,
            '{{rubric}}' => $cleanrubric,
            '{{answer}}' => $cleananswer,
            '{{maxscore}}' => $maxscorestr,
        ]);
    }

    /**
     * Build a prompt for suggesting a grading rubric from a question.
     *
     * @param string $question The essay question text.
     * @param float $maxscore Maximum achievable score for the question.
     * @return string The constructed prompt.
     */
    public static function build_rubric_prompt(string $question, float $maxscore = 10.0): string {
        $cleanquestion = self::sanitize_text($question, false);
        $maxscorestr = self::format_maxscore($maxscore);

        $template = plugin::get_rubric_prompt_template();

        return strtr($template, [
            '{{question}}' => $cleanquestion,
            '{{maxscore}}' => $maxscorestr,
        ]);
    }

    /**
     * Redact obvious personally identifiable information from text.
     *
     * Redacts email addresses, phone numbers (7-15 digits with separators or leading +),
     * and common student ID markers while avoiding false positives on years/dates/scores.
     *
     * @param string $text Plain text input.
     * @return string Redacted text.
     */
    private static function redact_pii(string $text): string {
        // 1. Email addresses.
        $text = preg_replace(
            '/[a-zA-Z0-9._%+\-]+@[a-zA-Z0-9.\-]+\.[a-zA-Z]{2,}/u',
            '[REDACTED]',
            $text
        ) ?? $text;

        // 2. Student ID markers (e.g., "Student ID: 12345", "ID number: STU-99", "Matricol: M12345").
        $text = preg_replace(
            '/\b(?:student\s*id|id\s*number|matricol(?:\s*nr\.?|\s*no\.?)?|idnp|cnp)(?:\s*[:#\-]\s*[a-zA-Z0-9\-\/_]+|\s+(?=[a-zA-Z0-9\-\/_]*\d)[a-zA-Z0-9\-\/_]+)/iu',
            '[REDACTED]',
            $text
        ) ?? $text;

        // 3. Phone numbers:
        //    - International format starting with '+' and 7..15 digits with optional separators.
        //    - Parenthesized area codes like (555) 123-4567 or 8 (800) 555-35-35.
        //    - Multi-group numbers with 3+ groups separated by spaces/hyphens (skipping ISO/common dates).
        //    - National numbers starting with 0 and 8..14 consecutive digits (e.g. 069123456).
        $phonepattern = '/(?<!\w)(?:'
            . '\+\d(?:[\s\-\.\(\)]*\d){6,14}'
            . '|(?:\d{1,3}[\s\-]*)?\(\d{2,5}\)[\s\-]*\d{2,4}(?:[\s\-]*\d{2,4}){1,3}'
            . '|\d{2,4}(?:[\s\-]\d{2,4}){2,4}'
            . '|0\d{7,14}'
            . ')(?!\w)/u';

        $text = preg_replace_callback($phonepattern, static function (array $matches): string {
            $candidate = $matches[0];

            // Avoid redacting standard calendar dates such as 2026-11-19 or 19-11-2026.
            if (preg_match('/^(?:\d{4}-\d{2}-\d{2}|\d{2}-\d{2}-\d{4})$/', $candidate)) {
                return $candidate;
            }

            $digits = preg_replace('/\D/', '', $candidate) ?? '';
            $digitcount = strlen($digits);
            if ($digitcount >= 7 && $digitcount <= 15) {
                return '[REDACTED]';
            }

            return $candidate;
        }, $text) ?? $text;

        return $text;
    }

    /**
     * Format maximum score cleanly (e.g., 10.0 -> "10", 7.5 -> "7.5").
     *
     * @param float $maxscore Maximum score.
     * @return string
     */
    private static function format_maxscore(float $maxscore): string {
        $normalized = max(0.0, round($maxscore, 2));
        $formatted = rtrim(rtrim(number_format($normalized, 2, '.', ''), '0'), '.');
        return ($formatted === '-0' || $formatted === '') ? '0' : $formatted;
    }
}
