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

use context_system;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/mcp_testcase.php');

/**
 * Tool mcp4ccs_user_find.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers    \local_mcp4ccs\mcp\tool\user_find
 */
final class user_find_test extends mcp_testcase {
    /** @var \stdClass */
    private $course;

    /** @var int Editing teacher in the course. */
    private $teacher;

    /** @var \stdClass Person to find. */
    private $person;

    protected function setUp(): void {
        parent::setUp();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->teacher = (int)$gen->create_and_enrol($this->course, 'editingteacher')->id;
        $this->person = $gen->create_user(['username' => 'anna.test', 'email' => 'Anna.Test@example.com',
            'firstname' => 'Anna', 'lastname' => 'Testowa', 'idnumber' => 'EMP-1']);
    }

    /**
     * Call the tool in the course.
     *
     * @param string $query Query.
     * @return array
     */
    private function find(string $query): array {
        return $this->call($this->teacher, 'mcp4ccs_user_find', ['courseid' => (int)$this->course->id, 'query' => $query]);
    }

    public function test_exact_email_or_username_ignoring_case(): void {
        foreach (['anna.test@example.com', 'ANNA.TEST@EXAMPLE.COM', 'anna.test', 'Anna.Test', '  anna.test '] as $query) {
            $r = $this->find($query);
            $this->assertSame([(int)$this->person->id], array_column($r['users'], 'userid'), $query);
            $this->assertSame('Anna Testowa', $r['users'][0]['fullname']);
            $this->assertFalse($r['users'][0]['enrolled']);
            $this->assertSame([], $r['users'][0]['roles']);
            $this->assertNull($r['note']);
        }
    }

    public function test_fragments_and_short_queries_find_nobody(): void {
        $this->getDataGenerator()->create_user(['username' => 'ab', 'email' => 'ab@example.com']);
        $queries = ['anna', 'anna.test@example', '@example.com', 'anna.tes_', '%', 'anna%', 'Testowa', '', '  ', 'ab'];
        foreach ($queries as $query) {
            $r = $this->find($query);
            $this->assertSame([], $r['users'], $query);
            $this->assertNotEmpty($r['note']);
        }
    }

    public function test_inactive_accounts_and_guest_are_skipped(): void {
        $gen = $this->getDataGenerator();
        $gen->create_user(['username' => 'zawieszona', 'suspended' => 1]);
        $gen->create_user(['username' => 'niepotwierdzona', 'confirmed' => 0]);
        $deleted = $gen->create_user(['username' => 'usunieta', 'email' => 'usunieta@example.com']);
        delete_user($deleted);
        foreach (['zawieszona', 'niepotwierdzona', 'usunieta', 'usunieta@example.com', 'guest'] as $query) {
            $this->assertSame([], $this->find($query)['users'], $query);
        }
    }

    public function test_shared_email_returns_at_most_five(): void {
        for ($i = 0; $i < 7; $i++) {
            $this->getDataGenerator()->create_user(['email' => 'wspolny@example.com']);
        }
        $this->assertCount(5, $this->find('wspolny@example.com')['users']);
    }

    public function test_identity_fields_follow_site_settings(): void {
        global $DB;
        set_config('showuseridentity', 'email,idnumber');
        $this->assertEquals(
            (object)['email' => 'Anna.Test@example.com', 'idnumber' => 'EMP-1'],
            $this->find('anna.test')['users'][0]['identity']
        );
        set_config('showuseridentity', '');
        $this->assertEquals((object)[], $this->find('anna.test')['users'][0]['identity']);

        set_config('showuseridentity', 'email');
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        assign_capability('moodle/site:viewuseridentity', CAP_PREVENT, $roleid, context_system::instance()->id, true);
        $this->assertEquals((object)[], $this->find('anna.test')['users'][0]['identity']);
    }

    public function test_existing_enrolment_and_roles(): void {
        $gen = $this->getDataGenerator();
        $gen->enrol_user($this->person->id, $this->course->id, 'student');
        $user = $this->find('anna.test')['users'][0];
        $this->assertTrue($user['enrolled']);
        $this->assertTrue($user['enrolment_active']);
        $this->assertSame(['Student'], $user['roles']);

        $gen->enrol_user($this->person->id, $this->course->id, 'student', 'manual', 0, 0, ENROL_USER_SUSPENDED);
        $user = $this->find('anna.test')['users'][0];
        $this->assertTrue($user['enrolled']);
        $this->assertFalse($user['enrolment_active']);
    }

    public function test_result_is_enough_to_enrol_the_person(): void {
        $r = $this->find('anna.test');
        $roles = array_column($r['assignable_roles'], 'id', 'name');
        $this->assertArrayNotHasKey('Manager', $roles);
        $this->write($this->teacher, 'enrol_user', ['courseid' => (int)$this->course->id,
            'userid' => $r['users'][0]['userid'], 'roleid' => $roles['Student']]);
        $this->assertSame(['Student'], $this->find('anna.test')['users'][0]['roles']);
    }

    public function test_denied_without_permission_to_enrol(): void {
        $teacher = (int)$this->getDataGenerator()->create_and_enrol($this->course, 'teacher')->id;
        $args = ['courseid' => (int)$this->course->id, 'query' => 'anna.test'];
        $this->assert_call_fails('permission_denied', $teacher, 'mcp4ccs_user_find', $args);
    }

    public function test_denied_in_a_course_where_the_caller_is_not_a_trainer(): void {
        $gen = $this->getDataGenerator();
        $other = $gen->create_course();
        $args = ['courseid' => (int)$other->id, 'query' => 'anna.test'];
        $this->assert_call_fails('permission_denied', $this->teacher, 'mcp4ccs_user_find', $args);

        // Also with the Moodle permission to enrol, but without trainer status.
        $gen->enrol_user($this->teacher, $other->id, 'student');
        $roleid = $gen->create_role();
        assign_capability('enrol/manual:enrol', CAP_ALLOW, $roleid, context_system::instance()->id);
        role_assign($roleid, $this->teacher, \context_course::instance($other->id)->id);
        $this->assert_call_fails('permission_denied', $this->teacher, 'mcp4ccs_user_find', $args);
    }
}
