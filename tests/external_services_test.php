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

use core_external\external_api;
use local_essay_ai_grader\ai_providers\manager;
use local_essay_ai_grader\ai_providers\provider_interface;
use local_essay_ai_grader\external\get_bulk_status;
use local_essay_ai_grader\external\get_models;
use local_essay_ai_grader\external\grade_essay;
use local_essay_ai_grader\external\queue_bulk_grading;
use local_essay_ai_grader\external\suggest_rubric;
use local_essay_ai_grader\privacy\provider as privacy_provider;
use local_essay_ai_grader\task\grade_essay_adhoc_task;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/quiz/locallib.php');
require_once($CFG->dirroot . '/question/engine/lib.php');

/**
 * Integration tests for external web services, bulk grading, quota, observer, and privacy API.
 *
 * @package    local_essay_ai_grader
 * @category   test
 * @copyright  2026 Mihail Croitor <mcroitor@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class external_services_test extends \advanced_testcase {

    protected function tearDown(): void {
        manager::reset();
        parent::tearDown();
    }

    /**
     * Install a deterministic mock AI provider capturing prompts.
     *
     * @param string $response Raw response to return from generate().
     * @return object Capturing mock instance with $lastprompt property.
     */
    private function install_mock_provider(string $response): object {
        $mock = new class($response) implements provider_interface {
            public string $lastprompt = '';
            private string $response;

            public function __construct(string $response) {
                $this->response = $response;
            }

            public function generate(string $prompt, int $contextid = 0, int $userid = 0): string {
                $this->lastprompt = $prompt;
                return $this->response;
            }

            public function list_models(): array {
                return [
                    ['name' => 'Mock Core AI Model', 'enabled' => true],
                ];
            }

            public function is_available(): bool {
                return true;
            }
        };

        manager::set_provider($mock);
        return $mock;
    }

    /**
     * Create a course, enrolled teacher/editingteacher/student, quiz with essay question, and submitted attempt.
     *
     * @param float $maxmark Question mark in quiz.
     * @param string $graderinfo Question graderinfo HTML.
     * @param string $studentanswer Submitted student essay HTML/text.
     * @return array Fixture data.
     */
    private function create_quiz_essay_fixture(
        float $maxmark = 5.0,
        string $graderinfo = '<p>Award 5 points for clear evidence.</p>',
        string $studentanswer = '<p>Solar energy reduces carbon emissions significantly.</p>'
    ): array {
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();

        $editingteacher = $gen->create_user(['username' => 'editteacher_' . uniqid()]);
        $teacher = $gen->create_user(['username' => 'teacher_' . uniqid()]);
        $student = $gen->create_user(['username' => 'student_' . uniqid()]);

        $gen->enrol_user($editingteacher->id, $course->id, 'editingteacher');
        $gen->enrol_user($teacher->id, $course->id, 'teacher');
        $gen->enrol_user($student->id, $course->id, 'student');

        $quizgen = $gen->get_plugin_generator('mod_quiz');
        $quiz = $quizgen->create_instance([
            'course' => $course->id,
            'grade' => $maxmark,
            'sumgrades' => $maxmark,
        ]);

        $cm = get_coursemodule_from_instance('quiz', $quiz->id, $course->id, false, MUST_EXIST);
        $coursecontext = \context_course::instance($course->id);
        $cmcontext = \context_module::instance($cm->id);

        /** @var \core_question_generator $qgen */
        $qgen = $gen->get_plugin_generator('core_question');
        $cat = $qgen->create_question_category(['contextid' => $coursecontext->id]);
        $question = $qgen->create_question('essay', null, [
            'category' => $cat->id,
            'name' => 'Climate Essay',
            'questiontext' => ['text' => '<p>Explain the impact of renewable energy.</p>', 'format' => FORMAT_HTML],
            'graderinfo' => ['text' => $graderinfo, 'format' => FORMAT_HTML],
            'defaultmark' => $maxmark,
        ]);

        quiz_add_quiz_question($question->id, $quiz, 1, $maxmark);

        // Start and submit a student attempt using mod_quiz attempt workflow.
        $this->setUser($student);
        $quizobj = \mod_quiz\quiz_settings::create($quiz->id, $student->id);
        $quba = \question_engine::make_questions_usage_by_activity('mod_quiz', $quizobj->get_context());
        $quba->set_preferred_behaviour($quizobj->get_quiz()->preferredbehaviour);

        $timenow = time();
        $attempt = quiz_create_attempt($quizobj, 1, false, $timenow, false, $student->id);
        $attempt = quiz_start_new_attempt($quizobj, $quba, $attempt, 1, $timenow);
        $attempt = quiz_attempt_save_started($quizobj, $quba, $attempt);

        $attemptobj = \mod_quiz\quiz_attempt::create($attempt->id);
        $attemptobj->process_submitted_actions($timenow, false, [
            1 => ['answer' => $studentanswer, 'answerformat' => FORMAT_HTML],
        ]);
        $attemptobj->process_submit($timenow, false);
        $attemptobj->process_grade_submission($timenow);

        return [
            'course' => $course,
            'coursecontext' => $coursecontext,
            'cm' => $cm,
            'cmcontext' => $cmcontext,
            'quiz' => $quiz,
            'question' => $question,
            'attempt' => $attempt,
            'qubaid' => (int)$attemptobj->get_uniqueid(),
            'slot' => 1,
            'editingteacher' => $editingteacher,
            'teacher' => $teacher,
            'student' => $student,
        ];
    }

    public function test_grade_essay_succeeds_for_teachers_and_preserves_human_in_the_loop(): void {
        global $DB;
        $this->resetAfterTest();

        $fixture = $this->create_quiz_essay_fixture(
            5.0,
            '<p>Check evidence and clarity.</p>',
            '<p>Renewable power replaces fossil fuels.</p>'
        );

        $aijson = json_encode([
            'feedback' => 'Well structured argument.',
            'score' => '8/10',
            'strengths' => ['Clear focus'],
            'areas_for_improvement' => ['Add statistics'],
        ]);
        $mock = $this->install_mock_provider($aijson);

        // Editing teacher executes grade_essay.
        $this->setUser($fixture['editingteacher']);
        $rawresult = grade_essay::execute($fixture['qubaid'], $fixture['slot']);
        $result = external_api::clean_returnvalue(grade_essay::execute_returns(), $rawresult);

        $this->assertTrue($result['success']);
        $this->assertSame('4/5', $result['score']); // 8/10 scaled to 5-point question.
        $this->assertEquals(4.0, $result['score_earned']);
        $this->assertEquals(5.0, $result['score_max']);
        $this->assertSame('ai_drafted', $result['status']);
        $this->assertFalse($result['sandbox']);
        $this->assertStringContainsString('Well structured argument.', $result['feedback']);
        $this->assertStringContainsString('Clear focus', $result['feedback']);

        // Verify prompt used server-side question text, graderinfo, answer, and maxscore.
        $this->assertStringContainsString('Explain the impact of renewable energy.', $mock->lastprompt);
        $this->assertStringContainsString('Check evidence and clarity.', $mock->lastprompt);
        $this->assertStringContainsString('Renewable power replaces fossil fuels.', $mock->lastprompt);
        $this->assertStringContainsString('5', $mock->lastprompt);

        // Verify audit log and status tables.
        $logs = $DB->get_records('local_essay_ai_logs', [
            'qubaid' => $fixture['qubaid'],
            'slot' => $fixture['slot'],
        ]);
        $this->assertCount(1, $logs);
        $log = reset($logs);
        $this->assertSame('grade_essay', $log->actiontype);
        $this->assertSame('success', $log->status);
        $this->assertEquals(0, (int)$log->sandbox);
        $this->assertEquals(4.0, (float)$log->suggested_score);

        $status = logger::get_status($fixture['qubaid'], $fixture['slot']);
        $this->assertNotNull($status);
        $this->assertSame('ai_drafted', $status->status);

        // Human-in-the-loop: numerical mark MUST NOT be assigned.
        $quba = \question_engine::load_questions_usage_by_activity($fixture['qubaid']);
        $qa = $quba->get_question_attempt($fixture['slot']);
        $this->assertEquals(\question_state::$needsgrading, $qa->get_state());
        $this->assertNull($qa->get_fraction());

        // Non-editing teacher is also allowed.
        $this->setUser($fixture['teacher']);
        $teacherresult = grade_essay::execute($fixture['qubaid'], $fixture['slot']);
        $this->assertTrue($teacherresult['success']);
    }

    public function test_student_rejected_from_all_external_services(): void {
        $this->resetAfterTest();
        $fixture = $this->create_quiz_essay_fixture();
        $this->install_mock_provider('{"feedback":"Nope","score":"1/5"}');

        $this->setUser($fixture['student']);

        $calls = [
            'grade_essay' => fn() => grade_essay::execute($fixture['qubaid'], $fixture['slot']),
            'suggest_rubric' => fn() => suggest_rubric::execute($fixture['coursecontext']->id, 'Essay prompt', 10.0),
            'get_models' => fn() => get_models::execute($fixture['coursecontext']->id),
            'queue_bulk_grading' => fn() => queue_bulk_grading::execute($fixture['quiz']->id, $fixture['cmcontext']->id),
            'get_bulk_status' => fn() => get_bulk_status::execute($fixture['quiz']->id, $fixture['cmcontext']->id),
        ];

        foreach ($calls as $name => $fn) {
            try {
                $fn();
                $this->fail("Expected required_capability_exception for student calling {$name}");
            } catch (\required_capability_exception $e) {
                $this->assertInstanceOf(\required_capability_exception::class, $e);
            }
        }
    }

    public function test_suggest_rubric_and_get_models_succeed_for_course_teacher(): void {
        global $DB;
        $this->resetAfterTest();

        $fixture = $this->create_quiz_essay_fixture();
        $mock = $this->install_mock_provider("Criteria:\n1. Thesis (5 pts)\n2. Evidence (5 pts)");

        $this->setUser($fixture['editingteacher']);

        $rubricres = external_api::clean_returnvalue(
            suggest_rubric::execute_returns(),
            suggest_rubric::execute($fixture['coursecontext']->id, '<p>Analyze industrial revolution.</p>', 10.0)
        );
        $this->assertTrue($rubricres['success']);
        $this->assertStringContainsString('Thesis (5 pts)', $rubricres['rubric']);
        $this->assertStringContainsString('Analyze industrial revolution.', $mock->lastprompt);

        $logs = $DB->get_records('local_essay_ai_logs', [
            'userid' => $fixture['editingteacher']->id,
            'actiontype' => 'suggest_rubric',
        ]);
        $this->assertCount(1, $logs);

        $models = external_api::clean_returnvalue(
            get_models::execute_returns(),
            get_models::execute($fixture['coursecontext']->id)
        );
        $this->assertCount(1, $models);
        $this->assertSame('Mock Core AI Model', $models[0]['name']);
        $this->assertTrue($models[0]['enabled']);
    }

    public function test_sandbox_mode_logs_without_mutating_status_or_attempt(): void {
        global $DB;
        $this->resetAfterTest();

        set_config('sandbox_mode', 1, 'local_essay_ai_grader');
        $fixture = $this->create_quiz_essay_fixture();
        $this->install_mock_provider('{"feedback":"Sandbox preview","score":"3/5"}');

        $this->setUser($fixture['editingteacher']);
        $result = grade_essay::execute($fixture['qubaid'], $fixture['slot']);

        $this->assertTrue($result['success']);
        $this->assertTrue($result['sandbox']);
        $this->assertSame('sandbox', $result['status']);

        $log = $DB->get_record('local_essay_ai_logs', ['qubaid' => $fixture['qubaid']], '*', MUST_EXIST);
        $this->assertEquals(1, (int)$log->sandbox);
        $this->assertNull(logger::get_status($fixture['qubaid'], $fixture['slot']));

        // Ad-hoc task in sandbox mode must not alter attempt comment or status.
        $task = new grade_essay_adhoc_task();
        $task->set_custom_data([
            'qubaid' => $fixture['qubaid'],
            'slot' => $fixture['slot'],
            'contextid' => $fixture['cmcontext']->id,
            'userid' => $fixture['editingteacher']->id,
        ]);
        $task->execute();

        $this->assertNull(logger::get_status($fixture['qubaid'], $fixture['slot']));
        $quba = \question_engine::load_questions_usage_by_activity($fixture['qubaid']);
        $qa = $quba->get_question_attempt($fixture['slot']);
        $this->assertSame('', (string)$qa->get_manual_comment()[0]);
    }

    public function test_quota_manager_enforces_hourly_limit(): void {
        $this->resetAfterTest();
        $fixture = $this->create_quiz_essay_fixture();
        $this->install_mock_provider('{"feedback":"OK","score":"4/5"}');

        set_config('max_requests_per_hour', 2, 'local_essay_ai_grader');
        $this->setUser($fixture['editingteacher']);

        $this->assertTrue(quota_manager::is_within_quota((int)$fixture['editingteacher']->id));
        grade_essay::execute($fixture['qubaid'], $fixture['slot']);
        grade_essay::execute($fixture['qubaid'], $fixture['slot']);

        $this->assertFalse(quota_manager::is_within_quota((int)$fixture['editingteacher']->id));
        $this->expectException(\moodle_exception::class);
        grade_essay::execute($fixture['qubaid'], $fixture['slot']);
    }

    public function test_observer_question_manually_graded_transitions_to_teacher_finalized(): void {
        $this->resetAfterTest();
        $fixture = $this->create_quiz_essay_fixture();
        $this->install_mock_provider('{"feedback":"Draft","score":"4/5"}');

        $this->setUser($fixture['editingteacher']);
        grade_essay::execute($fixture['qubaid'], $fixture['slot']);

        $before = logger::get_status($fixture['qubaid'], $fixture['slot']);
        $this->assertSame('ai_drafted', $before->status);

        $event = \mod_quiz\event\question_manually_graded::create([
            'objectid' => (int)$fixture['question']->id,
            'context' => $fixture['cmcontext'],
            'other' => [
                'quizid' => (int)$fixture['quiz']->id,
                'attemptid' => (int)$fixture['attempt']->id,
                'slot' => $fixture['slot'],
            ],
        ]);
        $event->trigger();

        $after = logger::get_status($fixture['qubaid'], $fixture['slot']);
        $this->assertNotNull($after);
        $this->assertSame('teacher_finalized', $after->status);
        $this->assertEquals((float)$before->suggested_score, (float)$after->suggested_score);
        $this->assertEquals((int)$before->logid, (int)$after->logid);
    }

    public function test_bulk_grader_and_adhoc_task_save_draft_comment_without_assigning_grade(): void {
        $this->resetAfterTest();
        $fixture = $this->create_quiz_essay_fixture(10.0);
        $this->install_mock_provider('{"feedback":"Bulk draft feedback.","score":"7/10"}');

        $this->setUser($fixture['editingteacher']);

        $ungraded = bulk_grader::find_ungraded_essays((int)$fixture['quiz']->id);
        $this->assertCount(1, $ungraded);
        $this->assertSame($fixture['qubaid'], $ungraded[0]['qubaid']);

        $queueres = external_api::clean_returnvalue(
            queue_bulk_grading::execute_returns(),
            queue_bulk_grading::execute((int)$fixture['quiz']->id, (int)$fixture['cmcontext']->id)
        );
        $this->assertSame(1, $queueres['queued']);
        $this->assertSame(0, $queueres['skipped']);

        // Second call should deduplicate the already queued slot.
        $queueres2 = queue_bulk_grading::execute((int)$fixture['quiz']->id, (int)$fixture['cmcontext']->id);
        $this->assertSame(0, $queueres2['queued']);
        $this->assertSame(1, $queueres2['skipped']);

        $statusbefore = external_api::clean_returnvalue(
            get_bulk_status::execute_returns(),
            get_bulk_status::execute((int)$fixture['quiz']->id, (int)$fixture['cmcontext']->id)
        );
        $this->assertSame(1, $statusbefore['total']);
        $this->assertSame(1, $statusbefore['queued']);

        // Execute queued ad-hoc task.
        $tasks = \core\task\manager::get_adhoc_tasks(grade_essay_adhoc_task::class);
        $this->assertCount(1, $tasks);
        $task = reset($tasks);
        $task->execute();

        $statusafter = get_bulk_status::execute((int)$fixture['quiz']->id, (int)$fixture['cmcontext']->id);
        $this->assertSame(1, $statusafter['ai_drafted']);
        $this->assertSame(0, $statusafter['queued']);

        // Verify draft comment was saved while question remains needsgrading with null mark.
        $quba = \question_engine::load_questions_usage_by_activity($fixture['qubaid']);
        $qa = $quba->get_question_attempt($fixture['slot']);
        $this->assertEquals(\question_state::$needsgrading, $qa->get_state());
        $this->assertNull($qa->get_fraction());
        [$comment] = $qa->get_manual_comment();
        $this->assertStringContainsString('Bulk draft feedback.', $comment);
        $this->assertStringContainsString('7/10', $comment);
    }

    public function test_privacy_provider_metadata_export_and_deletion(): void {
        global $DB;
        $this->resetAfterTest();

        $fixture = $this->create_quiz_essay_fixture();
        $this->install_mock_provider('{"feedback":"Privacy test","score":"4/5"}');

        $this->setUser($fixture['editingteacher']);
        grade_essay::execute($fixture['qubaid'], $fixture['slot']);

        $collection = new \core_privacy\local\metadata\collection('local_essay_ai_grader');
        $collection = privacy_provider::get_metadata($collection);
        $items = $collection->get_collection();
        $this->assertGreaterThanOrEqual(2, count($items));

        $contextlist = privacy_provider::get_contexts_for_userid((int)$fixture['editingteacher']->id);
        $this->assertContains((int)$fixture['cmcontext']->id, array_map('intval', $contextlist->get_contextids()));

        $userlist = new \core_privacy\local\request\userlist($fixture['cmcontext'], 'local_essay_ai_grader');
        privacy_provider::get_users_in_context($userlist);
        $this->assertContains((int)$fixture['editingteacher']->id, array_map('intval', $userlist->get_userids()));

        $approved = new \core_privacy\local\request\approved_contextlist(
            $fixture['editingteacher'],
            'local_essay_ai_grader',
            [$fixture['cmcontext']->id]
        );
        privacy_provider::export_user_data($approved);

        $writer = \core_privacy\local\request\writer::with_context($fixture['cmcontext']);
        $exported = $writer->get_data([
            get_string('pluginname', 'local_essay_ai_grader'),
            get_string('privacy:logs_path', 'local_essay_ai_grader'),
        ]);
        $this->assertNotEmpty($exported->logs);

        privacy_provider::delete_data_for_user($approved);
        $this->assertSame(0, $DB->count_records('local_essay_ai_logs', ['userid' => $fixture['editingteacher']->id]));

        // Status record survives with logid nullified (no broken FK).
        $status = logger::get_status($fixture['qubaid'], $fixture['slot']);
        $this->assertNotNull($status);
        $this->assertNull($status->logid);
    }

    public function test_hook_callbacks_quiz_report_without_mode_enqueues_bulk_grade(): void {
        global $PAGE;
        $this->resetAfterTest();

        $fixture = $this->create_quiz_essay_fixture();
        $this->install_mock_provider('{"feedback":"OK","score":"4/5"}');

        $previouspage = $PAGE;
        try {
            // Teacher on /mod/quiz/report.php?id=<cmid> (no &mode= param) should enqueue bulk_grade without throwing.
            $this->setUser($fixture['editingteacher']);
            $PAGE = new \moodle_page();
            $PAGE->set_cm($fixture['cm'], $fixture['course'], $fixture['quiz']);
            $PAGE->set_context($fixture['cmcontext']);
            $PAGE->set_url(new \moodle_url('/mod/quiz/report.php', ['id' => $fixture['cm']->id]));
            $PAGE->set_pagetype('mod-quiz-report');

            $hook = new \core\hook\output\before_footer_html_generation($PAGE->get_renderer('core'));
            hook_callbacks::before_footer_html_generation($hook);

            $amdprop = new \ReflectionProperty($PAGE->requires, 'amdjscode');
            $amdcode = implode("\n", $amdprop->getValue($PAGE->requires));
            $this->assertStringContainsString("require(['local_essay_ai_grader/bulk_grade']", $amdcode);
            $this->assertStringContainsString(
                "amd.init(" . (int)$fixture['quiz']->id . ", " . (int)$fixture['cmcontext']->id . ")",
                $amdcode
            );
            $this->assertStringNotContainsString("require(['local_essay_ai_grader/grade_essay']", $amdcode);

            // Student on the same URL must not receive bulk_grade or grade_essay.
            $this->setUser($fixture['student']);
            $PAGE = new \moodle_page();
            $PAGE->set_cm($fixture['cm'], $fixture['course'], $fixture['quiz']);
            $PAGE->set_context($fixture['cmcontext']);
            $PAGE->set_url(new \moodle_url('/mod/quiz/report.php', ['id' => $fixture['cm']->id]));
            $PAGE->set_pagetype('mod-quiz-report');

            $studenthook = new \core\hook\output\before_footer_html_generation($PAGE->get_renderer('core'));
            hook_callbacks::before_footer_html_generation($studenthook);

            $studentamdprop = new \ReflectionProperty($PAGE->requires, 'amdjscode');
            $studentamdcode = implode("\n", $studentamdprop->getValue($PAGE->requires));
            $this->assertStringNotContainsString('local_essay_ai_grader/', $studentamdcode);
        } finally {
            $PAGE = $previouspage;
        }
    }

    public function test_hook_callbacks_enqueue_grade_essay_and_suggest_rubric(): void {
        global $PAGE;
        $this->resetAfterTest();

        $fixture = $this->create_quiz_essay_fixture();
        $this->install_mock_provider('{"feedback":"OK","score":"4/5"}');

        $previouspage = $PAGE;
        $runhook = function (
            \moodle_url $url,
            \context $context,
            ?string $pagetype = null,
            bool $withcm = false
        ) use ($fixture): string {
            global $PAGE;
            $PAGE = new \moodle_page();
            if ($withcm) {
                $PAGE->set_cm($fixture['cm'], $fixture['course'], $fixture['quiz']);
            }
            $PAGE->set_context($context);
            $PAGE->set_url($url);
            if ($pagetype !== null) {
                $PAGE->set_pagetype($pagetype);
            }

            $hook = new \core\hook\output\before_footer_html_generation($PAGE->get_renderer('core'));
            hook_callbacks::before_footer_html_generation($hook);

            $amdprop = new \ReflectionProperty($PAGE->requires, 'amdjscode');
            return implode("\n", $amdprop->getValue($PAGE->requires));
        };

        try {
            $this->setUser($fixture['editingteacher']);

            // 1. Quiz manual grading report: both grade_essay and bulk_grade must be enqueued.
            $gradingreportcode = $runhook(
                new \moodle_url('/mod/quiz/report.php', ['id' => $fixture['cm']->id, 'mode' => 'grading']),
                $fixture['cmcontext'],
                'mod-quiz-report',
                true
            );
            $this->assertStringContainsString("require(['local_essay_ai_grader/grade_essay']", $gradingreportcode);
            $this->assertStringContainsString('"isgradingreport":true', $gradingreportcode);
            $this->assertStringContainsString("require(['local_essay_ai_grader/bulk_grade']", $gradingreportcode);
            $this->assertStringContainsString(
                "amd.init(" . (int)$fixture['quiz']->id . ", " . (int)$fixture['cmcontext']->id . ")",
                $gradingreportcode
            );

            // 2. Essay comment page (/question/type/essay/comment.php): grade_essay must be enqueued.
            $essaycommentcode = $runhook(
                new \moodle_url('/question/type/essay/comment.php'),
                $fixture['coursecontext'],
                null,
                false
            );
            $this->assertStringContainsString("require(['local_essay_ai_grader/grade_essay']", $essaycommentcode);
            $this->assertStringNotContainsString("require(['local_essay_ai_grader/bulk_grade']", $essaycommentcode);

            // 3. Quiz comment popup (/mod/quiz/comment.php): grade_essay must be enqueued.
            $quizcommentcode = $runhook(
                new \moodle_url('/mod/quiz/comment.php', [
                    'attempt' => $fixture['attempt']->id,
                    'slot' => $fixture['slot'],
                ]),
                $fixture['cmcontext'],
                'mod-quiz-comment',
                true
            );
            $this->assertStringContainsString("require(['local_essay_ai_grader/grade_essay']", $quizcommentcode);
            $this->assertStringNotContainsString("require(['local_essay_ai_grader/bulk_grade']", $quizcommentcode);

            // 4. Question bank essay edit page in course context: suggest_rubric must be enqueued for editingteacher.
            $suggestrubriccode = $runhook(
                new \moodle_url('/question/bank/editquestion/question.php', ['qtype' => 'essay']),
                $fixture['coursecontext'],
                'question-bank-editquestion-question',
                false
            );
            $this->assertStringContainsString("require(['local_essay_ai_grader/suggest_rubric']", $suggestrubriccode);
            $this->assertStringContainsString(
                "amd.init(" . (int)$fixture['coursecontext']->id . ")",
                $suggestrubriccode
            );
            $this->assertStringNotContainsString("require(['local_essay_ai_grader/grade_essay']", $suggestrubriccode);
            $this->assertStringNotContainsString("require(['local_essay_ai_grader/bulk_grade']", $suggestrubriccode);

            // 5. Student on question bank essay edit page must not receive any plugin AMD module.
            $this->setUser($fixture['student']);
            $studentcode = $runhook(
                new \moodle_url('/question/bank/editquestion/question.php', ['qtype' => 'essay']),
                $fixture['coursecontext'],
                'question-bank-editquestion-question',
                false
            );
            $this->assertStringNotContainsString('local_essay_ai_grader/', $studentcode);
        } finally {
            $PAGE = $previouspage;
        }
    }
}
