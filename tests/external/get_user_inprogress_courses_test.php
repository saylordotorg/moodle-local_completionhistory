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
use core_external\external_api;

/**
 * Course activity dates on the SIS staff record.
 *
 * @package    local_completionhistory
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(get_user_inprogress_courses::class)]
final class get_user_inprogress_courses_test extends advanced_testcase {
    /**
     * Only this learner's visits count. A later completion criterion must not hide an earlier visit.
     */
    public function test_dates_by_course(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('enabled', 1, 'local_completionhistory');
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $user = $gen->create_user();
        $other = $gen->create_user();
        $first = $gen->create_course();
        $second = $gen->create_course();
        $completed = $gen->create_course();
        foreach ([$first, $second, $completed] as $i => $course) {
            $gen->enrol_user($user->id, $course->id, 'student');
            $DB->insert_record('user_lastaccess', [
                'userid' => $user->id, 'courseid' => $course->id, 'timeaccess' => 1700000900 + $i,
            ]);
            $DB->insert_record('course_completions', [
                'userid' => $user->id, 'course' => $course->id, 'timestarted' => 1700000500 + $i,
                'timecompleted' => $course === $completed ? 1700000800 : null,
            ]);
        }

        $view = \core\event\course_viewed::create([
            'context' => \context_course::instance($first->id), 'userid' => $user->id,
        ])->get_data();
        foreach ([1700000300, 1700000200] as $time) {
            $view['timecreated'] = $time;
            $DB->insert_record('logstore_standard_log', $view);
        }
        $view['timecreated'] = 1700000100;
        $DB->insert_record('logstore_standard_log', $view + ['realuserid' => get_admin()->id]);
        $view['userid'] = $other->id;
        $DB->insert_record('logstore_standard_log', $view);

        $result = external_api::clean_returnvalue(
            get_user_inprogress_courses::execute_returns(),
            get_user_inprogress_courses::execute($user->id, true)
        );
        $this->assertSame([(int) $first->id, (int) $second->id], array_column($result['courses'], 'courseid'));
        $this->assertSame([1700000200, 1700000501], array_column($result['courses'], 'timestarted'));
        $this->assertSame([1700000900, 1700000901], array_column($result['courses'], 'timeaccess'));
    }

    /**
     * An access alone keeps the course in progress but does not give it a start date.
     */
    public function test_missing_start_and_legacy_response(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('enabled', 1, 'local_completionhistory');
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $user = $gen->create_and_enrol($course, 'student');
        $DB->insert_record('user_lastaccess', [
            'userid' => $user->id, 'courseid' => $course->id, 'timeaccess' => 1700000900,
        ]);
        $legacy = external_api::clean_returnvalue(
            get_user_inprogress_courses::execute_returns(),
            get_user_inprogress_courses::execute($user->id)
        );
        $this->assertArrayNotHasKey('timestarted', $legacy['courses'][0]);
        $this->assertArrayNotHasKey('timeaccess', $legacy['courses'][0]);
        $dated = get_user_inprogress_courses::execute($user->id, true);
        $this->assertSame(0, $dated['courses'][0]['timestarted']);
        $this->assertSame(1700000900, $dated['courses'][0]['timeaccess']);
    }
}
