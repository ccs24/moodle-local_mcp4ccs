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

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/mcp_testcase.php');

/**
 * Tool mcp4ccs_whoami.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers    \local_mcp4ccs\mcp\tool\whoami
 */
final class whoami_test extends mcp_testcase {
    /**
     * Call the tool.
     *
     * @param int $userid User.
     * @param array $args Arguments.
     * @return array
     */
    private function whoami(int $userid, array $args = []): array {
        return $this->call($userid, 'mcp4ccs_whoami', $args);
    }

    public function test_student(): void {
        global $CFG;
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['fullname' => 'Sprzedaż & negocjacje', 'shortname' => 'SN']);
        $student = $gen->create_and_enrol($course, 'student', ['firstname' => 'Anna', 'lastname' => 'Testowa',
            'username' => 'anna.test']);
        $group = $gen->create_group(['courseid' => $course->id, 'name' => 'Grupa B']);
        $gen->create_group(['courseid' => $course->id, 'name' => 'Grupa A']);
        $gen->create_group_member(['groupid' => $group->id, 'userid' => $student->id]);

        $r = $this->whoami((int)$student->id);
        $this->assertSame($CFG->wwwroot, $r['wwwroot']);
        $this->assertSame((int)$student->id, $r['userid']);
        $this->assertSame('Anna Testowa', $r['fullname']);
        $this->assertSame('anna.test', $r['username']);
        $this->assertFalse($r['is_trainer']);
        $this->assertSame('none', $r['access']);
        $this->assertNotEmpty($r['access_note']);
        $this->assertSame([[
            'courseid' => (int)$course->id,
            'shortname' => 'SN',
            'fullname' => 'Sprzedaż & negocjacje',
            'roles' => ['Student'],
            'groups' => ['Grupa B'],
            'has_read' => false,
            'is_trainer_here' => false,
        ]], $r['courses']);
        $this->assertSame(1, $r['total']);
        $this->assertNull($r['next_offset']);
    }

    public function test_course_creation_categories_and_client_hint(): void {
        $gen = $this->getDataGenerator();
        $category = $gen->create_category(['name' => 'MCP & sandbox']);
        $child = $gen->create_category(['name' => 'Grupa 1', 'parent' => $category->id]);
        $gen->create_category(['name' => 'Inna']);

        $r = $this->whoami((int)$this->create_coursecreator((int)$category->id)->id);
        $this->assertTrue($r['is_trainer']);
        $this->assertTrue($r['can_create_courses']);
        $this->assertSame([
            ['id' => (int)$category->id, 'name' => 'MCP & sandbox'],
            ['id' => (int)$child->id, 'name' => 'MCP & sandbox / Grupa 1'],
        ], $r['course_categories']);
        $this->assertSame([], $r['courses']);
        $this->assertSame(get_string('clienthinttrainer', 'local_mcp4ccs'), $r['client_hint']);

        $r = $this->whoami((int)$gen->create_and_enrol($gen->create_course(), 'student')->id);
        $this->assertFalse($r['can_create_courses']);
        $this->assertSame([], $r['course_categories']);
        $this->assertSame(get_string('clienthintnone', 'local_mcp4ccs'), $r['client_hint']);
    }

    public function test_at_most_fifty_categories(): void {
        for ($i = 0; $i < 51; $i++) {
            $this->getDataGenerator()->create_category();
        }
        $this->assertCount(50, $this->whoami((int)get_admin()->id)['course_categories']);
    }

    public function test_user_without_courses(): void {
        $r = $this->whoami((int)$this->getDataGenerator()->create_user()->id);
        $this->assertFalse($r['is_trainer']);
        $this->assertSame([], $r['courses']);
    }

    public function test_trainer_who_is_also_a_student(): void {
        $gen = $this->getDataGenerator();
        $own = $gen->create_course(['fullname' => 'A']);
        $other = $gen->create_course(['fullname' => 'B']);
        $user = (int)$gen->create_and_enrol($own, 'teacher')->id;
        $gen->enrol_user($user, $other->id, 'student');

        $r = $this->whoami($user);
        $this->assertTrue($r['is_trainer']);
        $this->assertSame('trainer', $r['access']);
        $this->assertSame([(int)$own->id, (int)$other->id], array_column($r['courses'], 'courseid'));
        $this->assertSame([true, false], array_column($r['courses'], 'has_read'));
        $this->assertSame([true, false], array_column($r['courses'], 'is_trainer_here'));
    }

    public function test_other_userid_is_ignored(): void {
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $student = (int)$gen->create_and_enrol($course, 'student')->id;
        $teacher = (int)$gen->create_and_enrol($course, 'editingteacher')->id;
        $this->assertSame($this->whoami($student), $this->whoami($student, ['userid' => $teacher]));
        $this->assertSame($student, $this->whoami($student, ['userid' => $teacher])['userid']);
    }

    public function test_only_active_enrolments(): void {
        $gen = $this->getDataGenerator();
        $active = $gen->create_course();
        $user = (int)$gen->create_and_enrol($active, 'student')->id;
        $gen->enrol_user($user, $gen->create_course()->id, 'student', 'manual', 0, 0, ENROL_USER_SUSPENDED);
        $this->assertSame([(int)$active->id], array_column($this->whoami($user)['courses'], 'courseid'));
    }

    public function test_suspended_trainer_enrolment_is_shown_without_access(): void {
        $gen = $this->getDataGenerator();
        $suspended = $gen->create_course(['fullname' => 'A']);
        $active = $gen->create_course(['fullname' => 'B']);
        $user = (int)$gen->create_and_enrol($active, 'teacher')->id;
        $gen->enrol_user($user, $suspended->id, 'teacher', 'manual', 0, 0, ENROL_USER_SUSPENDED);

        $r = $this->whoami($user);
        $this->assertTrue($r['is_trainer']);
        $this->assertSame([(int)$suspended->id, (int)$active->id], array_column($r['courses'], 'courseid'));
        $this->assertSame([true, true], array_column($r['courses'], 'has_read'));
        $this->assertSame([false, true], array_column($r['courses'], 'is_trainer_here'));
    }

    public function test_pagination(): void {
        $gen = $this->getDataGenerator();
        $user = (int)$gen->create_user()->id;
        foreach (['A', 'B', 'C'] as $name) {
            $gen->enrol_user($user, $gen->create_course(['fullname' => $name])->id, 'student');
        }
        $first = $this->whoami($user, ['limit' => 2]);
        $this->assertSame(['A', 'B'], array_column($first['courses'], 'fullname'));
        $this->assertSame(3, $first['total']);
        $this->assertSame(2, $first['next_offset']);
        $second = $this->whoami($user, ['limit' => 2, 'offset' => 2]);
        $this->assertSame(['C'], array_column($second['courses'], 'fullname'));
        $this->assertNull($second['next_offset']);
    }
}
