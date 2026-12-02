<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace local_completionhistory;

use advanced_testcase;
use local_completionhistory\local\course_config_service;

/**
 * A tracked exam attempt is recorded as it happens, on every supported Moodle version.
 *
 *   MOODLE 4.5 finishes an attempt when it is submitted and fires attempt_submitted.
 *
 *   MOODLE 5.0+ submits first (attempt_submitted, the attempt still 'submitted') and grades after
 *   (attempt_graded, the attempt now 'finished'). Before 0.14.1 only attempt_submitted was observed,
 *   so on 5.x no attempt was recorded until the exam backfill ran.
 *
 *   EITHER WAY, ONCE. Both observers share one idempotent recording path.
 *
 *   MANUAL GRADING. An attempt recorded before a person grades it takes its final grade when Moodle
 *   says manual grading is complete.
 *
 * @package    local_completionhistory
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_completionhistory\callbacks
 */
final class quiz_attempt_observer_test extends advanced_testcase {
    /** @var \stdClass The course. */
    private \stdClass $course;

    /** @var \stdClass Its program final exam quiz. */
    private \stdClass $quiz;

    /**
     * A program course whose one-question final exam is tracked.
     */
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        $this->resetAfterTest();
        set_config('enabled', 1, 'local_completionhistory');
        $this->setAdminUser();

        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course(['idnumber' => 'CL601']);
        $this->quiz = $gen->create_module('quiz', [
            'course' => $this->course->id,
            'questionsperpage' => 0,
            'grade' => 10,
            'sumgrades' => 1,
        ]);
        $qgen = $gen->get_plugin_generator('core_question');
        $category = $qgen->create_question_category(['name' => 'CL601 bank']);
        $question = $qgen->create_question('truefalse', null, ['category' => $category->id, 'name' => 'Q1']);
        quiz_add_quiz_question($question->id, $this->quiz);

