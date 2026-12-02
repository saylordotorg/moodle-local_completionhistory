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

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;

/**
 * External function: manually enrol a user (by email) into a course (by
 * idnumber or shortname) as a student. Used by the SIS course-window pacer
 * (SIS-53/66 — students activate 3-4 courses at a time and the SIS opens
 * exactly those) and by conferral (alumni resource center enrolment).
 *
 * Idempotent: an existing active enrolment is reported, not duplicated.
 *
 * @package    local_completionhistory
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class enrol_user_in_course extends external_api {
    /**
     * Describe the parameters accepted by execute().
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'email'          => new external_value(PARAM_EMAIL, 'User email (identity key)'),
            'courseidnumber' => new external_value(PARAM_RAW, 'Course idnumber (falls back to shortname match)'),
        ]);
    }

    /**
     * Enrol a learner into a course as a student through the manual enrolment method.
     *
     * @param string $email Email address identifying the learner.
     * @param string $courseidnumber Course idnumber, falling back to a shortname match.
     * @return array Outcome flags, the course id and any non-fatal warning.
     */
    public static function execute(string $email, string $courseidnumber): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/lib/enrollib.php');

        $params = self::validate_parameters(self::execute_parameters(), [
            'email'          => $email,
            'courseidnumber' => $courseidnumber,
        ]);

        $systemcontext = \context_system::instance();
        self::validate_context($systemcontext);
        \local_completionhistory\local\security::require_enabled();
        require_capability('local/completionhistory:integrate', $systemcontext);
        require_capability('local/completionhistory:enrolusers', $systemcontext);
        $user = \local_completionhistory\local\security::get_unique_local_user_by_email($params['email']);
        if (!$user) {
            throw new \moodle_exception('invaliduser', 'error');
        }
        if (!\local_completionhistory\local\security::is_learner_account($user)) {
            throw new \moodle_exception('invaliduser', 'error');
        }
        $course = $DB->get_record('course', ['idnumber' => $params['courseidnumber']]);
        if (!$course) {
            $course = $DB->get_record('course', ['shortname' => $params['courseidnumber']], '*', MUST_EXIST);
        }

        // Under the course's lock, so a delete cannot check the course and remove it around this
        // enrolment (course_admin header). The course is read again inside it: it may be gone.
        $lock = \local_completionhistory\local\course_admin::lock_course(
            (int) $course->id,
            \local_completionhistory\local\course_admin::ENROL_LOCK_TIMEOUT
        );
        try {
            $course = $DB->get_record('course', ['id' => $course->id], '*', MUST_EXIST);
            return self::enrol($course, $user);
        } finally {
            $lock->release();
        }
    }

    /**
     * Enrol the user, the course's lock held.
     *
     * @param \stdClass $course Course record.
     * @param \stdClass $user User record.
     * @return array As execute().
     */
    private static function enrol(\stdClass $course, \stdClass $user): array {
        global $DB;
        // Already actively enrolled (any method) — idempotent success.
        $context = \context_course::instance($course->id);
        if (is_enrolled($context, $user, '', true)) {
            return ['ok' => true, 'courseid' => (int) $course->id, 'already' => true, 'warning' => ''];
        }

        $plugin = enrol_get_plugin('manual');
        if (!$plugin) {
            throw new \moodle_exception('manualenrolunavailable', 'local_completionhistory');
        }

        $instance = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'manual', 'status' => ENROL_INSTANCE_ENABLED]);
        $warning = '';
        if (!$instance) {
            // Add (or re-enable) a manual instance so the SIS can always place students.
            $disabled = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'manual']);
            if ($disabled) {
                $plugin->update_status($disabled, ENROL_INSTANCE_ENABLED);
                $instance = $DB->get_record('enrol', ['id' => $disabled->id], '*', MUST_EXIST);
                $warning = 'Re-enabled the manual enrolment instance.';
            } else {
                $instanceid = $plugin->add_instance($course, $plugin->get_instance_defaults());
                $instance = $DB->get_record('enrol', ['id' => $instanceid], '*', MUST_EXIST);
                $warning = 'Created a manual enrolment instance.';
            }
        }

        // Resolved by shortname, and a FAILURE if there is no such role. The previous
        // `?: 5` fell back to a database-specific numeric id: on a site with customised
        // roles, id 5 may be an unrelated role or none at all, so the endpoint would
        // report a successful student enrolment while granting the wrong permissions —
        // or none. Reporting success for an enrolment that did not grant student access
        // is worse than refusing, because nobody goes looking.
        $studentroleid = (int) $DB->get_field('role', 'id', ['shortname' => 'student']);
        if ($studentroleid <= 0) {
            throw new \moodle_exception('studentrolemissing', 'local_completionhistory');
        }
        $plugin->enrol_user($instance, $user->id, $studentroleid, time(), 0, ENROL_USER_ACTIVE);
        return ['ok' => true, 'courseid' => (int) $course->id, 'already' => false, 'warning' => $warning];
    }

    /**
     * Describe the structure execute() returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'ok'       => new external_value(PARAM_BOOL, 'Enrolment succeeded'),
            'courseid' => new external_value(PARAM_INT, 'Moodle course id'),
            'already'  => new external_value(PARAM_BOOL, 'User was already actively enrolled'),
            'warning'  => new external_value(PARAM_RAW, 'Non-fatal warning, if any'),
        ]);
    }
}
