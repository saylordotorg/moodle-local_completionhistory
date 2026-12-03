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

/**
 * External function: each learner's completion state in each activity, as a resumable feed.
 *
 * WHY THIS EXISTS. `get_course_progress` gives the SIS one number per learner and course: the share
 * of the course's tracked activities completed. It deliberately says nothing about WHICH activities,
 * so the SIS cannot answer "has this student done the unit 3 quiz", "who is stuck on the same
 * activity", or "when did they last complete anything". This returns the detail behind that number:
 * one row per learner per course module, straight from `course_modules_completion`.
 *
 * WHAT A ROW IS. Moodle's own record of one learner's state in one activity:
 *   0 incomplete, 1 complete, 2 complete and passed, 3 complete and failed;
 * whether a teacher set it by hand (`overridden`), and when it last changed. A row with state 0 is
 * real: Moodle writes one when a learner un-ticks a manual completion or an automatic rule stops
 * being met. "No row" also means incomplete, and is simply not sent.
 *
 * NO ACTIVITY NAMES. A name lives in each module's own table, so naming rows here would mean one
 * query per module type per page. The SIS already holds every activity's name, type, section and
 * link by course-module id from `get_course_contents`, so it joins on `cmid`. `modname` is sent
 * because it is free (one join) and lets a row be read on its own.
 *
 * WHAT DRIVES THE FEED. A completion row's `timemodified` changes whenever its state does, so the
 * feed pages on (timemodified, id) with a keyset cursor. A row that changes again later reappears
 * later, with its new state, and the SIS overwrites what it had.
 *
 * ONLY SETTLED SECONDS ARE PAGED, as in `get_course_progress`: a row changed in the last
 * SETTLE_SECONDS is held back until the next call, so a row committed late in a second the cursor has
 * already passed cannot be skipped.
 *
 * WHAT IT CANNOT SEE: deleted completion rows. Moodle deletes them when a course is reset, when a
 * teacher unlocks and changes an activity's completion rules, when the activity is deleted, and when
 * a user is deleted. Nothing timestamped is left behind, so the SIS reconciles by re-reading from 0
 * now and then (its weekly restart) and marking rows the feed no longer offers.
 *
 * NOT RETURNED: names or emails. The SIS resolves on userid, as it does for every other feed.
 *
 * @package    local_completionhistory
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_activity_completion extends external_api {
    /** Hard ceiling on rows per call. A row is one small record, with no per-row work. */
    private const MAX_LIMIT = 2000;

    /** Changes newer than this many seconds are left for the next call (see the class docblock). */
    private const SETTLE_SECONDS = 120;

    /**
     * Advance the paging cursor past a page of rows.
     *
     * Pure and static so the ordering can be tested without a Moodle bootstrap. Rows arrive ordered by
     * (timemodified, id); the cursor is the LAST row's pair, because many rows share a second.
     *
     * @param array $rows Rows in query order, each with ->timemodified and ->id.
     * @param int $sincets Current cursor timestamp, returned unchanged when empty.
     * @param int $sinceid Current cursor row id, returned unchanged when empty.
     * @return array{0:int,1:int} [next_since, next_since_id]
     */
    public static function next_cursor(array $rows, int $sincets, int $sinceid): array {
        if (empty($rows)) {
            return [$sincets, $sinceid];
        }
        $last = end($rows);
        return [(int) $last->timemodified, (int) $last->id];
    }

    /**
     * Describe the parameters accepted by execute().
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'since' => new external_value(
                PARAM_INT,
                'Return completion rows that changed AFTER this timestamp (0 for all). Pass back next_since.',
                VALUE_DEFAULT,
                0
            ),
            'since_id' => new external_value(
                PARAM_INT,
                'Tie-break within since. Pass back next_since_id.',
                VALUE_DEFAULT,
                0
            ),
            'limit' => new external_value(
                PARAM_INT,
                'Maximum rows to return (capped at 2000)',
                VALUE_DEFAULT,
                500
            ),
        ]);
    }

    /**
     * Return a page of activity completion rows after a keyset cursor.
     *
     * @param int $since   Exclusive lower bound on timemodified.
     * @param int $sinceid Tie-break row id within $since.
     * @param int $limit   Maximum rows.
     * @return array
     */
    public static function execute(int $since = 0, int $sinceid = 0, int $limit = 500): array {
        global $CFG, $DB;

        $params = self::validate_parameters(self::execute_parameters(), [
            'since'    => $since,
            'since_id' => $sinceid,
            'limit'    => $limit,
        ]);

        $systemcontext = \context_system::instance();
        self::validate_context($systemcontext);
        \local_completionhistory\local\security::require_enabled();
        require_capability('local/completionhistory:integrate', $systemcontext);
        $since   = max(0, (int) $params['since']);
        $sinceid = max(0, (int) $params['since_id']);
        $limit   = max(1, min(self::MAX_LIMIT, (int) $params['limit']));

        // Site-wide completion off means no activity is tracked; say so with an empty page.
        if (empty($CFG->enablecompletion)) {
            return [
                'completions'             => [],
                'count'                   => 0,
                'next_since'              => $since,
                'next_since_id'           => $sinceid,
                'truncated'               => false,
                'site_completion_enabled' => false,
            ];
        }

        // Rows of courses with completion switched off, of activities being deleted and of deleted
        // users are left out: Moodle no longer reports on them either. Their rows reappear if the
        // course turns completion back on, because their timemodified is unchanged and a full re-read
        // starts from 0.
        $sql = "SELECT cmc.id, cmc.userid, cmc.coursemoduleid AS cmid, cmc.completionstate,
                       cmc.overrideby, cmc.timemodified,
                       cm.course AS courseid, cm.completion AS tracking, m.name AS modname,
                       c.idnumber AS course_idnumber
                  FROM {course_modules_completion} cmc
                  JOIN {course_modules} cm ON cm.id = cmc.coursemoduleid
                  JOIN {modules} m ON m.id = cm.module
                  JOIN {course} c ON c.id = cm.course
                  JOIN {user} u ON u.id = cmc.userid
                 WHERE c.enablecompletion = 1
                   AND cm.deletioninprogress = 0
                   AND u.deleted = 0
                   AND cmc.timemodified <= :settled
                   AND (cmc.timemodified > :since
                        OR (cmc.timemodified = :sincets AND cmc.id > :sinceid))
              ORDER BY cmc.timemodified ASC, cmc.id ASC";
        $sqlparams = [
            'settled' => time() - self::SETTLE_SECONDS,
            'since'   => $since,
            'sincets' => $since,
            'sinceid' => $sinceid,
        ];

        // A recordset: get_records_sql would key by id, which is unique here, but a recordset keeps the
        // page's memory flat however large the limit.
        $rs = $DB->get_recordset_sql($sql, $sqlparams, 0, $limit);
        $rows = [];
        $out = [];
        foreach ($rs as $r) {
            $rows[] = $r;
            $out[] = [
                'id'               => (int) $r->id,
                'userid'           => (int) $r->userid,
                'courseid'         => (int) $r->courseid,
                'course_idnumber'  => (string) ($r->course_idnumber ?? ''),
                'cmid'             => (int) $r->cmid,
                'modname'          => (string) $r->modname,
                'completion_state' => (int) $r->completionstate,
                'overridden'       => !empty($r->overrideby),
                'tracking'         => (int) $r->tracking,
                'timemodified'     => (int) $r->timemodified,
            ];
        }
        $rs->close();

        [$nextsince, $nextid] = self::next_cursor($rows, $since, $sinceid);

        return [
            'completions'             => $out,
            'count'                   => count($out),
            'next_since'              => $nextsince,
            'next_since_id'           => $nextid,
            // The page filled, so there may be more.
            'truncated'               => count($out) >= $limit,
            'site_completion_enabled' => true,
        ];
    }

    /**
     * Describe the structure execute() returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'completions' => new external_multiple_structure(new external_single_structure([
                'id'               => new external_value(PARAM_INT, 'course_modules_completion id; the cursor tie-break'),
                'userid'           => new external_value(PARAM_INT, 'Moodle user id'),
                'courseid'         => new external_value(PARAM_INT, 'Moodle course id'),
                'course_idnumber'  => new external_value(PARAM_RAW, 'Course idnumber (the SIS course key; may be empty)'),
                'cmid'             => new external_value(PARAM_INT, 'Course module id, as get_course_contents returns it'),
                'modname'          => new external_value(PARAM_ALPHANUMEXT, 'Module type, e.g. quiz, page, assign'),
                'completion_state' => new external_value(
                    PARAM_INT,
                    '0 incomplete, 1 complete, 2 complete and passed, 3 complete and failed'
                ),
                'overridden'       => new external_value(PARAM_BOOL, 'A teacher set this state by hand'),
                'tracking'         => new external_value(
                    PARAM_INT,
                    'The activity\'s completion tracking now: 0 none, 1 manual, 2 automatic. 0 means the '
                    . 'activity stopped tracking completion after this row was written'
                ),
                'timemodified'     => new external_value(PARAM_INT, 'When the state last changed; the cursor value'),
            ])),
            'count'                   => new external_value(PARAM_INT, 'Rows returned'),
            'next_since'              => new external_value(PARAM_INT, 'Pass as since on the next call'),
            'next_since_id'           => new external_value(PARAM_INT, 'Pass as since_id on the next call'),
            'truncated'               => new external_value(PARAM_BOOL, 'The page filled; call again for more'),
            'site_completion_enabled' => new external_value(PARAM_BOOL, 'Site-level completion tracking is on'),
        ]);
    }
}
