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

use stdClass;

/**
 * Records and queries per-attempt exam history.
 *
 * This service is the write path for individual quiz attempt outcomes
 * on configured exam tracks. It does not itself trigger achievement
 * capture — that remains the responsibility of the completion observer
 * and ledger_service. The link between an attempt and the resulting
 * achievement is set via link_to_achievement() once the achievement row
 * is confirmed.
 *
 * Typical flow for a program_final attempt:
 *   1. Quiz attempt finishes → quiz_attempt_submitted observer fires.
 *   2. Observer calls exam_attempt_service::record_attempt().
 *   3. If the attempt passed AND the course completes → ledger_service
 *      captures the achievement with exam context.
 *   4. Observer calls exam_attempt_service::link_to_achievement().
 *
 * For a program final exam split into parts (course_config_service::part_number), each
 * part is its own sequence: attempt_number and the attempt limit count that part's
 * attempts only, and exam_part records which part an attempt was.
 *
 * For open_dual courses:
 *   - DC attempts are recorded normally.
 *   - After 3 failed DC attempts the track is exhausted; cert attempts
 *     begin (or may have been running in parallel — policy decision).
 *   - The cert attempt that passes is linked to the achievement.
 *   - The failed DC attempts remain as unlinked audit rows.
 *
 * @package    local_completionhistory
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class exam_attempt_service {
    /**
     * Record a single exam attempt.
     *
     * @param int        $userid          Learner's user id.
     * @param int        $courseid        Course the exam belongs to.
     * @param int|null   $quizid          Quiz instance ID (null if recorded manually).
     * @param string     $examtrack       One of course_config_service::TRACK_* constants.
     * @param int        $attemptsallowed Max attempts on this track (0 = unlimited).
     * @param float|null $grade           Raw grade (0–100 scale or null).
     * @param bool|null  $passed          True/false/null if no pass threshold.
     * @param int        $timetaken       Unix timestamp when attempt was submitted.
     * @param int|null   $duration        Attempt duration in seconds; null or negative is stored as null.
     * @param int        $part            Part of the exam (0 when the exam is one quiz).
     * @return int New attempt record ID.
     */
    public static function record_attempt(
        int $userid,
        int $courseid,
        ?int $quizid,
        string $examtrack,
        int $attemptsallowed,
        ?float $grade,
        ?bool $passed,
        int $timetaken,
        ?int $duration = null,
        int $part = 0
    ): int {
        global $DB;

        // Compute next attempt number for this user/course/track (and part).
        $attemptnumber = self::count_attempts_on_track($userid, $courseid, $examtrack, $part) + 1;

        $record = new stdClass();
        $record->userid                  = $userid;
        $record->courseid                = $courseid;
        $record->quizid                  = $quizid;
        $record->exam_track              = $examtrack;
        $record->exam_part               = max(0, $part);
        $record->attempt_number          = $attemptnumber;
        $record->attempts_allowed        = $attemptsallowed;
        $record->grade_decimal           = $grade !== null ? round($grade, 5) : null;
        $record->grade_passed            = $passed !== null ? ($passed ? 1 : 0) : null;
        $record->resulted_in_completion  = 0; // Updated later if course completes.
        $record->achievementid           = null;
        $record->timetaken               = $timetaken;
        $record->duration                = ($duration !== null && $duration >= 0) ? $duration : null;
        $record->timecreated             = time();

        return $DB->insert_record('local_completionhistory_exam_attempt', $record);
    }

    /**
     * Mark an attempt as the one that resulted in course completion,
     * and link it to the achievement record.
     *
     * @param int $attemptid     The exam_attempt.id to update.
     * @param int $achievementid The achievement.id to link.
     */
    public static function link_to_achievement(int $attemptid, int $achievementid): void {
        global $DB;

        $DB->set_field('local_completionhistory_exam_attempt', 'resulted_in_completion', 1, ['id' => $attemptid]);
        $DB->set_field('local_completionhistory_exam_attempt', 'achievementid', $achievementid, ['id' => $attemptid]);
    }

    /**
     * Count attempts a user has made on a specific track (and part) for a course.
     *
     * @param int    $userid    Learner's user id.
     * @param int    $courseid  Course the exam belongs to.
     * @param string $examtrack Exam track to count attempts on.
     * @param int    $part      Part of the exam (0 when the exam is one quiz).
     * @return int
     */
    public static function count_attempts_on_track(int $userid, int $courseid, string $examtrack, int $part = 0): int {
        global $DB;

        return (int) $DB->count_records('local_completionhistory_exam_attempt', [
            'userid'     => $userid,
            'courseid'   => $courseid,
            'exam_track' => $examtrack,
            'exam_part'  => max(0, $part),
        ]);
    }

    /**
     * Give a course's recorded program final attempts their part, and renumber each part.
     *
     * Called when a course's parts are saved, so attempts recorded before (as one exam, or under
     * another split) count against the right part. Rows already right are left alone.
     *
     * @param int      $courseid Course whose attempts to align.
     * @param stdClass $config   The course's exam config (program_final_quizid is read).
     * @param int[]    $parts    Part number keyed by quiz id, as course_config_service::get_part_quizids().
     * @return int Rows whose part changed.
     */
    public static function apply_parts(int $courseid, stdClass $config, array $parts): int {
        global $DB;

        $track = course_config_service::TRACK_PROGRAM_FINAL;
        $rows = $DB->get_records(
            'local_completionhistory_exam_attempt',
            ['courseid' => $courseid, 'exam_track' => $track],
            'id',
            'id, userid, quizid, exam_part'
        );
        $changed = 0;
        $groups = [];
        foreach ($rows as $row) {
            $part = $row->quizid === null ? 0 : course_config_service::part_number((int) $row->quizid, $config, $parts);
            if ((int) $row->exam_part !== $part) {
                $DB->set_field('local_completionhistory_exam_attempt', 'exam_part', $part, ['id' => $row->id]);
                $groups[(int) $row->userid . '|' . (int) $row->exam_part] = [(int) $row->userid, (int) $row->exam_part];
                $changed++;
            }
            $groups[(int) $row->userid . '|' . $part] = [(int) $row->userid, $part];
        }
        if ($changed) {
            foreach ($groups as [$userid, $part]) {
                exam_backfill_service::renumber_group($userid, $courseid, $track, false, $part);
            }
        }
        return $changed;
    }

    /**
     * Check whether a user has exhausted all allowed attempts on a track.
     *
     * @param int    $userid          Learner's user id.
     * @param int    $courseid        Course the exam belongs to.
     * @param string $examtrack       Exam track to check.
     * @param int    $attemptsallowed 0 = unlimited (never exhausted).
     * @param int    $part            Part of the exam (0 when the exam is one quiz).
     * @return bool
     */
    public static function has_exhausted_track(
        int $userid,
        int $courseid,
        string $examtrack,
        int $attemptsallowed,
        int $part = 0
    ): bool {
        if ($attemptsallowed === 0) {
            return false; // Unlimited.
        }
        return self::count_attempts_on_track($userid, $courseid, $examtrack, $part) >= $attemptsallowed;
    }

    /**
     * Get all attempt records for a user/course, ordered by track, part, then attempt number.
     *
     * @param int      $userid   Learner's user id.
     * @param int      $courseid Course the exams belong to.
     * @param string[] $tracks   Optional filter to specific tracks.
     * @return stdClass[]
     */
    public static function get_attempts(int $userid, int $courseid, array $tracks = []): array {
        global $DB;

        $params = ['userid' => $userid, 'courseid' => $courseid];

        if (!empty($tracks)) {
            [$insql, $inparams] = $DB->get_in_or_equal($tracks, SQL_PARAMS_NAMED, 'track');
            $sql = "SELECT * FROM {local_completionhistory_exam_attempt}
                     WHERE userid = :userid AND courseid = :courseid AND exam_track {$insql}
                     ORDER BY exam_track, exam_part, attempt_number";
            $params = array_merge($params, $inparams);
        } else {
            $sql = "SELECT * FROM {local_completionhistory_exam_attempt}
                     WHERE userid = :userid AND courseid = :courseid
                     ORDER BY exam_track, exam_part, attempt_number";
        }

        return array_values($DB->get_records_sql($sql, $params));
    }

    /**
     * Get attempt records for a specific achievement (the completing attempt
     * plus all prior attempts on the same user/course).
     *
     * @param int $achievementid Achievement whose user/course attempts to return.
     * @return stdClass[]
     */
    public static function get_attempts_for_achievement(int $achievementid): array {
        global $DB;

        // Find the userid + courseid from the achievement.
        $ach = $DB->get_record('local_completionhistory_achievement', ['id' => $achievementid], 'userid, courseid');
        if (!$ach) {
            return [];
        }

        return self::get_attempts((int) $ach->userid, (int) $ach->courseid);
    }

    /**
     * Summarise attempts per track (and part) for a user/course.
     * Returns an array keyed by track name, or "track:part" for a part of a split exam, each with:
     *   track, part, total, passed, failed, exhausted, attempts_allowed.
     *
     * @param int $userid   Learner's user id.
     * @param int $courseid Course the exams belong to.
     * @return array
     */
    public static function summarise_by_track(int $userid, int $courseid): array {
        global $DB;

        $rows = self::get_attempts($userid, $courseid);
        $summary = [];

        foreach ($rows as $row) {
            $part = (int) ($row->exam_part ?? 0);
            $track = $row->exam_track . ($part > 0 ? ':' . $part : '');
            if (!isset($summary[$track])) {
                $summary[$track] = [
                    'track'            => $row->exam_track,
                    'part'             => $part,
                    'total'            => 0,
                    'passed'           => 0,
                    'failed'           => 0,
                    'attempts_allowed' => (int) $row->attempts_allowed,
                    'exhausted'        => false,
                ];
            }
            $summary[$track]['total']++;
            if ($row->grade_passed === '1' || $row->grade_passed === 1) {
                $summary[$track]['passed']++;
            } else if ($row->grade_passed === '0' || $row->grade_passed === 0) {
                $summary[$track]['failed']++;
            }
        }

        // Determine exhaustion.
        foreach ($summary as $track => &$info) {
            $allowed = $info['attempts_allowed'];
            $info['exhausted'] = ($allowed > 0 && $info['total'] >= $allowed);
        }
        unset($info);

        return $summary;
    }
}
