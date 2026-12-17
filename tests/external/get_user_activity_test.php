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
 * Tests for account status and optional program allocation dates.
 *
 * @package    local_completionhistory
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_completionhistory\external\get_user_activity
 */
final class get_user_activity_test extends advanced_testcase {
    /**
     * The plugin is on and the caller is the administrator.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('enabled', 1, 'local_completionhistory');
        $this->setAdminUser();
    }

    /**
     * One user's row, read through the external_api contract.
     *
     * @param int $userid Moodle user id.
     * @param bool $includeprograms Whether to request allocation dates.
     * @return array
     */
    private function row(int $userid, bool $includeprograms = false): array {
        $page = \core_external\external_api::clean_returnvalue(
            get_user_activity::execute_returns(),
            get_user_activity::execute([$userid], 0, 0, 1, false, $includeprograms)
        );
        $this->assertCount(1, $page['users']);
        return $page['users'][0];
    }

    /**
     * A student is not an administrator; made one, the next call says so; removed, it no longer does.
     */
    public function test_site_administrator_is_read_at_the_call(): void {
        global $CFG;
        $user = $this->getDataGenerator()->create_user();
        $this->assertSame(0, $this->row($user->id)['siteadmin']);

        $before = $CFG->siteadmins;
        set_config('siteadmins', $before . ',' . $user->id);
        $this->assertSame(1, $this->row($user->id)['siteadmin']);

        set_config('siteadmins', $before);
        $this->assertSame(0, $this->row($user->id)['siteadmin']);
    }

    /**
     * Suspension is still reported alongside it.
     */
    public function test_suspended_is_reported(): void {
        $user = $this->getDataGenerator()->create_user(['suspended' => 1]);
        $row = $this->row($user->id);
        $this->assertSame(1, $row['suspended']);
        $this->assertSame(0, $row['siteadmin']);
    }

    /**
     * Activity sweeps cannot opt in to a site-wide list of allocations.
     */
    public function test_programs_require_explicit_users(): void {
        $this->expectException(\invalid_parameter_exception::class);
        get_user_activity::execute(includeprograms: true);
    }

    /**
     * Zero must never be filtered into an unrestricted request.
     */
    public function test_programs_reject_zero_userid(): void {
        $this->expectException(\invalid_parameter_exception::class);
        get_user_activity::execute([0], includeprograms: true);
    }

    /**
     * Reject oversized lists rather than silently losing part of the requested set.
     */
    public function test_program_request_limit(): void {
        $this->expectException(\invalid_parameter_exception::class);
        get_user_activity::execute(range(1, 1001), includeprograms: true);
    }

    /**
     * A site without enrol_programs and a learner without an allocation have no dates to report.
     */
    public function test_programs_are_opt_in(): void {
        $user = $this->getDataGenerator()->create_user();
        $this->assertArrayNotHasKey('programs', $this->row($user->id));
        $this->assertSame([], $this->row($user->id, true)['programs']);
    }

    /**
     * Exercise the query with temporary tables on stock Moodle, where enrol_programs is absent.
     */
    public function test_program_dates_belong_to_the_requested_user(): void {
        global $DB;
        $manager = $DB->get_manager();
        $programs = new \xmldb_table('enrol_programs_programs');
        $allocations = new \xmldb_table('enrol_programs_allocations');
        if ($manager->table_exists($programs) || $manager->table_exists($allocations)) {
            $this->markTestSkipped('This fixture requires a Moodle installation without enrol_programs.');
        }
        $programs->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $programs->add_field('idnumber', XMLDB_TYPE_CHAR, '100');
        $programs->add_field('archived', XMLDB_TYPE_INTEGER, '1');
        $programs->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $allocations->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        foreach (['programid', 'userid', 'timestart', 'timedue', 'timeend', 'archived'] as $field) {
            $allocations->add_field($field, XMLDB_TYPE_INTEGER, '10');
        }
        $allocations->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $user = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        $manager->create_temp_table($programs);
        $manager->create_temp_table($allocations);
        try {
            $mba = $DB->insert_record('enrol_programs_programs', ['idnumber' => 'MBA', 'archived' => 0]);
            $mei = $DB->insert_record('enrol_programs_programs', ['idnumber' => 'MEI', 'archived' => 1]);
            $dates = ['timestart' => 1700000000, 'timedue' => 1800000000, 'timeend' => 1900000000];
            $id = $DB->insert_record('enrol_programs_allocations', [
                'programid' => $mba, 'userid' => $user->id, 'archived' => 0,
            ] + $dates);
            $DB->insert_record('enrol_programs_allocations', [
                'programid' => $mba, 'userid' => $other->id, 'archived' => 1, 'timedue' => null,
            ] + $dates);
            $this->assertSame([[
                'allocationid' => (int) $id, 'programidnumber' => 'MBA', 'timestart' => 1700000000,
                'timedue' => 1800000000, 'archived' => 0,
            ]], $this->row($user->id, true)['programs']);
            $second = $this->row($other->id, true)['programs'][0];
            $this->assertSame(0, $second['timedue']);
            $this->assertSame(1, $second['archived']);

            $DB->insert_record('enrol_programs_allocations', [
                'programid' => $mei, 'userid' => $user->id, 'archived' => 0,
            ] + $dates);
            $rows = $this->row($user->id, true)['programs'];
            $this->assertSame(['MBA', 'MEI'], array_column($rows, 'programidnumber'));
            $this->assertSame([0, 1], array_column($rows, 'archived'));
        } finally {
            $manager->drop_table($allocations);
            $manager->drop_table($programs);
        }
    }

    /**
     * The integration capability is required.
     */
    public function test_the_integration_capability_is_required(): void {
        $this->setUser($this->getDataGenerator()->create_user());
        $this->expectException(\required_capability_exception::class);
        get_user_activity::execute();
    }
}
