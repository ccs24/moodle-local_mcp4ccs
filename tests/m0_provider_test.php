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

use advanced_testcase;
use context_module;
use local_mcp\exception\api_exception;
use local_mcp\protocol\mcp_server;
use local_mcp\security\authenticated_identity;
use ReflectionMethod;

/**
 * M0: the provider is discovered by local_mcp and its tool respects Moodle permissions.
 *
 * Calls go through local_mcp's own tools/list and tools/call code paths.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers    \local_mcp4ccs\mcp\provider
 * @covers    \local_mcp4ccs\mcp\tool\probe
 */
final class m0_provider_test extends advanced_testcase {
    /** @var \stdClass */
    private $course;
    /** @var \stdClass */
    private $student;
    /** @var \stdClass */
    private $page;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->student = $gen->create_and_enrol($this->course, 'student');
        $this->page = $gen->create_module('page', ['course' => $this->course->id, 'name' => 'Lesson 1']);
    }

    /**
     * Run local_mcp tools/list for a user.
     *
     * @param int $userid
     * @return string[] Tool names.
     */
    private function list_tools(int $userid): array {
        $method = new ReflectionMethod(mcp_server::class, 'tool_definitions');
        $tools = $method->invoke(new mcp_server('server'), new authenticated_identity($userid, 'test', ['mcp:read']));
        return array_column($tools, 'name');
    }

    /**
     * Run local_mcp tools/call for a user.
     *
     * @param int $userid
     * @param array $args
     * @return array
     */
    private function call_probe(int $userid, array $args): array {
        $method = new ReflectionMethod(mcp_server::class, 'call_tool');
        return $method->invoke(
            new mcp_server('read'),
            'mcp4ccs_probe',
            $args,
            [],
            new authenticated_identity($userid, 'test', ['mcp:read']),
            'test-access'
        );
    }

    public function test_tool_listed_for_student(): void {
        $this->assertContains('mcp4ccs_probe', $this->list_tools((int)$this->student->id));
    }

    public function test_student_can_call_probe(): void {
        $this->setUser($this->student);
        $result = $this->call_probe((int)$this->student->id, ['cmid' => (int)$this->page->cmid]);
        $this->assertSame((int)$this->page->cmid, $result['cmid']);
        $this->assertSame('Lesson 1', $result['name']);
        $this->assertSame('page', $result['modname']);
        $this->assertStringContainsString('/mod/page/view.php?id=' . $this->page->cmid, $result['url']);
    }

    public function test_denied_when_readcontent_prohibited_in_activity(): void {
        global $DB;
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'student']);
        assign_capability(
            'local/mcp4ccs:readcontent',
            CAP_PROHIBIT,
            $roleid,
            context_module::instance($this->page->cmid)->id
        );
        $this->setUser($this->student);
        $this->expectException(api_exception::class);
        $this->call_probe((int)$this->student->id, ['cmid' => (int)$this->page->cmid]);
    }

    public function test_denied_for_hidden_activity(): void {
        set_coursemodule_visible($this->page->cmid, 0);
        $this->setUser($this->student);
        $this->expectException(api_exception::class);
        $this->call_probe((int)$this->student->id, ['cmid' => (int)$this->page->cmid]);
    }

    public function test_denied_for_not_enrolled_user(): void {
        $other = $this->getDataGenerator()->create_user();
        $this->setUser($other);
        $this->expectException(api_exception::class);
        $this->call_probe((int)$other->id, ['cmid' => (int)$this->page->cmid]);
    }
}
