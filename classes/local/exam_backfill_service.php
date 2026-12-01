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
 * Record historical quiz attempts that were never captured as exam attempts.
 *
 * WHY THIS EXISTS. The per-attempt log is written by an event observer on
 * \mod_quiz\event\attempt_submitted, and that observer declines any quiz which is not a
 * TRACKED exam for its course. So an attempt is captured only if the course's exam
 * configuration already existed when the attempt was submitted.
 *
 * That ordering is the problem. Configuring a course's exam track today captures nothing
 * that happened before today, and the site had 1,748 finished quiz attempts sitting behind
 * an empty configuration table — every one of them declined at the door, silently. The gap
 * grows with each course that gets configured, because each newly-mapped quiz brings its
 * own history of attempts that will never be recorded.
 *
 * WHAT IT DELIBERATELY DOES NOT DO. It does not write
 * local_completionhistory_exam_attempt directly, and it does not invent data. Every row
 * goes through the SAME derivation the observer uses — normalise the attempt grade to
 * 0-100 from quiz.sumgrades, take the pass threshold from the grade item, take the track
 * and attempts_allowed from course_exam_config — so a backfilled row and an
 * observer-written row for identical inputs are indistinguishable. Anything the observer
 * would have skipped is skipped here for the same reason.
 *
 * IDEMPOTENCY, and its honest limitation. The exam_attempt table has no column holding
 * the Moodle quiz_attempts.id, so there is no true foreign key to match on. This dedupes
 * on (userid, courseid, exam_track, timetaken), where timetaken is quiz_attempts.timefinish
 * — a user cannot submit two attempts of the same quiz in the same second, so the tuple is
 * unique in practice. A dedicated quizattemptid column would be strictly better and would
 * also let the observer become idempotent; it is not added here because it needs a schema
 * upgrade, and this service is useful without one. That is a known trade, not an oversight.
 *
 * ORDER MATTERS, AND ORDERING THE INSERTS IS NOT ENOUGH. record_attempt() derives
 * attempt_number from a COUNT of existing rows on the track, so it can only ever append.
 * Processing candidates oldest-first is necessary but not sufficient: if the observer has
 * already recorded a POST-configuration attempt, every older backfilled attempt is
 * appended AFTER it. A 2026 attempt recorded live stays number 1 while backfilled 2024 and
 * 2025 attempts become 2 and 3 — the sequence exposed to the SIS, and to any
 * attempts-exhausted display, is then in the wrong order entirely.
 *
 * An earlier version of this docblock described that behaviour as "continues the existing
 * numbering", as though appending were the intent. It is the defect.
 *
 * So after inserting, every touched (userid, courseid, exam_track) sequence is RENUMBERED
 * by (timetaken, id). That is what makes attempt_number mean "the Nth exam this learner
 * sat on this track" rather than "the Nth row we happened to write". It also repairs a
 * sequence corrupted by an earlier run.
 *
 * @package    local_completionhistory
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class exam_backfill_service {
    /**
     * Find finished quiz attempts on currently-tracked exam quizzes.
     *
     * Ordered by (userid, courseid, timefinish, id) so each learner's attempts are
     * processed oldest-first and the derived attempt_number reflects reality.
     *
     * @param int|null $courseid Restrict to one course.
     * @param int|null $userid   Restrict to one user.
     * @param int      $limit    0 for no limit.
     * @return array of attempt rows joined to their quiz + course + config
     */
    public static function candidates(?int $courseid = null, ?int $userid = null, int $limit = 0): array {
        global $DB;

        $params = [];
        $where = ['qa.state = :finished'];
        $params['finished'] = 'finished';

        // Only quizzes that are a tracked exam on their course, matching exactly what
        // course_config_service::get_track_for_quiz resolves: a track's quiz, or a further
        // part of a program course's final exam.
        $where[] = '(cec.program_final_quizid = qa.quiz OR cec.dc_quizid = qa.quiz OR cec.cert_quizid = qa.quiz
                     OR (ep.id IS NOT NULL AND cec.course_type = :program))';
        $params['program'] = course_config_service::TYPE_PROGRAM;

        if ($courseid !== null) {
            $where[] = 'q.course = :courseid';
            $params['courseid'] = $courseid;
        }
        if ($userid !== null) {
            $where[] = 'qa.userid = :userid';
            $params['userid'] = $userid;
        }

        $sql = "SELECT qa.id AS quizattemptid, qa.userid, qa.quiz AS quizid, qa.attempt AS moodleattempt,
                       qa.sumgrades, qa.timestart, qa.timefinish,
                       q.course AS courseid, q.sumgrades AS quizsumgrades, q.grade AS quizgrade,
                       cec.id AS configid,
                       cec.program_final_quizid, cec.dc_quizid, cec.cert_quizid,
                       cec.program_attempts_allowed, cec.dc_attempts_allowed, cec.cert_attempts_allowed
                  FROM {quiz_attempts} qa
                  JOIN {quiz} q ON q.id = qa.quiz
                  JOIN {local_completionhistory_course_exam_config} cec ON cec.courseid = q.course
             LEFT JOIN {local_completionhistory_exam_part} ep ON ep.quizid = qa.quiz AND ep.courseid = q.course
                 WHERE " . implode(' AND ', $where) . "
              ORDER BY qa.userid, q.course, qa.timefinish, qa.id";

        return $DB->get_records_sql($sql, $params, 0, $limit > 0 ? $limit : 0);
    }

    /** @var array<int,int[]> Exam parts per course, as course_config_service::get_part_quizids(), for one run. */
    private static array $parts = [];

    /**
     * Which track a candidate belongs to, how many attempts that track allows, and which part it is.
     *
     * Mirrors course_config_service::get_track_for_quiz rather than re-deciding, so the
     * two cannot disagree about what a quiz is.
     *
     * @param stdClass $row A row from candidates().
     * @return array{0:string,1:int,2:int} [track, attempts_allowed, part]
     */
    public static function track_of(stdClass $row): array {
        $quizid = (int) $row->quizid;
        $courseid = (int) $row->courseid;
        if (!array_key_exists($courseid, self::$parts)) {
            self::$parts[$courseid] = course_config_service::get_part_quizids($courseid);
        }
        $parts = self::$parts[$courseid];
        if ((int) $row->program_final_quizid === $quizid || isset($parts[$quizid])) {
            return [
                course_config_service::TRACK_PROGRAM_FINAL,
                (int) $row->program_attempts_allowed,
                course_config_service::part_number($quizid, $row, $parts),
            ];
        }
        if ((int) $row->dc_quizid === $quizid) {
            return [course_config_service::TRACK_DIRECT_CREDIT, (int) $row->dc_attempts_allowed, 0];
        }
        return [course_config_service::TRACK_CERTIFICATE, (int) $row->cert_attempts_allowed, 0];
    }

    /**
     * Already recorded? See the class docblock on why this tuple and not an attempt id.
     *
     * With a quiz, a row of another quiz submitted in the same second is not this attempt (two
     * parts of a split exam, say); a row with no quiz still counts, as it always has.
     *
     * @param int      $userid    Learner's user id.
     * @param int      $courseid  Course the exam belongs to.
     * @param string   $track     Exam track the attempt was made on.
     * @param int      $timetaken Submission timestamp of the attempt.
     * @param int|null $quizid    The attempt's quiz.
     * @return bool
     */
    public static function already_recorded(
        int $userid,
        int $courseid,
        string $track,
        int $timetaken,
        ?int $quizid = null
    ): bool {
        global $DB;

        $params = [
            'userid'     => $userid,
            'courseid'   => $courseid,
            'exam_track' => $track,
            'timetaken'  => $timetaken,
        ];
        if ($quizid === null) {
            return $DB->record_exists('local_completionhistory_exam_attempt', $params);
        }
        $params['quizid'] = $quizid;
        return $DB->record_exists_select(
            'local_completionhistory_exam_attempt',
            'userid = :userid AND courseid = :courseid AND exam_track = :exam_track AND timetaken = :timetaken
             AND (quizid = :quizid OR quizid IS NULL)',
            $params
        );
    }

    /**
     * Normalise an attempt's grade to 0-100, exactly as the observer does.
     *
     * @param stdClass $row Attempt row carrying sumgrades and quizsumgrades.
     * @return float|null Null when the attempt has no grade or the quiz has no total.
     */
    public static function grade_of(stdClass $row): ?float {
        if ($row->sumgrades === null || (float) $row->quizsumgrades <= 0) {
            return null;
        }
        return ((float) $row->sumgrades / (float) $row->quizsumgrades) * 100.0;
    }

    /**
     * Pass/fail against the grade item's threshold, on the same 0-100 scale.
     *
     * Returns null when there is no grade or no threshold — "no pass mark" is a third
     * state, and collapsing it to a fail would invent a failure on an academic record.
     *
     * @param stdClass   $row   Attempt row carrying the quiz id and quizgrade.
     * @param float|null $grade Normalised 0-100 grade, as returned by grade_of().
     * @return bool|null
     */
    public static function passed_of(stdClass $row, ?float $grade): ?bool {
        global $DB;

        if ($grade === null) {
            return null;
        }
        $gitem = $DB->get_record('grade_items', [
            'itemtype'     => 'mod',
            'itemmodule'   => 'quiz',
            'iteminstance' => (int) $row->quizid,
            'courseid'     => (int) $row->courseid,
        ]);
        if (!$gitem || (float) $gitem->gradepass <= 0 || (float) $row->quizgrade <= 0) {
            return null;
        }
        $threshold = ((float) $gitem->gradepass / (float) $row->quizgrade) * 100.0;
        return $grade >= $threshold;
    }

    /**
     * Duration in seconds, or null when the timestamps cannot support one.
     *
     * @param stdClass $row Attempt row carrying timestart and timefinish.
     * @return int|null
     */
    public static function duration_of(stdClass $row): ?int {
        $start = (int) $row->timestart;
        $finish = (int) $row->timefinish;
        return ($start > 0 && $finish > $start) ? ($finish - $start) : null;
    }

    /**
     * Renumber one (userid, courseid, exam_track, exam_part) sequence chronologically.
     *
     * attempt_number must mean "the Nth exam this learner sat on this track", not "the Nth
     * row we happened to write". record_attempt() can only append, so any insert of an
     * attempt older than an existing row leaves the sequence wrong; this is the step that
     * makes the ordering true regardless of insertion order.
     *
     * Ordered by (timetaken, id) — the id breaks ties because two attempts can, in
     * principle, share a submission second across different quizzes on one track.
     *
     * Rows already holding the right number are left alone, so the return value is the
     * number of rows this actually had to move.
     *
     * @param int    $userid   Learner's user id.
     * @param int    $courseid Course the exam belongs to.
     * @param string $track    Exam track whose sequence to renumber.
     * @param bool   $dryrun   Count what would change without writing.
     * @param int    $part     Part of the exam (0 when the exam is one quiz).
     * @return int Rows whose attempt_number was (or would be) corrected.
     */
    public static function renumber_group(
        int $userid,
        int $courseid,
        string $track,
        bool $dryrun = false,
        int $part = 0
    ): int {
        global $DB;

        // A recordSET, not get_records_sql: that keys its array by the first selected
        // column and would silently collapse a learner's rows into one.
        $rs = $DB->get_recordset_sql(
            "SELECT id, attempt_number, timetaken
               FROM {local_completionhistory_exam_attempt}
              WHERE userid = :userid AND courseid = :courseid AND exam_track = :track AND exam_part = :part
           ORDER BY timetaken, id",
            ['userid' => $userid, 'courseid' => $courseid, 'track' => $track, 'part' => $part]
        );

        $expected = 0;
        $changed = 0;
        foreach ($rs as $row) {
            $expected++;
            if ((int) $row->attempt_number !== $expected) {
                $changed++;
                if (!$dryrun) {
                    $DB->set_field(
                        'local_completionhistory_exam_attempt',
                        'attempt_number',
                        $expected,
                        ['id' => $row->id]
                    );
                }
            }
        }
        $rs->close();

        return $changed;
    }

    /**
     * Back-fill the candidates.
     *
     * @param bool     $dryrun   Report without writing.
     * @param int|null $courseid Restrict to one course.
     * @param int|null $userid   Restrict to one user.
     * @param int      $limit    0 for no limit.
     * @param callable|null $log Called with a message per candidate when verbose.
     * @return array{scanned:int,recorded:int,skipped:int,nograde:int,renumbered:int,sequences:int,rows:array}
     */
    public static function run(
        bool $dryrun = true,
        ?int $courseid = null,
        ?int $userid = null,
        int $limit = 0,
        ?callable $log = null
    ): array {
        self::$parts = [];
        $candidates = self::candidates($courseid, $userid, $limit);
        $scanned = 0;
        $recorded = 0;
        $skipped = 0;
        $nograde = 0;
        $rows = [];
        // Every (userid, courseid, track, part) this run inserted into. Renumbered afterwards,
        // because record_attempt can only APPEND and an older attempt inserted after a
        // newer one would otherwise carry a higher number than the exam it preceded.
        $touched = [];

        foreach ($candidates as $row) {
            $scanned++;
            [$track, $allowed, $part] = self::track_of($row);
            $timetaken = (int) ($row->timefinish ?: 0);

            if ($timetaken <= 0) {
                // Without a submission time the row cannot be deduped or ordered, and a
                // fabricated timestamp would be worse than the missing attempt.
                $skipped++;
                if ($log) {
                    $log(sprintf('skip  quizattempt=%d user=%d: no timefinish', $row->quizattemptid, $row->userid));
                }
                continue;
            }

            if (self::already_recorded((int) $row->userid, (int) $row->courseid, $track, $timetaken, (int) $row->quizid)) {
                $skipped++;
                if ($log) {
                    $log(sprintf(
                        'skip  quizattempt=%d user=%d course=%d %s: already recorded',
                        $row->quizattemptid,
                        $row->userid,
                        $row->courseid,
                        $track
                    ));
                }
                continue;
            }

            $grade = self::grade_of($row);
            if ($grade === null) {
                $nograde++;
            }
            $passed = self::passed_of($row, $grade);
            $duration = self::duration_of($row);

            $rows[] = [
                'quizattemptid' => (int) $row->quizattemptid,
                'userid'        => (int) $row->userid,
                'courseid'      => (int) $row->courseid,
                'quizid'        => (int) $row->quizid,
                'track'         => $track,
                'part'          => $part,
                'grade'         => $grade,
                'passed'        => $passed,
                'timetaken'     => $timetaken,
            ];

            if ($log) {
                $log(sprintf(
                    '%s quizattempt=%d user=%d course=%d %s grade=%s passed=%s taken=%d',
                    $dryrun ? 'would' : 'write',
                    $row->quizattemptid,
                    $row->userid,
                    $row->courseid,
                    $track,
                    $grade === null ? 'null' : number_format($grade, 2),
                    $passed === null ? 'null' : ($passed ? '1' : '0'),
                    $timetaken
                ));
            }

            if (!$dryrun) {
                exam_attempt_service::record_attempt(
                    (int) $row->userid,
                    (int) $row->courseid,
                    (int) $row->quizid,
                    $track,
                    $allowed,
                    $grade,
                    $passed,
                    $timetaken,
                    $duration,
                    $part
                );
            }
            $touched[(int) $row->userid . '|' . (int) $row->courseid . '|' . $track . '|' . $part] = [
                (int) $row->userid, (int) $row->courseid, $track, $part,
            ];
            $recorded++;
        }

        // Make attempt_number chronological for every sequence this run wrote into. Also
        // repairs a sequence an earlier run left out of order.
        //
        // In a DRY RUN this figure means something different and weaker, so it must not be
        // presented as a prediction: the candidate rows have not been inserted, so what it
        // measures is disorder ALREADY present in the table, not the disorder the inserts
        // would introduce. That cannot be predicted without simulating the writes.
        $renumbered = 0;
        foreach ($touched as [$u, $c, $t, $p]) {
            $moved = self::renumber_group($u, $c, $t, $dryrun, $p);
            $renumbered += $moved;
            if ($moved > 0 && $log) {
                $log($dryrun
                    ? sprintf('note  user=%d course=%d %s: %d existing row(s) already out of '
                        . 'chronological order (pre-insert)', $u, $c, $t, $moved)
                    : sprintf(
                        'renum user=%d course=%d %s: %d row(s) moved into chronological order',
                        $u,
                        $c,
                        $t,
                        $moved
                    ));
            }
        }

        return [
            'scanned'    => $scanned,
            'recorded'   => $recorded,
            'skipped'    => $skipped,
            'nograde'    => $nograde,
            'renumbered' => $renumbered,
            'sequences'  => count($touched),
            'rows'       => $rows,
        ];
    }
}
