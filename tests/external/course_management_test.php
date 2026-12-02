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
 * Tests for course management from the SIS Courses page (0.15.0).
 *
 * The properties worth pinning:
 *
 *   A COURSE ANYONE USED IS NEVER DELETED, whatever the caller sends. An enrolment of any
 *   status, a grade or a ledger row is enough; the course can still be hidden.
 *   THE DELETE IS CONFIRMED BY NAME, so a wrong id cannot delete a different course.
 *   AN EDIT CHANGES ONLY WHAT IT IS SENT, and hiding keeps the enrolments.
 *   THE SITE FRONT PAGE IS NEVER A COURSE TO CHANGE.
 *   IT NEEDS ITS OWN CAPABILITY on top of :integrate.
 *
 * @package    local_completionhistory
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_completionhistory\external\create_course
 * @covers \local_completionhistory\external\update_course
 * @covers \local_completionhistory\external\get_course_usage
 * @covers \local_completionhistory\external\delete_course
 * @covers \local_completionhistory\local\course_admin
 */
final class course_management_test extends advanced_testcase {
    /**
     * Set up test state.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('enabled', 1, 'local_completionhistory');
        $this->setAdminUser();
    }

    /**
     * A create makes the course with the fields sent, hidden by default.
     */
    public function test_create_course(): void {
        global $DB;
        $category = $this->getDataGenerator()->create_category();

        $out = create_course::execute('Strategy', 'MBA700', 'MBA700', (int) $category->id, false, 'Plain summary');
        $out = \core_external\external_api::clean_returnvalue(create_course::execute_returns(), $out);

        $course = $DB->get_record('course', ['id' => $out['id']], '*', MUST_EXIST);
        $this->assertSame('MBA700', $course->idnumber);
        $this->assertSame('Strategy', $course->fullname);
        $this->assertEquals($category->id, $course->category);
        $this->assertEquals(0, $course->visible);
        $this->assertEquals(FORMAT_PLAIN, $course->summaryformat);
    }

    /**
     * A create without an idnumber, or with one already used, is refused.
     */
    public function test_create_course_refuses_missing_or_taken_idnumber(): void {
        $category = $this->getDataGenerator()->create_category();
        $this->getDataGenerator()->create_course(['shortname' => 'MBA601', 'idnumber' => 'MBA601']);

        try {
            create_course::execute('Strategy', 'MBA700', '  ', (int) $category->id);
            $this->fail('A blank idnumber must be refused.');
        } catch (\invalid_parameter_exception $e) {
            $this->assertStringContainsString('idnumber', $e->getMessage());
        }

        $this->expectException(\moodle_exception::class);
        create_course::execute('Another', 'MBA701', 'MBA601', (int) $category->id);
    }

    /**
     * An edit changes only the fields sent and reports which changed.
     */
    public function test_update_course_changes_only_what_is_sent(): void {
        global $DB;
        $course = $this->getDataGenerator()->create_course(['shortname' => 'MBA601', 'idnumber' => 'MBA601', 'fullname' => 'Old']);

        $out = update_course::execute((int) $course->id, 'Corporate Finance', 'MBA601');
        $out = \core_external\external_api::clean_returnvalue(update_course::execute_returns(), $out);

        $this->assertSame(['fullname'], $out['changed']);
        $after = $DB->get_record('course', ['id' => $course->id], '*', MUST_EXIST);
        $this->assertSame('Corporate Finance', $after->fullname);
        $this->assertSame('MBA601', $after->idnumber);
    }

    /**
     * Hiding keeps the enrolment.
     */
    public function test_hiding_keeps_enrolments(): void {
        global $DB;
        $course = $this->getDataGenerator()->create_course(['idnumber' => 'MBA601']);
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');

        update_course::execute((int) $course->id, null, null, null, null, false);

        $this->assertEquals(0, $DB->get_field('course', 'visible', ['id' => $course->id]));
        $this->assertTrue(is_enrolled(\context_course::instance($course->id), $student));
    }

