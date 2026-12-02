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

namespace local_completionhistory\form;

use advanced_testcase;
use local_completionhistory\local\course_config_service;

/**
 * Saving a course's exam configuration from the form.
 *
 *   A HIDDEN TRACK IS NOT POSTED. The form hides the tracks a course type does not use, and the
 *   browser does not post a hidden field. A program course posts no direct credit or certificate
 *   fields, and must still validate and save (MBA607 on degrees, 2026-12-02).
 *
 *   ONLY THE TYPE'S OWN TRACKS ARE RANGE-CHECKED.
 *
 *   AN UNPOSTED FIELD KEEPS ITS STORED VALUE, unless its quiz is now chosen for the type's own track.
 *
 * @package    local_completionhistory
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_completionhistory\form\course_exam_config_form
 */
final class course_exam_config_form_test extends advanced_testcase {
    /** @var \stdClass The course. */
    private \stdClass $course;

    /** @var \stdClass[] Three quizzes in the course. */
    private array $quizzes = [];

    /**
     * A course with three quizzes.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('enabled', 1, 'local_completionhistory');
        $this->setAdminUser();

        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course(['shortname' => 'MBA607']);
        foreach (['Program Final Exam', 'Direct Credit Exam', 'Certificate Final Exam'] as $name) {
            $this->quizzes[] = $gen->create_module('quiz', ['course' => $this->course->id, 'name' => $name]);
        }
    }

    /**
     * Submit the form as the browser would, with only the given fields posted.
     *
     * @param array $posted Posted fields, besides the course.
     * @return course_exam_config_form
     */
    private function submit(array $posted): course_exam_config_form {
        $quizoptions = ['' => get_string('examconfig_noquiz', 'local_completionhistory')];
        foreach ($this->quizzes as $quiz) {
            $quizoptions[$quiz->id] = $quiz->name;
        }
        course_exam_config_form::mock_submit(['courseid' => $this->course->id] + $posted);
        $url = new \moodle_url('/local/completionhistory/course_exam_config.php', [
            'action' => 'edit',
            'courseid' => $this->course->id,
        ]);
        return new course_exam_config_form($url, ['course' => $this->course, 'quizoptions' => $quizoptions]);
    }

    /**
     * Validate the submission and save it, as course_exam_config.php does.
     *
     * @param array $posted Posted fields, besides the course.
     * @return \stdClass The saved config.
     */
    private function save(array $posted): \stdClass {
        $data = $this->submit($posted)->get_data();
        $this->assertNotNull($data, 'The submission should validate.');
        $stored = course_config_service::get_config((int) $data->courseid);
        course_config_service::save_config(course_exam_config_form::config_from($data, $stored));
        return course_config_service::get_config((int) $this->course->id);
    }

    /**
     * The fields the browser posts for a program course: no direct credit or certificate fields.
     *
     * @param int $attempts Program attempts allowed.
     * @return array
     */
    private function program_post(int $attempts = 3): array {
        $posted = [
            'course_type' => course_config_service::TYPE_PROGRAM,
            'program_final_quizid' => $this->quizzes[0]->id,
            'program_attempts_allowed' => $attempts,
            'notes' => 'Program final exam',
        ];
        foreach (array_keys(course_exam_config_form::part_fields()) as $field) {
            $posted[$field] = '';
        }
        return $posted;
    }

    /**
     * A new program course validates and saves without the hidden tracks' fields.
     */
    public function test_program_course_saves_without_hidden_tracks(): void {
        $form = $this->submit($this->program_post());
        $data = $form->get_data();
        $this->assertNotNull($data, 'A program course should validate without the direct credit and certificate fields.');
        $this->assertFalse(isset($data->dc_attempts_allowed), 'A field that was not posted is not in the data.');
        $this->assertFalse(isset($data->cert_attempts_allowed), 'A field that was not posted is not in the data.');

        $saved = $this->save($this->program_post());
        $this->assertSame(course_config_service::TYPE_PROGRAM, $saved->course_type);
        $this->assertEquals($this->quizzes[0]->id, $saved->program_final_quizid);
        $this->assertEquals(3, $saved->program_attempts_allowed);
        $this->assertSame([], $saved->program_part_quizids);
        $this->assertSame('Program final exam', $saved->notes);
        // Not posted, so the defaults for a course not configured yet.
        $this->assertEquals(3, $saved->dc_attempts_allowed);
        $this->assertEquals(0, $saved->cert_attempts_allowed);
        $this->assertNull($saved->dc_quizid);
        $this->assertNull($saved->cert_quizid);
    }

