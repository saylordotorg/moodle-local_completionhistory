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

use advanced_testcase;

/**
 * Tests for the question bank feed (SIS-271, A4).
 *
 *   THE COURSE'S BANKS. Its shared bank (the course context on 4.5, a question bank activity on 5.x)
 *   and a quiz's own bank; never another course's.
 *
 *   ONE ROW PER ENTRY, AS ITS LATEST VERSION, with the category path the XML export would write, plain
 *   text and no answers. Descriptions are left out.
 *
 *   PAGES DO NOT LOSE OR REPEAT A ROW, and changedsince narrows to what changed.
 *
 *   ITS OWN CAPABILITY: integrate alone is not enough.
 *
 * @package    local_completionhistory
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_completionhistory\external\get_question_bank
 */
final class get_question_bank_test extends advanced_testcase {
    /** @var \stdClass The course. */
    private \stdClass $course;

    /** @var \stdClass Another course, whose bank must not appear. */
    private \stdClass $other;

    /** @var \stdClass The quiz with a bank of its own. */
    private \stdClass $quiz;

    /** @var array Questions by name. */
    private array $questions = [];

    /**
     * MBA609: a shared bank with a "Unit 1" category holding "1a" (two questions and a description),
     * a quiz bank with one question, and a second course with one question.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('enabled', 1, 'local_completionhistory');
        $this->setAdminUser();

        $gen = $this->getDataGenerator();
        $qgen = $gen->get_plugin_generator('core_question');
        $this->course = $gen->create_course(['idnumber' => 'MBA609']);
        $this->other = $gen->create_course(['idnumber' => 'MBA601']);

        $unit = $qgen->create_question_category([
            'name' => 'Unit 1/2',
            'contextid' => \context_course::instance($this->course->id)->id,
        ]);
        $outcome = $qgen->create_question_category(['name' => '1a', 'parent' => $unit->id]);
        $this->questions['Strategy one'] = $qgen->create_question('truefalse', null, [
            'category' => $outcome->id,
            'name' => 'Strategy one',
            'questiontext' => [
                'text' => '<p>Is a <b>moat</b> &amp; a niche the same?</p><script>x()</script>',
                'format' => FORMAT_HTML,
            ],
        ]);
        $this->questions['Strategy two'] = $qgen->create_question('shortanswer', null, [
            'category' => $outcome->id,
            'name' => 'Strategy two',
        ]);
        $qgen->create_question('description', null, ['category' => $outcome->id, 'name' => 'Instructions']);

        $this->quiz = $gen->create_module('quiz', ['course' => $this->course->id]);
        $quizcat = $qgen->create_question_category([
            'name' => 'Final',
            'contextid' => \context_module::instance($this->quiz->cmid)->id,
        ]);
        $this->questions['Quiz own'] = $qgen->create_question('truefalse', null, [
            'category' => $quizcat->id,
            'name' => 'Quiz own',
        ]);

        $othercat = $qgen->create_question_category([
            'name' => 'Other',
            'contextid' => \context_course::instance($this->other->id)->id,
        ]);
        $qgen->create_question('truefalse', null, ['category' => $othercat->id, 'name' => 'Not this course']);
    }

    /**
     * Call the function as the web service would, return values cleaned.
     *
     * @param array $args Arguments.
     * @return array
     */
    private function call(array $args): array {
        $result = get_question_bank::execute(
            $args['courseids'],
            $args['since_id'] ?? 0,
            $args['changedsince'] ?? 0,
            $args['limit'] ?? 500
        );
        return \core_external\external_api::clean_returnvalue(get_question_bank::execute_returns(), $result);
    }

    /**
     * Rows keyed by question name.
     *
     * @param array $result A call's result.
     * @return array
     */
    private function by_name(array $result): array {
        $out = [];
        foreach ($result['questions'] as $row) {
            $out[$row['name']] = $row;
        }
        return $out;
    }

    /**
     * The course bank and the quiz bank are read; descriptions and other courses are not.
     */
    public function test_reads_the_course_and_quiz_banks_and_nothing_else(): void {
        $result = $this->call(['courseids' => [$this->course->id]]);
        $rows = $this->by_name($result);

        $this->assertEqualsCanonicalizing(
            ['Strategy one', 'Strategy two', 'Quiz own'],
            array_keys($rows),
            'the description and the other course are left out'
        );
        $this->assertSame(
            [['id' => (int) $this->course->id, 'idnumber' => 'MBA609', 'shortname' => $this->course->shortname]],
            $result['courses']
        );

        $one = $rows['Strategy one'];
        $this->assertSame((int) $this->course->id, $one['courseid']);
        $this->assertSame('Unit 1//2/1a', $one['categorypath'], 'a "/" in a name is written "//", as the XML export does');
        $this->assertSame('1a', $one['categoryname']);
        $this->assertSame('Is a moat & a niche the same?', $one['questiontext'], 'plain text, no script');
        $this->assertSame('truefalse', $one['qtype']);
        $this->assertSame(1, $one['version']);
        $this->assertSame('ready', $one['status']);
        $this->assertSame(1.0, $one['defaultmark']);
        $this->assertGreaterThan(0, $one['questionbankentryid']);
        $this->assertContains($one['bankmodname'], ['', 'qbank'], 'the course bank: the course on 4.5, a qbank on 5.x');

        $quizown = $rows['Quiz own'];
        $this->assertSame('quiz', $quizown['bankmodname']);
        $this->assertSame((int) $this->quiz->cmid, $quizown['bankcmid']);
        $this->assertSame('Final', $quizown['categorypath']);

        $this->assertArrayNotHasKey('answers', $one, 'no answers in the feed');
        $this->assertArrayNotHasKey('generalfeedback', $one);
    }

