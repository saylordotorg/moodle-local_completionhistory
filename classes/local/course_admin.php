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
 * WORK LEFT IN ACTIVITIES counts too, because it outlives the enrolment: a student who submits an
 * assignment, posts in a forum or answers a lesson and is then unenrolled leaves no enrolment,
 * grade or attempt behind, but the submission is still in the course and deleting the course
 * destroys it. Every activity type stores that work in its own tables, so rather than list them it
 * is read where they all report it: Moodle's standard log, as a participating event that changed
 * something (edulevel participating, crud not 'r'; a student viewing a page is not work), and
 * activity completion (course_modules_completion, course_modules_viewed). The log count stops at
 * LOG_COUNT_CAP: whether a course is in use is the question, not how much. Site admins' rows are
 * left out of both, so an admin clicking through a new course does not make it undeletable. A log
 * purged by the site's log lifetime cannot be read; work that old has a grade or completion too.
 *
 * ONE CHANGE AT A TIME PER COURSE. delete_course takes lock_course() and checks the usage again
 * inside it, and enrol_user_in_course takes the same lock, so the SIS cannot enrol a student into a
 * course between the check and the delete. delete_course also turns the course's enrolment
 * methods off for that moment (freeze_enrolment()), so self enrolment and Moodle's own enrol
 * screens cannot either, and turns them back on when it does not delete.
 *
 * @package    local_completionhistory
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class course_admin {
    /** The most standard log rows usage() counts. */
    public const LOG_COUNT_CAP = 1000;

    /** Seconds delete_course waits for a course another request is changing. */
    public const DELETE_LOCK_TIMEOUT = 10;

    /** Seconds enrol_user_in_course waits for a course a delete is checking. */
    public const ENROL_LOCK_TIMEOUT = 30;

    /** @var \core\lock\lock_factory|null One factory per request, so a lock this request holds is refused, not stacked. */
    private static $lockfactory = null;

    /**
     * The course's lock, shared by delete_course and enrol_user_in_course.
     *
     * @param int $courseid Moodle course id.
     * @param int $timeout Seconds to wait for it.
     * @return \core\lock\lock Release it in a finally.
     */
    public static function lock_course(int $courseid, int $timeout): \core\lock\lock {
        if (self::$lockfactory === null) {
            self::$lockfactory = \core\lock\lock_config::get_lock_factory('local_completionhistory_course');
        }
        $lock = self::$lockfactory->get_lock('course_' . $courseid, $timeout);
        if (!$lock) {
            throw new \moodle_exception('coursebusy', 'local_completionhistory');
        }
        return $lock;
    }

    /**
     * Turn off the course's enabled enrolment methods, so nobody can enrol while a delete decides.
     *
     * @param int $courseid Moodle course id.
     * @return array The instances turned off, for thaw_enrolment().
     */
    public static function freeze_enrolment(int $courseid): array {
        global $CFG;
        require_once($CFG->dirroot . '/lib/enrollib.php');
        $frozen = [];
        foreach (enrol_get_instances($courseid, true) as $instance) {
            $plugin = enrol_get_plugin($instance->enrol);
            if ($plugin) {
                $plugin->update_status($instance, ENROL_INSTANCE_DISABLED);
                $frozen[] = $instance;
            }
        }
        return $frozen;
    }

    /**
     * Turn back on what freeze_enrolment() turned off, when the course was not deleted.
     *
     * @param array $frozen Instances from freeze_enrolment().
     */
    public static function thaw_enrolment(array $frozen): void {
        global $DB;
        foreach ($frozen as $instance) {
            try {
                $current = $DB->get_record('enrol', ['id' => $instance->id]);
                $plugin = enrol_get_plugin($instance->enrol);
                if ($current && $plugin) {
                    $plugin->update_status($current, ENROL_INSTANCE_ENABLED);
                }
            } catch (\Throwable $e) {
                debugging('Could not re-enable enrolment instance ' . $instance->id . ': ' . $e->getMessage(), DEBUG_DEVELOPER);
            }
        }
    }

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
     * @return array Counts: enrolments, grades, attempts, completions, achievements, examattempts,
     *               activitycompletions, learnerwork (the last capped at LOG_COUNT_CAP).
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
        // Site admins' own clicks while setting a course up are not learner work.
        [$notadmin, $adminparams] = $DB->get_in_or_equal(array_keys(get_admins()), SQL_PARAMS_NAMED, 'adm', false);
        $activitycompletions = $DB->count_records_sql(
            "SELECT COUNT(1) FROM {course_modules_completion} cmc JOIN {course_modules} cm ON cm.id = cmc.coursemoduleid
              WHERE cm.course = :courseid AND cmc.userid {$notadmin}",
            ['courseid' => $courseid] + $adminparams
        ) + $DB->count_records_sql(
            "SELECT COUNT(1) FROM {course_modules_viewed} cmv JOIN {course_modules} cm ON cm.id = cmv.coursemoduleid
              WHERE cm.course = :courseid AND cmv.userid {$notadmin}",
            ['courseid' => $courseid] + $adminparams
        );
        $learnerwork = 0;
        if ($DB->get_manager()->table_exists('logstore_standard_log')) {
            $learnerwork = count($DB->get_records_sql(
                "SELECT id FROM {logstore_standard_log}
                  WHERE courseid = :courseid AND edulevel = :participating AND crud <> 'r' AND userid {$notadmin}",
                ['courseid' => $courseid, 'participating' => \core\event\base::LEVEL_PARTICIPATING] + $adminparams,
                0,
                self::LOG_COUNT_CAP
            ));
        }
        return [
            'enrolments' => (int) $enrolments,
            'grades' => (int) $grades,
            'attempts' => (int) $attempts,
            'completions' => (int) $completions,
            'achievements' => (int) $DB->count_records('local_completionhistory_achievement', ['courseid' => $courseid]),
            'examattempts' => (int) $DB->count_records('local_completionhistory_exam_attempt', ['courseid' => $courseid]),
            'activitycompletions' => (int) $activitycompletions,
            'learnerwork' => (int) $learnerwork,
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
