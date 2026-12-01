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

namespace local_completionhistory\local;

use advanced_testcase;

/**
 * A program final exam split across several quizzes (MBA609: four unit final exams).
 *
 *   EVERY PART IS TRACKED. The configured program final quiz is part 1; the further parts are
 *   recorded by the observer and found by the backfill, each attempt carrying its part.
 *
 *   EACH PART IS ITS OWN SEQUENCE. attempt_number counts that part's attempts only.
 *
 *   A COURSE WITHOUT PARTS IS UNCHANGED. Its attempts are part 0, numbered as before.
 *
 *   SETTING PARTS LATER fixes the attempts already recorded: each gets its part and is renumbered.
 *
 * @package    local_completionhistory
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_completionhistory\local\course_config_service
 * @covers \local_completionhistory\local\exam_attempt_service
 * @covers \local_completionhistory\local\exam_backfill_service
 * @covers \local_completionhistory\callbacks
 */
final class exam_parts_test extends advanced_testcase {
    /** @var \stdClass The course. */
    private \stdClass $course;

    /** @var \stdClass[] Its unit final exam quizzes, units 1 to 3. */
    private array $quizzes = [];

    /** @var \stdClass A practice quiz in the same course, never tracked. */
    private \stdClass $practice;

    /**
     * A course with three one-question unit final exams and a practice quiz.
     */
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        $this->resetAfterTest();
        set_config('enabled', 1, 'local_completionhistory');
        $this->setAdminUser();

        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course(['idnumber' => 'CL609']);
        $qgen = $gen->get_plugin_generator('core_question');
        $category = $qgen->create_question_category(['name' => 'CL609 bank']);
        foreach (['Unit 1 Final Exam', 'Unit 2 Final Exam', 'Unit 3 Final Exam', 'Practice'] as $i => $name) {
            $quiz = $gen->create_module('quiz', [
                'course' => $this->course->id,
                'name' => $name,
                'questionsperpage' => 0,
                'grade' => 10,
                'sumgrades' => 1,
            ]);
            $question = $qgen->create_question('truefalse', null, ['category' => $category->id, 'name' => "Q{$i}"]);
            quiz_add_quiz_question($question->id, $quiz);
            if ($name === 'Practice') {
                $this->practice = $quiz;
            } else {
                $this->quizzes[] = $quiz;
            }
        }
    }

    /**
     * Configure the course as a program course, its exam in the given parts.
     *
     * @param int[] $partquizids Further parts' quiz ids, in order.
     * @return void
     */
    private function configure(array $partquizids): void {
        course_config_service::save_config((object) [
            'courseid' => $this->course->id,
            'course_type' => course_config_service::TYPE_PROGRAM,
            'program_final_quizid' => $this->quizzes[0]->id,
            'program_part_quizids' => $partquizids,
            'program_attempts_allowed' => 3,
            'dc_attempts_allowed' => 3,
            'cert_attempts_allowed' => 0,
        ]);
    }

    /**
     * A learner sits a quiz and finishes it, which fires the observer.
     *
     * @param \stdClass $user Learner.
     * @param \stdClass $quiz The quiz.
     * @param int $finish When the attempt finished.
     * @return void
     */
    private function sit(\stdClass $user, \stdClass $quiz, int $finish): void {
        global $DB;
        $this->getDataGenerator()->enrol_user($user->id, $this->course->id, 'student');
        $quizobj = \mod_quiz\quiz_settings::create($quiz->id, $user->id);
        $quba = \question_engine::make_questions_usage_by_activity('mod_quiz', $quizobj->get_context());
        $quba->set_preferred_behaviour($quizobj->get_quiz()->preferredbehaviour);
        $number = $DB->count_records('quiz_attempts', ['quiz' => $quiz->id, 'userid' => $user->id]) + 1;
        $attempt = quiz_create_attempt($quizobj, $number, false, $finish - 600, false, $user->id);
        quiz_start_new_attempt($quizobj, $quba, $attempt, $number, $finish - 600);
        quiz_attempt_save_started($quizobj, $quba, $attempt);

        $attemptobj = \mod_quiz\quiz_attempt::create($attempt->id);
        $attemptobj->process_submitted_actions($finish - 60, false, [1 => ['answer' => '1']]);
        if (method_exists($attemptobj, 'process_submit')) {
            $attemptobj->process_submit($finish, false);
            $attemptobj->process_grade_submission($finish);
            // Moodle 5.0+ fires attempt_submitted before the attempt is graded and finished, so the
            // observer skipped it. Hand it the event again now the attempt is finished, as 4.5 does.
            $recorded = $DB->count_records('local_completionhistory_exam_attempt', ['quizid' => $quiz->id, 'userid' => $user->id]);
            if (course_config_service::get_track_for_quiz((int) $quiz->id) && $recorded < $number) {
                \local_completionhistory\callbacks::quiz_attempt_submitted(\mod_quiz\event\attempt_submitted::create([
                    'objectid' => $attempt->id,
                    'relateduserid' => $user->id,
                    'courseid' => $this->course->id,
                    'context' => $quizobj->get_context(),
                    'other' => ['submitterid' => $user->id, 'quizid' => $quiz->id],
                ]));
            }
        } else {
            $attemptobj->process_finish($finish, false);
        }
    }

    /**
     * The learner's recorded attempts as [quiz name, part, attempt number], oldest first.
     *
     * @param int $userid Learner.
     * @return array
     */
    private function recorded(int $userid): array {
        global $DB;
        $names = [];
        foreach (array_merge($this->quizzes, [$this->practice]) as $quiz) {
            $names[(int) $quiz->id] = $quiz->name;
        }
        $rows = $DB->get_records('local_completionhistory_exam_attempt', ['userid' => $userid], 'timetaken, id');
        return array_values(array_map(
            static fn($r) => [$names[(int) $r->quizid], (int) $r->exam_part, (int) $r->attempt_number],
            $rows
        ));
    }

    /**
     * The further parts are saved in order; part 1 is the program final quiz, a practice quiz is untracked.
     */
    public function test_the_parts_are_saved_and_each_quiz_resolves_to_its_part(): void {
        $this->configure([$this->quizzes[1]->id, $this->quizzes[2]->id]);

        $config = course_config_service::get_config((int) $this->course->id);
        $this->assertSame([(int) $this->quizzes[1]->id, (int) $this->quizzes[2]->id], $config->program_part_quizids);

        foreach ($this->quizzes as $i => $quiz) {
            $track = course_config_service::get_track_for_quiz((int) $quiz->id);
            $this->assertSame(course_config_service::TRACK_PROGRAM_FINAL, $track->track);
            $this->assertSame($i + 1, $track->part);
            $this->assertSame(3, $track->attempts_allowed);
        }
        $this->assertNull(course_config_service::get_track_for_quiz((int) $this->practice->id));
    }

    /**
     * A course whose exam is one quiz keeps part 0, and its other quizzes stay untracked.
     */
    public function test_a_course_without_parts_is_part_zero(): void {
        $this->configure([]);

        $this->assertSame([], course_config_service::get_config((int) $this->course->id)->program_part_quizids);
        $this->assertSame(0, course_config_service::get_track_for_quiz((int) $this->quizzes[0]->id)->part);
        $this->assertNull(course_config_service::get_track_for_quiz((int) $this->quizzes[1]->id));
    }

    /**
     * Attempts recorded by the observer carry their part and are numbered within it.
     */
    public function test_the_observer_numbers_each_part_on_its_own(): void {
        $this->configure([$this->quizzes[1]->id, $this->quizzes[2]->id]);
        $user = $this->getDataGenerator()->create_user();

        $this->sit($user, $this->quizzes[0], 1000000);
        $this->sit($user, $this->quizzes[1], 1001000);
        $this->sit($user, $this->quizzes[1], 1002000);
        $this->sit($user, $this->practice, 1003000);
        $this->sit($user, $this->quizzes[2], 1004000);

        $this->assertSame([
            ['Unit 1 Final Exam', 1, 1],
            ['Unit 2 Final Exam', 2, 1],
            ['Unit 2 Final Exam', 2, 2],
            ['Unit 3 Final Exam', 3, 1],
        ], $this->recorded((int) $user->id));
    }

    /**
     * The backfill records attempts on every part, numbered within each, and only once.
     */
    public function test_the_backfill_finds_every_part(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        // Sat before the course was configured: nothing recorded yet.
        $this->sit($user, $this->quizzes[2], 1000000);
        $this->sit($user, $this->quizzes[0], 1001000);
        $this->sit($user, $this->quizzes[2], 1002000);
        $this->assertSame(0, $DB->count_records('local_completionhistory_exam_attempt'));

        $this->configure([$this->quizzes[1]->id, $this->quizzes[2]->id]);
        $result = exam_backfill_service::run(false, (int) $this->course->id);

        $this->assertSame(3, $result['recorded']);
        $this->assertSame([
            ['Unit 3 Final Exam', 3, 1],
            ['Unit 1 Final Exam', 1, 1],
            ['Unit 3 Final Exam', 3, 2],
        ], $this->recorded((int) $user->id));

        // A second run records nothing more.
        $this->assertSame(0, exam_backfill_service::run(false, (int) $this->course->id)['recorded']);
    }

    /**
     * Attempts recorded before the parts were set are given their part and renumbered within it.
     */
    public function test_setting_parts_later_gives_recorded_attempts_their_part(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $this->configure([]);
        $this->sit($user, $this->quizzes[0], 1000000);
        // Recorded as one exam, say by an earlier configuration that tracked unit 2 instead.
        exam_attempt_service::record_attempt(
            (int) $user->id,
            (int) $this->course->id,
            (int) $this->quizzes[1]->id,
            course_config_service::TRACK_PROGRAM_FINAL,
            3,
            100.0,
            true,
            1001000
        );
        $this->sit($user, $this->quizzes[0], 1002000);
        $this->assertSame([
            ['Unit 1 Final Exam', 0, 1],
            ['Unit 2 Final Exam', 0, 2],
            ['Unit 1 Final Exam', 0, 3],
        ], $this->recorded((int) $user->id));

        $this->configure([$this->quizzes[1]->id]);

        $this->assertSame([
            ['Unit 1 Final Exam', 1, 1],
            ['Unit 2 Final Exam', 2, 1],
            ['Unit 1 Final Exam', 1, 2],
        ], $this->recorded((int) $user->id));
        $this->assertSame(3, $DB->count_records('local_completionhistory_exam_attempt'));
    }

    /**
     * A part must be a quiz of the course, not part 1 or another part, and needs a part 1.
     */
    public function test_parts_must_be_other_quizzes_of_the_course(): void {
        $other = $this->getDataGenerator()->create_module('quiz', ['course' => $this->getDataGenerator()->create_course()->id]);
        foreach ([[$other->id], [$this->quizzes[0]->id], [$this->quizzes[1]->id, $this->quizzes[1]->id]] as $parts) {
            try {
                $this->configure($parts);
                $this->fail('Accepted parts ' . json_encode($parts));
            } catch (\invalid_parameter_exception $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }

        $this->expectException(\invalid_parameter_exception::class);
        course_config_service::save_config((object) [
            'courseid' => $this->course->id,
            'course_type' => course_config_service::TYPE_PROGRAM,
            'program_final_quizid' => null,
            'program_part_quizids' => [$this->quizzes[1]->id],
        ]);
    }

    /**
     * Parts are dropped when the course stops being a program course or its config is deleted.
     */
    public function test_parts_go_with_the_program_type_and_the_config(): void {
        global $DB;
        $this->configure([$this->quizzes[1]->id]);

        course_config_service::save_config((object) [
            'courseid' => $this->course->id,
            'course_type' => course_config_service::TYPE_OPEN_CERT,
            'cert_quizid' => $this->quizzes[0]->id,
            'program_part_quizids' => [$this->quizzes[1]->id],
        ]);
        $this->assertSame(0, $DB->count_records(course_config_service::PART_TABLE));

        $this->configure([$this->quizzes[1]->id]);
        course_config_service::delete_config((int) $this->course->id);
        $this->assertSame(0, $DB->count_records(course_config_service::PART_TABLE));
    }
}
