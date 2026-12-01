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
 * Tests for the course contents feed (SIS-272): sections and activities in course order, with
 * visibility, restrictions, completion tracking and grading, and no learner data.
 *
 * @package    local_completionhistory
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_completionhistory\external\get_course_contents
 */
final class get_course_contents_test extends advanced_testcase {
    /**
     * Call the function as the web service would, return values cleaned.
     *
     * @param array $courseids Course ids.
     * @return array
     */
    private function call(array $courseids): array {
        return \core_external\external_api::clean_returnvalue(
            get_course_contents::execute_returns(),
            get_course_contents::execute($courseids)
        );
    }

    /**
     * Sections and activities come back in course order, with their flags; another course is left out.
     */
    public function test_sections_and_activities_in_course_order(): void {
        $this->resetAfterTest();
        set_config('enabled', 1, 'local_completionhistory');
        set_config('enablecompletion', 1);
        $this->setAdminUser();
        $gen = $this->getDataGenerator();

        $course = $gen->create_course(['idnumber' => 'MBA609', 'numsections' => 2, 'enablecompletion' => 1]);
        $page = $gen->create_module('page', ['course' => $course->id, 'section' => 1, 'name' => 'Read this',
            'completion' => COMPLETION_TRACKING_MANUAL]);
        $quiz = $gen->create_module('quiz', ['course' => $course->id, 'section' => 1, 'name' => 'Unit 1 final',
            'completion' => COMPLETION_TRACKING_AUTOMATIC, 'completionview' => 1]);
        $hidden = $gen->create_module('url', ['course' => $course->id, 'section' => 2, 'name' => 'Hidden link', 'visible' => 0]);
        $restricted = $gen->create_module('page', ['course' => $course->id, 'section' => 2, 'name' => 'After the quiz',
            'availability' => '{"op":"&","c":[{"type":"date","d":">=","t":4102444800}],"showc":[true]}']);
        $other = $gen->create_course();
        $gen->create_module('page', ['course' => $other->id, 'name' => 'Elsewhere']);

        $result = $this->call([$course->id, 999999]);
        $this->assertCount(1, $result['courses'], 'a missing course is left out');
        $c = $result['courses'][0];
        $this->assertSame('MBA609', $c['idnumber']);
        $this->assertTrue($c['enablecompletion']);
        $this->assertSame([0, 1, 2], array_column($c['sections'], 'number'));

        $mods = [];
        foreach ($c['modules'] as $m) {
            $mods[$m['name']] = $m;
        }
        $this->assertSame(
            ['Read this', 'Unit 1 final', 'Hidden link', 'After the quiz'],
            array_column($c['modules'], 'name'),
            'course order, and nothing from the other course'
        );
        $this->assertSame([1, 1], [$mods['Read this']['section'], $mods['Read this']['position']]);
        $this->assertSame([1, 2], [$mods['Unit 1 final']['section'], $mods['Unit 1 final']['position']]);
        $this->assertSame((int) $quiz->cmid, $mods['Unit 1 final']['cmid']);
        $this->assertSame('quiz', $mods['Unit 1 final']['modname']);
        $this->assertStringContainsString('/mod/quiz/view.php?id=' . $quiz->cmid, $mods['Unit 1 final']['url']);
        $this->assertTrue($mods['Unit 1 final']['graded'], 'a quiz has a grade item');
        $this->assertFalse($mods['Read this']['graded']);
        $this->assertSame(COMPLETION_TRACKING_MANUAL, $mods['Read this']['completion']);
        $this->assertSame(COMPLETION_TRACKING_AUTOMATIC, $mods['Unit 1 final']['completion']);
        $this->assertFalse($mods['Hidden link']['visible']);
        $this->assertTrue($mods['Read this']['visible']);
        $this->assertTrue($mods['After the quiz']['restricted']);
        $this->assertFalse($mods['Read this']['restricted']);
        $this->assertSame((int) $page->cmid, $mods['Read this']['cmid']);
        $this->assertSame((int) $hidden->cmid, $mods['Hidden link']['cmid']);
        $this->assertSame((int) $restricted->cmid, $mods['After the quiz']['cmid']);
    }

    /**
     * Without the integration capability the call is refused.
     */
    public function test_needs_the_integration_capability(): void {
        $this->resetAfterTest();
        set_config('enabled', 1, 'local_completionhistory');
        $course = $this->getDataGenerator()->create_course();
        $this->setUser($this->getDataGenerator()->create_user());
        $this->expectException(\required_capability_exception::class);
        $this->call([$course->id]);
    }

    /**
     * More than twenty courses in one call is refused.
     */
    public function test_at_most_twenty_courses(): void {
        $this->resetAfterTest();
        set_config('enabled', 1, 'local_completionhistory');
        $this->setAdminUser();
        $this->expectException(\invalid_parameter_exception::class);
        $this->call(range(1, get_course_contents::MAX_COURSES + 1));
    }
}
