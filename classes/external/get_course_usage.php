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
 * External function: what has used a course, counted, so the SIS can say whether it can be deleted
 * or only hidden, and why. Counts only, no learner data. delete_course asks the same question
 * again itself.
 *
 * Capability: integrate AND managecourses, the same as the delete it prepares for.
 *
 * @package    local_completionhistory
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_course_usage extends external_api {
    /**
     * Describe the parameters accepted by execute().
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Moodle course id'),
        ]);
    }

    /**
     * Count what has used the course.
     *
     * @param int $courseid Moodle course id.
     * @return array The counts, whether the course is in use, and the text a delete must confirm.
     */
    public static function execute(int $courseid): array {
        $params = self::validate_parameters(self::execute_parameters(), ['courseid' => $courseid]);

        $systemcontext = \context_system::instance();
        self::validate_context($systemcontext);
        \local_completionhistory\local\security::require_enabled();
        require_capability('local/completionhistory:integrate', $systemcontext);
        require_capability('local/completionhistory:managecourses', $systemcontext);

        $course = course_admin::get_course($params['courseid']);
        $usage = course_admin::usage((int) $course->id);
        return [
            'courseid' => (int) $course->id,
            'inuse' => course_admin::in_use($usage),
            'confirmtext' => course_admin::confirm_text($course),
        ] + $usage;
    }

    /**
     * Describe the structure execute() returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'courseid'     => new external_value(PARAM_INT, 'Moodle course id'),
            'inuse'        => new external_value(PARAM_BOOL, 'Anything below is non-zero, so the course can only be hidden'),
            'confirmtext'  => new external_value(PARAM_RAW, 'What delete_course must be sent to confirm: idnumber, else shortname'),
            'enrolments'   => new external_value(PARAM_INT, 'User enrolments, any status'),
            'grades'       => new external_value(PARAM_INT, 'Grades with a final grade'),
            'attempts'     => new external_value(PARAM_INT, 'Quiz attempts'),
            'completions'  => new external_value(PARAM_INT, 'Course completions'),
            'achievements' => new external_value(PARAM_INT, 'Rows in this plugin\'s achievement ledger'),
            'examattempts' => new external_value(PARAM_INT, 'Rows in this plugin\'s exam attempt log'),
            'activitycompletions' => new external_value(PARAM_INT, 'Activity completion and viewed rows'),
            'learnerwork'  => new external_value(PARAM_INT, 'Logged learner actions that changed something, up to 1000'),
        ]);
    }
}
