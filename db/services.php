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

/**
 * Web service definitions for local_completionhistory.
 *
 * @package    local_completionhistory
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$functions = [
    'local_completionhistory_get_user_certificates' => [
        'classname'    => 'local_completionhistory\external\get_user_certificates',
        'description'  => 'List a learner\'s issued tool_certificate certificates, by email.',
        'type'         => 'read',
        // Not callable from page JavaScript: a by-email read reachable with any
        // logged-in session cookie would let one user enumerate another's
        // certificate codes, and a code is a bearer credential for the public
        // verify page. Server-to-server tokens only.
        'ajax'         => false,
        'capabilities' => 'local/completionhistory:viewcertificates',
    ],
    'local_completionhistory_revoke_course_certificate' => [
        'classname'    => 'local_completionhistory\external\revoke_course_certificate',
        'description'  => 'Revoke the course certificate identified by a matching achievement and certificate code.',
        'type'         => 'write',
        'ajax'         => false,
        'capabilities' => 'local/completionhistory:integrate,local/completionhistory:revokecertificates',
    ],
    'local_completionhistory_get_user_achievements' => [
        'classname'    => 'local_completionhistory\external\get_user_achievements',
        'description'  => 'Retrieve achievement records for a user.',
        'type'         => 'read',
        'ajax'         => true,
        'capabilities' => 'local/completionhistory:viewown',
    ],
    'local_completionhistory_get_course_replacement' => [
        'classname'    => 'local_completionhistory\external\get_course_replacement',
        'description'  => 'Get the replacement mapping for a retired course.',
        'type'         => 'read',
        'ajax'         => true,
        'capabilities' => 'local/completionhistory:viewown',
    ],
    'local_completionhistory_get_recent_achievements' => [
        'classname'    => 'local_completionhistory\external\get_recent_achievements',
        'description'  => 'Retrieve recent achievement records for SIS sync.',
        'type'         => 'read',
        'ajax'         => false,
        'capabilities' => 'local/completionhistory:integrate',
    ],
    'local_completionhistory_get_purge_audit' => [
        'classname'    => 'local_completionhistory\external\get_purge_audit',
        'description'  => 'Retrieve purge audit records.',
        'type'         => 'read',
        'ajax'         => false,
        'capabilities' => 'local/completionhistory:integrate',
    ],
    'local_completionhistory_get_unsynced_outbox' => [
        'classname'    => 'local_completionhistory\external\get_unsynced_outbox',
        'description'  => 'Retrieve unsynced outbox rows (durable SIS sync queue).',
        'type'         => 'read',
        'ajax'         => false,
        'capabilities' => 'local/completionhistory:integrate',
    ],
    'local_completionhistory_mark_outbox_sent' => [
        'classname'    => 'local_completionhistory\external\mark_outbox_sent',
        'description'  => 'Acknowledge outbox rows after the SIS has consumed them.',
        'type'         => 'write',
        'ajax'         => false,
        'capabilities' => 'local/completionhistory:integrate',
    ],
    'local_completionhistory_provision_applicant' => [
        'classname'    => 'local_completionhistory\external\provision_applicant',
        'description'  => 'Create/find a user account by email (SIS admissions). Account only — '
            . 'programme placement is an SIS fact since SIS-165.',
        'type'         => 'write',
        'ajax'         => false,
        'capabilities' => 'local/completionhistory:integrate,local/completionhistory:provisionusers',
    ],
    'local_completionhistory_get_profile_fields' => [
        'classname'    => 'local_completionhistory\external\get_profile_fields',
        'description'  => 'List the standard and custom user profile fields the SIS field mapping may write. '
            . 'Field definitions only, never user data.',
        'type'         => 'read',
        'ajax'         => false,
        'capabilities' => 'local/completionhistory:integrate',
    ],
    'local_completionhistory_set_user_fields' => [
        'classname'    => 'local_completionhistory\external\set_user_fields',
        'description'  => 'Write SIS-mapped fields (ID number, standard and custom profile fields) to a learner '
            . 'account, one outcome per field. The SIS is authoritative; empty values are never written.',
        'type'         => 'write',
        'ajax'         => false,
        'capabilities' => 'local/completionhistory:integrate,local/completionhistory:updateprofiles',
    ],
    'local_completionhistory_set_password' => [
        'classname'    => 'local_completionhistory\external\set_password',
        'description'  => 'Complete one-time initial password setup for an eligible manual-auth learner.',
        'type'         => 'write',
        'ajax'         => false,
        'capabilities' => 'local/completionhistory:integrate,local/completionhistory:resetpasswords',
    ],
    // Six contact fields and nothing else, so the SIS never needs core_user_update_users —
    // which could also change auth, password, username and roles (SIS-33). Non-learner
    // accounts are refused, matching create_login_key.
    'local_completionhistory_update_user_profile' => [
        'classname'    => 'local_completionhistory\external\update_user_profile',
        'description'  => 'Apply a SIS profile correction to whitelisted Moodle contact fields, by email.',
        'type'         => 'write',
        'ajax'         => false,
        'capabilities' => 'local/completionhistory:integrate,local/completionhistory:updateprofiles',
    ],
    // Proctoring flags for the SIS exam-review queue. The plugin evaluates these
    // rules at render time only, so without this the matches exist nowhere the SIS
    // can see them (SIS-69).
    'local_completionhistory_get_flagged_attempts' => [
        'classname'    => 'local_completionhistory\external\get_flagged_attempts',
        'description'  => 'Exam attempts matching the configured system flags (SIS exam-review case queue).',
        'type'         => 'read',
        'ajax'         => false,
        'capabilities' => 'local/completionhistory:integrate',
    ],
    // Course catalog, wrapping core reads the SIS token is deliberately not
    // authorised for. Without this the SIS course sync had never worked (SIS-44).
    'local_completionhistory_list_courses' => [
        'classname'    => 'local_completionhistory\\external\\list_courses',
        'description'  => 'Course catalog and category tree (SIS course mapping / catalog sync).',
        'type'         => 'read',
        'ajax'         => false,
        'capabilities' => 'local/completionhistory:integrate',
    ],
    // Login and last-access timestamps, which are a different question from
    // academic activity and could not be answered at all before (SIS-43).
    'local_completionhistory_get_grade_items' => [
        'classname'    => 'local_completionhistory\external\get_grade_items',
        'description'  => 'Per-grade-item grades for SIS grade ingestion (SIS-42). Authorised alternative to the core '
            . 'gradereport_user_get_grade_items, which the SIS token cannot call.',
        'type'         => 'read',
        'ajax'         => false,
        'capabilities' => 'local/completionhistory:integrate',
    ],
    'local_completionhistory_get_user_activity' => [
        'classname'    => 'local_completionhistory\\external\\get_user_activity',
        'description'  => 'Login and last-access timestamps for learners (SIS engagement / last-login reporting).',
        'type'         => 'read',
        'ajax'         => false,
        'capabilities' => 'local/completionhistory:integrate',
    ],
    'local_completionhistory_list_programs' => [
        'classname'    => 'local_completionhistory\external\list_programs',
        'description'  => 'List enrol_programs programs and their member courses (SIS program registry sync).',
        'type'         => 'read',
        'ajax'         => false,
        'capabilities' => 'local/completionhistory:integrate',
    ],
    'local_completionhistory_get_course_progress' => [
        'classname'    => 'local_completionhistory\external\get_course_progress',
        'description'  => 'Per-learner, per-course progress as Moodle measures it (share of completion-tracked '
            . 'activities completed), as a resumable feed for the SIS mid-course survey (SIS-246).',
        'type'         => 'read',
        'ajax'         => false,
        'capabilities' => 'local/completionhistory:integrate',
    ],
    // Each learner's completion state in each activity, the detail behind get_course_progress.
    'local_completionhistory_get_activity_completion' => [
        'classname'    => 'local_completionhistory\\external\\get_activity_completion',
        'description'  => 'Per-learner, per-activity completion state (incomplete, complete, passed, failed), '
            . 'whether a teacher overrode it and when it changed, as a resumable feed. No names.',
        'type'         => 'read',
        'ajax'         => false,
        'capabilities' => 'local/completionhistory:integrate',
    ],
    'local_completionhistory_get_user_inprogress_courses' => [
        'classname'    => 'local_completionhistory\external\get_user_inprogress_courses',
        'description'  => 'Courses a user has started but not completed (SIS requirements/teach-out engine).',
        'type'         => 'read',
        'ajax'         => false,
        'capabilities' => 'local/completionhistory:integrate',
    ],
    'local_completionhistory_enrol_user_in_course' => [
        'classname'    => 'local_completionhistory\external\enrol_user_in_course',
        'description'  => 'Manually enrol a user into a course by email + idnumber (SIS course-window pacer / alumni enrolment).',
        'type'         => 'write',
        'ajax'         => false,
        'capabilities' => 'local/completionhistory:integrate,local/completionhistory:enrolusers',
    ],
    // The counterpart of the enrolment above, and 'write' for the same reason: it changes
    // what a learner can open. SUSPENDS rather than deletes — see the class comment for why
    // a link labelled "Leave" must not be able to remove a student's grades.
    'local_completionhistory_unenrol_user_from_course' => [
        'classname'    => 'local_completionhistory\external\unenrol_user_from_course',
        'description'  => 'Suspend a learner\'s manual enrolment in a course by email + idnumber, keeping grades and '
            . 'attempts (SIS "Leave course").',
        'type'         => 'write',
        'ajax'         => false,
        'capabilities' => 'local/completionhistory:integrate,local/completionhistory:enrolusers',
    ],
    // SIS-264 Part B. 'write': it changes how many times a learner may sit an exam. A per-user quiz
    // override on the course's program final quiz; never lowers one, and writes nothing when none is needed.
    'local_completionhistory_grant_exam_attempts' => [
        'classname'    => 'local_completionhistory\external\grant_exam_attempts',
        'description'  => 'Give a learner a fresh set of program final exam attempts in a course, by email + idnumber, '
            . 'through a per-user quiz override (SIS course reset on admission to a new programme).',
        'type'         => 'write',
        'ajax'         => false,
        'capabilities' => 'local/completionhistory:integrate,local/completionhistory:grantattempts',
    ],
    // SIS-242: the questions of every recorded exam attempt, for the per-question exam audit.
    'local_completionhistory_get_question_attempts' => [
        'classname'    => 'local_completionhistory\\external\\get_question_attempts',
        'description'  => 'Page through the questions of recorded exam attempts: question, bank entry, category, '
            . 'maximum mark and the final state and fraction. No response text or learner identity.',
        'type'         => 'read',
        'ajax'         => false,
        'capabilities' => 'local/completionhistory:integrate',
    ],
    // SIS-271 (A4): each course's question bank, so questions can be tagged before anyone draws them.
    'local_completionhistory_get_question_bank' => [
        'classname'    => 'local_completionhistory\\external\\get_question_bank',
        'description'  => 'Page through the question banks of given courses (course and activity banks, Moodle 4.5 '
            . 'and 5.x layouts): entry, version, name, type, category path, plain question text and default mark. '
            . 'No answers or feedback.',
        'type'         => 'read',
        'ajax'         => false,
        'capabilities' => 'local/completionhistory:integrate,local/completionhistory:readquestionbank',
    ],
    // SIS-272: each course's sections, activities and resources, for the SIS course panel.
    'local_completionhistory_get_course_contents' => [
        'classname'    => 'local_completionhistory\\external\\get_course_contents',
        'description'  => 'The sections and activities of given courses: type, name, link, visibility, '
            . 'restrictions, completion tracking and grading. No learner data.',
        'type'         => 'read',
        'ajax'         => false,
        'capabilities' => 'local/completionhistory:integrate',
    ],
    // SIS-270: names and emails of exam takers the SIS cannot otherwise identify.
    'local_completionhistory_get_exam_takers' => [
        'classname'    => 'local_completionhistory\\external\\get_exam_takers',
        'description'  => 'Name and email of given users, only those with a recorded exam attempt.',
        'type'         => 'read',
        'ajax'         => false,
        'capabilities' => 'local/completionhistory:integrate',
    ],
    // Backfills on a site whose command line the institution cannot reach (0.11.0): queued here,
    // run by cron, read back with get_backfill_run.
    'local_completionhistory_request_backfill' => [
        'classname'    => 'local_completionhistory\external\request_backfill',
        'description'  => 'Queue a backfill or grade refresh (achievements, exams or grades) for cron, or return '
            . 'the run of that job already queued or running.',
        'type'         => 'write',
        'ajax'         => false,
        'capabilities' => 'local/completionhistory:integrate,local/completionhistory:runbackfill',
    ],
    'local_completionhistory_get_backfill_run' => [
        'classname'    => 'local_completionhistory\external\get_backfill_run',
        'description'  => 'Read one backfill run: status, counts and the last lines of output.',
        'type'         => 'read',
        'ajax'         => false,
        'capabilities' => 'local/completionhistory:integrate,local/completionhistory:runbackfill',
    ],
    // The one function here that can produce a LOGGED-IN BROWSER SESSION rather than
    // just data. 'write' rather than 'read' for that reason, even though it writes only
    // a key: the type is what an administrator reads when deciding what a token can do,
    // and calling this a read would understate it (SIS-29).
    // Course management from the SIS Courses page (0.15.0). 'write' and not AJAX-callable, like the
    // enrolment functions. A delete is refused inside Moodle for a course anyone has used.
    'local_completionhistory_create_course' => [
        'classname'    => 'local_completionhistory\\external\\create_course',
        'description'  => 'Create a course (full name, short name, idnumber, category, visibility, plain-text summary) '
            . 'with the site\'s course defaults (SIS Courses page).',
        'type'         => 'write',
        'ajax'         => false,
        'capabilities' => 'local/completionhistory:integrate,local/completionhistory:managecourses',
    ],
    'local_completionhistory_update_course' => [
        'classname'    => 'local_completionhistory\\external\\update_course',
        'description'  => 'Change a course\'s full name, short name, idnumber, category, visibility or summary; '
            . 'only the fields sent change (SIS Courses page, including hiding a course).',
        'type'         => 'write',
        'ajax'         => false,
        'capabilities' => 'local/completionhistory:integrate,local/completionhistory:managecourses',
    ],
    'local_completionhistory_get_course_usage' => [
        'classname'    => 'local_completionhistory\\external\\get_course_usage',
        'description'  => 'Count what has used a course (enrolments, grades, quiz attempts, completions, ledger rows), '
            . 'so the SIS can say whether it may be deleted. Counts only.',
        'type'         => 'read',
        'ajax'         => false,
        'capabilities' => 'local/completionhistory:integrate,local/completionhistory:managecourses',
    ],
    'local_completionhistory_delete_course' => [
        'classname'    => 'local_completionhistory\\external\\delete_course',
        'description'  => 'Delete a course nobody has used, confirmed by its idnumber (else shortname). Refused for a '
            . 'course with any enrolment, grade, attempt or completion.',
        'type'         => 'write',
        'ajax'         => false,
        'capabilities' => 'local/completionhistory:integrate,local/completionhistory:managecourses',
    ],
    'local_completionhistory_create_login_key' => [
        'classname'    => 'local_completionhistory\external\create_login_key',
        'description'  => 'Mint a single-use, IP-bound, 60-second key that logs one student into Moodle in a browser '
            . '(SIS "Open in Moodle" deep links).',
        'type'         => 'write',
        // Not callable from page JavaScript. An AJAX-exposed login-key minter would be
        // reachable with any logged-in user's session cookie, which is a different and
        // much larger attack surface than a server-to-server token.
        'ajax'         => false,
        'capabilities' => 'local/completionhistory:integrate,local/completionhistory:createloginkeys',
    ],
];

/*
 * THIS SERVICE NAME MUST NOT BE CHANGED, despite the plugin now being displayed as "Saylor SIS
 * Integration". It is not a label — it is the key Moodle matches on.
 *
 * `external_update_descriptions()` (lib/upgradelib.php) loads the site's services for this
 * component and, for any whose `name` is absent from the array below, runs:
 *
 *     delete_records('external_tokens',            ['externalserviceid' => $dbservice->id]);
 *     delete_records('external_services_functions', ...);
 *     delete_records('external_services_users',     ...);
 *     delete_records('external_services',           ['id' => $dbservice->id]);
 *
 * It matches on NAME, not on `shortname` — the shortname below is only kept in step afterwards.
 * So renaming this key does not rename the service: it DELETES the production token and the
 * authorised-user grant on the next upgrade, then creates an empty new service. The SIS would
 * start failing to authenticate the moment the plugin was upgraded, with nothing in the plugin
 * pointing at the cause.
 *
 * Rename it only alongside minting a new token and updating the Moodle secret, deliberately.
 */
