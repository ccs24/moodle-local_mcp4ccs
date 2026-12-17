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
 * Trainer access policy (SPEC section 5).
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
     * Policy whose search for a course with local/mcp4ccs:read always fails.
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
            protected function can_read_any_course(int $userid): bool {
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

    public function test_student_sees_only_whoami(): void {
        $student = (int)$this->getDataGenerator()->create_and_enrol($this->course, 'student')->id;
        $this->assertSame(['mcp4ccs_whoami'], $this->list_tools($student));
    }

    public function test_student_calls_are_denied(): void {
        $gen = $this->getDataGenerator();
        $student = (int)$gen->create_and_enrol($this->course, 'student')->id;
        $page = $gen->create_module('page', ['course' => $this->course->id]);
        $forum = $gen->create_module('forum', ['course' => $this->course->id]);
        $discussion = $gen->get_plugin_generator('mod_forum')->create_discussion(
            ['course' => $this->course->id, 'forum' => $forum->id, 'userid' => $student]
        );

        $this->assert_call_fails('permission_denied', $student, 'mcp4ccs_file_list', ['courseid' => (int)$this->course->id]);
        $this->assert_call_fails('permission_denied', $student, 'page_get_content', ['cmid' => (int)$page->cmid]);
        // Students may reply in the forum in Moodle: only the policy denies this WRITE call.
        $reply = ['postid' => (int)$discussion->firstpost, 'message' => 'x'];
        $this->assert_call_fails('permission_denied', $student, 'forum_reply_to_post', $reply, 'write');
        $this->assertSame(1, $this->count_posts((int)$discussion->id));
    }

    public function test_editing_teacher_sees_full_set(): void {
        $teacher = (int)$this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher')->id;
        $tools = $this->list_tools($teacher);
        $this->assertSame($this->list_tools((int)get_admin()->id), $tools);
        foreach (
            ['create_section', 'assign_save_grade_and_feedback', 'forum_reply_to_post', 'page_get_content',
                'mcp4ccs_whoami', 'mcp4ccs_file_list', 'mcp4ccs_course_outline'] as $tool
        ) {
            $this->assertContains($tool, $tools);
        }
    }

    public function test_non_editing_teacher_can_grade(): void {
        $gen = $this->getDataGenerator();
        $teacher = (int)$gen->create_and_enrol($this->course, 'teacher')->id;
        $student = (int)$gen->create_and_enrol($this->course, 'student')->id;
        $assign = $gen->create_module('assign', ['course' => $this->course->id]);

        $tools = $this->list_tools($teacher);
        foreach (['assign_save_grade_and_feedback', 'get_submissions', 'mcp4ccs_file_list', 'mcp4ccs_course_outline'] as $tool) {
            $this->assertContains($tool, $tools);
        }
        (new access_policy())->authorize_tool(
            $teacher,
            'assign_save_grade_and_feedback',
            true,
            \context_module::instance($assign->cmid),
            []
        );
        // The whole path through local_mcp, up to the preview: nothing is written.
        $args = ['cmid' => (int)$assign->cmid, 'userid' => $student, 'grade' => 80, 'feedback' => 'Dobrze',
            'expected_submission_timemodified' => 0, 'expected_feedback_sha256' => hash('sha256', '')];
        $preview = $this->call($teacher, 'assign_save_grade_and_feedback', $args, 'write');
        $this->assertTrue($preview['confirmation_required']);

        // Moodle permissions still decide: no right to edit the course.
        $this->assert_call_fails(
            'permission_denied',
            $teacher,
            'create_section',
            ['courseid' => (int)$this->course->id, 'name' => 'Nowa'],
            'write'
        );
    }

    public function test_trainer_in_one_course_is_student_in_another(): void {
        $gen = $this->getDataGenerator();
        $other = $gen->create_course();
        $user = (int)$gen->create_and_enrol($this->course, 'editingteacher')->id;
        $gen->enrol_user($user, $other->id, 'student');
        $this->setAdminUser();
        $resource = $gen->create_module('resource', ['course' => $other->id]);

        foreach (['mcp4ccs_file_list', 'mcp4ccs_course_outline'] as $tool) {
            $this->assertIsArray($this->call($user, $tool, ['courseid' => (int)$this->course->id]));
            $this->assert_call_fails('permission_denied', $user, $tool, ['courseid' => (int)$other->id]);
        }
        $this->assert_call_fails('permission_denied', $user, 'mcp4ccs_file_list', ['cmid' => (int)$resource->cmid]);
    }

    public function test_category_role_makes_a_trainer(): void {
        $gen = $this->getDataGenerator();
        $category = $gen->create_category();
        $gen->create_course(['category' => $category->id]);
        $user = (int)$gen->create_user()->id;
        $roleid = $gen->create_role(['shortname' => 'konsultant']);
        assign_capability('local/mcp4ccs:read', CAP_ALLOW, $roleid, context_system::instance()->id);
        $this->assertFalse((new access_policy())->is_trainer($user));

        role_assign($roleid, $user, \context_coursecat::instance($category->id)->id);
        access_policy::reset_cache();
        $this->assertTrue((new access_policy())->is_trainer($user));
        $this->assertSame($this->list_tools((int)get_admin()->id), $this->list_tools($user));
    }

    public function test_fullmcp_user_without_course_roles_sees_full_set(): void {
        $user = (int)$this->fullmcp_user()->id;
        $this->assertTrue((new access_policy())->is_trainer($user));
        $this->assertSame($this->list_tools((int)get_admin()->id), $this->list_tools($user));
    }

    public function test_failure_does_not_block_admin_or_fullmcp(): void {
        $policy = $this->failing_policy();
        foreach ([(int)get_admin()->id, (int)$this->fullmcp_user()->id] as $userid) {
            $this->assertTrue($policy->is_trainer($userid));
            $this->assertTrue($policy->tool_visible($userid, 'create_course', true));
        }
    }

    public function test_failure_leaves_everybody_else_with_whoami(): void {
        $policy = $this->failing_policy();
        $teacher = (int)$this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher')->id;
        $this->assertFalse($policy->is_trainer($teacher));
        $this->assertTrue($policy->tool_visible($teacher, 'mcp4ccs_whoami', false));
        $this->assertFalse($policy->tool_visible($teacher, 'create_course', true));
        $this->assertFalse($policy->tool_visible($teacher, 'mcp4ccs_course_outline', false));
    }

    public function test_own_tool_is_matched_by_provider_not_by_prefix(): void {
        $student = (int)$this->getDataGenerator()->create_and_enrol($this->course, 'student')->id;
        $policy = new access_policy();
        $this->assertSame(['mcp4ccs_whoami'], access_policy::public_tools());
        $this->assertFalse($policy->tool_visible($student, 'mcp4ccs_impostor', false));
        $this->assertFalse($policy->tool_visible($student, 'mcp4ccs_whoami', true));
    }

    public function test_decision_is_cached_per_request(): void {
        $user = (int)$this->getDataGenerator()->create_and_enrol($this->course, 'student')->id;
        $policy = new access_policy();
        $this->assertFalse($policy->is_trainer($user));
        $this->getDataGenerator()->enrol_user($user, $this->course->id, 'teacher');
        $this->assertFalse($policy->is_trainer($user));
        access_policy::reset_cache();
        $this->assertTrue($policy->is_trainer($user));
    }

    /**
     * Number of posts in a discussion.
     *
     * @param int $discussionid Discussion.
     * @return int
     */
    private function count_posts(int $discussionid): int {
        global $DB;
        return $DB->count_records('forum_posts', ['discussion' => $discussionid]);
    }
}
