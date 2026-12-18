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

use context_module;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/mcp_testcase.php');

/**
 * Tool mcp4ccs_course_outline.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers    \local_mcp4ccs\mcp\tool\course_outline
 */
final class course_outline_test extends mcp_testcase {
    /** @var \stdClass */
    private $course;
    /** @var \stdClass */
    private $student;

    protected function setUp(): void {
        parent::setUp();
        set_config('enableavailability', 1);
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course(['numsections' => 3]);
        $this->student = $this->create_reader($this->course);
    }

    /**
     * Outline for the student.
     *
     * @param array $args Extra arguments.
     * @return array
     */
    private function outline(array $args = []): array {
        return $this->call((int)$this->student->id, 'mcp4ccs_course_outline', ['courseid' => (int)$this->course->id] + $args);
    }

    /**
     * Activities of the outline by name.
     *
     * @param array $outline Outline.
     * @return array<string, array>
     */
    private function activities(array $outline): array {
        $out = [];
        foreach ($outline['sections'] as $section) {
            foreach ($section['activities'] ?? [] as $activity) {
                $out[$activity['name']] = $activity;
            }
        }
        return $out;
    }

    public function test_outline_contents(): void {
        global $DB;
        $gen = $this->getDataGenerator();
        $DB->set_field(
            'course_sections',
            'summary',
            '<p>Wprowadzenie do <b>procesu</b> SDP</p>',
            ['course' => $this->course->id, 'section' => 1]
        );
        rebuild_course_cache($this->course->id, true);
        $page = $gen->create_module('page', ['course' => $this->course->id, 'section' => 1, 'name' => 'Lekcja',
            'intro' => '<p>Opis lekcji</p>']);
        $gen->create_module('label', ['course' => $this->course->id, 'section' => 1, 'intro' => '<p>Tekst etykiety</p>']);
        $gen->create_module('quiz', ['course' => $this->course->id, 'section' => 2, 'name' => 'Test']);

        $outline = $this->outline();
        $this->assertSame((int)$this->course->id, $outline['courseid']);
        $this->assertSame(4, $outline['total']);
        $this->assertNull($outline['next_offset']);
        $this->assertSame('Wprowadzenie do procesu SDP', $outline['sections'][1]['summary']);

        $activities = $this->activities($outline);
        $this->assertSame((int)$page->cmid, $activities['Lekcja']['cmid']);
        $this->assertSame('page', $activities['Lekcja']['type']);
        $this->assertSame('Opis lekcji', $activities['Lekcja']['description']);
        $this->assertSame(
            ['tool' => 'page_get_content', 'arguments' => ['cmid' => (int)$page->cmid]],
            $activities['Lekcja']['read_with']
        );
        $this->assertSame('get_quiz', $activities['Test']['read_with']['tool']);
        $labels = array_values(array_filter($activities, fn($a) => $a['type'] === 'label'));
        $this->assertSame('Tekst etykiety', $labels[0]['text']);
    }

    public function test_quiz_lesson_scorm_and_h5p_hints_work(): void {
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $gen->create_module('quiz', ['course' => $this->course->id, 'name' => 'Quiz']);
        $gen->create_module('lesson', ['course' => $this->course->id, 'name' => 'Lekcja']);
        $gen->create_module('scorm', ['course' => $this->course->id, 'name' => 'Paczka']);
        $gen->create_module('h5pactivity', ['course' => $this->course->id, 'name' => 'Ćwiczenie',
            'packagefilepath' => 'local/mcp4ccs/tests/fixtures/h5p_multichoice.h5p']);
        $expected = ['Quiz' => 'get_quiz', 'Lekcja' => 'mcp4ccs_lesson_read', 'Paczka' => 'mcp4ccs_scorm_read',
            'Ćwiczenie' => 'mcp4ccs_h5p_read'];
        foreach (['editingteacher' => $expected, 'teacher' => $expected] as $role => $tools) {
            $userid = (int)$gen->create_and_enrol($this->course, $role)->id;
            $outline = $this->call($userid, 'mcp4ccs_course_outline', ['courseid' => (int)$this->course->id]);
            $activities = $this->activities($outline);
            foreach ($tools as $name => $tool) {
                $hint = $activities[$name]['read_with'] ?? null;
                $this->assertSame($tool, $hint['tool'] ?? null, "$role: $name");
                if ($hint && $role === 'editingteacher') {
                    $this->assertIsArray($this->call($userid, $hint['tool'], $hint['arguments']));
                }
            }
        }
    }

