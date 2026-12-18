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
use local_mcp4ccs\local\hidden_tools;
use local_mcp4ccs\local\trainer_access;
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
 * @covers    \local_mcp4ccs\local\trainer_access
 * @covers    \local_mcp4ccs\local\hidden_tools
 */
final class access_policy_test extends mcp_testcase {
    /** @var \stdClass */
    private $course;

    protected function setUp(): void {
        parent::setUp();
        $this->course = $this->getDataGenerator()->create_course();
    }

    /**
     * Policy whose course checks always fail.
     *
     * @return access_policy
     */
    private function failing_policy(): access_policy {
        return new access_policy(new class extends trainer_access {
            /**
             * Simulated failure.
             *
             * @param int $userid User.
             * @return bool
             */
            protected function trains_any_course(int $userid): bool {
                throw new \dml_read_exception('simulated');
            }

            /**
             * Simulated failure.
             *
             * @param int $userid User.
             * @param int $courseid Course.
             * @return bool
             */
            protected function trains_course(int $userid, int $courseid): bool {
                throw new \dml_read_exception('simulated');
            }
        });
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

    public function test_editing_teacher_sees_all_but_hidden_tools(): void {
        $teacher = (int)$this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher')->id;
        $tools = $this->list_tools($teacher);
        $admin = $this->list_tools((int)get_admin()->id);
        $this->assertSame(array_values(array_diff($admin, hidden_tools::DEFAULTS)), $tools);
        foreach (
            ['create_section', 'assign_save_grade_and_feedback', 'forum_reply_to_post', 'page_get_content',
                'mcp4ccs_whoami', 'mcp4ccs_file_list', 'mcp4ccs_course_outline', 'mcp4ccs_course_create',
                'badges_create', 'cohort_enrol_cohort'] as $tool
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

    public function test_trainer_gets_no_tool_in_a_course_where_they_are_a_student(): void {
        $gen = $this->getDataGenerator();
        $other = $gen->create_course();
        $user = (int)$gen->create_and_enrol($this->course, 'editingteacher')->id;
        $gen->enrol_user($user, $other->id, 'student');
        $this->setAdminUser();

        foreach ([[$this->course, true], [$other, false]] as [$course, $allowed]) {
            $page = $gen->create_module('page', ['course' => $course->id, 'content' => 'Treść']);
            $forum = $gen->create_module('forum', ['course' => $course->id]);
            $discussion = $gen->get_plugin_generator('mod_forum')->create_discussion(
                ['course' => $course->id, 'forum' => $forum->id, 'userid' => $user]
            );
            $calls = [
                ['page_get_content', ['cmid' => (int)$page->cmid], 'read'],
                ['forum_get_posts', ['discussionid' => (int)$discussion->id], 'read'],
                ['mcp4ccs_course_outline', ['courseid' => (int)$course->id], 'read'],
                ['mcp4ccs_file_list', ['cmid' => (int)$page->cmid], 'read'],
                ['forum_reply_to_post', ['postid' => (int)$discussion->firstpost, 'message' => 'x'], 'write'],
            ];
            foreach ($calls as [$tool, $args, $side]) {
                if ($allowed) {
                    $this->assertIsArray($this->call($user, $tool, $args, $side), $tool);
                } else {
                    $this->assert_call_fails('permission_denied', $user, $tool, $args, $side);
                }
            }
            $this->assertSame(1, $this->count_posts((int)$discussion->id));
        }
    }

    public function test_trainer_is_denied_in_a_course_they_are_not_enrolled_in(): void {
        $user = (int)$this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher')->id;
        $other = $this->getDataGenerator()->create_course();
        $context = context_course::instance($other->id);
        $this->assert_denied($user, 'get_course_contents', $context, ['courseid' => (int)$other->id]);
    }

    public function test_second_course_in_arguments_is_checked(): void {
        $gen = $this->getDataGenerator();
        $other = $gen->create_course();
        $user = (int)$gen->create_and_enrol($this->course, 'editingteacher')->id;
        $gen->enrol_user($user, $other->id, 'student');
        $own = (int)$gen->create_module('page', ['course' => $this->course->id])->cmid;
        $foreign = (int)$gen->create_module('page', ['course' => $other->id])->cmid;
        $context = \context_module::instance($own);

        (new access_policy())->authorize_tool(
            $user,
            'copy_activity_images',
            true,
            $context,
            ['sourcecmid' => $own, 'destinationcmid' => $own]
        );
        $this->assert_denied($user, 'copy_activity_images', $context, ['sourcecmid' => $foreign, 'destinationcmid' => $own]);
        $this->assert_denied($user, 'badges_set_criteria', $context, ['cmids' => [$own, $foreign]]);
        $foreigncontext = (int)\context_module::instance($foreign)->id;
        $this->assert_denied($user, 'list_question_categories', $context, ['contextid' => $foreigncontext]);
    }

    public function test_suspended_trainer_loses_the_course_and_keeps_the_active_one(): void {
        global $DB;
        $gen = $this->getDataGenerator();
        $active = $gen->create_course();
        $user = (int)$gen->create_and_enrol($active, 'editingteacher')->id;
        $gen->enrol_user($user, $this->course->id, 'editingteacher', 'manual', 0, 0, ENROL_USER_SUSPENDED);
        // Guest access must not replace the suspended enrolment.
        $DB->set_field('enrol', 'status', ENROL_INSTANCE_ENABLED, ['courseid' => $this->course->id, 'enrol' => 'guest']);

        foreach (['get_course_contents', 'mcp4ccs_course_outline', 'mcp4ccs_file_list'] as $tool) {
            $this->assert_call_fails('permission_denied', $user, $tool, ['courseid' => (int)$this->course->id]);
            $this->assertIsArray($this->call($user, $tool, ['courseid' => (int)$active->id]));
        }
    }

    public function test_trainer_with_only_inactive_enrolments_sees_only_whoami(): void {
        $gen = $this->getDataGenerator();
        $user = (int)$gen->create_user()->id;
        $gen->enrol_user($user, $this->course->id, 'editingteacher', 'manual', 0, 0, ENROL_USER_SUSPENDED);
        $gen->enrol_user($user, $gen->create_course()->id, 'teacher', 'manual', time() - WEEKSECS, time() - DAYSECS);
        $this->assertSame(['mcp4ccs_whoami'], $this->list_tools($user));
    }

    public function test_category_context_is_left_to_moodle(): void {
        global $DB;
        $gen = $this->getDataGenerator();
        $category = $gen->create_category();
        $user = (int)$gen->create_and_enrol($this->course, 'editingteacher')->id;
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'coursecreator']);
        role_assign($roleid, $user, \context_coursecat::instance($category->id)->id);

        $args = ['fullname' => 'Nowy kurs', 'shortname' => 'NK', 'categoryid' => (int)$category->id];
        $this->assertTrue($this->call($user, 'mcp4ccs_course_create', $args, 'write')['confirmation_required']);
    }

    public function test_category_role_alone_does_not_make_a_trainer(): void {
        $gen = $this->getDataGenerator();
        $category = $gen->create_category();
        $course = $gen->create_course(['category' => $category->id]);
        $user = (int)$gen->create_user()->id;
        $roleid = $gen->create_role(['shortname' => 'konsultant']);
        assign_capability('local/mcp4ccs:read', CAP_ALLOW, $roleid, context_system::instance()->id);
        role_assign($roleid, $user, \context_coursecat::instance($category->id)->id);
        $this->assertSame(['mcp4ccs_whoami'], $this->list_tools($user));

        // Consultants are enrolled in the course with a teacher role.
        $gen->enrol_user($user, $course->id, 'teacher');
        trainer_access::reset_cache();
        $this->assertTrue((new access_policy())->is_trainer($user));
    }

    public function test_fullmcp_user_without_course_roles_sees_full_set(): void {
        $user = (int)$this->fullmcp_user()->id;
        $this->assertTrue((new access_policy())->is_trainer($user));
        $this->assertSame($this->list_tools((int)get_admin()->id), $this->list_tools($user));
        $context = context_course::instance($this->course->id);
        foreach ([$user, (int)get_admin()->id] as $userid) {
            (new access_policy())->authorize_tool($userid, 'update_course', true, $context, []);
        }
    }

    public function test_failure_does_not_block_admin_or_fullmcp(): void {
        $policy = $this->failing_policy();
        foreach ([(int)get_admin()->id, (int)$this->fullmcp_user()->id] as $userid) {
            $this->assertTrue($policy->is_trainer($userid));
            $this->assertTrue($policy->tool_visible($userid, 'create_course', true));
            $policy->authorize_tool($userid, 'update_course', true, context_course::instance($this->course->id), []);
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

    public function test_hidden_tools_exist(): void {
        $this->assertSame([], array_diff(hidden_tools::DEFAULTS, $this->list_tools((int)get_admin()->id)));
        $this->assertSame(hidden_tools::DEFAULTS, hidden_tools::names());
        // The old setting no longer counts: the defaults always apply.
        set_config('hiddentools', '', 'local_mcp4ccs');
        $this->assertSame(hidden_tools::DEFAULTS, hidden_tools::names());
    }

    public function test_hidden_tool_is_denied_even_with_the_moodle_permission(): void {
        $teacher = (int)$this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher')->id;
        $roleid = $this->getDataGenerator()->create_role();
        assign_capability('moodle/site:config', CAP_ALLOW, $roleid, context_system::instance()->id);
        role_assign($roleid, $teacher, context_system::instance()->id);

        $this->assertNotContains('get_site_config', $this->list_tools($teacher));
        $this->assert_call_fails('permission_denied', $teacher, 'get_site_config', []);
        $fullmcp = (int)$this->fullmcp_user()->id;
        foreach ([(int)get_admin()->id, $fullmcp] as $userid) {
            $this->assertContains('get_site_config', $this->list_tools($userid));
        }
        $this->assertIsArray($this->call((int)get_admin()->id, 'get_site_config', []));

        // The settings apply at once: extra hides more tools, shown reveals default ones.
        set_config('hiddentools_extra', "create_section\r\n  mcp4ccs_whoami\r\n", 'local_mcp4ccs');
        set_config('hiddentools_shown', 'get_site_config, create_course', 'local_mcp4ccs');
        $tools = $this->list_tools($teacher);
        $this->assertContains('get_site_config', $tools);
        $this->assertContains('create_course', $tools);
        $this->assertNotContains('get_site_status', $tools);
        $this->assertNotContains('create_section', $tools);
        $this->assertContains('mcp4ccs_whoami', $tools);
        $this->assert_call_fails('permission_denied', $teacher, 'create_section', ['courseid' => (int)$this->course->id,
            'name' => 'X'], 'write');
        // The tool itself also requires a site admin, so only the policy is asked here.
        (new access_policy())->authorize_tool($teacher, 'get_site_config', false, context_system::instance(), []);
        foreach ([(int)get_admin()->id, $fullmcp] as $userid) {
            $this->assertContains('create_section', $this->list_tools($userid));
        }

        set_config('hiddentools_extra', '', 'local_mcp4ccs');
        set_config('hiddentools_shown', '', 'local_mcp4ccs');
        $this->assertSame(
            array_values(array_diff($this->list_tools((int)get_admin()->id), hidden_tools::DEFAULTS)),
            $this->list_tools($teacher)
        );
    }

    public function test_core_course_creation_tools_are_hidden_from_trainers(): void {
        $teacher = (int)$this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher')->id;
        $creator = (int)$this->create_coursecreator((int)$this->getDataGenerator()->create_category()->id)->id;
        foreach ([$teacher, $creator] as $userid) {
            $tools = $this->list_tools($userid);
            $this->assertNotContains('create_course', $tools);
            $this->assertNotContains('bulk_create_courses', $tools);
            $this->assertContains('mcp4ccs_course_create', $tools);
        }
        foreach ([(int)get_admin()->id, (int)$this->fullmcp_user()->id] as $userid) {
            $tools = $this->list_tools($userid);
            $this->assertContains('create_course', $tools);
            $this->assertContains('bulk_create_courses', $tools);
        }
    }

    public function test_course_creation_right_gives_general_status_only(): void {
        $category = $this->getDataGenerator()->create_category();
        $user = (int)$this->create_coursecreator((int)$category->id)->id;
        $access = new trainer_access();
        $this->assertTrue($access->anywhere($user));
        $this->assertFalse($access->in_course((int)$this->course->id, $user));
        $this->assertSame([(int)$category->id], $access->course_creation_categories($user));

        $student = (int)$this->getDataGenerator()->create_and_enrol($this->course, 'student')->id;
        $this->assertSame([], $access->course_creation_categories($student));
    }

    public function test_decision_is_cached_per_request(): void {
        $user = (int)$this->getDataGenerator()->create_and_enrol($this->course, 'student')->id;
        $policy = new access_policy();
        $this->assertFalse($policy->is_trainer($user));
        $this->getDataGenerator()->enrol_user($user, $this->course->id, 'teacher');
        $this->assertFalse($policy->is_trainer($user));
        trainer_access::reset_cache();
        $this->assertTrue($policy->is_trainer($user));
    }

    /**
     * Assert that the policy denies a call.
     *
     * @param int $userid User.
     * @param string $tool Tool.
     * @param \context $context Resolved context.
     * @param array $args Arguments.
     * @return void
     */
    private function assert_denied(int $userid, string $tool, \context $context, array $args): void {
        try {
            (new access_policy())->authorize_tool($userid, $tool, false, $context, $args);
            $this->fail("$tool should be denied");
        } catch (api_exception $e) {
            $this->assertSame('permission_denied', $e->machinecode);
        }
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
