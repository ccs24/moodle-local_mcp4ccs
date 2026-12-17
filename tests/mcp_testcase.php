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
use context_course;
use context_system;
use local_mcp\exception\api_exception;
use local_mcp\protocol\mcp_server;
use local_mcp\security\authenticated_identity;
use local_mcp4ccs\local\trainer_access;
use ReflectionMethod;
use stdClass;

/**
 * Base class: calls tools through local_mcp's own tools/list and tools/call code.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class mcp_testcase extends advanced_testcase {
    /**
     * Reset the trainer status cache before each test.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        trainer_access::reset_cache();
    }

    /**
     * Enrol a user who reads the course through MCP but otherwise sees it as a student does.
     *
     * Holds the student role plus a role with only local/mcp4ccs:read, so that tests can check that activity
     * visibility, access restrictions and groups still apply to trainers. The real teacher roles see
     * hidden and restricted activities.
     *
     * @param stdClass $course Course.
     * @param array $record User fields.
     * @return stdClass User.
     */
    protected function create_reader(stdClass $course, array $record = []): stdClass {
        global $DB;
        $user = $this->getDataGenerator()->create_and_enrol($course, 'student', $record);
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'mcpreader']);
        if (!$roleid) {
            $roleid = $this->getDataGenerator()->create_role(['shortname' => 'mcpreader']);
            assign_capability('local/mcp4ccs:read', CAP_ALLOW, $roleid, context_system::instance()->id);
        }
        role_assign($roleid, $user->id, context_course::instance($course->id)->id);
        return $user;
    }

    /**
     * Assert that two calls fail in the same way: code, HTTP status, public message and details.
     *
     * @param string $code Expected machine code.
     * @param int $userid User.
     * @param string $tool Tool.
     * @param array $first Arguments of the first call.
     * @param array $second Arguments of the second call.
     * @return void
     */
    protected function assert_same_failure(string $code, int $userid, string $tool, array $first, array $second): void {
        $failures = [];
        foreach ([$first, $second] as $args) {
            try {
                $this->call($userid, $tool, $args);
                $this->fail("Expected $code from $tool");
            } catch (api_exception $e) {
                $failures[] = [$e->machinecode, $e->httpstatus, $e->get_public_message(), $e->getMessage(), $e->details];
            }
        }
        $this->assertSame($code, $failures[0][0]);
        $this->assertSame($failures[0], $failures[1]);
    }

    /**
     * Names returned by tools/list.
     *
     * @param int $userid User.
     * @param string[] $scopes Token scopes.
     * @return string[]
     */
    protected function list_tools(int $userid, array $scopes = ['mcp:read', 'mcp:write']): array {
        $method = new ReflectionMethod(mcp_server::class, 'tool_definitions');
        $tools = $method->invoke(new mcp_server('server'), new authenticated_identity($userid, 'test', $scopes));
        return array_column($tools, 'name');
    }

    /**
     * Call a tool as the user.
     *
     * @param int $userid User.
     * @param string $tool Tool name.
     * @param array $args Arguments.
     * @param string $side read or write.
     * @return array
     */
    protected function call(int $userid, string $tool, array $args, string $side = 'read'): array {
        $this->setUser($userid);
        $method = new ReflectionMethod(mcp_server::class, 'call_tool');
        return $method->invoke(
            new mcp_server($side),
            $tool,
            $args,
            [],
            new authenticated_identity($userid, 'test', ['mcp:' . $side]),
            'test-access'
        );
    }

    /**
     * Call a WRITE tool and confirm its preview.
     *
     * @param int $userid User.
     * @param string $tool Tool name.
     * @param array $args Arguments.
     * @return array{0: array, 1: array, 2: string} Preview, result of the write, used confirmation token.
     */
    protected function write(int $userid, string $tool, array $args): array {
        $pending = $this->call($userid, $tool, $args, 'write');
        $this->assertTrue($pending['confirmation_required']);
        $token = $pending['confirmation_token'];
        return [$pending['preview'], $this->call($userid, $tool, $args + ['confirmation_token' => $token], 'write'), $token];
    }

    /**
     * User with the course creator role in a category and no courses.
     *
     * @param int $categoryid Category.
     * @return stdClass User.
     */
    protected function create_coursecreator(int $categoryid): stdClass {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'coursecreator'], MUST_EXIST);
        role_assign($roleid, $user->id, \context_coursecat::instance($categoryid)->id);
        return $user;
    }

    /**
     * Assert that a call fails with the given machine code.
     *
     * @param string $code Expected api_exception machine code.
     * @param int $userid User.
     * @param string $tool Tool.
     * @param array $args Arguments.
     * @param string $side read or write.
     * @return void
     */
    protected function assert_call_fails(
        string $code,
        int $userid,
        string $tool,
        array $args,
        string $side = 'read'
    ): void {
        try {
            $this->call($userid, $tool, $args, $side);
            $this->fail("Expected $code from $tool");
        } catch (api_exception $e) {
            $this->assertSame($code, $e->machinecode);
        }
    }
}
