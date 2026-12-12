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
use local_mcp\exception\api_exception;
use local_mcp\protocol\mcp_server;
use local_mcp\security\authenticated_identity;
use local_mcp4ccs\mcp\access_policy;
use ReflectionMethod;

/**
 * Base class: calls tools through local_mcp's own tools/list and tools/call code.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class mcp_testcase extends advanced_testcase {
    /**
     * Reset the policy cache before each test.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        access_policy::reset_cache();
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
     * Call a READ tool as the user.
     *
     * @param int $userid User.
     * @param string $tool Tool name.
     * @param array $args Arguments.
     * @return array
     */
    protected function call(int $userid, string $tool, array $args): array {
        $this->setUser($userid);
        $method = new ReflectionMethod(mcp_server::class, 'call_tool');
        return $method->invoke(
            new mcp_server('read'),
            $tool,
            $args,
            [],
            new authenticated_identity($userid, 'test', ['mcp:read']),
            'test-access'
        );
    }

    /**
     * Assert that a call fails with the given machine code.
     *
     * @param string $code Expected api_exception machine code.
     * @param int $userid User.
     * @param string $tool Tool.
     * @param array $args Arguments.
     * @return void
     */
    protected function assert_call_fails(string $code, int $userid, string $tool, array $args): void {
        try {
            $this->call($userid, $tool, $args);
            $this->fail("Expected $code from $tool");
        } catch (api_exception $e) {
            $this->assertSame($code, $e->machinecode);
        }
    }
}