    public function test_read_with_does_not_depend_on_removed_allow_list(): void {
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $page = $gen->create_module('page', ['course' => $this->course->id, 'name' => 'Lekcja']);
        $resource = $gen->create_module('resource', ['course' => $this->course->id, 'name' => 'Plik']);
        set_config('allowedtools', 'book_list_chapters', 'local_mcp4ccs');

        $teacher = (int)$gen->create_and_enrol($this->course, 'teacher')->id;
        foreach ([(int)$this->student->id, $teacher] as $userid) {
            $outline = $this->call($userid, 'mcp4ccs_course_outline', ['courseid' => (int)$this->course->id]);
            $activities = $this->activities($outline);
            $this->assertSame(
                ['tool' => 'page_get_content', 'arguments' => ['cmid' => (int)$page->cmid]],
                $activities['Lekcja']['read_with']
            );
            $this->assertSame(
                ['tool' => 'mcp4ccs_file_list', 'arguments' => ['cmid' => (int)$resource->cmid]],
                $activities['Plik']['read_with']
            );
        }
    }

    public function test_hidden_and_prohibited_activities_are_omitted(): void {
        global $DB;
        $gen = $this->getDataGenerator();
        $hidden = $gen->create_module('page', ['course' => $this->course->id, 'name' => 'Ukryta']);
        set_coursemodule_visible($hidden->cmid, 0);
        $prohibited = $gen->create_module('page', ['course' => $this->course->id, 'name' => 'Zabroniona']);
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'student']);
        assign_capability('local/mcp4ccs:readcontent', CAP_PROHIBIT, $roleid, context_module::instance($prohibited->cmid)->id);
        $gen->create_module('page', ['course' => $this->course->id, 'name' => 'Widoczna']);

        $names = array_keys($this->activities($this->outline()));
        $this->assertSame(['Widoczna'], $names);
    }

    public function test_restricted_activity_is_listed_as_unavailable(): void {
        $availability = json_encode(['op' => '&', 'showc' => [true],
            'c' => [['type' => 'date', 'd' => '>=', 't' => time() + WEEKSECS]]]);
        $this->getDataGenerator()->create_module('page', ['course' => $this->course->id, 'name' => 'Później',
            'intro' => 'Sekret', 'availability' => $availability]);

        $activity = $this->activities($this->outline())['Później'];
        $this->assertFalse($activity['available']);
        $this->assertNotEmpty($activity['availability']);
        $this->assertArrayNotHasKey('description', $activity);
        $this->assertArrayNotHasKey('read_with', $activity);
    }

    public function test_pagination_by_sections(): void {
        $first = $this->outline(['offset' => 0, 'limit' => 3]);
        $this->assertCount(3, $first['sections']);
        $this->assertSame(3, $first['next_offset']);
        $second = $this->outline(['offset' => 3, 'limit' => 3]);
        $this->assertCount(1, $second['sections']);
        $this->assertSame(3, $second['sections'][0]['section']);
        $this->assertNull($second['next_offset']);
    }

    public function test_not_enrolled_user_is_denied(): void {
        $other = $this->getDataGenerator()->create_user();
        $this->assert_call_fails(
            'permission_denied',
            (int)$other->id,
            'mcp4ccs_course_outline',
            ['courseid' => (int)$this->course->id]
        );
    }

    public function test_denied_without_readcontent(): void {
        global $DB;
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'student']);
        assign_capability('local/mcp4ccs:readcontent', CAP_PROHIBIT, $roleid, \context_course::instance($this->course->id)->id);
        $this->assert_call_fails(
            'permission_denied',
            (int)$this->student->id,
            'mcp4ccs_course_outline',
            ['courseid' => (int)$this->course->id]
        );
    }
}
