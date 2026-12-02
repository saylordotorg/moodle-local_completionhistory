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

namespace local_completionhistory\local;

/**
 * Shared rules for the SIS course management functions (create_course, update_course,
 * get_course_usage, delete_course).
 *
 * WHAT "IN USE" MEANS. Deleting a course destroys its enrolments, grades, attempts and
 * completions, so the SIS deletes only a course nobody has used, and Moodle checks again here at
 * the moment of the delete rather than trusting the caller. A course is in use when it has ANY
 * user enrolment (suspended and expired ones too), any grade, any quiz attempt, any course
 * completion, or any row in this plugin's achievement ledger or exam attempt log. Those two are
 * kept after a course is deleted, so they would survive, but a course that produced them is
 * plainly not an empty one.
 *
 * @package    local_completionhistory
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class course_admin {
    /**
     * The course, refusing the site front page, which is never a course to change.
     *
     * @param int $courseid Moodle course id.
     * @return \stdClass The course record.
     */
    public static function get_course(int $courseid): \stdClass {
        global $DB;
        if ($courseid === (int) SITEID) {
            throw new \moodle_exception('cannotmanagesitecourse', 'local_completionhistory');
        }
        return $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);
    }

    /**
     * Throw unless the category exists.
     *
     * @param int $categoryid Course category id.
     */
    public static function require_category(int $categoryid): void {
        if (!\core_course_category::get($categoryid, IGNORE_MISSING, true)) {
            throw new \moodle_exception('invalidcategoryid', 'error');
        }
    }

    /**
     * What has used the course, counted.
     *
     * @param int $courseid Moodle course id.
     * @return array Counts: enrolments, grades, attempts, completions, achievements, examattempts.
     */
    public static function usage(int $courseid): array {
        global $DB;
        $enrolments = $DB->count_records_sql(
            'SELECT COUNT(1) FROM {user_enrolments} ue JOIN {enrol} e ON e.id = ue.enrolid WHERE e.courseid = :courseid',
            ['courseid' => $courseid]
        );
        $grades = $DB->count_records_sql(
            'SELECT COUNT(1) FROM {grade_grades} gg JOIN {grade_items} gi ON gi.id = gg.itemid
              WHERE gi.courseid = :courseid AND gg.finalgrade IS NOT NULL',
            ['courseid' => $courseid]
        );
        $attempts = $DB->count_records_sql(
            'SELECT COUNT(1) FROM {quiz_attempts} qa JOIN {quiz} q ON q.id = qa.quiz WHERE q.course = :courseid',
            ['courseid' => $courseid]
        );
        $completions = $DB->count_records_select(
            'course_completions',
            'course = :courseid AND timecompleted IS NOT NULL',
            ['courseid' => $courseid]
        );
        return [
            'enrolments' => (int) $enrolments,
            'grades' => (int) $grades,
            'attempts' => (int) $attempts,
            'completions' => (int) $completions,
            'achievements' => (int) $DB->count_records('local_completionhistory_achievement', ['courseid' => $courseid]),
            'examattempts' => (int) $DB->count_records('local_completionhistory_exam_attempt', ['courseid' => $courseid]),
        ];
    }

    /**
     * Whether any of the counts is non-zero.
     *
     * @param array $usage Counts from usage().
     * @return bool
     */
    public static function in_use(array $usage): bool {
        return array_sum($usage) > 0;
    }

    /**
     * What a caller must send to confirm a delete: the course's idnumber, else its shortname.
     *
     * Asked for on top of the id so that a wrong or stale id cannot delete a different course
     * than the one the admin was looking at.
     *
     * @param \stdClass $course Course record.
     * @return string
     */
    public static function confirm_text(\stdClass $course): string {
        return trim((string) $course->idnumber) !== '' ? (string) $course->idnumber : (string) $course->shortname;
    }
}