        course_config_service::save_config((object) [
            'courseid' => $this->course->id,
            'course_type' => course_config_service::TYPE_PROGRAM,
            'program_final_quizid' => $this->quiz->id,
            'program_attempts_allowed' => 3,
            'dc_attempts_allowed' => 3,
            'cert_attempts_allowed' => 0,
        ]);
    }

    /**
     * A learner starts the exam and answers its question; the attempt is not yet submitted.
     *
     * @param \stdClass $user Learner.
     * @param int $start When the attempt started.
     * @return \mod_quiz\quiz_attempt
     */
    private function start(\stdClass $user, int $start): \mod_quiz\quiz_attempt {
        $this->getDataGenerator()->enrol_user($user->id, $this->course->id, 'student');
        $quizobj = \mod_quiz\quiz_settings::create($this->quiz->id, $user->id);
        $quba = \question_engine::make_questions_usage_by_activity('mod_quiz', $quizobj->get_context());
        $quba->set_preferred_behaviour($quizobj->get_quiz()->preferredbehaviour);
        $attempt = quiz_create_attempt($quizobj, 1, false, $start, false, $user->id);
        quiz_start_new_attempt($quizobj, $quba, $attempt, 1, $start);
        quiz_attempt_save_started($quizobj, $quba, $attempt);
        $attemptobj = \mod_quiz\quiz_attempt::create($attempt->id);
        $attemptobj->process_submitted_actions($start + 60, false, [1 => ['answer' => '1']]);
        return $attemptobj;
    }

    /**
     * Submit and grade the attempt, on either Moodle version.
     *
     * @param \mod_quiz\quiz_attempt $attemptobj The attempt.
     * @param int $finish When it finished.
     * @return void
     */
    private function finish(\mod_quiz\quiz_attempt $attemptobj, int $finish): void {
        if (method_exists($attemptobj, 'process_submit')) {
            $attemptobj->process_submit($finish, false);
            $attemptobj->process_grade_submission($finish);
        } else {
            $attemptobj->process_finish($finish, false);
        }
    }

    /**
     * The learner's recorded exam attempts.
     *
     * @param int $userid Learner.
     * @return \stdClass[]
     */
    private function recorded(int $userid): array {
        global $DB;
        return array_values($DB->get_records('local_completionhistory_exam_attempt', ['userid' => $userid]));
    }

    /**
     * A finished exam attempt is recorded once, with its grade, whichever Moodle version finishes it.
     */
    public function test_a_finished_attempt_is_recorded_once(): void {
        $user = $this->getDataGenerator()->create_user();
        $attemptobj = $this->start($user, 1000000);

        if (method_exists($attemptobj, 'process_submit')) {
            // Moodle 5.0+: submitted, not yet graded, is not yet an exam result.
            $attemptobj->process_submit(1000600, false);
            $this->assertSame([], $this->recorded((int) $user->id), 'an ungraded submission is not recorded');
            $attemptobj->process_grade_submission(1000600);
        } else {
            $attemptobj->process_finish(1000600, false);
        }

        $rows = $this->recorded((int) $user->id);
        $this->assertCount(1, $rows);
        $this->assertSame((int) $this->quiz->id, (int) $rows[0]->quizid);
        $this->assertSame(course_config_service::TRACK_PROGRAM_FINAL, $rows[0]->exam_track);
        $this->assertSame(1, (int) $rows[0]->attempt_number);
        $this->assertSame(1000600, (int) $rows[0]->timetaken);
        $this->assertNotNull($rows[0]->grade_decimal, 'recorded once graded, with its grade');
    }

    /**
     * Both observers can see the same finished attempt; it is still recorded once.
     */
    public function test_recording_is_idempotent(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $attemptobj = $this->start($user, 1000000);
        if (method_exists($attemptobj, 'process_submit')) {
            $attemptobj->process_submit(1000600, false);
            $attemptobj->process_grade_submission(1000600);
        } else {
            $attemptobj->process_finish(1000600, false);
        }
        $this->assertCount(1, $this->recorded((int) $user->id));

        $params = [
            'objectid' => $attemptobj->get_attemptid(),
            'relateduserid' => $user->id,
            'courseid' => $this->course->id,
            'context' => \context_module::instance($attemptobj->get_cmid()),
            'other' => ['submitterid' => $user->id, 'quizid' => $this->quiz->id],
        ];
        callbacks::quiz_attempt_submitted(\mod_quiz\event\attempt_submitted::create($params));
        // Any event carrying the attempt id stands in for attempt_graded, which Moodle 4.5 lacks.
        callbacks::quiz_attempt_graded(\mod_quiz\event\attempt_submitted::create($params));

        $this->assertCount(1, $this->recorded((int) $user->id));
        $this->assertSame(1, $DB->count_records('local_completionhistory_exam_attempt'));
    }

    /**
     * Manual grading completed: the recorded row takes the attempt's final grade, or the attempt is recorded.
     */
    public function test_manual_grading_completed_settles_the_recorded_grade(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $attemptobj = $this->start($user, 1000000);
        $this->finish($attemptobj, 1000600);
        $event = fn() => \mod_quiz\event\attempt_manual_grading_completed::create([
            'objectid' => $attemptobj->get_attemptid(),
            'relateduserid' => $user->id,
            'courseid' => $this->course->id,
            'context' => \context_module::instance($attemptobj->get_cmid()),
            'other' => ['quizid' => $this->quiz->id],
        ]);

        // As if recorded while a question still awaited a person's grade.
        $DB->set_field('local_completionhistory_exam_attempt', 'grade_decimal', null, ['userid' => $user->id]);
        $DB->set_field('local_completionhistory_exam_attempt', 'grade_passed', null, ['userid' => $user->id]);
        callbacks::quiz_attempt_manually_graded($event());
        $rows = $this->recorded((int) $user->id);
        $this->assertCount(1, $rows);
        $this->assertNotNull($rows[0]->grade_decimal, 'the final grade replaces the pending one');

        // Not recorded at all (say the plugin was disabled then): recorded now, once.
        $DB->delete_records('local_completionhistory_exam_attempt', ['userid' => $user->id]);
        callbacks::quiz_attempt_manually_graded($event());
        callbacks::quiz_attempt_manually_graded($event());
        $this->assertCount(1, $this->recorded((int) $user->id));
    }
}