    /**
     * The fields that were not posted keep their stored values.
     */
    public function test_unposted_fields_keep_stored_values(): void {
        course_config_service::save_config((object) [
            'courseid' => $this->course->id,
            'course_type' => course_config_service::TYPE_OPEN_DUAL,
            'dc_quizid' => $this->quizzes[1]->id,
            'cert_quizid' => $this->quizzes[2]->id,
            'program_attempts_allowed' => 3,
            'dc_attempts_allowed' => 5,
            'cert_attempts_allowed' => 7,
        ]);

        $saved = $this->save($this->program_post(2));
        $this->assertSame(course_config_service::TYPE_PROGRAM, $saved->course_type);
        $this->assertEquals(2, $saved->program_attempts_allowed);
        $this->assertEquals(5, $saved->dc_attempts_allowed);
        $this->assertEquals(7, $saved->cert_attempts_allowed);
        $this->assertEquals($this->quizzes[1]->id, $saved->dc_quizid);
        $this->assertEquals($this->quizzes[2]->id, $saved->cert_quizid);
    }

    /**
     * A kept quiz that is now the program final quiz leaves its hidden track, so the save succeeds.
     */
    public function test_kept_quiz_chosen_again_leaves_hidden_track(): void {
        course_config_service::save_config((object) [
            'courseid' => $this->course->id,
            'course_type' => course_config_service::TYPE_OPEN_DUAL,
            'dc_quizid' => $this->quizzes[0]->id,
            'cert_quizid' => $this->quizzes[2]->id,
            'program_attempts_allowed' => 3,
            'dc_attempts_allowed' => 3,
            'cert_attempts_allowed' => 0,
        ]);

        $saved = $this->save($this->program_post());
        $this->assertEquals($this->quizzes[0]->id, $saved->program_final_quizid);
        $this->assertNull($saved->dc_quizid);
        $this->assertEquals($this->quizzes[2]->id, $saved->cert_quizid);
    }

    /**
     * The course type's own attempts fields are still range-checked.
     */
    public function test_own_track_still_range_checked(): void {
        $this->assertNull($this->submit($this->program_post(0))->get_data());
        $this->assertNull($this->submit($this->program_post(11))->get_data());

        $this->assertNull($this->submit([
            'course_type' => course_config_service::TYPE_OPEN_DUAL,
            'dc_quizid' => $this->quizzes[1]->id,
            'dc_attempts_allowed' => 0,
            'cert_quizid' => $this->quizzes[2]->id,
            'cert_attempts_allowed' => 0,
            'notes' => '',
        ])->get_data());

        $this->assertNull($this->submit([
            'course_type' => course_config_service::TYPE_OPEN_CERT,
            'cert_quizid' => $this->quizzes[2]->id,
            'cert_attempts_allowed' => 100,
            'notes' => '',
        ])->get_data());
    }

    /**
     * Which attempts fields each course type checks.
     */
    public function test_attempt_ranges_per_type(): void {
        $this->assertSame(
            ['program_attempts_allowed'],
            array_keys(course_exam_config_form::attempt_ranges(course_config_service::TYPE_PROGRAM))
        );
        $this->assertSame(
            ['dc_attempts_allowed', 'cert_attempts_allowed'],
            array_keys(course_exam_config_form::attempt_ranges(course_config_service::TYPE_OPEN_DUAL))
        );
        $this->assertSame(
            ['cert_attempts_allowed'],
            array_keys(course_exam_config_form::attempt_ranges(course_config_service::TYPE_OPEN_CERT))
        );
        $this->assertSame([], course_exam_config_form::attempt_ranges(course_config_service::TYPE_STANDARD));
    }
}
