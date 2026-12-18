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

use completion_info;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/mcp_testcase.php');

/**
 * Tool mcp4ccs_course_completion_set.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers    \local_mcp4ccs\mcp\tool\course_completion_set
 */
final class course_completion_set_test extends mcp_testcase {
    /** @var \stdClass */
    private $course;

    /** @var int Editing teacher. */
    private $teacher;

    /** @var int[] Tracked activities. */
    private $cmids = [];

    protected function setUp(): void {
        global $CFG;
        require_once($CFG->libdir . '/completionlib.php');
        require_once($CFG->dirroot . '/completion/criteria/completion_criteria_date.php');
        parent::setUp();
        $CFG->enablecompletion = 1;
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course(['enablecompletion' => 1]);
        $this->teacher = (int)$gen->create_and_enrol($this->course, 'editingteacher')->id;
        foreach (['Lekcja A', 'Lekcja B', 'Lekcja C'] as $name) {
            $this->cmids[] = (int)$gen->create_module('page', ['course' => $this->course->id, 'name' => $name,
                'completion' => COMPLETION_TRACKING_MANUAL])->cmid;
        }
    }

    /**
     * Activity criteria of the course.
     *
     * @return int[] cmids
     */
    private function criteria(): array {
        $ids = array_map(
            fn($c) => (int)$c->moduleinstance,
            (new completion_info(get_course($this->course->id)))->get_criteria(COMPLETION_CRITERIA_TYPE_ACTIVITY)
        );
        sort($ids);
        return $ids;
    }

    /**
     * Arguments.
     *
     * @param int[] $cmids Activities.
     * @param string $aggregation all or any.
     * @return array
     */
    private function args(array $cmids, string $aggregation = 'all'): array {
        return ['courseid' => (int)$this->course->id, 'activities' => $cmids, 'aggregation' => $aggregation];
    }

    public function test_set_and_replace(): void {
        [$a, $b, $c] = $this->cmids;
        $date = new \completion_criteria_date();
        $data = (object)['id' => $this->course->id, 'criteria_date' => 1, 'criteria_date_value' => time() + WEEKSECS];
        $date->update_config($data);

        [$preview, $result] = $this->write($this->teacher, 'mcp4ccs_course_completion_set', $this->args([$a, $b]));
        $this->assertSame([], $preview['before']['activities']);
        $this->assertSame(['Lekcja A', 'Lekcja B'], array_column($preview['after']['activities'], 'name'));
        $this->assertCount(1, $preview['other_conditions_unchanged']);
        $this->assertSame([$a, $b], $this->criteria());
        $this->assertSame('all', $result['aggregation']);

        $pending = $this->call($this->teacher, 'mcp4ccs_course_completion_set', $this->args([$c], 'any'), 'write');
        $this->assertSame(['Lekcja A', 'Lekcja B'], array_column($pending['preview']['before']['activities'], 'name'));
        $this->assertSame([$a, $b], $this->criteria());
        [, $result] = $this->write($this->teacher, 'mcp4ccs_course_completion_set', $this->args([$c], 'any'));
        $this->assertSame([$c], $this->criteria());
        $this->assertSame('any', $result['aggregation']);
        $info = new completion_info(get_course($this->course->id));
        $this->assertSame(COMPLETION_AGGREGATION_ANY, (int)$info->get_aggregation_method(COMPLETION_CRITERIA_TYPE_ACTIVITY));
        $this->assertCount(1, $info->get_criteria(COMPLETION_CRITERIA_TYPE_DATE));
    }

    public function test_refusals(): void {
        global $DB;
        $untracked = (int)$this->getDataGenerator()->create_module('page', ['course' => $this->course->id,
            'name' => 'Bez śledzenia', 'completion' => COMPLETION_TRACKING_NONE])->cmid;
        try {
            $this->call($this->teacher, 'mcp4ccs_course_completion_set', $this->args([$this->cmids[0], $untracked]), 'write');
            $this->fail('An untracked activity was accepted');
        } catch (\local_mcp\exception\api_exception $e) {
            $this->assertSame('invalid_params', $e->machinecode);
            $this->assertStringContainsString('Bez śledzenia', $e->get_public_message());
        }
        $othercourse = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $foreign = (int)$this->getDataGenerator()->create_module('page', ['course' => $othercourse->id,
            'completion' => COMPLETION_TRACKING_MANUAL])->cmid;
        $this->assert_call_fails(
            'invalid_params',
            $this->teacher,
            'mcp4ccs_course_completion_set',
            $this->args([$foreign]),
            'write'
        );
        $teacher = (int)$this->getDataGenerator()->create_and_enrol($this->course, 'teacher')->id;
        $this->assert_call_fails(
            'permission_denied',
            $teacher,
            'mcp4ccs_course_completion_set',
            $this->args($this->cmids),
            'write'
        );

        $DB->set_field('course', 'enablecompletion', 0, ['id' => $this->course->id]);
        $this->assert_call_fails(
            'completion_disabled',
            $this->teacher,
            'mcp4ccs_course_completion_set',
            $this->args($this->cmids),
            'write'
        );
        $this->assertSame([], $this->criteria());
    }

    public function test_locked_criteria_are_kept(): void {
        $this->write($this->teacher, 'mcp4ccs_course_completion_set', $this->args([$this->cmids[0]]));
        $student = (int)$this->getDataGenerator()->create_and_enrol($this->course, 'student')->id;
        $info = new completion_info(get_course($this->course->id));
        $criterion = current($info->get_criteria(COMPLETION_CRITERIA_TYPE_ACTIVITY));
        (new \completion_criteria_completion(['course' => $this->course->id, 'userid' => $student,
            'criteriaid' => $criterion->id]))->mark_complete();
        $this->assertTrue($info->is_course_locked());

        try {
            $this->call($this->teacher, 'mcp4ccs_course_completion_set', $this->args([$this->cmids[1]]), 'write');
            $this->fail('Locked criteria were changed');
        } catch (\local_mcp\exception\api_exception $e) {
            $this->assertSame('completion_locked', $e->machinecode);
            $this->assertStringContainsString('in the browser', $e->get_public_message());
        }
        $this->assertSame([$this->cmids[0]], $this->criteria());
    }
}
