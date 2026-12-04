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
 * Tests for the account status the SIS reads at a passkey sign-in (0.17.0).
 *
 *   SITE ADMINISTRATOR, AS OF NOW. An account made an administrator after it was first read is
 *   reported as one on the next call, and one removed from the list stops being reported.
 *
 *   SUSPENDED, as before.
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
     * @return array
     */
    private function row(int $userid): array {
        $page = \core_external\external_api::clean_returnvalue(
            get_user_activity::execute_returns(),
            get_user_activity::execute([$userid], 0, 0, 1, false)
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
     * The integration capability is required.
     */
    public function test_the_integration_capability_is_required(): void {
        $this->setUser($this->getDataGenerator()->create_user());
        $this->expectException(\required_capability_exception::class);
        get_user_activity::execute();
    }
}
