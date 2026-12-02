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
 * External function: create a course from the SIS Courses page.
 *
 * The idnumber is required, although Moodle does not require one: the SIS files program
 * membership, completions and exams under it, so a course it made without one could not be used
 * anywhere in the SIS. The site's default course settings (format, completion, and so on) apply,
 * as they do to a course made in Moodle. The summary is plain text.
 *
 * Capability: integrate AND managecourses. Not AJAX-callable.
 *
 * @package    local_completionhistory
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class create_course extends external_api {
    /**
     * Describe the parameters accepted by execute().
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'fullname'   => new external_value(PARAM_TEXT, 'Course full name'),
            'shortname'  => new external_value(PARAM_TEXT, 'Course short name, unique on the site'),
            'idnumber'   => new external_value(PARAM_RAW, 'Course idnumber (the SIS course code), unique on the site'),
            'categoryid' => new external_value(PARAM_INT, 'Course category id'),
            'visible'    => new external_value(PARAM_BOOL, 'Visible to students', VALUE_DEFAULT, false),
            'summary'    => new external_value(PARAM_TEXT, 'Plain-text summary', VALUE_DEFAULT, ''),
        ]);
    }

    /**
     * Create the course.
     *
     * @param string $fullname Course full name.
     * @param string $shortname Course short name.
     * @param string $idnumber Course idnumber.
     * @param int $categoryid Category id.
     * @param bool $visible Visible to students.
     * @param string $summary Plain-text summary.
     * @return array The new course's id, shortname and idnumber.
     */
    public static function execute(
        string $fullname,
        string $shortname,
        string $idnumber,
        int $categoryid,
        bool $visible = false,
        string $summary = ''
    ): array {
        global $CFG;
        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->libdir . '/completionlib.php');

        $params = self::validate_parameters(self::execute_parameters(), [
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

        $fullname = trim($params['fullname']);
        $shortname = trim($params['shortname']);
        $idnumber = trim($params['idnumber']);
        if ($fullname === '' || $shortname === '' || $idnumber === '') {
            throw new \invalid_parameter_exception('fullname, shortname and idnumber are all required.');
        }
        course_admin::require_category($params['categoryid']);

        // The site's course defaults first, as a course made through the Moodle form gets them;
        // then what the SIS sent. create_course() checks shortname and idnumber are unique.
        $data = (object) (array) get_config('moodlecourse');
        $data->fullname = $fullname;
        $data->shortname = $shortname;
        $data->idnumber = $idnumber;
        $data->category = $params['categoryid'];
        $data->visible = $params['visible'] ? 1 : 0;
        $data->summary = trim($params['summary']);
        $data->summaryformat = FORMAT_PLAIN;
        $data->startdate = usergetmidnight(time());
        if (!\completion_info::is_enabled_for_site()) {
            $data->enablecompletion = 0;
        }

        $course = create_course($data);
        return ['id' => (int) $course->id, 'shortname' => (string) $course->shortname, 'idnumber' => (string) $course->idnumber];
    }

    /**
     * Describe the structure execute() returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'id'        => new external_value(PARAM_INT, 'The new course id'),
            'shortname' => new external_value(PARAM_TEXT, 'Course short name'),
            'idnumber'  => new external_value(PARAM_RAW, 'Course idnumber'),
        ]);
    }
}
