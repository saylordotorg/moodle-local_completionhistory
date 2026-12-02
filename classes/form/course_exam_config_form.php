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

namespace local_completionhistory\form;

use html_writer;
use local_completionhistory\local\course_config_service;

defined('MOODLE_INTERNAL') || die();
require_once($CFG->libdir . '/formslib.php');

/**
 * Form for adding or editing a course exam configuration.
 *
 * Custom data:
 *   - course      stdClass|null  The course being edited (id, fullname, shortname), or null when adding.
 *   - quizoptions array          Quiz select options keyed by quiz id ('' => not mapped) for that course.
 *
 * The per-track sections are shown and hidden with hideIf rules keyed on the
 * course type, so no page-level JavaScript is needed.
 *
 * @package    local_completionhistory
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class course_exam_config_form extends \moodleform {
    /** @var int Smallest number of attempts for the limited (program and direct credit) tracks. */
    const LIMITED_ATTEMPTS_MIN = 1;
    /** @var int Largest number of attempts for the limited (program and direct credit) tracks. */
    const LIMITED_ATTEMPTS_MAX = 10;
    /** @var int Smallest number of certificate attempts (0 means unlimited). */
    const CERT_ATTEMPTS_MIN = 0;
    /** @var int Largest number of certificate attempts. */
    const CERT_ATTEMPTS_MAX = 99;
    /** @var int Most parts a program final exam can be split into (part 1 is the program final quiz). */
    const MAX_PARTS = 6;

    /**
     * The form fields for parts 2 to MAX_PARTS of a split program final exam.
     *
     * @return int[] Part number keyed by field name.
     */
    public static function part_fields(): array {
        $fields = [];
        for ($part = 2; $part <= self::MAX_PARTS; $part++) {
            $fields['program_part_' . $part] = $part;
        }
        return $fields;
    }

    /**
     * The further parts' quiz ids, in part order, from submitted form data.
     *
     * @param array $data Submitted data.
     * @return int[]
     */
    public static function parts_from(array $data): array {
        $parts = [];
        foreach (array_keys(self::part_fields()) as $field) {
            if (!empty($data[$field])) {
                $parts[] = (int) $data[$field];
            }
        }
        return $parts;
    }

    /**
     * Form values for a saved config's further parts.
     *
     * @param int[] $partquizids Quiz ids in part order, as course_config_service::get_config() gives them.
     * @return array Quiz id (or '') keyed by field name.
     */
    public static function part_defaults(array $partquizids): array {
        $values = [];
        $partquizids = array_values($partquizids);
        foreach (self::part_fields() as $field => $part) {
            $values[$field] = $partquizids[$part - 2] ?? '';
        }
        return $values;
    }

    /**
     * The attempts fields a course type uses, with the range each must be in.
     *
     * Only these are checked: the other tracks' fields are hidden for the type, and the browser does
     * not post a hidden field, so it would read as 0 and fail its range.
     *
     * @param string $coursetype One of the course_config_service::TYPE_* constants.
     * @return array [min, max] keyed by field name.
     */
    public static function attempt_ranges(string $coursetype): array {
        $limited = [self::LIMITED_ATTEMPTS_MIN, self::LIMITED_ATTEMPTS_MAX];
        $cert = [self::CERT_ATTEMPTS_MIN, self::CERT_ATTEMPTS_MAX];
        return match ($coursetype) {
            course_config_service::TYPE_PROGRAM   => ['program_attempts_allowed' => $limited],
            course_config_service::TYPE_OPEN_DUAL => ['dc_attempts_allowed' => $limited, 'cert_attempts_allowed' => $cert],
            course_config_service::TYPE_OPEN_CERT => ['cert_attempts_allowed' => $cert],
            default                               => [],
        };
    }

    /**
     * The config to save from the form's data and the course's stored config.
     *
     * A field the course type hides is not posted, so it keeps its stored value (or the default for a
     * course not configured yet) rather than being cleared. A kept quiz that is now chosen for the
     * course type's own track is dropped from the hidden one, so one quiz is never on two tracks.
     *
     * @param \stdClass $data   The form's get_data().
     * @param \stdClass $stored course_config_service::get_config() for the course.
     * @return \stdClass For course_config_service::save_config().
     */
    public static function config_from(\stdClass $data, \stdClass $stored): \stdClass {
        $config = new \stdClass();
        $config->courseid    = (int) $data->courseid;
        $config->course_type = $data->course_type;

        $posted = [];
        $kept = [];
        foreach (['program_final_quizid', 'dc_quizid', 'cert_quizid'] as $field) {
            if (isset($data->$field)) {
                $config->$field = ((int) $data->$field) ?: null;
                $posted[] = (int) $config->$field;
            } else {
                $config->$field = empty($stored->$field) ? null : (int) $stored->$field;
                $kept[] = $field;
            }
        }

        $partsposted = false;
        foreach (array_keys(self::part_fields()) as $field) {
            $partsposted = $partsposted || isset($data->$field);
        }
        if ($partsposted) {
            $config->program_part_quizids = self::parts_from((array) $data);
            $posted = array_merge($posted, $config->program_part_quizids);
        } else {
            $config->program_part_quizids = array_map('intval', $stored->program_part_quizids ?? []);
        }

        foreach ($kept as $field) {
            if ($config->$field !== null && in_array($config->$field, $posted, true)) {
                $config->$field = null;
            }
        }
        if (!$partsposted) {
            $config->program_part_quizids = array_values(array_diff($config->program_part_quizids, $posted));
        }

        foreach (['program_attempts_allowed', 'dc_attempts_allowed', 'cert_attempts_allowed'] as $field) {
            $config->$field = isset($data->$field) ? (int) $data->$field : (int) ($stored->$field ?? 0);
        }

        $config->notes = $data->notes ?? ($stored->notes ?? '');
        return $config;
    }

    /**
     * Form definition.
     *
     * @return void
     */
    protected function definition(): void {
        $mform = $this->_form;
        $course = $this->_customdata['course'] ?? null;
        $quizoptions = $this->_customdata['quizoptions'] ?? [
            '' => get_string('examconfig_noquiz', 'local_completionhistory'),
        ];

        // Course: locked once known, searchable when adding.
        if ($course) {
            $mform->addElement('hidden', 'courseid', (int) $course->id);
            $mform->setType('courseid', PARAM_INT);
            $mform->addElement(
                'static',
                'coursename',
                get_string('course'),
                format_string($course->fullname) . ' (' . s($course->shortname) . ')'
            );
        } else {
            $mform->addElement(
                'autocomplete',
                'courseid',
                get_string('course'),
                [],
                ['ajax' => 'core_course/form_course_selector', 'multiple' => false]
            );
            $mform->addRule('courseid', get_string('required'), 'required', null, 'client');
            $mform->setType('courseid', PARAM_INT);
        }

        // Course type drives which track sections are visible.
        $mform->addElement(
            'select',
            'course_type',
            get_string('examconfig_type', 'local_completionhistory'),
            course_config_service::type_labels()
        );
        $mform->setType('course_type', PARAM_ALPHA);
        $mform->setDefault('course_type', course_config_service::TYPE_STANDARD);

        // Program Final track.
        $this->add_track_section(
            'program',
            get_string('track_program_final', 'local_completionhistory'),
            'program_final_quizid',
            'program_attempts_allowed',
            get_string('examconfig_attempts', 'local_completionhistory'),
            $quizoptions
        );

        // Further parts of a program final exam split across quizzes, one numbered select each so
        // the part order is the administrator's, not the quizzes' name order.
        foreach (self::part_fields() as $field => $part) {
            $mform->addElement(
                'select',
                $field,
                get_string('examconfig_part', 'local_completionhistory', $part),
                $quizoptions
            );
            $mform->setType($field, PARAM_INT);
        }
        $mform->addHelpButton('program_part_2', 'examconfig_parts', 'local_completionhistory');

        // Direct Credit track.
        $this->add_track_section(
            'dc',
            get_string('track_direct_credit', 'local_completionhistory'),
            'dc_quizid',
            'dc_attempts_allowed',
            get_string('examconfig_attempts', 'local_completionhistory'),
            $quizoptions
        );

        // Certificate track.
        $this->add_track_section(
            'cert',
            get_string('track_certificate', 'local_completionhistory'),
            'cert_quizid',
            'cert_attempts_allowed',
            get_string('examconfig_cert_attempts', 'local_completionhistory'),
            $quizoptions
        );
        $mform->addElement(
            'static',
            'cert_attempts_help',
            '',
            get_string('examconfig_cert_attempts_help', 'local_completionhistory')
        );

        // Show each section only for the course types that use its track.
        $nocert = [course_config_service::TYPE_STANDARD, course_config_service::TYPE_PROGRAM];
        $programfields = array_merge(['program_heading', 'program_final_quizid'], array_keys(self::part_fields()));
        foreach (array_merge($programfields, ['program_attempts_allowed']) as $name) {
            $mform->hideIf($name, 'course_type', 'neq', course_config_service::TYPE_PROGRAM);
        }
        foreach (['dc_heading', 'dc_quizid', 'dc_attempts_allowed'] as $name) {
            $mform->hideIf($name, 'course_type', 'neq', course_config_service::TYPE_OPEN_DUAL);
        }
        foreach (['cert_heading', 'cert_quizid', 'cert_attempts_allowed', 'cert_attempts_help'] as $name) {
            $mform->hideIf($name, 'course_type', 'in', $nocert);
        }

        // Notes.
        $mform->addElement(
            'textarea',
            'notes',
            get_string('examconfig_notes', 'local_completionhistory'),
            ['rows' => 3, 'cols' => 60]
        );
        $mform->setType('notes', PARAM_TEXT);

        $this->add_action_buttons(true, get_string('savechanges'));
    }

    /**
     * Add the heading, quiz select and attempts input for one exam track.
     *
     * @param string $prefix        Section prefix used for the heading element name.
     * @param string $heading       Track label shown above the section.
     * @param string $quizfield     Name of the quiz id field.
     * @param string $attemptsfield Name of the attempts allowed field.
     * @param string $attemptslabel Label for the attempts field.
     * @param array  $quizoptions   Quiz select options.
     * @return void
     */
    private function add_track_section(
        string $prefix,
        string $heading,
        string $quizfield,
        string $attemptsfield,
        string $attemptslabel,
        array $quizoptions
    ): void {
        $mform = $this->_form;

        $mform->addElement(
            'static',
            $prefix . '_heading',
            '',
            html_writer::tag('span', $heading, ['class' => 'lch-track-heading'])
        );

        $mform->addElement(
            'select',
            $quizfield,
            get_string('examconfig_quiz', 'local_completionhistory'),
            $quizoptions
        );
        $mform->setType($quizfield, PARAM_INT);

        $mform->addElement('text', $attemptsfield, $attemptslabel, ['size' => 4]);
        $mform->setType($attemptsfield, PARAM_INT);
        $mform->addRule($attemptsfield, get_string('err_numeric', 'form'), 'numeric', null, 'client');
    }

    /**
     * Server-side validation.
     *
     * @param array $data  Submitted data.
     * @param array $files Submitted files.
     * @return array Errors keyed by element name.
     */
    public function validation($data, $files): array {
        global $DB;

        $errors = parent::validation($data, $files);

        $courseid = (int) ($data['courseid'] ?? 0);
        if ($courseid <= 0 || !$DB->record_exists('course', ['id' => $courseid])) {
            $errors['courseid'] = get_string('error_nocourse', 'local_completionhistory');
        }

        if (!array_key_exists($data['course_type'] ?? '', course_config_service::type_labels())) {
            $errors['course_type'] = get_string('required');
        }

        // Parts filled in order from part 2, each a different quiz from part 1, the other parts and the
        // other tracks.
        if (($data['course_type'] ?? '') === course_config_service::TYPE_PROGRAM && self::parts_from($data)) {
            if (empty($data['program_final_quizid'])) {
                $errors['program_final_quizid'] = get_string('required');
            }
            $used = array_filter(array_map('intval', [$data['dc_quizid'] ?? 0, $data['cert_quizid'] ?? 0]));
            $used[] = (int) ($data['program_final_quizid'] ?? 0);
            $gap = false;
            foreach (array_keys(self::part_fields()) as $field) {
                $quizid = (int) ($data[$field] ?? 0);
                if ($quizid <= 0) {
                    $gap = true;
                    continue;
                }
                if ($gap) {
                    $errors[$field] = get_string('error_partgap', 'local_completionhistory');
                } else if (in_array($quizid, $used, true)) {
                    $errors[$field] = get_string('error_quiztwice', 'local_completionhistory');
                }
                $used[] = $quizid;
            }
        }

        // Only the course type's own tracks: the others are hidden, so not posted.
        foreach (self::attempt_ranges((string) ($data['course_type'] ?? '')) as $field => [$min, $max]) {
            $value = (int) ($data[$field] ?? 0);
            if ($value < $min || $value > $max) {
                $errors[$field] = get_string(
                    'examconfig_attempts_range',
                    'local_completionhistory',
                    (object) ['min' => $min, 'max' => $max]
                );
            }
        }

        return $errors;
    }
}
