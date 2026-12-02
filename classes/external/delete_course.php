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
use local_completionhistory\local\course_admin;

/**
 * External function: delete a course nobody has used, from the SIS Courses page.
 *
 * REFUSED FOR A COURSE IN USE, checked here at the moment of the delete (course_admin::usage),
 * whatever the caller believes, and checked again under the course's lock with its enrolment
 * methods turned off, so nothing can enrol between the check and the delete. Deleting a course
 * destroys its enrolments, grades, attempts, completions and the work left in its activities; a
 * course anyone used can only be hidden (update_course, visible = false).
 *
 * CONFIRMED BY NAME. The caller must also send the course's idnumber (else its shortname), so a
 * wrong or stale id cannot delete a different course than the one the admin was looking at.
 *
 * Capability: integrate AND managecourses. Not AJAX-callable.
 *
 * @package    local_completionhistory
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class delete_course extends external_api {
    /**
     * Describe the parameters accepted by execute().
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Moodle course id'),
            'confirm'  => new external_value(PARAM_RAW, 'The course idnumber, else its shortname, exactly'),
        ]);
    }

    /**
     * Delete the course if nobody has used it.
     *
     * @param int $courseid Moodle course id.
     * @param string $confirm The course idnumber, else its shortname.
     * @return array The deleted course's id and the confirmation it matched.
     */
    public static function execute(int $courseid, string $confirm): array {
        global $CFG;
        require_once($CFG->dirroot . '/course/lib.php');

        $params = self::validate_parameters(self::execute_parameters(), ['courseid' => $courseid, 'confirm' => $confirm]);

        $systemcontext = \context_system::instance();
        self::validate_context($systemcontext);
        \local_completionhistory\local\security::require_enabled();
        require_capability('local/completionhistory:integrate', $systemcontext);
        require_capability('local/completionhistory:managecourses', $systemcontext);

        $course = course_admin::get_course($params['courseid']);
        $expected = course_admin::confirm_text($course);
        if ($params['confirm'] !== $expected) {
            throw new \moodle_exception('coursedeleteconfirmmismatch', 'local_completionhistory', '', $expected);
        }
        // Refuse a course in use at once, then again under the course's lock with its enrolment
        // methods off, so nothing enrols between that check and the delete (course_admin header).
        self::refuse_if_in_use((int) $course->id);
        $lock = course_admin::lock_course((int) $course->id, course_admin::DELETE_LOCK_TIMEOUT);
        try {
            $frozen = course_admin::freeze_enrolment((int) $course->id);
            $deleted = false;
            try {
                self::refuse_if_in_use((int) $course->id);
                if (!delete_course($course, false)) {
                    throw new \moodle_exception('coursedeletefailed', 'local_completionhistory');
                }
                $deleted = true;
            } finally {
                if (!$deleted) {
                    course_admin::thaw_enrolment($frozen);
                }
            }
        } finally {
            $lock->release();
        }
        fix_course_sortorder();
        return ['courseid' => (int) $course->id, 'deleted' => true, 'confirmed' => $expected];
    }

    /**
     * Throw courseinuse, naming what was counted, unless nobody has used the course.
     *
     * @param int $courseid Moodle course id.
     */
    private static function refuse_if_in_use(int $courseid): void {
        $usage = course_admin::usage($courseid);
        if (!course_admin::in_use($usage)) {
            return;
        }
        $parts = [];
        foreach ($usage as $what => $count) {
            if ($count > 0) {
                $parts[] = "{$count} {$what}";
            }
        }
        throw new \moodle_exception('courseinuse', 'local_completionhistory', '', implode(', ', $parts));
    }

    /**
     * Describe the structure execute() returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'courseid'  => new external_value(PARAM_INT, 'The deleted course id'),
            'deleted'   => new external_value(PARAM_BOOL, 'Always true: anything else throws'),
            'confirmed' => new external_value(PARAM_RAW, 'The idnumber or shortname the delete was confirmed with'),
        ]);
    }
}