$services = [
    'Completion History SIS' => [
        'functions'       => [
            'local_completionhistory_get_user_certificates',
            'local_completionhistory_revoke_course_certificate',
            'local_completionhistory_get_user_achievements',
            'local_completionhistory_get_course_replacement',
            'local_completionhistory_get_recent_achievements',
            'local_completionhistory_get_purge_audit',
            'local_completionhistory_get_unsynced_outbox',
            'local_completionhistory_mark_outbox_sent',
            'local_completionhistory_provision_applicant',
            'local_completionhistory_set_password',
            'local_completionhistory_get_flagged_attempts',
            'local_completionhistory_list_courses',
            'local_completionhistory_get_user_activity',
            'local_completionhistory_get_grade_items',
            'local_completionhistory_list_programs',
            'local_completionhistory_get_user_inprogress_courses',
            'local_completionhistory_get_course_progress',
            'local_completionhistory_get_activity_completion',
            'local_completionhistory_enrol_user_in_course',
            'local_completionhistory_unenrol_user_from_course',
            'local_completionhistory_grant_exam_attempts',
            'local_completionhistory_request_backfill',
            'local_completionhistory_get_question_attempts',
            'local_completionhistory_get_question_bank',
            'local_completionhistory_get_course_contents',
            'local_completionhistory_get_exam_takers',
            'local_completionhistory_get_backfill_run',
            'local_completionhistory_create_login_key',
            'local_completionhistory_update_user_profile',
            'local_completionhistory_get_profile_fields',
            'local_completionhistory_set_user_fields',
            'local_completionhistory_create_course',
            'local_completionhistory_update_course',
            'local_completionhistory_get_course_usage',
            'local_completionhistory_delete_course',
        ],
        'restrictedusers' => 1,
        'enabled'         => 0,
        'shortname'       => 'completionhistory_sis',
    ],
];
