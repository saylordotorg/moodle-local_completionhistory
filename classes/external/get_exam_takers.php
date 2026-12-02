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
 * Name and email of the people who sat a tracked exam, for the SIS (SIS-270).
 *
 * WHY. The exam feed carries a Moodle user id only. The SIS learns who an account belongs to from a
 * completion or from an account it created itself, so someone who sat an entrance exam and has not
 * applied (a prospect) appears in the SIS as a bare user id. Admissions wants to see them by name.
 *
 * DELIBERATELY NARROW. It answers only for accounts with at least one recorded exam attempt
 * (local_completionhistory_exam_attempt), never for any other account, so it cannot be used to read
 * the site's user list. Deleted accounts are left out. A user id it does not answer for is simply
 * missing from the result.
 *
 * Capability: the integration capability, like the exam attempt feed itself; the SIS already receives
 * names and emails with completions.
 *
 * @package    local_completionhistory
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_exam_takers extends external_api {
    /** User ids per call. */
    public const MAX_USERS = 200;

    /**
     * Describe the parameters accepted by execute().
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'userids' => new external_multiple_structure(
                new external_value(PARAM_INT, 'Moodle user id'),
                'Exam takers to name (at most 200)'
            ),
        ]);
    }

    /**
     * Name the exam takers among the given user ids.
     *
     * @param array $userids Moodle user ids.
     * @return array
     */
    public static function execute(array $userids): array {
        global $DB;
        $params = self::validate_parameters(self::execute_parameters(), ['userids' => $userids]);
        $systemcontext = \context_system::instance();
        self::validate_context($systemcontext);
        \local_completionhistory\local\security::require_enabled();
        require_capability('local/completionhistory:integrate', $systemcontext);

        $ids = array_values(array_unique(array_filter(array_map('intval', $params['userids']), fn($id) => $id > 0)));
        if (count($ids) > self::MAX_USERS) {
            throw new invalid_parameter_exception('At most ' . self::MAX_USERS . ' users per call.');
        }
        if (!$ids) {
            return ['users' => []];
        }
        [$in, $inparams] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'u');
        $rows = $DB->get_records_sql(
            "SELECT u.id, u.firstname, u.lastname, u.email, u.suspended
               FROM {user} u
              WHERE u.id $in
                AND u.deleted = 0
                AND EXISTS (SELECT 1 FROM {local_completionhistory_exam_attempt} ea WHERE ea.userid = u.id)
           ORDER BY u.id",
            $inparams
        );
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id'        => (int) $row->id,
                'firstname' => (string) $row->firstname,
                'lastname'  => (string) $row->lastname,
                'email'     => (string) $row->email,
                'suspended' => (bool) $row->suspended,
            ];
        }
        return ['users' => $out];
    }

    /**
     * Describe the return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'users' => new external_multiple_structure(new external_single_structure([
                'id'        => new external_value(PARAM_INT, 'Moodle user id'),
                'firstname' => new external_value(PARAM_TEXT, 'First name'),
                'lastname'  => new external_value(PARAM_TEXT, 'Last name'),
                'email'     => new external_value(PARAM_RAW_TRIMMED, 'Email address'),
                'suspended' => new external_value(PARAM_BOOL, 'The account is suspended'),
            ]), 'The given users who have a recorded exam attempt; any other id is left out'),
        ]);
    }
}
