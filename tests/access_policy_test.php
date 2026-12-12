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

use context_course;
use context_system;
use local_mcp\exception\api_exception;
use local_mcp\extension\manager;
use local_mcp4ccs\mcp\access_policy;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/mcp_testcase.php');

/**
 * Participant access policy (SPEC section 5).
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers    \local_mcp4ccs\mcp\access_policy
 */
final class access_policy_test extends mcp_testcase {
    /** @var \stdClass */
    private $course;

    protected function setUp(): void {
        parent::setUp();
        $this->course = $this->getDataGenerator()->create_course();
    }

    /**
     * Policy whose course:update check always fails.
     *
     * @return access_policy
     */
    private function failing_policy(): access_policy {
        return new class extends access_policy {
            /**
             * Simulated failure.
             *
             * @param int $userid User.
             * @return bool
             */
            protected function can_update_any_course(int $userid): bool {
                throw new \dml_read_exception('simulated');
            }
        };
    }

    /**
     * User holding local/mcp4ccs:fullmcp through a system role, nothing else.
     *
     * @return \stdClass
     */
    private function fullmcp_user(): \stdClass {
        $user = $this->getDataGenerator()->create_user();
        $roleid = $this->getDataGenerator()->create_role(['shortname' => 'mcpfull']);
        assign_capability('local/mcp4ccs:fullmcp', CAP_ALLOW, $roleid, context_system::instance()->id);
        role_assign($roleid, $user->id, context_system::instance()->id);
        return $user;
    }

    public function test_policy_is_registered_with_local_mcp(): void {
        $classes = array_map('get_class', manager::access_policies());
        $this->assertContains(access_policy::class, $classes);
    }

    public function test_student_tools_list_is_restricted(): void {
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $tools = $this->list_tools((int)$student->id);

        foreach (['mcp4ccs_course_outline', 'mcp4ccs_file_list', 'mcp4ccs_file_read'] as $own) {
            $this->assertContains($own, $tools);
        }
        foreach (access_policy::DEFAULT_ALLOWED_TOOLS as $allowed) {
            $this->assertContains($allowed, $tools);
        }
        foreach (['forum_reply_to_post', 'send_message', 'create_course', 'get_course_participants', 'search_users'] as $hidden) {
            $this->assertNotContains($hidden, $tools);
        }
        $this->assertCount(3 + count(access_policy::DEFAULT_ALLOWED_TOOLS), $tools);
    }

    public function test_student_cannot_invoke_hidden_tools(): void {
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $policy = new access_policy();
        $context = context_course::instance($this->course->id);
        foreach (
            ['forum_reply_to_post' => true, 'send_message' => true, 'create_course' => true,
                     'get_course_participants' => false] as $tool => $write
        ) {
            try {
                $policy->authorize_tool((int)$student->id, $tool, $write, $context, []);
                $this->fail("$tool should be denied");
            } catch (api_exception $e) {
                $this->assertSame('permission_denied', $e->machinecode);
            }
        }
        $policy->authorize_tool((int)$student->id, 'mcp4ccs_course_outline', false, $context, []);
        $policy->authorize_tool((int)$student->id, 'page_get_content', false, $context, []);
    }

    public function test_student_call_to_hidden_tool_is_denied_by_server(): void {
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        // Students may view their own course: only the policy denies this call.
        $this->assert_call_fails(
            'permission_denied',
            (int)$student->id,
            'get_course_sections',
            ['courseid' => (int)$this->course->id]
        );
    }

    public function test_editing_teacher_sees_full_set(): void {
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $admintools = $this->list_tools((int)get_admin()->id);
        $this->assertSame($admintools, $this->list_tools((int)$teacher->id));
        $this->assertContains('forum_reply_to_post', $admintools);
        $this->assertContains('create_course', $admintools);
    }

    public function test_non_editing_teacher_is_restricted(): void {
        // The SPEC rule uses moodle/course:update, which the "teacher" archetype does not have.
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'teacher');
        $this->assertTrue((new access_policy())->is_restricted((int)$teacher->id));
    }

    public function test_fullmcp_user_is_not_restricted(): void {
        $user = $this->fullmcp_user();
        $this->assertFalse((new access_policy())->is_restricted((int)$user->id));
        $this->assertContains('create_course', $this->list_tools((int)$user->id));
    }

    public function test_failure_does_not_block_admin_or_fullmcp(): void {
        $policy = $this->failing_policy();
        $admin = (int)get_admin()->id;
        $full = (int)$this->fullmcp_user()->id;
        $this->assertFalse($policy->is_restricted($admin));
        $this->assertFalse($policy->is_restricted($full));
        $this->assertTrue($policy->tool_visible($admin, 'create_course', true));
        $this->assertTrue($policy->tool_visible($full, 'create_course', true));
    }

    public function test_failure_restricts_everybody_else(): void {
        $policy = $this->failing_policy();
        $teacher = (int)$this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher')->id;
        $this->assertTrue($policy->is_restricted($teacher));
        $this->assertFalse($policy->tool_visible($teacher, 'create_course', true));
        $this->assertTrue($policy->tool_visible($teacher, 'mcp4ccs_course_outline', false));
    }

    public function test_allowed_tools_setting(): void {
        $student = (int)$this->getDataGenerator()->create_and_enrol($this->course, 'student')->id;
        set_config('allowedtools', "get_user_courses\nsend_message", 'local_mcp4ccs');
        $policy = new access_policy();
        $this->assertTrue($policy->tool_visible($student, 'get_user_courses', false));
        $this->assertFalse($policy->tool_visible($student, 'page_get_content', false));
        // A WRITE tool on the list stays hidden.
        $this->assertFalse($policy->tool_visible($student, 'send_message', true));
    }

    public function test_prefix_alone_does_not_make_a_tool_visible(): void {
        $student = (int)$this->getDataGenerator()->create_and_enrol($this->course, 'student')->id;
        $this->assertFalse((new access_policy())->tool_visible($student, 'mcp4ccs_impostor', false));
    }

    public function test_decision_is_cached_per_request(): void {
        $user = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $policy = new access_policy();
        $this->assertTrue($policy->is_restricted((int)$user->id));
        $this->getDataGenerator()->enrol_user($user->id, $this->course->id, 'editingteacher');
        $this->assertTrue($policy->is_restricted((int)$user->id));
        access_policy::reset_cache();
        $this->assertFalse($policy->is_restricted((int)$user->id));
    }
}
