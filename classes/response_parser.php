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
 * Response parser for AI-generated essay feedback.
 *
 * @package    local_essay_ai_grader
 * @copyright  2026 Mihail Croitor <mcroitor@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_essay_ai_grader;

defined('MOODLE_INTERNAL') || die();

/**
 * Parses LLM grading responses into sanitized HTML feedback and normalized scores.
 */
class response_parser {

    /**
     * Parse the AI response and extract feedback, score, and structured lists.
     *
     * @param string $response Raw response from AI.
     * @param float $maxScore Maximum possible score for the question.
     * @return array{
     *     feedback: string,
     *     feedback_raw: string,
     *     score: string,
     *     score_earned: float,
     *     score_max: float,
     *     strengths: string[],
     *     areas_for_improvement: string[]
     * }
     */
    public static function parse(string $response, float $maxScore = 10.0): array {
        $response = trim($response);
        $maxScore = max(0.0, round($maxScore, 2));

        $json = self::extract_json($response);
        if ($json !== null) {
            return self::parse_json($json, $maxScore);
        }

        return self::parse_fallback($response, $maxScore);
    }

    /**
     * Extract the first valid outermost balanced JSON object from response text.
     *
     * Handles raw JSON, markdown code fences (```json ... ```), and prose containing
     * unrelated curly braces outside the JSON payload.
     *
     * @param string $response Raw response text.
     * @return array|null Decoded JSON associative array or null.
     */
    private static function extract_json(string $response): ?array {
        if ($response === '') {
            return null;
        }

        // First try direct decode on raw trimmed response.
        $decoded = json_decode($response, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            return $decoded;
        }

        // Strip markdown code fence markers while preserving contents.
        $stripped = preg_replace('/```(?:json)?\s*/i', '', $response) ?? $response;
        $stripped = str_replace('```', '', $stripped);
        $stripped = trim($stripped);

        $decoded = json_decode($stripped, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            return $decoded;
        }

        // String-aware balanced brace scan across candidate '{' positions.
        $len = strlen($stripped);
        $offset = 0;
        while ($offset < $len) {
            $start = strpos($stripped, '{', $offset);
            if ($start === false) {
                break;
            }

            $depth = 0;
            $instring = false;
            $escape = false;
            $end = null;

            for ($i = $start; $i < $len; $i++) {
                $ch = $stripped[$i];
                if ($instring) {
                    if ($escape) {
                        $escape = false;
                    } else if ($ch === '\\') {
                        $escape = true;
                    } else if ($ch === '"') {
                        $instring = false;
                    }
                    continue;
                }

                if ($ch === '"') {
                    $instring = true;
                } else if ($ch === '{') {
                    $depth++;
                } else if ($ch === '}') {
                    $depth--;
                    if ($depth === 0) {
                        $end = $i;
                        break;
                    }
                }
            }

            if ($end !== null) {
                $candidate = substr($stripped, $start, $end - $start + 1);
                $decoded = json_decode($candidate, true);
                if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                    return $decoded;
                }
            }

            $offset = $start + 1;
        }

