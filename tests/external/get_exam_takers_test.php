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
 * Tests for naming exam takers (SIS-270): only accounts with a recorded exam attempt are named, never
 * any other account, and never a deleted one.
 *
 * @package    local_completionhistory
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_completionhistory\external\get_exam_takers
 */
final class get_exam_takers_test extends advanced_testcase {
    /**
     * Record an exam attempt for a user, as the observer or the backfill would.
     *
     * @param int $userid User.
     * @param int $courseid Course.
     */
    private function record_attempt(int $userid, int $courseid): void {
        global $DB;
        $DB->insert_record('local_completionhistory_exam_attempt', (object) [
            'userid' => $userid,
            'courseid' => $courseid,
            'quizid' => 1,
            'exam_track' => 'entrance',
            'attempt_number' => 1,
            'attempts_allowed' => 3,
            'grade_decimal' => 76,
            'grade_passed' => 0,
            'resulted_in_completion' => 0,
            'timetaken' => time(),
            'timecreated' => time(),
        ]);
    }

    /**
     * Only accounts with a recorded exam attempt are named; deleted and unknown accounts are left out.
     */
    public function test_names_only_exam_takers(): void {
        $this->resetAfterTest();
        set_config('enabled', 1, 'local_completionhistory');
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['idnumber' => 'MBA-PREP']);

        $taker = $gen->create_user(['firstname' => 'Ada', 'lastname' => 'Prospect', 'email' => 'ada@example.com']);
        $suspended = $gen->create_user(['firstname' => 'Sam', 'lastname' => 'Paused', 'suspended' => 1]);
        $stranger = $gen->create_user(['firstname' => 'Not', 'lastname' => 'Asked']);
        $gone = $gen->create_user();
        foreach ([$taker, $suspended, $gone] as $user) {
            $this->record_attempt((int) $user->id, (int) $course->id);
        }
        delete_user($gone);

        $result = \core_external\external_api::clean_returnvalue(
            get_exam_takers::execute_returns(),
            get_exam_takers::execute([$taker->id, $suspended->id, $stranger->id, $gone->id, 999999])
        );
        $this->assertSame([
            ['id' => (int) $taker->id, 'firstname' => 'Ada', 'lastname' => 'Prospect', 'email' => 'ada@example.com',
                'suspended' => false],
            ['id' => (int) $suspended->id, 'firstname' => 'Sam', 'lastname' => 'Paused', 'email' => $suspended->email,
                'suspended' => true],
        ], $result['users'], 'no exam attempt, a deleted account or an unknown id: not named');
    }

    /**
     * Without the integration capability the call is refused.
     */
    public function test_needs_the_integration_capability(): void {
        $this->resetAfterTest();
        set_config('enabled', 1, 'local_completionhistory');
        $this->setUser($this->getDataGenerator()->create_user());
        $this->expectException(\required_capability_exception::class);
        get_exam_takers::execute([2]);
    }

    /**
     * More than two hundred users in one call is refused.
     */
    public function test_at_most_two_hundred_users(): void {
        $this->resetAfterTest();
        set_config('enabled', 1, 'local_completionhistory');
        $this->setAdminUser();
        $this->expectException(\invalid_parameter_exception::class);
        get_exam_takers::execute(range(1, get_exam_takers::MAX_USERS + 1));
    }
}
