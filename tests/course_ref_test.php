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

use local_mcp\exception\api_exception;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/mcp_testcase.php');

/**
 * Course named by shortname instead of courseid in every mcp4ccs tool with a course parameter.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers    \local_mcp4ccs\local\course_ref
 */
final class course_ref_test extends mcp_testcase {
    /** @var \stdClass SBX-M10 */
    private $course;

    /** @var \stdClass SBX-M10-R */
    private $similar;

    /** @var int Editing teacher in both courses. */
    private $teacher;

    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course(['shortname' => 'SBX-M10', 'enablecompletion' => 1]);
        $this->similar = $gen->create_course(['shortname' => 'SBX-M10-R']);
        $this->teacher = (int)$gen->create_and_enrol($this->course, 'editingteacher')->id;
        $gen->enrol_user($this->teacher, $this->similar->id, 'editingteacher');
        $DB->set_field('course', 'enablecompletion', 1, ['id' => $this->course->id]);
    }

    /**
     * Tools with a course parameter and their other arguments.
     *
     * @return array<string, array{0: string, 1: array}> name => [side, arguments]
     */
    private function tools(): array {
        $cmid = (int)$this->getDataGenerator()->create_module('page', ['course' => $this->course->id,
            'completion' => COMPLETION_TRACKING_MANUAL])->cmid;
        $tools = [
            'mcp4ccs_course_outline' => ['read', []],
            'mcp4ccs_file_list' => ['read', []],
            'mcp4ccs_grading_queue' => ['read', []],
            'mcp4ccs_user_find' => ['read', ['query' => 'nobody@example.com']],
            'mcp4ccs_folder_create' => ['write', ['section' => 0, 'name' => 'F',
                'files' => [['filename' => 'a.txt', 'file_base64' => base64_encode('a')]]]],
            'mcp4ccs_course_completion_set' => ['write', ['activities' => [$cmid]]],
        ];
        if (local\deepengage::available()) {
            $template = $this->getDataGenerator()->get_plugin_generator('mod_deepengage')->create_template();
            $tools['mcp4ccs_deepengage_templates'] = ['read', []];
            $tools['mcp4ccs_deepengage_create'] = ['write', ['section' => 0, 'name' => 'D',
                'templates' => [['id' => (int)$template->id]]]];
        }
        if (mcp\tool\supervideo_create::available()) {
            $tools['mcp4ccs_supervideo_create'] = ['write', ['section' => 0, 'name' => 'V',
                'videourl' => 'https://vimeo.com/76979871']];
        }
        return $tools;
    }

    /**
     * Course label of a result or preview.
     *
     * @param array $result Result.
     * @return array
     */
    private static function course_of(array $result): array {
        return ($result['preview'] ?? $result)['course'];
    }

    public function test_shortname_names_the_course_in_every_tool(): void {
        foreach ($this->tools() as $tool => [$side, $args]) {
            $result = $this->call($this->teacher, $tool, $args + ['shortname' => 'sbx-m10'], $side);
            $this->assertSame(['id' => (int)$this->course->id, 'fullname' => $this->course->fullname,
                'shortname' => 'SBX-M10'], self::course_of($result), $tool);
            if ($tool === 'mcp4ccs_course_completion_set') {
                // SBX-M10-R does not track completion: the refusal shows that the right course was read.
                $this->assert_call_fails(
                    'completion_disabled',
                    $this->teacher,
                    $tool,
                    $args + ['shortname' => 'SBX-M10-R'],
                    $side
                );
            } else {
                $result = $this->call($this->teacher, $tool, $args + ['shortname' => 'SBX-M10-R'], $side);
                $this->assertSame((int)$this->similar->id, self::course_of($result)['id'], $tool);
            }
            $result = $this->call($this->teacher, $tool, $args + ['courseid' => (int)$this->course->id], $side);
            $this->assertSame('SBX-M10', self::course_of($result)['shortname'], $tool);
        }
    }

    public function test_exactly_one_course_parameter(): void {
        foreach ($this->tools() as $tool => [$side, $args]) {
            $this->assert_call_fails('invalid_params', $this->teacher, $tool, $args, $side);
            $this->assert_call_fails(
                'invalid_params',
                $this->teacher,
                $tool,
                $args + ['courseid' => (int)$this->course->id, 'shortname' => 'SBX-M10'],
                $side
            );
        }
        $this->assert_call_fails(
            'invalid_params',
            $this->teacher,
            'mcp4ccs_file_list',
            ['shortname' => 'SBX-M10', 'cmid' => 1]
        );
    }

    public function test_missing_course_and_course_without_access_fail_the_same_way(): void {
        $student = $this->getDataGenerator()->create_course(['shortname' => 'SBX-STUDENT']);
        $this->getDataGenerator()->enrol_user($this->teacher, $student->id, 'student');
        foreach ($this->tools() as $tool => [$side, $args]) {
            $errors = [];
            foreach (['SBX-NONE', 'SBX-STUDENT', 'SBX-M1'] as $shortname) {
                try {
                    $this->call($this->teacher, $tool, $args + ['shortname' => $shortname], $side);
                    $this->fail("$tool accepted $shortname");
                } catch (api_exception $e) {
                    $errors[] = [$e->machinecode, $e->get_public_message()];
                }
            }
            $this->assertSame([$errors[0], $errors[0]], [$errors[1], $errors[2]], $tool);
            $this->assertSame('permission_denied', $errors[0][0], $tool);
        }
    }
}
