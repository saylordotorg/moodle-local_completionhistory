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

namespace local_completionhistory\external;

use advanced_testcase;

/**
 * Tests for the quiz attempt id on the SIS exam attempt feed (0.17.0).
 *
 *   EACH RECORDED ATTEMPT NAMES ITS QUIZ ATTEMPT, so the SIS can link to Moodle's review page.
 *
 *   NOTHING IS INVENTED. An exam attempt whose quiz attempt is gone, or that never had one, carries
 *   null; a preview is never taken for the learner's attempt.
 *
 * @package    local_completionhistory
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_completionhistory\external\get_flagged_attempts
 */
final class get_flagged_attempts_test extends advanced_testcase {
    /** @var \stdClass The exam quiz. */
    private \stdClass $quiz;

    /** @var \stdClass The course. */
    private \stdClass $course;

    /**
     * A course with a one-question quiz.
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
            'grade' => 100,
            'sumgrades' => 1,
        ]);
        $qgen = $gen->get_plugin_generator('core_question');
        $category = $qgen->create_question_category(['name' => 'CL601 final bank']);
        $question = $qgen->create_question('truefalse', null, ['category' => $category->id, 'name' => 'Q1']);
        quiz_add_quiz_question($question->id, $this->quiz);
    }

    /**
     * A learner sits the quiz and the attempt is finished.
     *
     * @param \stdClass $user Learner.
     * @param int $finish When the attempt finished.
     * @return \stdClass The quiz attempt row.
     */
    private function sit(\stdClass $user, int $finish): \stdClass {
        global $DB;
        $this->getDataGenerator()->enrol_user($user->id, $this->course->id, 'student');
        $quizobj = \mod_quiz\quiz_settings::create($this->quiz->id, $user->id);
        $quba = \question_engine::make_questions_usage_by_activity('mod_quiz', $quizobj->get_context());
        $quba->set_preferred_behaviour($quizobj->get_quiz()->preferredbehaviour);
        $attempt = quiz_create_attempt($quizobj, 1, false, $finish - 600, false, $user->id);
        quiz_start_new_attempt($quizobj, $quba, $attempt, 1, $finish - 600);
        quiz_attempt_save_started($quizobj, $quba, $attempt);

        $attemptobj = \mod_quiz\quiz_attempt::create($attempt->id);
        $attemptobj->process_submitted_actions($finish - 60, false, [1 => ['answer' => '1']]);
        if (method_exists($attemptobj, 'process_submit')) {
            $attemptobj->process_submit($finish, false);
            $attemptobj->process_grade_submission($finish);
        } else {
            $attemptobj->process_finish($finish, false);
        }
        return $DB->get_record('quiz_attempts', ['id' => $attempt->id], '*', MUST_EXIST);
    }

    /**
     * Record an exam attempt, as the observer or the backfill would.
     *
     * @param int $userid Learner.
     * @param int|null $quizid Quiz, or null for a manual record.
     * @param int $timetaken When it was taken.
     * @return int Exam attempt id.
     */
    private function record(int $userid, ?int $quizid, int $timetaken): int {
        global $DB;
        return (int) $DB->insert_record('local_completionhistory_exam_attempt', (object) [
            'userid' => $userid,
            'courseid' => $this->course->id,
            'quizid' => $quizid,
            'exam_track' => 'program_final',
            'attempt_number' => 1,
            'attempts_allowed' => 3,
            'grade_decimal' => 100,
            'grade_passed' => 1,
            'resulted_in_completion' => 0,
            'timetaken' => $timetaken,
            'duration' => 600,
            'timecreated' => time(),
        ]);
    }

    /**
     * Every attempt the feed holds, flagged or not, keyed by exam attempt id.
     *
     * @return array
     */
    private function attempts(): array {
        $page = \core_external\external_api::clean_returnvalue(
            get_flagged_attempts::execute_returns(),
            get_flagged_attempts::execute(0, 0, 200, false)
        );
        return array_column($page['attempts'], null, 'attemptid');
    }

    /**
     * A recorded attempt carries the id of the quiz attempt it was taken from.
     */
    public function test_a_recorded_attempt_names_its_quiz_attempt(): void {
        $learner = $this->getDataGenerator()->create_user();
        $quizattempt = $this->sit($learner, time() - DAYSECS);
        $id = $this->record($learner->id, $this->quiz->id, (int) $quizattempt->timefinish);

        $this->assertSame((int) $quizattempt->id, $this->attempts()[$id]['quiz_attemptid']);
    }

    /**
     * Another learner's attempt at the same second is not taken for this one.
     */
    public function test_the_match_is_per_learner(): void {
        $gen = $this->getDataGenerator();
        $finish = time() - DAYSECS;
        $one = $gen->create_user();
        $two = $gen->create_user();
        $first = $this->sit($one, $finish);
        $second = $this->sit($two, $finish);
        $a = $this->record($one->id, $this->quiz->id, $finish);
        $b = $this->record($two->id, $this->quiz->id, $finish);

        $attempts = $this->attempts();
        $this->assertSame((int) $first->id, $attempts[$a]['quiz_attemptid']);
        $this->assertSame((int) $second->id, $attempts[$b]['quiz_attemptid']);
    }

    /**
     * A manual record, or one whose quiz attempt is gone, carries null rather than a guess.
     */
    public function test_no_quiz_attempt_is_null(): void {
        global $DB;
        $gen = $this->getDataGenerator();
        $manual = $this->record($gen->create_user()->id, null, time() - DAYSECS);

        $learner = $gen->create_user();
        $quizattempt = $this->sit($learner, time() - 2 * DAYSECS);
        $gone = $this->record($learner->id, $this->quiz->id, (int) $quizattempt->timefinish);
        $DB->delete_records('quiz_attempts', ['id' => $quizattempt->id]);

        $attempts = $this->attempts();
        $this->assertNull($attempts[$manual]['quiz_attemptid']);
        $this->assertNull($attempts[$gone]['quiz_attemptid']);
    }

    /**
     * A preview at the same second is never taken for the learner's attempt.
     */
    public function test_a_preview_is_not_the_attempt(): void {
        global $DB;
        $learner = $this->getDataGenerator()->create_user();
        $quizattempt = $this->sit($learner, time() - DAYSECS);
        $DB->set_field('quiz_attempts', 'preview', 1, ['id' => $quizattempt->id]);
        $id = $this->record($learner->id, $this->quiz->id, (int) $quizattempt->timefinish);

        $this->assertNull($this->attempts()[$id]['quiz_attemptid']);
    }
}