        return null;
    }

    /**
     * Parse structured JSON response into the normalized output contract.
     *
     * @param array $data Parsed JSON data.
     * @param float $maxScore Maximum possible score.
     * @return array
     */
    private static function parse_json(array $data, float $maxScore): array {
        $rawfeedback = '';
        if (isset($data['feedback']) && is_scalar($data['feedback'])) {
            $rawfeedback = trim((string) $data['feedback']);
        }

        $scoreinput = $data['score'] ?? '';
        $scoreparts = self::extract_score($scoreinput, $maxScore, true);

        $strengths = self::normalize_string_list($data['strengths'] ?? []);
        $improvements = self::normalize_string_list($data['areas_for_improvement'] ?? []);

        $htmlfeedback = self::format_feedback_html($rawfeedback, $strengths, $improvements);

        return [
            'feedback' => $htmlfeedback,
            'feedback_raw' => $rawfeedback,
            'score' => $scoreparts['display'],
            'score_earned' => $scoreparts['earned'],
            'score_max' => $scoreparts['max'],
            'strengths' => $strengths,
            'areas_for_improvement' => $improvements,
        ];
    }

    /**
     * Fallback parser for non-JSON responses.
     *
     * @param string $response Raw response text.
     * @param float $maxScore Maximum possible score.
     * @return array
     */
    private static function parse_fallback(string $response, float $maxScore): array {
        $scoreparts = self::extract_score($response, $maxScore, false);

        $cleaned = preg_replace(
            '/^(?:Score|Grade|Mark|Points|Балл|Оценка|Scor|Nota)\s*:\s*\d+(?:[.,]\d+)?\s*[\/:]\s*\d+(?:[.,]\d+)?\s*$/mi',
            '',
            $response
        ) ?? $response;
        $cleaned = trim($cleaned);
        $rawfeedback = $cleaned !== '' ? $cleaned : $response;

        return [
            'feedback' => self::format_feedback_html($rawfeedback, [], []),
            'feedback_raw' => $rawfeedback,
            'score' => $scoreparts['display'],
            'score_earned' => $scoreparts['earned'],
            'score_max' => $scoreparts['max'],
            'strengths' => [],
            'areas_for_improvement' => [],
        ];
    }

    /**
     * Extract and normalize score against the question's maximum score.
     *
     * @param mixed $scoreInput Score text or number from AI output.
     * @param float $maxScore Target maximum score.
     * @param bool $allowplainnumber Whether a bare number (e.g. "7.5" or 8) is accepted.
     * @return array{display: string, earned: float, max: float}
     */
    private static function extract_score(mixed $scoreInput, float $maxScore, bool $allowplainnumber): array {
        $earned = 0.0;
        $parsedmax = $maxScore;
        $matched = false;

        if (is_int($scoreInput) || is_float($scoreInput)) {
            $earned = (float) $scoreInput;
            $parsedmax = $maxScore;
            $matched = true;
        } else if (is_string($scoreInput)) {
            $text = trim($scoreInput);

            if (preg_match('/(\d+(?:[.,]\d+)?)\s*[\/:]\s*(\d+(?:[.,]\d+)?)/u', $text, $matches)) {
                $earned = (float) str_replace(',', '.', $matches[1]);
                $parsedmax = (float) str_replace(',', '.', $matches[2]);
                $matched = true;
            } else if ($allowplainnumber && preg_match('/^\s*(\d+(?:[.,]\d+)?)\s*$/u', $text, $matches)) {
                $earned = (float) str_replace(',', '.', $matches[1]);
                $parsedmax = $maxScore;
                $matched = true;
            }
        }

        if ($matched && $maxScore > 0.0) {
            if ($parsedmax > 0.0) {
                if (abs($parsedmax - $maxScore) > 0.001) {
                    $earned = round($earned * ($maxScore / $parsedmax), 2);
                } else {
                    $earned = round($earned, 2);
                }
            } else {
                $earned = 0.0;
            }
            $earned = max(0.0, min($earned, $maxScore));
        } else {
            $earned = 0.0;
        }

        return [
            'display' => self::format_number($earned) . '/' . self::format_number($maxScore),
            'earned' => $earned,
            'max' => $maxScore,
        ];
    }

    /**
     * Normalize an array of strengths or improvement points into clean strings.
     *
     * @param mixed $items Raw value from JSON.
     * @return string[]
     */
    private static function normalize_string_list(mixed $items): array {
        if (!is_array($items)) {
            return [];
        }

        $result = [];
        foreach ($items as $item) {
            if (!is_scalar($item)) {
                continue;
            }
            $clean = trim((string) $item);
            if ($clean !== '') {
                $result[] = $clean;
            }
        }

        return $result;
    }

    /**
     * Format plain-text feedback and structured lists into sanitized HTML.
     *
     * @param string $rawfeedback Main feedback text.
     * @param string[] $strengths List of strengths.
     * @param string[] $improvements List of areas for improvement.
     * @return string Sanitized HTML safe for Moodle TinyMCE/comment editor.
     */
    private static function format_feedback_html(string $rawfeedback, array $strengths, array $improvements): string {
        $parts = [];

        $normalized = str_replace(["\r\n", "\r"], "\n", trim($rawfeedback));
        if ($normalized !== '') {
            $paragraphs = preg_split("/\n{2,}/", $normalized) ?: [$normalized];
            foreach ($paragraphs as $paragraph) {
                $paragraph = trim($paragraph);
                if ($paragraph === '') {
                    continue;
                }
                $lines = array_map(static fn(string $line): string => self::escape_html($line), explode("\n", $paragraph));
                $parts[] = '<p>' . implode('<br>', $lines) . '</p>';
            }
        }

        if (!empty($strengths)) {
            $heading = self::get_section_heading('feedback_strengths', 'Strengths');
            $items = array_map(
                static fn(string $item): string => '<li>' . self::escape_html($item) . '</li>',
                $strengths
            );
            $parts[] = '<h4>' . self::escape_html($heading) . '</h4><ul>' . implode('', $items) . '</ul>';
        }

        if (!empty($improvements)) {
            $heading = self::get_section_heading('feedback_improvements', 'Areas for Improvement');
            $items = array_map(
                static fn(string $item): string => '<li>' . self::escape_html($item) . '</li>',
                $improvements
            );
            $parts[] = '<h4>' . self::escape_html($heading) . '</h4><ul>' . implode('', $items) . '</ul>';
        }

        $html = implode("\n", $parts);
        if ($html === '') {
            return '';
        }

        if (function_exists('clean_text')) {
            return clean_text($html, FORMAT_HTML);
        }

        return $html;
    }

    /**
     * Escape plain text for safe inclusion in HTML tags.
     *
     * @param string $text Plain text.
     * @return string Escaped HTML text.
     */
    private static function escape_html(string $text): string {
        if (function_exists('s')) {
            return s($text);
        }
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Resolve localized heading with safe fallback when string manager is unavailable.
     *
     * @param string $key Language string key.
     * @param string $fallback Fallback text.
     * @return string
     */
    private static function get_section_heading(string $key, string $fallback): string {
        if (function_exists('get_string')) {
            return get_string($key, 'local_essay_ai_grader');
        }
        return $fallback;
    }

    /**
     * Format a numeric score cleanly (e.g., 4.0 -> "4", 7.50 -> "7.5").
     *
     * @param float $value Numeric value.
     * @return string
     */
    private static function format_number(float $value): string {
        $formatted = rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
        return ($formatted === '-0' || $formatted === '') ? '0' : $formatted;
    }
}
