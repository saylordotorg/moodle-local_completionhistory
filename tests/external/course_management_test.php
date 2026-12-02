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
 *   status, a grade or a ledger row is enough; the course can still be hidden. So is work a
 *   student left in an activity before being unenrolled, read from the log and from activity
 *   completion; a site admin's own clicks, and a student only reading, are not.
 *   A DELETE AND AN ENROLMENT NEVER OVERLAP: both take the course's lock, and the delete turns
 *   the course's enrolment methods off while it decides, and back on when it does not delete.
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
 * @covers \local_completionhistory\external\enrol_user_in_course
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
     * A row in the standard log, as an event of the given kind would write it.
     *
     * @param \stdClass $course Course.
     * @param int $userid Who acted.
     * @param string $crud c, r, u or d.
     * @param int $edulevel \core\event\base::LEVEL_*.
     */
    private function log_row(\stdClass $course, int $userid, string $crud, int $edulevel): void {
        global $DB;
        $context = \context_course::instance($course->id);
        $DB->insert_record('logstore_standard_log', (object) [
            'eventname' => '\\mod_assign\\event\\assessable_submitted',
            'component' => 'mod_assign',
            'action' => 'submitted',
            'target' => 'assessable',
            'crud' => $crud,
            'edulevel' => $edulevel,
            'contextid' => $context->id,
            'contextlevel' => CONTEXT_COURSE,
            'contextinstanceid' => $course->id,
            'userid' => $userid,
            'courseid' => $course->id,
            'anonymous' => 0,
            'timecreated' => time(),
        ]);
    }

    /**
     * Work a student left in an activity keeps the course after they are unenrolled; reading, or an
     * admin's own work, does not.
     */
    public function test_delete_refused_for_work_left_after_unenrolment(): void {
        global $DB;
        $course = $this->getDataGenerator()->create_course(['idnumber' => 'MBA602']);
        $student = $this->getDataGenerator()->create_user();

        $this->log_row($course, (int) $student->id, 'r', \core\event\base::LEVEL_PARTICIPATING);
        $this->log_row($course, get_admin()->id, 'c', \core\event\base::LEVEL_PARTICIPATING);
        $this->log_row($course, (int) $student->id, 'u', \core\event\base::LEVEL_TEACHING);
        $usage = get_course_usage::execute((int) $course->id);
        $this->assertFalse($usage['inuse'], 'reading, an admin\'s work and teaching actions are not learner work');
        $this->assertSame(0, $usage['learnerwork']);

        $this->log_row($course, (int) $student->id, 'c', \core\event\base::LEVEL_PARTICIPATING);
        $usage = get_course_usage::execute((int) $course->id);
        $this->assertTrue($usage['inuse']);
        $this->assertSame(1, $usage['learnerwork']);
        $this->assertSame(0, $usage['enrolments']);

        try {
            delete_course::execute((int) $course->id, 'MBA602');
            $this->fail('A course holding a student\'s work must not be deleted.');
        } catch (\moodle_exception $e) {
            $this->assertSame('courseinuse', $e->errorcode);
        }
        $this->assertTrue($DB->record_exists('course', ['id' => $course->id]));
    }

    /**
     * A student's activity completion alone makes a course in use; an admin's does not.
     */
    public function test_activity_completion_makes_course_in_use(): void {
        global $DB;
        $course = $this->getDataGenerator()->create_course(['idnumber' => 'MBA603', 'enablecompletion' => 1]);
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $student = $this->getDataGenerator()->create_user();

        $DB->insert_record('course_modules_viewed', (object) [
            'coursemoduleid' => $page->cmid, 'userid' => get_admin()->id, 'timecreated' => time(),
        ]);
        $this->assertFalse(get_course_usage::execute((int) $course->id)['inuse']);

        $DB->insert_record('course_modules_completion', (object) [
            'coursemoduleid' => $page->cmid, 'userid' => $student->id, 'completionstate' => 1, 'timemodified' => time(),
        ]);
        $usage = get_course_usage::execute((int) $course->id);
        $this->assertTrue($usage['inuse']);
        $this->assertSame(1, $usage['activitycompletions']);

        $this->expectException(\moodle_exception::class);
        delete_course::execute((int) $course->id, 'MBA603');
    }

    /**
     * While another request holds the course, a delete is refused as busy and changes nothing.
     */
    public function test_delete_waits_for_the_course_lock(): void {
        global $DB;
        $course = $this->getDataGenerator()->create_course(['idnumber' => 'MBA604']);
        $enabled = $DB->count_records('enrol', ['courseid' => $course->id, 'status' => ENROL_INSTANCE_ENABLED]);
        $this->assertGreaterThan(0, $enabled);

        $lock = \local_completionhistory\local\course_admin::lock_course((int) $course->id, 0);
        try {
            delete_course::execute((int) $course->id, 'MBA604');
            $this->fail('A delete must not run while the course is held.');
        } catch (\moodle_exception $e) {
            $this->assertSame('coursebusy', $e->errorcode);
        } finally {
            $lock->release();
        }
        $this->assertTrue($DB->record_exists('course', ['id' => $course->id]));
        $this->assertSame($enabled, $DB->count_records('enrol', ['courseid' => $course->id, 'status' => ENROL_INSTANCE_ENABLED]));

        delete_course::execute((int) $course->id, 'MBA604');
        $this->assertFalse($DB->record_exists('course', ['id' => $course->id]));
    }

    /**
     * While a delete holds the course, the SIS's enrolment is refused as busy and enrols nobody.
     */
    public function test_enrolment_waits_for_the_course_lock(): void {
        global $DB;
        $course = $this->getDataGenerator()->create_course(['idnumber' => 'MBA605']);
        $student = $this->getDataGenerator()->create_user(['auth' => 'manual']);

        $lock = \local_completionhistory\local\course_admin::lock_course((int) $course->id, 0);
        try {
            enrol_user_in_course::execute($student->email, 'MBA605');
            $this->fail('An enrolment must not run while the course is held.');
        } catch (\moodle_exception $e) {
            $this->assertSame('coursebusy', $e->errorcode);
        } finally {
            $lock->release();
        }
        $this->assertFalse(is_enrolled(\context_course::instance($course->id), $student));

        $this->assertTrue(enrol_user_in_course::execute($student->email, 'MBA605')['ok']);
        $this->assertTrue(is_enrolled(\context_course::instance($course->id), $student));
    }

    /**
     * Freezing turns every enabled enrolment method off; thawing turns those, and only those, back on.
     */
    public function test_freeze_and_thaw_enrolment(): void {
        global $DB;
        $course = $this->getDataGenerator()->create_course();
        $DB->delete_records('enrol', ['courseid' => $course->id]);
        $self = (object) ['id' => enrol_get_plugin('self')->add_instance($course, ['status' => ENROL_INSTANCE_ENABLED])];
        $guest = (object) ['id' => enrol_get_plugin('guest')->add_instance($course, ['status' => ENROL_INSTANCE_DISABLED])];
        $this->assertSame(1, $DB->count_records('enrol', ['courseid' => $course->id, 'status' => ENROL_INSTANCE_ENABLED]));

        $frozen = \local_completionhistory\local\course_admin::freeze_enrolment((int) $course->id);
        $this->assertSame(0, $DB->count_records('enrol', ['courseid' => $course->id, 'status' => ENROL_INSTANCE_ENABLED]));

        \local_completionhistory\local\course_admin::thaw_enrolment($frozen);
        $this->assertEquals(ENROL_INSTANCE_ENABLED, $DB->get_field('enrol', 'status', ['id' => $self->id]));
        $this->assertEquals(ENROL_INSTANCE_DISABLED, $DB->get_field('enrol', 'status', ['id' => $guest->id]));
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
