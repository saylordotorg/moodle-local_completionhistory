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
 * Manages per-course exam assessment model configuration.
 *
 * Course types:
 *   standard    — No exam tracking. Default for unconfigured courses.
 *   program     — One program final exam, limited attempts (default 3). The exam may be split
 *                 into parts, one quiz each (MBA609: four unit final exams): the configured
 *                 quiz is part 1 and the further parts are in local_completionhistory_exam_part.
 *                 Each part's attempts are numbered, and limited, on their own.
 *   open_dual   — Direct credit exam + certificate final exam. DC has limited
 *                 attempts; cert is unlimited. Failing DC does not block cert.
 *   open_cert   — Certificate final exam only, unlimited attempts.
 *
 * @package    local_completionhistory
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class course_config_service {
    /** @var string Course type: no exam tracking (the default for unconfigured courses). */
    const TYPE_STANDARD  = 'standard';
    /** @var string Course type: one program final exam with limited attempts. */
    const TYPE_PROGRAM   = 'program';
    /** @var string Course type: direct credit exam plus certificate final exam. */
    const TYPE_OPEN_DUAL = 'open_dual';
    /** @var string Course type: certificate final exam only. */
    const TYPE_OPEN_CERT = 'open_cert';

    /** @var string Exam track: the program final exam. */
    const TRACK_PROGRAM_FINAL = 'program_final';
    /** @var string Exam track: the direct credit exam. */
    const TRACK_DIRECT_CREDIT = 'direct_credit';
    /** @var string Exam track: the certificate final exam. */
    const TRACK_CERTIFICATE   = 'certificate';

    /** @var string Table of the further parts of a program final exam. */
    const PART_TABLE = 'local_completionhistory_exam_part';

    /**
     * Human-readable labels for course types.
     *
     * @return string[] Labels keyed by course type constant.
     */
    public static function type_labels(): array {
        return [
            self::TYPE_STANDARD  => get_string('course_type_standard', 'local_completionhistory'),
            self::TYPE_PROGRAM   => get_string('course_type_program', 'local_completionhistory'),
            self::TYPE_OPEN_DUAL => get_string('course_type_open_dual', 'local_completionhistory'),
            self::TYPE_OPEN_CERT => get_string('course_type_open_cert', 'local_completionhistory'),
        ];
    }

    /**
     * Human-readable labels for exam tracks.
     *
     * @return string[] Labels keyed by track constant.
     */
    public static function track_labels(): array {
        return [
            self::TRACK_PROGRAM_FINAL => get_string('track_program_final', 'local_completionhistory'),
            self::TRACK_DIRECT_CREDIT => get_string('track_direct_credit', 'local_completionhistory'),
            self::TRACK_CERTIFICATE   => get_string('track_certificate', 'local_completionhistory'),
        ];
    }

    /**
     * Get the exam config for a course. Returns defaults if not configured.
     *
     * @param int $courseid Course id.
     * @return stdClass Config record with all fields populated.
     */
    public static function get_config(int $courseid): stdClass {
        global $DB;

        $config = $DB->get_record('local_completionhistory_course_exam_config', ['courseid' => $courseid]);
        if ($config) {
            $config->program_part_quizids = array_keys(self::get_part_quizids($courseid));
            return $config;
        }

        // Return a default (unsaved) config object.
        $default = new stdClass();
        $default->id                      = 0;
        $default->courseid                = $courseid;
        $default->course_type             = self::TYPE_STANDARD;
        $default->program_final_quizid    = null;
        $default->program_part_quizids    = [];
        $default->dc_quizid               = null;
        $default->cert_quizid             = null;
        $default->program_attempts_allowed = 3;
        $default->dc_attempts_allowed      = 3;
        $default->cert_attempts_allowed    = 0; // Unlimited.
        $default->notes                   = '';
        $default->timecreated             = 0;
        $default->timemodified            = 0;
        return $default;
    }

    /**
     * Save (insert or update) a course exam config.
     *
     * @param stdClass $config Must have courseid and course_type set.
     * @return int Record ID.
     */
    public static function save_config(stdClass $config): int {
        global $DB;

        $config = self::validate_config($config);
        $parts = $config->program_part_quizids;
        unset($config->program_part_quizids);
        $now = time();
        $existing = $DB->get_record('local_completionhistory_course_exam_config', ['courseid' => $config->courseid]);

        $transaction = $DB->start_delegated_transaction();
        if ($existing) {
            $config->id           = $existing->id;
            $config->timecreated  = $existing->timecreated;
            $config->timemodified = $now;
            $DB->update_record('local_completionhistory_course_exam_config', $config);
        } else {
            $config->timecreated  = $now;
            $config->timemodified = $now;
            $config->id = $DB->insert_record('local_completionhistory_course_exam_config', $config);
        }
        self::save_parts($config, $parts, $now);
        $transaction->allow_commit();

        return (int) $config->id;
    }

    /**
     * The further parts of a course's program final exam, in part order.
     *
     * @param int $courseid Course id.
     * @return int[] Part number (2, 3, ...) keyed by quiz id; empty when the exam is one quiz.
     */
    public static function get_part_quizids(int $courseid): array {
        global $DB;

        $parts = [];
        $rows = $DB->get_records(self::PART_TABLE, ['courseid' => $courseid], 'partnumber', 'id, quizid, partnumber');
        foreach ($rows as $row) {
            $parts[(int) $row->quizid] = (int) $row->partnumber;
        }
        return $parts;
    }

    /**
     * Which part of the exam a tracked quiz is.
     *
     * 0 when the exam is one quiz: every course configured before parts existed, and every direct
     * credit and certificate exam. When the program final exam has further parts, the configured
     * program final quiz is part 1 and the others carry their own numbers.
     *
     * @param int      $quizid The quiz.
     * @param stdClass $config The course's exam config (program_final_quizid is read).
     * @param int[]    $parts  get_part_quizids() for the course.
     * @return int
     */
    public static function part_number(int $quizid, stdClass $config, array $parts): int {
        if (isset($parts[$quizid])) {
            return $parts[$quizid];
        }
        if ($parts && (int) ($config->program_final_quizid ?? 0) === $quizid) {
            return 1;
        }
        return 0;
    }

    /**
     * Replace a course's exam parts, and bring its recorded attempts in line.
     *
     * Attempts recorded before the parts were set (or under a different split) are given their part
     * and renumbered within it, so attempt_number and the attempt limit stay per part.
     *
     * @param stdClass $config Validated config with id, courseid and program_final_quizid.
     * @param int[]    $parts  Validated further quiz ids, in part order.
     * @param int      $now    Timestamp.
     * @return void
     */
    private static function save_parts(stdClass $config, array $parts, int $now): void {
        global $DB;

        $current = self::get_part_quizids((int) $config->courseid);
        $wanted = [];
        foreach (array_values($parts) as $i => $quizid) {
            $wanted[$quizid] = $i + 2;
        }
        if ($current === $wanted) {
            if ($wanted) {
                exam_attempt_service::apply_parts((int) $config->courseid, $config, $wanted);
            }
            return;
        }

        $DB->delete_records(self::PART_TABLE, ['courseid' => $config->courseid]);
        foreach ($wanted as $quizid => $partnumber) {
            $DB->insert_record(self::PART_TABLE, (object) [
                'courseid'    => (int) $config->courseid,
                'quizid'      => $quizid,
                'partnumber'  => $partnumber,
                'timecreated' => $now,
            ]);
        }
        exam_attempt_service::apply_parts((int) $config->courseid, $config, $wanted);
    }

    /**
     * Delete the exam config for a course (resets to 'standard' defaults).
     *
     * @param int $courseid Course id.
     * @return void
     */
    public static function delete_config(int $courseid): void {
        global $DB;
        $DB->delete_records(self::PART_TABLE, ['courseid' => $courseid]);
        $DB->delete_records('local_completionhistory_course_exam_config', ['courseid' => $courseid]);
    }

    /**
     * Get all configured courses (paginated).
     *
     * @param int $page    0-based page number.
     * @param int $perpage Records per page.
     * @return array ['configs' => stdClass[], 'total' => int]
     */
    public static function get_all_configs(int $page = 0, int $perpage = 50): array {
        global $DB;

        $page = max(0, $page);
        $perpage = max(1, min(100, $perpage));
        $total   = $DB->count_records('local_completionhistory_course_exam_config');
        $configs = $DB->get_records(
            'local_completionhistory_course_exam_config',
            null,
            'timemodified DESC',
            '*',
            $page * $perpage,
            $perpage
        );

        return ['configs' => array_values($configs), 'total' => $total];
    }

    /**
     * Validate references and bounded values before persisting configuration.
     *
     * @param stdClass $config Submitted configuration.
     * @return stdClass Sanitized clone.
     */
    private static function validate_config(stdClass $config): stdClass {
        global $DB;

        $config = clone $config;
        $config->courseid = (int) ($config->courseid ?? 0);
        if ($config->courseid <= 0 || !$DB->record_exists('course', ['id' => $config->courseid])) {
            throw new \invalid_parameter_exception('A valid course is required.');
        }

        $types = array_keys(self::type_labels());
        if (!in_array($config->course_type ?? '', $types, true)) {
            throw new \invalid_parameter_exception('Unknown course exam type.');
        }

        $quizfields = ['program_final_quizid', 'dc_quizid', 'cert_quizid'];
        $quizids = [];
        foreach ($quizfields as $field) {
            $quizid = empty($config->$field) ? null : (int) $config->$field;
            if (
                $quizid !== null && !$DB->record_exists('quiz', [
                    'id' => $quizid,
                    'course' => $config->courseid,
                ])
            ) {
                throw new \invalid_parameter_exception('Every selected quiz must belong to the configured course.');
            }
            if ($quizid !== null && in_array($quizid, $quizids, true)) {
                throw new \invalid_parameter_exception('A quiz cannot be assigned to more than one exam track.');
            }
            $config->$field = $quizid;
            if ($quizid !== null) {
                $quizids[] = $quizid;
            }
        }

        // Further parts of the program final exam: program courses only, and only beside a part 1.
        $parts = [];
        $submitted = $config->program_part_quizids ?? [];
        if (!is_array($submitted)) {
            $submitted = $submitted === '' || $submitted === null ? [] : explode(',', (string) $submitted);
        }
        if ($config->course_type === self::TYPE_PROGRAM) {
            foreach ($submitted as $quizid) {
                $quizid = (int) $quizid;
                if ($quizid <= 0) {
                    continue;
                }
                if (!$DB->record_exists('quiz', ['id' => $quizid, 'course' => $config->courseid])) {
                    throw new \invalid_parameter_exception('Every selected quiz must belong to the configured course.');
                }
                if (in_array($quizid, $quizids, true) || in_array($quizid, $parts, true)) {
                    throw new \invalid_parameter_exception('A quiz cannot be assigned to more than one exam track.');
                }
                $parts[] = $quizid;
            }
            if ($parts && empty($config->program_final_quizid)) {
                throw new \invalid_parameter_exception('Choose the program final quiz (part 1) before further parts.');
            }
        }
        $config->program_part_quizids = $parts;

        foreach (['program_attempts_allowed', 'dc_attempts_allowed', 'cert_attempts_allowed'] as $field) {
            $value = (int) ($config->$field ?? 0);
            if ($value < 0 || $value > 99) {
                throw new \invalid_parameter_exception('Attempts allowed must be between 0 and 99.');
            }
            $config->$field = $value;
        }

        $config->notes = clean_param((string) ($config->notes ?? ''), PARAM_TEXT);
        return $config;
    }

    /**
     * Determine which exam track a quiz belongs to for a given course.
     * Returns null if the quiz is not configured as a tracked exam.
     *
     * @param int $quizid Quiz instance id.
     * @return stdClass|null Object with ->courseid, ->config, ->track, ->attempts_allowed and ->part
     *                       (see part_number()), or null.
     */
    public static function get_track_for_quiz(int $quizid): ?stdClass {
        global $DB;

        $sql = "SELECT id, courseid,
                       course_type,
                       program_final_quizid,
                       dc_quizid,
                       cert_quizid,
                       program_attempts_allowed,
                       dc_attempts_allowed,
                       cert_attempts_allowed
                  FROM {local_completionhistory_course_exam_config}
                 WHERE program_final_quizid = :q1
                    OR dc_quizid = :q2
                    OR cert_quizid = :q3";

        $row = $DB->get_record_sql($sql, ['q1' => $quizid, 'q2' => $quizid, 'q3' => $quizid]);
        if (!$row) {
            // A further part of a program final exam.
            $row = $DB->get_record_sql(
                "SELECT cec.id, cec.courseid, cec.course_type, cec.program_final_quizid, cec.dc_quizid,
                        cec.cert_quizid, cec.program_attempts_allowed, cec.dc_attempts_allowed,
                        cec.cert_attempts_allowed
                   FROM {" . self::PART_TABLE . "} p
                   JOIN {local_completionhistory_course_exam_config} cec ON cec.courseid = p.courseid
                  WHERE p.quizid = :quizid AND cec.course_type = :program",
                ['quizid' => $quizid, 'program' => self::TYPE_PROGRAM]
            );
            if (!$row) {
                return null;
            }
        }

        $result           = new stdClass();
        $result->courseid = $row->courseid;
        $result->config   = $row;
        $parts            = self::get_part_quizids((int) $row->courseid);
        $result->part     = self::part_number($quizid, $row, $parts);

        if ((int) $row->program_final_quizid === $quizid || isset($parts[$quizid])) {
            $result->track            = self::TRACK_PROGRAM_FINAL;
            $result->attempts_allowed = (int) $row->program_attempts_allowed;
        } else if ((int) $row->dc_quizid === $quizid) {
            $result->track            = self::TRACK_DIRECT_CREDIT;
            $result->attempts_allowed = (int) $row->dc_attempts_allowed;
        } else {
            $result->track            = self::TRACK_CERTIFICATE;
            $result->attempts_allowed = (int) $row->cert_attempts_allowed;
        }

        return $result;
    }

    /**
     * Returns the active exam tracks for a course type.
     * Used to validate attempt recording.
     *
     * @param string $coursetype One of the TYPE_* constants.
     * @return string[] Track constants active for that type.
     */
    public static function tracks_for_type(string $coursetype): array {
        return match ($coursetype) {
            self::TYPE_PROGRAM   => [self::TRACK_PROGRAM_FINAL],
            self::TYPE_OPEN_DUAL => [self::TRACK_DIRECT_CREDIT, self::TRACK_CERTIFICATE],
            self::TYPE_OPEN_CERT => [self::TRACK_CERTIFICATE],
            default              => [],
        };
    }
}
