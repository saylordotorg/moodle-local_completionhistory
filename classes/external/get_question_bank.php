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
 * The question bank of each course, every question its quizzes can draw from, for the SIS (SIS-271, A4).
 *
 * WHY. The SIS only learns a question once a student's attempt draws it (get_question_attempts). To
 * tag questions with outcomes before anyone sits the exam, and to count outcome coverage over the
 * whole bank, it needs the bank itself. Until now staff uploaded Moodle's XML export by hand.
 *
 * WHICH BANKS. Every question category in the course's own context or in the context of one of its
 * activities. That reads both layouts: before Moodle 5.0 a course's shared questions sit in the
 * course context; from 5.0 they sit in question bank activities (mod_qbank). A quiz's own bank ("This
 * quiz") is an activity context in both. Each row says which bank it came from (bankcmid, bankmodname;
 * 0 and '' for the course context).
 *
 * WHAT A ROW SAYS. One row per question bank entry, as its LATEST version: the entry id (the key
 * get_question_attempts also carries, so the SIS matches attempts exactly), its version and status,
 * Moodle idnumber, name, type, category (path below the bank's top category, as Moodle's XML export
 * writes it), the question text as plain text, and the default mark. NO ANSWERS: no correct answers,
 * no feedback, no hints (SIS plan decision 1). A Cloze question's subquestions (parent <> 0) are not
 * entries of their own and are left out, as are description and random items, which carry no mark.
 *
 * PAGING. Ordered by entry id with a strict keyset (since_id). A full read (changedsince 0) returns
 * the whole bank, so the SIS can mark what is gone; changedsince returns only entries whose latest
 * version was saved after it.
 *
 * Capability: the integration capability AND readquestionbank, because question text is exam
 * content the plugin has otherwise never sent (SIS plan decision 5).
 *
 * @package    local_completionhistory
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_question_bank extends external_api {
    /** Hard ceiling on rows per call, whatever the caller asks for. */
    private const MAX_LIMIT = 1000;

    /** Courses per call. */
    public const MAX_COURSES = 50;

    /** Characters of question text returned: what the SIS keeps. */
    public const MAX_TEXT = 4000;

    /** Question types that are not questions a student answers for a mark. */
    private const SKIPPED_QTYPES = ['description', 'random'];

    /**
     * A category's path below its bank's top category, as Moodle's XML export writes it: names joined
     * by "/", a "/" inside a name written "//". Pure and static so tests can exercise it without Moodle.
     *
     * @param array $categories Category id => object with ->name and ->parent, for the whole bank.
     * @param int $categoryid The category.
     * @return string The path, or 'top' for a question filed in the top category itself.
     */
    public static function category_path(array $categories, int $categoryid): string {
        $names = [];
        $seen = [];
        $id = $categoryid;
        while (isset($categories[$id]) && !isset($seen[$id])) {
            $seen[$id] = true;
            $category = $categories[$id];
            if ((int) $category->parent === 0) {
                break;
            }
            array_unshift($names, str_replace('/', '//', trim((string) $category->name)));
            $id = (int) $category->parent;
        }
        return $names ? implode('/', $names) : 'top';
    }

    /**
     * Question text as plain text: tags and embedded files removed, entities decoded, whitespace
     * collapsed, at most MAX_TEXT characters.
     *
     * A Cloze (multianswer) question's gaps are blanked. Moodle stores its text with {#n} placeholders
     * and the answers in subquestions, which this feed leaves out; a text that still carries an inline
     * definition such as {1:MULTICHOICE:=right~wrong} has it blanked too, so no answer is ever sent.
     *
     * @param string $html Question text as stored.
     * @param string $qtype Question type.
     * @return string
     */
    public static function plain_text(string $html, string $qtype = ''): string {
        if ($qtype === 'multianswer') {
            $html = preg_replace('/\{#\d+\}|\{\d*:(?:\\\\.|[^{}\\\\])*\}/u', ' ____ ', $html) ?? '';
        }
        $text = preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is', ' ', $html) ?? '';
        $text = preg_replace('/<(br|\/p|\/div|\/li|\/h[1-6]|\/tr)\b[^>]*>/i', ' ', $text) ?? '';
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        return \core_text::substr($text, 0, self::MAX_TEXT);
    }

    /**
     * Describe the parameters accepted by execute().
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseids' => new external_multiple_structure(
                new external_value(PARAM_INT, 'Course id'),
                'Courses whose banks to read (at most 50)'
            ),
            'since_id' => new external_value(
                PARAM_INT,
                'Return entries with an id AFTER this one (0 for the first page). Pass back next_since_id.',
                VALUE_DEFAULT,
                0
            ),
            'changedsince' => new external_value(
                PARAM_INT,
                'Only entries whose latest version was saved after this time (0 for the whole bank)',
                VALUE_DEFAULT,
                0
            ),
            'limit' => new external_value(PARAM_INT, 'Rows per page (at most 1000)', VALUE_DEFAULT, 500),
        ]);
    }

    /**
     * One page of the courses' question bank entries.
     *
     * @param array $courseids Course ids.
     * @param int $sinceid Entry id cursor.
     * @param int $changedsince Time filter, 0 for everything.
     * @param int $limit Rows per page.
     * @return array
     */
    public static function execute(array $courseids, int $sinceid = 0, int $changedsince = 0, int $limit = 500): array {
        global $DB;
        $params = self::validate_parameters(self::execute_parameters(), [
            'courseids'    => $courseids,
            'since_id'     => $sinceid,
            'changedsince' => $changedsince,
            'limit'        => $limit,
        ]);
        $systemcontext = \context_system::instance();
        self::validate_context($systemcontext);
        \local_completionhistory\local\security::require_enabled();
        require_capability('local/completionhistory:integrate', $systemcontext);
        require_capability('local/completionhistory:readquestionbank', $systemcontext);

        $ids = array_values(array_unique(array_filter(array_map('intval', $params['courseids']), fn($id) => $id > 0)));
        if (count($ids) > self::MAX_COURSES) {
            throw new invalid_parameter_exception('At most ' . self::MAX_COURSES . ' courses per call.');
        }
        $sinceid = max(0, (int) $params['since_id']);
        $changedsince = max(0, (int) $params['changedsince']);
        $limit = max(1, min(self::MAX_LIMIT, (int) $params['limit']));
        $empty = ['courses' => [], 'questions' => [], 'next_since_id' => $sinceid, 'truncated' => false];
        if (!$ids) {
            return $empty;
        }

        [$coursein, $courseparams] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'c');
        $courses = $DB->get_records_select(
            'course',
            "id $coursein AND id <> :siteid",
            $courseparams + ['siteid' => SITEID],
            'id',
            'id, idnumber, shortname'
        );
        $empty['courses'] = array_values(array_map(fn($c) => [
            'id' => (int) $c->id, 'idnumber' => (string) $c->idnumber, 'shortname' => (string) $c->shortname,
        ], $courses));
        if (!$courses) {
            return $empty;
        }

        // The banks: the course contexts, and every activity context in those courses that holds a
        // question category. Only contexts with categories, so the list stays short.
        [$foundin, $foundparams] = $DB->get_in_or_equal(array_keys($courses), SQL_PARAMS_NAMED, 'f');
        $banks = [];
        $coursectx = $DB->get_records_sql(
            "SELECT ctx.id, ctx.instanceid AS courseid
               FROM {context} ctx
              WHERE ctx.contextlevel = :level AND ctx.instanceid $foundin",
            $foundparams + ['level' => CONTEXT_COURSE]
        );
        foreach ($coursectx as $ctx) {
            $banks[(int) $ctx->id] = ['courseid' => (int) $ctx->courseid, 'cmid' => 0, 'modname' => ''];
        }
        $modulectx = $DB->get_records_sql(
            "SELECT DISTINCT ctx.id, cm.course AS courseid, cm.id AS cmid, m.name AS modname
               FROM {question_categories} qc
               JOIN {context} ctx ON ctx.id = qc.contextid AND ctx.contextlevel = :level
               JOIN {course_modules} cm ON cm.id = ctx.instanceid
               JOIN {modules} m ON m.id = cm.module
              WHERE cm.course $foundin",
            $foundparams + ['level' => CONTEXT_MODULE]
        );
        foreach ($modulectx as $ctx) {
            $banks[(int) $ctx->id] = [
                'courseid' => (int) $ctx->courseid,
                'cmid' => (int) $ctx->cmid,
                'modname' => (string) $ctx->modname,
            ];
        }

        [$ctxin, $ctxparams] = $DB->get_in_or_equal(array_keys($banks), SQL_PARAMS_NAMED, 'x');
        $categories = $DB->get_records_select(
            'question_categories',
            "contextid $ctxin",
            $ctxparams,
            'id',
            'id, name, parent, contextid'
        );
        if (!$categories) {
            return $empty;
        }

        [$skipin, $skipparams] = $DB->get_in_or_equal(self::SKIPPED_QTYPES, SQL_PARAMS_NAMED, 'q', false);
        $sql = "SELECT qbe.id AS entryid,
                       qbe.idnumber,
                       qbe.questioncategoryid AS categoryid,
                       qc.contextid,
                       qv.version,
                       qv.status,
                       q.id AS questionid,
                       q.name,
                       q.qtype,
                       q.questiontext,
                       q.defaultmark,
                       q.timemodified
                  FROM {question_bank_entries} qbe
                  JOIN {question_categories} qc ON qc.id = qbe.questioncategoryid
                  JOIN {question_versions} qv
                       ON qv.questionbankentryid = qbe.id
                      AND qv.version = (
                           SELECT MAX(v2.version)
                             FROM {question_versions} v2
                            WHERE v2.questionbankentryid = qbe.id
                      )
                  JOIN {question} q ON q.id = qv.questionid
                 WHERE qc.contextid $ctxin
                   AND qbe.id > :sinceid
                   AND q.parent = 0
                   AND q.qtype $skipin
                   AND q.timemodified > :changedsince
              ORDER BY qbe.id ASC";
        $rows = $DB->get_records_sql(
            $sql,
            $ctxparams + $skipparams + ['sinceid' => $sinceid, 'changedsince' => $changedsince ?: -1],
            0,
            $limit
        );

        $out = [];
        foreach ($rows as $row) {
            $bank = $banks[(int) $row->contextid];
            $path = self::category_path($categories, (int) $row->categoryid);
            $out[] = [
                'courseid'            => $bank['courseid'],
                'bankcmid'            => $bank['cmid'],
                'bankmodname'         => $bank['modname'],
                'questionbankentryid' => (int) $row->entryid,
                'idnumber'            => (string) ($row->idnumber ?? ''),
                'version'             => (int) $row->version,
                'status'              => (string) $row->status,
                'questionid'          => (int) $row->questionid,
                'name'                => (string) $row->name,
                'qtype'               => (string) $row->qtype,
                'categoryid'          => (int) $row->categoryid,
                'categorypath'        => $path,
                'categoryname'        => trim((string) ($categories[(int) $row->categoryid]->name ?? '')),
                'questiontext'        => self::plain_text((string) $row->questiontext, (string) $row->qtype),
                'defaultmark'         => (float) $row->defaultmark,
                'timemodified'        => (int) $row->timemodified,
            ];
        }
        $last = $rows ? end($rows) : null;
        return [
            'courses'       => $empty['courses'],
            'questions'     => $out,
            'next_since_id' => $last ? (int) $last->entryid : $sinceid,
            'truncated'     => count($rows) === $limit,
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
                'id'        => new external_value(PARAM_INT, 'Course id'),
                'idnumber'  => new external_value(PARAM_RAW, 'Course ID number'),
                'shortname' => new external_value(PARAM_TEXT, 'Course short name'),
            ]), 'The requested courses that exist: a course listed here with no questions has an empty bank'),
            'questions' => new external_multiple_structure(new external_single_structure([
                'courseid'            => new external_value(PARAM_INT, 'Course id'),
                'bankcmid'            => new external_value(PARAM_INT, 'Course module of the bank; 0 for the course\'s own bank'),
                'bankmodname'         => new external_value(PARAM_RAW, 'Module of the bank (qbank, quiz); empty for the course'),
                'questionbankentryid' => new external_value(PARAM_INT, 'Question bank entry: the question across versions'),
                'idnumber'            => new external_value(PARAM_RAW, 'Moodle ID number of the entry, may be empty'),
                'version'             => new external_value(PARAM_INT, 'Latest version'),
                'status'              => new external_value(PARAM_ALPHA, 'Status of that version: ready, hidden or draft'),
                'questionid'          => new external_value(PARAM_INT, 'Question id of that version'),
                'name'                => new external_value(PARAM_TEXT, 'Question name'),
                'qtype'               => new external_value(PARAM_PLUGIN, 'Question type'),
                'categoryid'          => new external_value(PARAM_INT, 'Question category id'),
                'categorypath'        => new external_value(PARAM_RAW, 'Category path below the bank\'s top category'),
                'categoryname'        => new external_value(PARAM_RAW, 'Category name'),
                'questiontext'        => new external_value(PARAM_RAW, 'Question text as plain text, at most 4000 characters'),
                'defaultmark'         => new external_value(PARAM_FLOAT, 'Default mark'),
                'timemodified'        => new external_value(PARAM_INT, 'When that version was saved'),
            ])),
            'next_since_id' => new external_value(PARAM_INT, 'Pass back as since_id'),
            'truncated'     => new external_value(PARAM_BOOL, 'A full page: call again with the cursor'),
        ]);
    }
}
