<?php
// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace local_mcp4ccs;

use assign;
use context_module;
use local_mcp4ccs\local\assign_grading;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/mcp_testcase.php');

/**
 * Tools mcp4ccs_rubric_create, mcp4ccs_rubric_grade and mcp4ccs_grading_queue.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers    \local_mcp4ccs\mcp\tool\rubric_create
 * @covers    \local_mcp4ccs\mcp\tool\rubric_grade
 * @covers    \local_mcp4ccs\mcp\tool\grading_queue
 * @covers    \local_mcp4ccs\local\assign_grading
 */
final class rubric_grading_test extends mcp_testcase {
    /** @var \stdClass */
    private $course;

    /** @var int Editing teacher. */
    private $teacher;

    /** @var \stdClass Student. */
    private $student;

    protected function setUp(): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/assign/locallib.php');
        parent::setUp();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->teacher = (int)$gen->create_and_enrol($this->course, 'editingteacher')->id;
        $this->student = $gen->create_and_enrol($this->course, 'student', ['firstname' => 'Ewa', 'lastname' => 'Nowak']);
    }

    /**
     * Assignment with online text and feedback comments, graded out of 100.
     *
     * @param array $record Extra fields.
     * @return int cmid
     */
    private function assignment(array $record = []): int {
        $assign = $this->getDataGenerator()->create_module('assign', $record + [
            'course' => $this->course->id,
            'name' => 'Analiza konta',
            'grade' => 100,
            'assignsubmission_onlinetext_enabled' => 1,
            'assignfeedback_comments_enabled' => 1,
            'submissiondrafts' => 0,
        ]);
        return (int)$assign->cmid;
    }

    /**
     * Rubric arguments: two criteria, 0/2/4 and 0/3/6 points.
     *
     * @param int $cmid Assignment.
     * @return array
     */
    private function rubric_args(int $cmid): array {
        return ['cmid' => $cmid, 'name' => 'Analiza', 'criteria' => [
            ['description' => 'Trafność triggera', 'levels' => [
                ['definition' => 'Brak', 'score' => 0], ['definition' => 'Częściowo', 'score' => 2],
                ['definition' => 'Trafny', 'score' => 4],
            ]],
            ['description' => 'Plan działania', 'levels' => [
                ['definition' => 'Brak', 'score' => 0], ['definition' => 'Ogólny', 'score' => 3],
                ['definition' => 'Konkretny', 'score' => 6],
            ]],
        ]];
    }

    /**
     * Create the rubric through the tool.
     *
     * @param int $cmid Assignment.
     * @return array Result.
     */
    private function create_rubric(int $cmid): array {
        return $this->write($this->teacher, 'mcp4ccs_rubric_create', $this->rubric_args($cmid))[1];
    }

    /**
     * Submit online text as the user.
     *
     * @param int $cmid Assignment.
     * @param int $userid Student.
     * @return int Submission time.
     */
    private function submit(int $cmid, int $userid): int {
        $this->getDataGenerator()->get_plugin_generator('mod_assign')->create_submission(
            ['cmid' => $cmid, 'userid' => $userid, 'onlinetext' => 'Moja analiza']
        );
        return (int)$this->assign($cmid)->get_user_submission($userid, false)->timemodified;
    }

    /**
     * Fresh assignment object.
     *
     * @param int $cmid Assignment.
     * @return assign
     */
    private function assign(int $cmid): assign {
        [$course, $cm] = get_course_and_cm_from_cmid($cmid, 'assign');
        return new assign(context_module::instance($cm->id), $cm, $course);
    }

    /**
     * Grade arguments.
     *
     * @param int $cmid Assignment.
     * @param int $userid Student.
     * @param int $time Submission time.
     * @param array $extra Extra arguments.
     * @return array
     */
    private function grade_args(int $cmid, int $userid, int $time, array $extra = []): array {
        return $extra + ['cmid' => $cmid, 'userid' => $userid, 'expected_timemodified' => $time, 'criteria' => [
            ['criterion' => 1, 'level' => 4, 'remark' => 'Dobry trigger'],
            ['criterion' => 2, 'level' => 3],
        ], 'feedback' => 'Plan do doprecyzowania'];
    }

    /**
     * Gradebook grade of the student.
     *
     * @param int $cmid Assignment.
     * @param int $userid Student.
     * @return float|null
     */
    private function gradebook(int $cmid, int $userid): ?float {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        $assign = $this->assign($cmid);
        $grades = grade_get_grades($this->course->id, 'mod', 'assign', $assign->get_instance()->id, $userid);
        $grade = $grades->items[0]->grades[$userid]->grade ?? null;
        return $grade === null ? null : (float)$grade;
    }

    public function test_rubric_create_previews_then_activates(): void {
        global $DB;
        $cmid = $this->assignment();
        $pending = $this->call($this->teacher, 'mcp4ccs_rubric_create', $this->rubric_args($cmid), 'write');
        $preview = $pending['preview'];
        $this->assertSame('Analiza konta', $preview['assignment']['name']);
        $this->assertSame(10.0, $preview['max_points']);
        $this->assertSame([0.0, 2.0, 4.0], array_column($preview['rubric']['criteria'][0]['levels'], 'score'));
        $this->assertStringContainsString('100.00', $preview['grade_conversion']);
        $this->assertSame(0, $DB->count_records('grading_definitions'));
        $this->assertSame('simple', assign_grading::method($this->assign($cmid)));

        $dry = $this->call($this->teacher, 'mcp4ccs_rubric_create', $this->rubric_args($cmid) + ['dry_run' => true], 'write');
        $this->assertArrayNotHasKey('definitionid', $dry);
        $this->assertSame(0, $DB->count_records('grading_definitions'));

        $result = $this->create_rubric($cmid);
        $this->assertSame(2, $result['criteria']);
        $this->assertSame(10.0, $result['max_points']);
        $this->assertTrue($result['ready']);
        $this->assertStringContainsString('/grade/grading/manage.php?areaid=', $result['manage_url']);
        $this->assertSame('rubric', assign_grading::method($this->assign($cmid)));
        $this->assertSame(6, $DB->count_records('gradingform_rubric_levels'));
    }

    public function test_rubric_create_never_replaces_a_grading_form(): void {
        global $DB;
        $cmid = $this->assignment();
        $this->create_rubric($cmid);
        $this->assert_call_fails(
            'grading_form_exists',
            $this->teacher,
            'mcp4ccs_rubric_create',
            $this->rubric_args($cmid),
            'write'
        );
        $this->assertSame(1, $DB->count_records('grading_definitions'));

        $guided = $this->assignment();
        $this->setUser($this->teacher);
        $this->getDataGenerator()->get_plugin_generator('gradingform_guide')
            ->get_test_guide(context_module::instance($guided), 'mod_assign', 'submissions');
        try {
            $this->call($this->teacher, 'mcp4ccs_rubric_create', $this->rubric_args($guided), 'write');
            $this->fail('A marking guide was replaced');
        } catch (\local_mcp\exception\api_exception $e) {
            $this->assertSame('grading_form_exists', $e->machinecode);
            $this->assertStringContainsString('Marking guide', $e->get_public_message());
        }
        $this->assertSame('guide', assign_grading::manager($this->assign($guided))->get_active_method());
        $this->assertSame(2, $DB->count_records('grading_definitions'));
    }

    /**
     * Invalid rubrics.
     *
     * @return array
     */
    public static function invalid_rubrics(): array {
        $change = fn(array $patch) => fn($a) => array_replace_recursive($a, ['criteria' => $patch]);
        return [
            'one level' => [$change([0 => ['levels' => [1 => null, 2 => null]]])],
            'empty criterion' => [$change([0 => ['description' => '  ']])],
            'empty level' => [$change([1 => ['levels' => [0 => ['definition' => ' ']]]])],
            'duplicate points' => [$change([1 => ['levels' => [2 => ['score' => 3]]]])],
            'negative points' => [$change([1 => ['levels' => [2 => ['score' => -1]]]])],
            'no criteria' => [fn($a) => ['criteria' => []] + $a],
        ];
    }

    /**
     * Invalid rubrics are refused without saving anything.
     *
     * @dataProvider invalid_rubrics
     * @param callable $change Change of the valid arguments.
     */
    public function test_rubric_create_validation(callable $change): void {
        global $DB;
        $cmid = $this->assignment();
        $args = $change($this->rubric_args($cmid));
        foreach ($args['criteria'] as &$criterion) {
            $criterion['levels'] = array_values(array_filter($criterion['levels'] ?? []));
        }
        $this->assert_call_fails('invalid_params', $this->teacher, 'mcp4ccs_rubric_create', $args, 'write');
        $this->assertSame(0, $DB->count_records('grading_definitions'));
    }

    public function test_rubric_create_needs_editing_rights(): void {
        $cmid = $this->assignment();
        $teacher = (int)$this->getDataGenerator()->create_and_enrol($this->course, 'teacher')->id;
        $this->assert_call_fails('permission_denied', $teacher, 'mcp4ccs_rubric_create', $this->rubric_args($cmid), 'write');
    }

    public function test_rubric_grade_without_workflow_matches_the_rubric(): void {
        global $DB;
        $cmid = $this->assignment();
        $this->create_rubric($cmid);
        $time = $this->submit($cmid, (int)$this->student->id);

        [$preview, $result] = $this->write(
            $this->teacher,
            'mcp4ccs_rubric_grade',
            $this->grade_args($cmid, (int)$this->student->id, $time)
        );
        $this->assertSame('Ewa Nowak', $preview['participant']['fullname']);
        $this->assertSame(7.0, $preview['points']);
        $this->assertSame('70.00', $preview['grade']);
        $this->assertNull($preview['replaces_grade']);
        $this->assertNull($preview['workflow']);
        $this->assertSame('Trafny', $preview['criteria'][0]['level']);

        // The same levels through the rubric API, as the grading form computes them.
        $assign = $this->assign($cmid);
        $controller = assign_grading::rubric($assign);
        $controller->set_grade_range(make_grades_menu(100), true);
        $instance = $controller->get_or_create_instance(0, $this->teacher, 0);
        $levels = [];
        foreach ($controller->get_definition()->rubric_criteria as $id => $criterion) {
            $scores = array_column($criterion['levels'], 'score', 'id');
            $levels[$id] = ['levelid' => array_search(count($levels) ? 3 : 4, $scores)];
        }
        $instance->update(['criteria' => $levels]);
        $expected = (float)$instance->get_grade();
        $this->assertSame(70.0, $expected);

        $this->assertSame('70.00', $result['grade']);
        $this->assertSame((float)$assign->get_user_grade($this->student->id, false)->grade, $expected);
        $this->assertSame($expected, $this->gradebook($cmid, (int)$this->student->id));
        $gradeid = $assign->get_user_grade($this->student->id, false)->id;
        $this->assertStringContainsString(
            'Plan do doprecyzowania',
            $DB->get_field('assignfeedback_comments', 'commenttext', ['grade' => $gradeid])
        );
        $remark = $DB->sql_compare_text('remark');
        $this->assertTrue($DB->record_exists_select(
            'gradingform_rubric_fillings',
            "$remark = :remark",
            ['remark' => 'Dobry trigger']
        ));
    }

    public function test_rubric_grade_with_marking_workflow(): void {
        $cmid = $this->assignment(['markingworkflow' => 1]);
        $this->create_rubric($cmid);
        $student = (int)$this->student->id;
        $time = $this->submit($cmid, $student);

        [$preview, $result] = $this->write($this->teacher, 'mcp4ccs_rubric_grade', $this->grade_args($cmid, $student, $time));
        $this->assertSame(['before' => 'notmarked', 'after' => 'notmarked'], $preview['workflow']);
        $this->assertSame('70.00', $result['grade']);
        $this->assertSame('notmarked', $result['workflowstate']);
        $this->assertNull($this->gradebook($cmid, $student));

        $args = $this->grade_args($cmid, $student, $time, ['workflowstate' => 'readyforrelease',
            'criteria' => [['criterion' => 1, 'level' => 2], ['criterion' => 2, 'level' => 6]]]);
        [$preview, $result] = $this->write($this->teacher, 'mcp4ccs_rubric_grade', $args);
        $this->assertSame(['before' => 'notmarked', 'after' => 'readyforrelease'], $preview['workflow']);
        $this->assertSame('70.00', $preview['replaces_grade']);
        $this->assertSame('80.00', $result['grade']);
        $this->assertSame('readyforrelease', $result['workflowstate']);
        $this->assertNull($this->gradebook($cmid, $student));

        $this->assert_call_fails('grade_locked', $this->teacher, 'mcp4ccs_rubric_grade', $args, 'write');

        $this->write($this->teacher, 'assign_release_grades', ['cmid' => $cmid, 'userid' => $student,
            'expected_state' => 'readyforrelease']);
        $this->assertSame(80.0, $this->gradebook($cmid, $student));
        $this->setUser($student);
        $grades = grade_get_grades($this->course->id, 'mod', 'assign', $this->assign($cmid)->get_instance()->id, $student);
        $this->assertFalse((bool)$grades->items[0]->grades[$student]->hidden);
    }

    public function test_rubric_grade_refusals(): void {
        $cmid = $this->assignment();
        $student = (int)$this->student->id;
        $time = $this->submit($cmid, $student);
        $this->assert_call_fails(
            'rubric_not_active',
            $this->teacher,
            'mcp4ccs_rubric_grade',
            $this->grade_args($cmid, $student, $time),
            'write'
        );
        $this->create_rubric($cmid);

        $this->assert_call_fails(
            'submission_changed',
            $this->teacher,
            'mcp4ccs_rubric_grade',
            $this->grade_args($cmid, $student, $time - 60),
            'write'
        );
        $this->assert_call_fails(
            'invalid_params',
            $this->teacher,
            'mcp4ccs_rubric_grade',
            $this->grade_args($cmid, $student, $time, ['criteria' => [['criterion' => 1, 'level' => 4]]]),
            'write'
        );
        $this->assert_call_fails('invalid_params', $this->teacher, 'mcp4ccs_rubric_grade', $this->grade_args(
            $cmid,
            $student,
            $time,
            ['criteria' => [['criterion' => 1, 'level' => 4], ['criterion' => 1, 'level' => 2]]]
        ), 'write');
        $this->assert_call_fails('invalid_params', $this->teacher, 'mcp4ccs_rubric_grade', $this->grade_args(
            $cmid,
            $student,
            $time,
            ['criteria' => [['criterion' => 1, 'level' => 5], ['criterion' => 2, 'level' => 3]]]
        ), 'write');
        $outsider = (int)$this->getDataGenerator()->create_user()->id;
        $this->assert_call_fails(
            'permission_denied',
            $this->teacher,
            'mcp4ccs_rubric_grade',
            $this->grade_args($cmid, $outsider, 0),
            'write'
        );
        $this->assertFalse($this->assign($cmid)->get_user_grade($student, false));

        $this->write($this->teacher, 'mcp4ccs_rubric_grade', $this->grade_args($cmid, $student, $time));
        $pending = $this->call($this->teacher, 'mcp4ccs_rubric_grade', $this->grade_args(
            $cmid,
            $student,
            $time,
            ['criteria' => [['criterion' => 1, 'level' => 0], ['criterion' => 2, 'level' => 0]]]
        ), 'write');
        $this->assertSame('70.00', $pending['preview']['replaces_grade']);
        $this->assertSame('0.00', $pending['preview']['grade']);
        $this->assertTrue((new mcp\tool\rubric_grade())->is_destructive());
        $this->assertSame(70.0, $this->gradebook($cmid, $student));
    }

    public function test_rubric_grade_by_ids_and_without_comments(): void {
        $cmid = $this->assignment(['assignfeedback_comments_enabled' => 0]);
        $this->create_rubric($cmid);
        $student = (int)$this->student->id;
        $time = $this->submit($cmid, $student);
        $criteria = array_values(assign_grading::rubric($this->assign($cmid))->get_definition()->rubric_criteria);
        $choices = [];
        foreach ($criteria as $criterion) {
            $choices[] = ['criterion' => (int)$criterion['id'], 'level' => (int)array_key_last($criterion['levels'])];
        }

        $this->assert_call_fails(
            'invalid_params',
            $this->teacher,
            'mcp4ccs_rubric_grade',
            $this->grade_args($cmid, $student, $time, ['criteria' => $choices]),
            'write'
        );
        $args = $this->grade_args($cmid, $student, $time, ['criteria' => $choices]);
        unset($args['feedback']);
        [$preview, $result] = $this->write($this->teacher, 'mcp4ccs_rubric_grade', $args);
        $this->assertSame([(int)$criteria[0]['id'], (int)$criteria[1]['id']], array_column($preview['criteria'], 'criterion_id'));
        $this->assertSame('100.00', $result['grade']);
    }

    public function test_rubric_grade_by_teacher_in_separate_groups(): void {
        $gen = $this->getDataGenerator();
        $cmid = $this->assignment(['groupmode' => SEPARATEGROUPS]);
        $this->create_rubric($cmid);
        $teacher = (int)$gen->create_and_enrol($this->course, 'teacher')->id;
        $other = (int)$gen->create_and_enrol($this->course, 'student')->id;
        $mine = $gen->create_group(['courseid' => $this->course->id]);
        $theirs = $gen->create_group(['courseid' => $this->course->id]);
        $gen->create_group_member(['groupid' => $mine->id, 'userid' => $teacher]);
        $gen->create_group_member(['groupid' => $mine->id, 'userid' => $this->student->id]);
        $gen->create_group_member(['groupid' => $theirs->id, 'userid' => $other]);
        $time = $this->submit($cmid, (int)$this->student->id);
        $othertime = $this->submit($cmid, $other);

        [, $result] = $this->write($teacher, 'mcp4ccs_rubric_grade', $this->grade_args($cmid, (int)$this->student->id, $time));
        $this->assertSame('70.00', $result['grade']);
        $this->assert_call_fails(
            'permission_denied',
            $teacher,
            'mcp4ccs_rubric_grade',
            $this->grade_args($cmid, $other, $othertime),
            'write'
        );
        $this->assertFalse($this->assign($cmid)->get_user_grade($other, false));
    }

    public function test_grading_queue(): void {
        global $DB;
        $gen = $this->getDataGenerator();
        $student = (int)$this->student->id;
        $empty = $this->assignment(['name' => 'Bez prac']);
        $late = $this->assignment(['name' => 'Późniejsze', 'groupmode' => SEPARATEGROUPS]);
        $early = $this->assignment(['name' => 'Wcześniejsze']);
        $this->assignment(['name' => 'Ukryte', 'visible' => 0]);
        $hidden = (int)$DB->get_field_sql('SELECT MAX(id) FROM {course_modules}');
        $this->create_rubric($early);
        $other = (int)$gen->create_and_enrol($this->course, 'student')->id;
        foreach ([$early, $hidden, $late] as $cmid) {
            $this->submit($cmid, $other);
        }
        $time = $this->submit($late, $student);
        $DB->set_field('assign_submission', 'timemodified', $time - DAYSECS, ['userid' => $other]);
        $DB->set_field(
            'assign_submission',
            'timemodified',
            $time - 2 * DAYSECS,
            ['userid' => $other, 'assignment' => $this->assign($early)->get_instance()->id]
        );

        $queue = $this->call($this->teacher, 'mcp4ccs_grading_queue', ['courseid' => (int)$this->course->id]);
        $this->assertSame(['Wcześniejsze', 'Późniejsze', 'Ukryte', 'Bez prac'], array_column($queue['assignments'], 'name'));
        [$first, $second, , $none] = $queue['assignments'];
        $this->assertSame(['rubric', 1, false], [$first['grading_method'], $first['need_grading'], $first['marking_workflow']]);
        $this->assertSame($time - 2 * DAYSECS, $first['submissions'][0]['submission_timemodified']);
        $this->assertSame(['simple', 2], [$second['grading_method'], $second['need_grading']]);
        $this->assertSame([$other, $student], array_column($second['submissions'], 'userid'));
        $this->assertSame('Ewa Nowak', $second['submissions'][1]['fullname']);
        $this->assertSame([0, []], [$none['need_grading'], $none['submissions']]);
        $this->assertSame(4, $queue['need_grading_total']);

        $this->write($this->teacher, 'mcp4ccs_rubric_grade', $this->grade_args($early, $other, $time - 2 * DAYSECS));
        $queue = $this->call($this->teacher, 'mcp4ccs_grading_queue', ['courseid' => (int)$this->course->id, 'limit' => 2]);
        $this->assertSame(['Późniejsze', 'Ukryte'], array_column($queue['assignments'], 'name'));
        $this->assertSame([4, 2], [$queue['total'], $queue['next_offset']]);

        // A teacher without editing rights in one group, not allowed to see hidden activities.
        $teacher = (int)$gen->create_and_enrol($this->course, 'teacher')->id;
        $group = $gen->create_group(['courseid' => $this->course->id]);
        $gen->create_group_member(['groupid' => $group->id, 'userid' => $teacher]);
        $gen->create_group_member(['groupid' => $group->id, 'userid' => $student]);
        $roleid = (int)$DB->get_field('role', 'id', ['shortname' => 'teacher']);
        $context = \context_course::instance($this->course->id);
        assign_capability('moodle/course:viewhiddenactivities', CAP_PROHIBIT, $roleid, $context);
        $queue = $this->call($teacher, 'mcp4ccs_grading_queue', ['courseid' => (int)$this->course->id]);
        $this->assertSame(['Późniejsze', 'Bez prac', 'Wcześniejsze'], array_column($queue['assignments'], 'name'));
        $this->assertSame([$student], array_column($queue['assignments'][0]['submissions'], 'userid'));
        $this->assertSame(1, $queue['assignments'][0]['need_grading']);

        $this->assert_call_fails('permission_denied', $student, 'mcp4ccs_grading_queue', ['courseid' => (int)$this->course->id]);
    }

    public function test_grading_queue_groups(): void {
        $gen = $this->getDataGenerator();
        $student = (int)$this->student->id;
        $other = (int)$gen->create_and_enrol($this->course, 'student', ['firstname' => 'Jan', 'lastname' => 'Bąk'])->id;
        $teacher = (int)$gen->create_and_enrol($this->course, 'teacher')->id;
        $alpha = $gen->create_group(['courseid' => $this->course->id, 'name' => 'Alfa']);
        $beta = $gen->create_group(['courseid' => $this->course->id, 'name' => 'Beta']);
        foreach ([[$alpha, $teacher], [$alpha, $student], [$beta, $student], [$beta, $other]] as [$group, $userid]) {
            $gen->create_group_member(['groupid' => $group->id, 'userid' => $userid]);
        }
        $separate = $this->assignment(['name' => 'Oddzielne', 'groupmode' => SEPARATEGROUPS]);
        $open = $this->assignment(['name' => 'Bez grup']);
        foreach ([$separate, $open] as $cmid) {
            $this->submit($cmid, $student);
            $this->submit($cmid, $other);
        }
        $groups = function (int $userid) {
            $result = [];
            foreach ($this->call($userid, 'mcp4ccs_grading_queue', ['courseid' => (int)$this->course->id])['assignments'] as $a) {
                $result[$a['name']] = array_combine(
                    array_column($a['submissions'], 'userid'),
                    array_column($a['submissions'], 'groups')
                );
            }
            ksort($result);
            return $result;
        };
        $this->assertEquals(['Bez grup' => [$student => ['Alfa', 'Beta'], $other => ['Beta']],
            'Oddzielne' => [$student => ['Alfa', 'Beta'], $other => ['Beta']]], $groups($this->teacher));
        $this->assertEquals(['Bez grup' => [$student => ['Alfa', 'Beta'], $other => ['Beta']],
            'Oddzielne' => [$student => ['Alfa']]], $groups($teacher));
    }

    public function test_grade_unlocked_by_marking_workflow_tool(): void {
        $cmid = $this->assignment(['markingworkflow' => 1]);
        $this->create_rubric($cmid);
        $student = (int)$this->student->id;
        $time = $this->submit($cmid, $student);
        $args = $this->grade_args($cmid, $student, $time, ['workflowstate' => 'readyforrelease']);
        $this->write($this->teacher, 'mcp4ccs_rubric_grade', $args);
        $this->assert_call_fails('grade_locked', $this->teacher, 'mcp4ccs_rubric_grade', $args, 'write');

        [, $result] = $this->write($this->teacher, 'assign_set_marking_workflow', ['cmid' => $cmid, 'userid' => $student,
            'state' => 'inmarking', 'expected_state' => 'readyforrelease']);
        $this->assertSame('inmarking', $result['state']);
        [$preview, $result] = $this->write($this->teacher, 'mcp4ccs_rubric_grade', $this->grade_args(
            $cmid,
            $student,
            $time,
            ['criteria' => [['criterion' => 1, 'level' => 4], ['criterion' => 2, 'level' => 6]]]
        ));
        $this->assertSame(['before' => 'inmarking', 'after' => 'inmarking'], $preview['workflow']);
        $this->assertSame('70.00', $preview['replaces_grade']);
        $this->assertSame(['100.00', 'inmarking'], [$result['grade'], $result['workflowstate']]);
    }

    public function test_tools_need_trainer_status_in_the_course(): void {
        $cmid = $this->assignment();
        $this->create_rubric($cmid);
        $time = $this->submit($cmid, (int)$this->student->id);
        // A trainer elsewhere who is only a student here.
        $other = $this->getDataGenerator()->create_course();
        $trainer = (int)$this->getDataGenerator()->create_and_enrol($other, 'editingteacher')->id;
        $this->getDataGenerator()->enrol_user($trainer, $this->course->id, 'student');
        $fresh = $this->assignment();

        $this->assert_call_fails('permission_denied', $trainer, 'mcp4ccs_grading_queue', ['courseid' => (int)$this->course->id]);
        $this->assert_call_fails('permission_denied', $trainer, 'mcp4ccs_rubric_create', $this->rubric_args($fresh), 'write');
        $this->assert_call_fails(
            'permission_denied',
            $trainer,
            'mcp4ccs_rubric_grade',
            $this->grade_args($cmid, (int)$this->student->id, $time),
            'write'
        );
    }
}