    /**
     * An edited question is one row, as its latest version.
     */
    public function test_one_row_per_entry_as_its_latest_version(): void {
        $qgen = $this->getDataGenerator()->get_plugin_generator('core_question');
        $qgen->update_question($this->questions['Strategy one'], null, ['name' => 'Strategy one, revised']);

        $rows = $this->by_name($this->call(['courseids' => [$this->course->id]]));
        $this->assertArrayNotHasKey('Strategy one', $rows, 'the old version is not a row of its own');
        $this->assertSame(2, $rows['Strategy one, revised']['version']);
    }

    /**
     * Paging one row at a time returns every entry once, in order.
     */
    public function test_pages_neither_lose_nor_repeat_a_row(): void {
        $seen = [];
        $since = 0;
        for ($page = 0; $page < 10; $page++) {
            $result = $this->call(['courseids' => [$this->course->id], 'since_id' => $since, 'limit' => 1]);
            foreach ($result['questions'] as $row) {
                $seen[] = $row['questionbankentryid'];
            }
            $since = $result['next_since_id'];
            if (!$result['truncated']) {
                break;
            }
        }
        $this->assertCount(3, $seen);
        $this->assertSame($seen, array_values(array_unique($seen)));
        $all = array_column($this->call(['courseids' => [$this->course->id]])['questions'], 'questionbankentryid');
        $this->assertSame($all, $seen);
    }

    /**
     * changedsince returns only entries saved after it.
     */
    public function test_changedsince_returns_only_what_changed(): void {
        global $DB;
        $DB->set_field_select('question', 'timemodified', 1000, 'id > 0');
        $DB->set_field('question', 'timemodified', 5000, ['id' => $this->questions['Strategy two']->id]);

        $rows = $this->by_name($this->call(['courseids' => [$this->course->id], 'changedsince' => 2000]));
        $this->assertSame(['Strategy two'], array_keys($rows));
    }

    /**
     * A course with an empty bank is listed with no questions; a missing course is not listed.
     */
    public function test_an_empty_or_missing_course(): void {
        $empty = $this->getDataGenerator()->create_course(['idnumber' => 'EMPTY1']);
        $result = $this->call(['courseids' => [$empty->id, 999999]]);
        $this->assertSame([], $result['questions']);
        $this->assertSame([(int) $empty->id], array_column($result['courses'], 'id'), 'a missing course is not listed');
    }

    /**
     * The integration capability alone does not read question text.
     */
    public function test_integrate_alone_is_not_enough(): void {
        $user = $this->getDataGenerator()->create_user();
        $role = $this->getDataGenerator()->create_role();
        assign_capability('local/completionhistory:integrate', CAP_ALLOW, $role, \context_system::instance());
        role_assign($role, $user->id, \context_system::instance());
        $this->setUser($user);

        $this->expectException(\required_capability_exception::class);
        $this->call(['courseids' => [$this->course->id]]);
    }

    /**
     * More than fifty courses in one call is refused.
     */
    public function test_at_most_fifty_courses(): void {
        $this->expectException(\invalid_parameter_exception::class);
        $this->call(['courseids' => range(1, get_question_bank::MAX_COURSES + 1)]);
    }

    /**
     * A Cloze question's gaps are blanked, whether stored as placeholders or as inline answers.
     */
    public function test_cloze_answers_are_never_sent(): void {
        $this->assertSame(
            'Capital of France: ____ .',
            get_question_bank::plain_text('<p>Capital of France: {#1}.</p>', 'multianswer')
        );
        $this->assertSame(
            'Pick ____ or ____ now',
            get_question_bank::plain_text('Pick {1:MULTICHOICE:=Paris~Lyon} or {2:SHORTANSWER:=a\\}b~%50%c} now', 'multianswer')
        );
        $this->assertSame(
            'Keep {1:MULTICHOICE:=x} as typed',
            get_question_bank::plain_text('Keep {1:MULTICHOICE:=x} as typed', 'essay'),
            'only a Cloze question is rewritten'
        );
    }

    /**
     * Category paths are built below the top category and stop on a cycle.
     */
    public function test_category_path(): void {
        $cats = [
            1 => (object) ['name' => 'top', 'parent' => 0],
            2 => (object) ['name' => 'Default for MBA609', 'parent' => 1],
            3 => (object) ['name' => ' 1a ', 'parent' => 2],
            4 => (object) ['name' => 'loop', 'parent' => 4],
        ];
        $this->assertSame('Default for MBA609/1a', get_question_bank::category_path($cats, 3));
        $this->assertSame('top', get_question_bank::category_path($cats, 1));
        $this->assertSame('loop', get_question_bank::category_path($cats, 4), 'a cycle ends rather than hangs');
    }
}
