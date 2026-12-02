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
use invalid_parameter_exception;

/**
 * The structure of each course, its sections and every activity and resource in them, for the SIS
 * course panel's Activities tab (SIS-272).
 *
 * WHAT A COURSE SAYS. Its sections in course order (number, name, visibility, and whether it is a
 * subsection another activity owns, as Moodle 5.0+ allows), then each activity and resource: course
 * module id, section and position in it, module type, name, link, visibility, whether access is
 * restricted, whether and how it tracks completion, whether it has a grade item, when it was added,
 * and whether it is being deleted. Whether the course tracks completion at all is on the course.
 *
 * NO LEARNER DATA. Nothing here depends on who asks or reads any learner's progress, so it sits under
 * the existing integration capability.
 *
 * @package    local_completionhistory
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_course_contents extends external_api {
    /** Courses per call: each one builds Moodle's course cache. */
    public const MAX_COURSES = 20;

    /**
     * Describe the parameters accepted by execute().
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseids' => new external_multiple_structure(
                new external_value(PARAM_INT, 'Course id'),
                'Courses to describe (at most 20)'
            ),
        ]);
    }

    /**
     * The courses' sections and activities.
     *
     * @param array $courseids Course ids.
     * @return array
     */
    public static function execute(array $courseids): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');
        $params = self::validate_parameters(self::execute_parameters(), ['courseids' => $courseids]);
        $systemcontext = \context_system::instance();
        self::validate_context($systemcontext);
        \local_completionhistory\local\security::require_enabled();
        require_capability('local/completionhistory:integrate', $systemcontext);

        $ids = array_values(array_unique(array_filter(array_map('intval', $params['courseids']), fn($id) => $id > 0)));
        if (count($ids) > self::MAX_COURSES) {
            throw new invalid_parameter_exception('At most ' . self::MAX_COURSES . ' courses per call.');
        }
        if (!$ids) {
            return ['courses' => []];
        }
        [$in, $inparams] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'c');
        $courses = $DB->get_records_select('course', "id $in AND id <> :siteid", $inparams + ['siteid' => SITEID], 'id');

        $out = [];
        foreach ($courses as $course) {
            $out[] = self::describe($course);
        }
        return ['courses' => $out];
    }

    /**
     * One course's sections and activities.
     *
     * @param \stdClass $course Course record.
     * @return array
     */
    private static function describe(\stdClass $course): array {
        global $DB;
        $modinfo = get_fast_modinfo($course, -1);

        // Activities with a grade item of their own (any item number: a workshop has two).
        $graded = [];
        $items = $DB->get_recordset(
            'grade_items',
            ['courseid' => $course->id, 'itemtype' => 'mod'],
            '',
            'id, itemmodule, iteminstance'
        );
        foreach ($items as $item) {
            $graded[$item->itemmodule . ':' . $item->iteminstance] = true;
        }
        $items->close();

        $sections = [];
        $modules = [];
        $cmsbysection = $modinfo->get_sections();
        foreach ($modinfo->get_section_info_all() as $section) {
            $sections[] = [
                'number'    => (int) $section->section,
                'name'      => (string) get_section_name($course, $section),
                'visible'   => (bool) $section->visible,
                'delegated' => !empty($section->component),
            ];
            $position = 0;
            foreach ($cmsbysection[$section->section] ?? [] as $cmid) {
                $cm = $modinfo->get_cm($cmid);
                $position++;
                $modules[] = [
                    'cmid'               => (int) $cm->id,
                    'section'            => (int) $section->section,
                    'position'           => $position,
                    'modname'            => (string) $cm->modname,
                    'name'               => (string) $cm->name,
                    'url'                => $cm->url ? $cm->url->out(false) : '',
                    'visible'            => (bool) $cm->visible,
                    'visibleoncoursepage' => (bool) $cm->visibleoncoursepage,
                    'restricted'         => !empty($cm->availability),
                    'completion'         => (int) $cm->completion,
                    'graded'             => isset($graded[$cm->modname . ':' . $cm->instance]),
                    'added'              => (int) $cm->added,
                    'deletioninprogress' => !empty($cm->deletioninprogress),
                ];
            }
        }
        return [
            'id'               => (int) $course->id,
            'idnumber'         => (string) $course->idnumber,
            'shortname'        => (string) $course->shortname,
            'format'           => (string) $course->format,
            'enablecompletion' => (bool) $course->enablecompletion,
            'visible'          => (bool) $course->visible,
            'sections'         => $sections,
            'modules'          => $modules,
        ];
    }

    /**
     * Describe the return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'courses' => new external_multiple_structure(new external_single_structure([
                'id'               => new external_value(PARAM_INT, 'Course id'),
                'idnumber'         => new external_value(PARAM_RAW, 'Course ID number'),
                'shortname'        => new external_value(PARAM_TEXT, 'Course short name'),
                'format'           => new external_value(PARAM_PLUGIN, 'Course format'),
                'enablecompletion' => new external_value(PARAM_BOOL, 'Whether the course tracks completion'),
                'visible'          => new external_value(PARAM_BOOL, 'Whether the course is visible'),
                'sections' => new external_multiple_structure(new external_single_structure([
                    'number'    => new external_value(PARAM_INT, 'Section number'),
                    'name'      => new external_value(PARAM_TEXT, 'Section name as the course shows it'),
                    'visible'   => new external_value(PARAM_BOOL, 'Whether the section is visible'),
                    'delegated' => new external_value(PARAM_BOOL, 'A subsection owned by an activity (Moodle 5.0+)'),
                ]), 'Sections in course order'),
                'modules' => new external_multiple_structure(new external_single_structure([
                    'cmid'                => new external_value(PARAM_INT, 'Course module id'),
                    'section'             => new external_value(PARAM_INT, 'Section number'),
                    'position'            => new external_value(PARAM_INT, 'Position in the section, from 1'),
                    'modname'             => new external_value(PARAM_PLUGIN, 'Module type, e.g. quiz, page, url'),
                    'name'                => new external_value(PARAM_TEXT, 'Activity or resource name'),
                    'url'                 => new external_value(PARAM_URL, 'Link to it; empty if it has no page of its own'),
                    'visible'             => new external_value(PARAM_BOOL, 'Visible to students'),
                    'visibleoncoursepage' => new external_value(PARAM_BOOL, 'Shown on the course page'),
                    'restricted'          => new external_value(PARAM_BOOL, 'Access is restricted by conditions'),
                    'completion'          => new external_value(PARAM_INT, 'Completion tracking: 0 none, 1 manual, 2 automatic'),
                    'graded'              => new external_value(PARAM_BOOL, 'It has a grade item'),
                    'added'               => new external_value(PARAM_INT, 'When it was added'),
                    'deletioninprogress'  => new external_value(PARAM_BOOL, 'It is being deleted'),
                ]), 'Activities and resources in course order'),
            ])),
        ]);
    }
}