    /**
     * An unused course is deleted when confirmed by its idnumber.
     */
    public function test_delete_unused_course(): void {
        global $DB;
        $course = $this->getDataGenerator()->create_course(['idnumber' => 'MBA799']);

        $usage = get_course_usage::execute((int) $course->id);
        $this->assertFalse($usage['inuse']);
        $this->assertSame('MBA799', $usage['confirmtext']);

        $out = delete_course::execute((int) $course->id, 'MBA799');
        $this->assertTrue($out['deleted']);
        $this->assertFalse($DB->record_exists('course', ['id' => $course->id]));
    }

    /**
     * A course without an idnumber is confirmed by its shortname, and a wrong confirmation deletes nothing.
     */
    public function test_delete_needs_the_right_confirmation(): void {
        global $DB;
        $course = $this->getDataGenerator()->create_course(['shortname' => 'SANDBOX', 'idnumber' => '']);

        try {
            delete_course::execute((int) $course->id, 'sandbox');
            $this->fail('A confirmation that does not match exactly must be refused.');
        } catch (\moodle_exception $e) {
            $this->assertSame('coursedeleteconfirmmismatch', $e->errorcode);
        }
        $this->assertTrue($DB->record_exists('course', ['id' => $course->id]));

        delete_course::execute((int) $course->id, 'SANDBOX');
        $this->assertFalse($DB->record_exists('course', ['id' => $course->id]));
    }

    /**
     * A course with a suspended enrolment is in use and is not deleted.
     */
    public function test_delete_refused_for_course_with_any_enrolment(): void {
        global $DB;
        $course = $this->getDataGenerator()->create_course(['idnumber' => 'MBA601']);
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student', 'manual', 0, 0, ENROL_USER_SUSPENDED);

        $usage = get_course_usage::execute((int) $course->id);
        $this->assertTrue($usage['inuse']);
        $this->assertSame(1, $usage['enrolments']);

        try {
            delete_course::execute((int) $course->id, 'MBA601');
            $this->fail('A course with an enrolment must not be deleted.');
        } catch (\moodle_exception $e) {
            $this->assertSame('courseinuse', $e->errorcode);
        }
        $this->assertTrue($DB->record_exists('course', ['id' => $course->id]));
    }

    /**
     * A ledger row alone makes a course in use.
     */
    public function test_delete_refused_for_course_with_ledger_rows(): void {
        global $DB;
        $course = $this->getDataGenerator()->create_course(['idnumber' => 'MBA601']);
        $DB->insert_record('local_completionhistory_achievement', (object) [
            'ledgeruuid' => \core\uuid::generate(),
            'userid' => 2,
            'courseid' => $course->id,
            'courseidnumber_snapshot' => 'MBA601',
            'coursename_snapshot' => 'Corporate Finance',
            'completiontime' => time(),
            'source_component' => 'core_completion',
            'source_event' => 'test',
            'source_event_hash' => hash('sha256', 'course-management-test'),
            'timecreated' => time(),
        ]);

        $this->assertSame(1, get_course_usage::execute((int) $course->id)['achievements']);
        $this->expectException(\moodle_exception::class);
        delete_course::execute((int) $course->id, 'MBA601');
    }

    /**
     * The site front page is never a course to change.
     */
    public function test_site_course_is_refused(): void {
        $this->expectException(\moodle_exception::class);
        update_course::execute((int) SITEID, 'Renamed');
    }

    /**
     * Without :managecourses nothing changes, even with :integrate.
     */
    public function test_requires_managecourses(): void {
        $course = $this->getDataGenerator()->create_course(['idnumber' => 'MBA601']);
        $user = $this->getDataGenerator()->create_user();
        $roleid = $this->getDataGenerator()->create_role();
        assign_capability('local/completionhistory:integrate', CAP_ALLOW, $roleid, \context_system::instance());
        role_assign($roleid, $user->id, \context_system::instance());
        $this->setUser($user);

        $this->expectException(\required_capability_exception::class);
        update_course::execute((int) $course->id, 'Renamed');
    }
}
