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
use context_system;

/**
 * Security and certificate manager integration for registrar withdrawals.
 *
 * @package    local_completionhistory
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_completionhistory\external\revoke_course_certificate
 */
final class revoke_course_certificate_test extends advanced_testcase {
    /**
     * Sign in with precisely the requested system capabilities.
     *
     * @param array $capabilities Capability names to grant.
     */
    private function login_caller(array $capabilities): void {
        $userid = $this->getDataGenerator()->create_user()->id;
        $contextid = context_system::instance()->id;
        $roleid = create_role('Certificate test', 'certtest', '');
        foreach ($capabilities as $capability) {
            assign_capability($capability, CAP_ALLOW, $roleid, $contextid);
        }
        role_assign($roleid, $userid, $contextid);
        $this->setUser($userid);
    }

    /**
     * A disabled plugin cannot revoke anything.
     */
    public function test_disabled_plugin(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enabled', 0, 'local_completionhistory');
        $this->expectException(\moodle_exception::class);
        revoke_course_certificate::execute('1234', 42, 7, 'TEST123');
    }

    /**
     * The existing certificate read token gains no write access.
     */
    public function test_read_only_service_cannot_revoke(): void {
        $this->resetAfterTest();
        set_config('enabled', 1, 'local_completionhistory');
        $this->login_caller(['local/completionhistory:viewcertificates']);
        $this->expectException(\required_capability_exception::class);
        revoke_course_certificate::execute('1234', 42, 7, 'TEST123');
    }

    /**
     * An integration account needs a separate grant.
     */
    public function test_integration_alone_cannot_revoke(): void {
        $this->resetAfterTest();
        set_config('enabled', 1, 'local_completionhistory');
        $this->login_caller(['local/completionhistory:integrate']);
        $this->expectException(\required_capability_exception::class);
        revoke_course_certificate::execute('1234', 42, 7, 'TEST123');
    }

    /**
     * Even the dedicated integration grant cannot bypass the certificate manager.
     */
    public function test_native_course_capability_is_required(): void {
        $this->resetAfterTest();
        set_config('enabled', 1, 'local_completionhistory');
        $this->login_caller([
            'local/completionhistory:integrate',
            'local/completionhistory:revokecertificates',
            'moodle/course:view',
        ]);
        $course = $this->getDataGenerator()->create_course();
        if (class_exists(\tool_certificate\template::class)) {
            $this->expectException(\required_capability_exception::class);
        } else {
            $this->expectException(\moodle_exception::class);
            $this->expectExceptionMessage(get_string('certificaterevocationunavailable', 'local_completionhistory'));
        }
        revoke_course_certificate::execute('1234', 42, (int) $course->id, 'TEST123');
    }

    /**
     * A wrong student, course, achievement or ID cannot affect the real issue. A retry is safe.
     */
    public function test_only_the_matching_issue_is_revoked(): void {
        global $DB;
        if (!class_exists(\tool_certificate\template::class)) {
            $this->markTestSkipped('Requires the optional Moodle certificate manager.');
        }
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        set_config('enabled', 1, 'local_completionhistory');
        $generator = $this->getDataGenerator();
        $student = $generator->create_user();
        $course = $generator->create_course();
        $another = $generator->create_course();
        $userid = (int) $student->id;
        $courseid = (int) $course->id;
        $achievement = $generator->get_plugin_generator('local_completionhistory')->create_achievement([
            'userid' => $userid,
            'courseid' => $courseid,
            'grade_passed' => 1,
        ]);
        $uuid = $achievement->ledgeruuid;
        $certificates = $generator->get_plugin_generator('tool_certificate');
        $template = $certificates->create_template(['name' => 'Degree course']);
        $issue = $certificates->issue($template, $student, null, [], 'tool_certificate', $courseid);
        $this->login_caller([
            'local/completionhistory:integrate',
            'local/completionhistory:revokecertificates',
            'moodle/course:view',
            'tool/certificate:issue',
        ]);
        $mismatches = [
            ['wrong', $userid, $courseid, $issue->code],
            [$uuid, $userid + 1, $courseid, $issue->code],
            [$uuid, $userid, (int) $another->id, $issue->code],
            [$uuid, $userid, $courseid, 'OTHER123'],
        ];
        foreach ($mismatches as $args) {
            try {
                revoke_course_certificate::execute(...$args);
                $this->fail('A mismatched request was accepted.');
            } catch (\moodle_exception $e) {
                $this->assertSame('certificateissuemismatch', $e->errorcode);
            }
            $this->assertTrue($DB->record_exists('tool_certificate_issues', ['id' => $issue->id]));
        }

        $result = revoke_course_certificate::execute($uuid, $userid, $courseid, strtolower($issue->code));
        $this->assertSame(['ledgeruuid' => $uuid, 'revoked' => true], $result);
        $this->assertFalse($DB->record_exists('tool_certificate_issues', ['id' => $issue->id]));
        $replacement = $certificates->issue($template, $student, null, [], 'tool_certificate', $courseid);
        $this->assertSame($result, revoke_course_certificate::execute($uuid, $userid, $courseid, $issue->code));
        $this->assertTrue($DB->record_exists('tool_certificate_issues', ['id' => $replacement->id]));
    }
}
