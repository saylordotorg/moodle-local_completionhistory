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
use local_completionhistory\local\artifact_service;
use local_completionhistory\local\ledger_service;
use local_completionhistory\local\security;

/**
 * Revoke one certificate linked to the specified course achievement.
 *
 * @package    local_completionhistory
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class revoke_course_certificate extends external_api {
    /**
     * Describe the achievement and the certificate the registrar selected.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'ledgeruuid' => new external_value(PARAM_ALPHANUMEXT, 'Achievement UUID'),
            'userid' => new external_value(PARAM_INT, 'Recipient Moodle user ID'),
            'courseid' => new external_value(PARAM_INT, 'Moodle course ID'),
            'code' => new external_value(PARAM_ALPHANUM, 'Certificate verification code'),
        ]);
    }

    /**
     * Resolve the issue from the ledger on this site and revoke it with the certificate manager.
     *
     * @param string $ledgeruuid Achievement UUID.
     * @param int $userid Recipient Moodle user ID.
     * @param int $courseid Moodle course ID.
     * @param string $code Certificate verification code.
     * @return array Confirmation for this exact achievement.
     */
    public static function execute(string $ledgeruuid, int $userid, int $courseid, string $code): array {
        global $DB;

        $params = self::validate_parameters(self::execute_parameters(), compact('ledgeruuid', 'userid', 'courseid', 'code'));
        $context = \context_system::instance();
        self::validate_context($context);
        security::require_enabled();
        require_capability('local/completionhistory:integrate', $context);
        require_capability('local/completionhistory:revokecertificates', $context);

        if (!class_exists(\tool_certificate\template::class)) {
            throw new \moodle_exception('certificaterevocationunavailable', 'local_completionhistory');
        }
        $code = strtoupper($params['code']);
        if ($userid <= 0 || $courseid <= 0 || $courseid === SITEID || !preg_match('/^[A-Z0-9]{6,20}$/D', $code)) {
            throw new \invalid_parameter_exception('Invalid course certificate reference.');
        }
        $coursecontext = \context_course::instance($courseid);
        self::validate_context($coursecontext);
        require_capability('tool/certificate:issue', $coursecontext);

        $achievement = $DB->get_record('local_completionhistory_achievement', [
            'ledgeruuid' => $params['ledgeruuid'],
            'userid' => $params['userid'],
            'courseid' => $params['courseid'],
        ], 'id, ledgeruuid, artifactstorage');
        if (!$achievement) {
            throw new \moodle_exception('certificateissuemismatch', 'local_completionhistory');
        }

        $confirmation = ['ledgeruuid' => $achievement->ledgeruuid, 'revoked' => true];
        $stored = artifact_service::certificate_code_from_storage((string) $achievement->artifactstorage);
        if (strtoupper($stored) !== $code) {
            // A timeout can lose the response after the observer cleared the artifact. Only a recorded
            // withdrawal of this code on this achievement can confirm a retry. Never touch a replacement.
            $history = $DB->get_records('local_completionhistory_ach_revision', [
                'achievementid' => $achievement->id,
                'fieldname' => 'artifactstorage',
                'reason' => ledger_service::REVISION_CERTIFICATE_CLEARED,
            ], '', 'id, oldvalue');
            foreach ($history as $change) {
                $previous = artifact_service::certificate_code_from_storage((string) $change->oldvalue);
                if (strtoupper($previous) === $code && !$DB->record_exists('tool_certificate_issues', ['code' => $previous])) {
                    return $confirmation;
                }
            }
            throw new \moodle_exception('certificateissuemismatch', 'local_completionhistory');
        }

        $issue = $DB->get_record('tool_certificate_issues', [
            'code' => $stored,
            'userid' => $userid,
            'courseid' => $courseid,
        ], 'id, templateid', MUST_EXIST);
        // Enforce the same template and tenant checks as the certificate manager's own action.
        $template = \tool_certificate\template::instance($issue->templateid);
        if (!$template->can_revoke($userid, $coursecontext)) {
            throw new \required_capability_exception($coursecontext, 'tool/certificate:issue', 'nopermissions', 'error');
        }
        $template->revoke_issue((int) $issue->id);
        if ($DB->record_exists('tool_certificate_issues', ['code' => $stored])) {
            throw new \moodle_exception('certificaterevocationunavailable', 'local_completionhistory');
        }
        return $confirmation;
    }

    /**
     * Describe a successful revocation.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'ledgeruuid' => new external_value(PARAM_ALPHANUMEXT, 'Achievement UUID'),
            'revoked' => new external_value(PARAM_BOOL, 'Certificate revocation confirmed'),
        ]);
    }
}
