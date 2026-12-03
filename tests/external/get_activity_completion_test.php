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
 * Tests for the per-activity completion feed.
 *
 * The properties pinned are the ones the SIS relies on:
 *
 *   A ROW IS MOODLE'S RECORD: the course module, its type, the state, whether a teacher set it, and
 *   when it changed, with the course's idnumber so the SIS can file it.
 *
 *   AN UN-TICKED COMPLETION IS SENT as state 0, so the SIS does not go on showing it as done.
 *
 *   THE FEED PAGES. Two rows in the same second are both delivered across pages, and a row changed in
 *   the last two minutes waits for the next call.
 *
 *   ONLY TRACKED DATA. Courses with completion off are left out, and site completion off is said.
 *
 * @package    local_completionhistory
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_completionhistory\external\get_activity_completion
 */
final class get_activity_completion_test extends advanced_testcase {
    /**
     * Set up test state.
     */
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        require_once($CFG->libdir . '/completionlib.php');
        $this->resetAfterTest();
        set_config('enabled', 1, 'local_completionhistory');
        set_config('enablecompletion', 1);
        $this->setAdminUser();
    }

    /**
     * A course with two manually-completed pages and the given students enrolled.
     *
     * @param int $students How many students to enrol.
     * @param array $courseopts Extra course fields.
     * @return array{0:\stdClass,1:array,2:array} [course, course modules, users]
     */
    private function course_with_two_pages(int $students, array $courseopts = []): array {
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['enablecompletion' => 1, 'idnumber' => 'MBA601'] + $courseopts);
        $cms = [];
        foreach ([1, 2] as $n) {
            $page = $gen->create_module('page', ['course' => $course->id, 'completion' => COMPLETION_TRACKING_MANUAL]);
            $cms[] = get_coursemodule_from_id('page', $page->cmid);
        }
        $users = [];
        for ($i = 0; $i < $students; $i++) {
            $users[] = $user = $gen->create_user();
            $gen->enrol_user($user->id, $course->id, 'student');
        }
        return [$course, $cms, $users];
    }

    /**
     * Read one page through the external API's own cleaning, as a web-service call would.
     *
     * @param int $since Cursor timestamp.
     * @param int $sinceid Cursor id.
     * @param int $limit Page size.
     * @return array
     */
    private function page(int $since = 0, int $sinceid = 0, int $limit = 50): array {
        return \core_external\external_api::clean_returnvalue(
            get_activity_completion::execute_returns(),
            get_activity_completion::execute($since, $sinceid, $limit)
        );
    }

    /**
     * A completed activity arrives as one row describing exactly that activity.
     */
    public function test_a_completed_activity_is_one_row(): void {
        global $DB;
        [$course, $cms, [$user]] = $this->course_with_two_pages(1);
        (new \completion_info($course))->update_state($cms[1], COMPLETION_COMPLETE, $user->id);
        $DB->set_field('course_modules_completion', 'timemodified', 1700000000);

        $result = $this->page();

        $this->assertTrue($result['site_completion_enabled']);
        $this->assertCount(1, $result['completions']);
        $row = $result['completions'][0];
        $this->assertSame((int) $user->id, $row['userid']);
        $this->assertSame((int) $course->id, $row['courseid']);
        $this->assertSame('MBA601', $row['course_idnumber']);
        $this->assertSame((int) $cms[1]->id, $row['cmid']);
        $this->assertSame('page', $row['modname']);
        $this->assertSame(COMPLETION_COMPLETE, $row['completion_state']);
        $this->assertFalse($row['overridden']);
        $this->assertSame(COMPLETION_TRACKING_MANUAL, $row['tracking']);
        $this->assertSame(1700000000, $row['timemodified']);
        $this->assertSame([1700000000, $row['id']], [$result['next_since'], $result['next_since_id']]);
        $this->assertFalse($result['truncated']);
    }

    /**
     * Un-ticking a manual completion is sent as state 0, not dropped.
     */
    public function test_an_unticked_completion_is_sent_as_incomplete(): void {
        global $DB;
        [$course, $cms, [$user]] = $this->course_with_two_pages(1);
        $completion = new \completion_info($course);
        $completion->update_state($cms[0], COMPLETION_COMPLETE, $user->id);
        $completion->update_state($cms[0], COMPLETION_INCOMPLETE, $user->id);
        $DB->set_field('course_modules_completion', 'timemodified', 1700000000);

        $result = $this->page();

        $this->assertCount(1, $result['completions']);
        $this->assertSame(COMPLETION_INCOMPLETE, $result['completions'][0]['completion_state']);
    }

    /**
     * A state a teacher set by hand says so.
     */
    public function test_a_teacher_override_is_flagged(): void {
        global $DB;
        [$course, $cms, [$user]] = $this->course_with_two_pages(1);
        (new \completion_info($course))->update_state($cms[0], COMPLETION_COMPLETE, $user->id);
        $DB->set_field('course_modules_completion', 'overrideby', get_admin()->id);
        $DB->set_field('course_modules_completion', 'timemodified', 1700000000);

        $result = $this->page();

        $this->assertTrue($result['completions'][0]['overridden']);
    }

    /**
     * Two rows in the same second are both delivered when the page holds one, and nothing repeats.
     */
    public function test_pages_through_rows_sharing_a_second(): void {
        global $DB;
        [$course, $cms, $users] = $this->course_with_two_pages(2);
        $completion = new \completion_info($course);
        foreach ($users as $user) {
            $completion->update_state($cms[0], COMPLETION_COMPLETE, $user->id);
        }
        $DB->set_field('course_modules_completion', 'timemodified', 1700000000);

        $first = $this->page(0, 0, 1);
        $this->assertCount(1, $first['completions']);
        $this->assertTrue($first['truncated']);
        $second = $this->page($first['next_since'], $first['next_since_id'], 1);
        $this->assertCount(1, $second['completions']);
        $seen = [$first['completions'][0]['userid'], $second['completions'][0]['userid']];
        sort($seen);
        $want = [(int) $users[0]->id, (int) $users[1]->id];
        sort($want);
        $this->assertSame($want, $seen);

        $third = $this->page($second['next_since'], $second['next_since_id'], 1);
        $this->assertSame([], $third['completions']);
        $this->assertSame(
            [$second['next_since'], $second['next_since_id']],
            [$third['next_since'], $third['next_since_id']],
            'An empty page leaves the cursor where it was'
        );
    }

    /**
     * A change in the last two minutes is held back, so a later same-second change cannot slip
     * behind the cursor.
     */
    public function test_an_unsettled_change_waits_for_the_next_call(): void {
        [$course, $cms, [$user]] = $this->course_with_two_pages(1);
        (new \completion_info($course))->update_state($cms[0], COMPLETION_COMPLETE, $user->id);

        $result = $this->page();
        $this->assertSame([], $result['completions']);
        $this->assertSame(0, $result['next_since']);
    }

    /**
     * A course with completion switched off contributes nothing.
     */
    public function test_a_course_without_completion_is_left_out(): void {
        global $DB;
        [$course, $cms, [$user]] = $this->course_with_two_pages(1);
        (new \completion_info($course))->update_state($cms[0], COMPLETION_COMPLETE, $user->id);
        $DB->set_field('course_modules_completion', 'timemodified', 1700000000);
        $DB->set_field('course', 'enablecompletion', 0, ['id' => $course->id]);

        $this->assertSame([], $this->page()['completions']);
    }

    /**
     * With site completion off, the page is empty and says why.
     */
    public function test_site_completion_off_is_reported(): void {
        global $DB;
        [$course, $cms, [$user]] = $this->course_with_two_pages(1);
        (new \completion_info($course))->update_state($cms[0], COMPLETION_COMPLETE, $user->id);
        $DB->set_field('course_modules_completion', 'timemodified', 1700000000);
        set_config('enablecompletion', 0);

        $result = $this->page();
        $this->assertSame([], $result['completions']);
        $this->assertFalse($result['site_completion_enabled']);
    }

    /**
     * Without the integration capability the call is refused.
     */
    public function test_requires_the_integration_capability(): void {
        $this->setUser($this->getDataGenerator()->create_user());
        $this->expectException(\required_capability_exception::class);
        get_activity_completion::execute(0, 0, 10);
    }

    /**
     * The cursor helper keeps the cursor on an empty page and takes the last row otherwise.
     */
    public function test_next_cursor(): void {
        $this->assertSame([5, 7], get_activity_completion::next_cursor([], 5, 7));
        $rows = [(object) ['timemodified' => 10, 'id' => 3], (object) ['timemodified' => 12, 'id' => 1]];
        $this->assertSame([12, 1], get_activity_completion::next_cursor($rows, 0, 0));
    }
}
