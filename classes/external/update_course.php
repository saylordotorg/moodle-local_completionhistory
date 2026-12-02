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
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use local_completionhistory\local\course_admin;

/**
 * External function: edit a course from the SIS Courses page, and hide or show it.
 *
 * Every field is optional and only the ones sent change. Hiding is `visible = false`: it keeps
 * every enrolment, grade and attempt and can be undone, which is why the SIS offers it for any
 * course and a delete only for an unused one (delete_course). update_course() checks shortname
 * and idnumber stay unique.
 *
 * Capability: integrate AND managecourses. Not AJAX-callable.
 *
 * @package    local_completionhistory
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class update_course extends external_api {
    /**
     * Describe the parameters accepted by execute().
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid'   => new external_value(PARAM_INT, 'Moodle course id'),
            'fullname'   => new external_value(PARAM_TEXT, 'New full name', VALUE_DEFAULT, null),
            'shortname'  => new external_value(PARAM_TEXT, 'New short name', VALUE_DEFAULT, null),
            'idnumber'   => new external_value(PARAM_RAW, 'New idnumber', VALUE_DEFAULT, null),
            'categoryid' => new external_value(PARAM_INT, 'New category id', VALUE_DEFAULT, null),
            'visible'    => new external_value(PARAM_BOOL, 'Visible to students', VALUE_DEFAULT, null),
            'summary'    => new external_value(PARAM_TEXT, 'New plain-text summary', VALUE_DEFAULT, null),
        ]);
    }

    /**
     * Change the fields sent.
     *
     * @param int $courseid Moodle course id.
     * @param string|null $fullname New full name.
     * @param string|null $shortname New short name.
     * @param string|null $idnumber New idnumber.
     * @param int|null $categoryid New category id.
     * @param bool|null $visible Visible to students.
     * @param string|null $summary New plain-text summary.
     * @return array The course id and the fields changed.
     */
    public static function execute(
        int $courseid,
        ?string $fullname = null,
        ?string $shortname = null,
        ?string $idnumber = null,
        ?int $categoryid = null,
        ?bool $visible = null,
        ?string $summary = null
    ): array {
        global $CFG;
        require_once($CFG->dirroot . '/course/lib.php');

        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid'   => $courseid,
            'fullname'   => $fullname,
            'shortname'  => $shortname,
            'idnumber'   => $idnumber,
            'categoryid' => $categoryid,
            'visible'    => $visible,
            'summary'    => $summary,
        ]);

        $systemcontext = \context_system::instance();
        self::validate_context($systemcontext);
        \local_completionhistory\local\security::require_enabled();
        require_capability('local/completionhistory:integrate', $systemcontext);
        require_capability('local/completionhistory:managecourses', $systemcontext);

        $course = course_admin::get_course($params['courseid']);
        $data = (object) ['id' => (int) $course->id];
        $changed = [];

        foreach (['fullname', 'shortname', 'idnumber'] as $field) {
            if ($params[$field] === null) {
                continue;
            }
            $value = trim($params[$field]);
            if ($value === '') {
                throw new \invalid_parameter_exception("{$field} cannot be blank.");
            }
            if ($value !== (string) $course->$field) {
                $data->$field = $value;
                $changed[] = $field;
            }
        }
        if ($params['categoryid'] !== null && (int) $params['categoryid'] !== (int) $course->category) {
            course_admin::require_category($params['categoryid']);
            $data->category = $params['categoryid'];
            $changed[] = 'categoryid';
        }
        if ($params['visible'] !== null && (int) $params['visible'] !== (int) $course->visible) {
            $data->visible = $params['visible'] ? 1 : 0;
            $changed[] = 'visible';
        }
        if ($params['summary'] !== null) {
            $data->summary = trim($params['summary']);
            $data->summaryformat = FORMAT_PLAIN;
            $changed[] = 'summary';
        }

        if ($changed) {
            update_course($data);
        }
        return ['courseid' => (int) $course->id, 'changed' => $changed];
    }

    /**
     * Describe the structure execute() returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'courseid' => new external_value(PARAM_INT, 'Moodle course id'),
            'changed'  => new external_multiple_structure(new external_value(PARAM_ALPHA, 'A field that changed')),
        ]);
    }
}
