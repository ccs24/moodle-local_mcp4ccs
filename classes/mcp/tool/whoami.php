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

/**
 * Tool mcp4ccs_whoami.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\mcp\tool;

use context;
use context_course;
use core_user;
use local_mcp\read\tool\base_tool;
use local_mcp\security\authenticated_identity;
use local_mcp4ccs\local\preview_labels;
use local_mcp4ccs\local\tool_health;
use local_mcp4ccs\local\trainer_access;
use stdClass;

/**
 * The account behind the connection and its courses. The only tool available to users who are not trainers.
 */
final class whoami extends base_tool {
    /** @var int Default courses per response. */
    private const DEFAULT_LIMIT = 50;

    /** @var int Most course creation categories listed. */
    private const MAX_CATEGORIES = 50;

    /** @var trainer_access Trainer status. */
    private trainer_access $access;

    /**
     * Constructor.
     */
    public function __construct() {
        $this->access = new trainer_access();
    }

    /**
     * Tool name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'mcp4ccs_whoami';
    }

    /**
     * Tool title.
     *
     * @return string
     */
    public function get_title(): string {
        return 'Who am I in Moodle';
    }

    /**
     * Tool description for the model.
     *
     * @return string
     */
    public function get_description(): string {
        return 'Use at the start of a conversation to confirm which Moodle account this connection works as and which '
            . 'courses it can reach: returns the user, whether they have trainer access, and the courses they are '
            . 'enrolled in with their roles and groups. Work only in courses with is_trainer_here=true. has_read=true '
            . 'with is_trainer_here=false means that the enrolment is suspended or has expired. '
            . 'course_categories lists where the user can create courses with mcp4ccs_course_create. '
            . 'Tell the user client_hint when a tool seems to be missing. For trainers, tools_health tells whether all '
            . 'mcp4ccs tools are registered on the server (status ok); otherwise report the missing tools to the user. '
            . 'Always describes the connected account; another user cannot be requested. Courses are paginated (offset, limit).';
    }

    /**
     * Input schema: optional pagination only. Unknown arguments are accepted and ignored.
     *
     * @return array
     */
    public function get_input_schema(): array {
        return ['additionalProperties' => true] + $this->object_schema([
            'offset' => ['type' => 'integer', 'minimum' => 0],
            'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200,
                'description' => 'Courses, default ' . self::DEFAULT_LIMIT . '.'],
        ]);
    }

    /**
     * Capability checked by local_mcp in the caller's own user context.
     *
     * local_mcp requires a capability and denies an empty one. It always allows this one to users looking at
     * their own account, so the tool works for every authenticated MCP user without a role.
     *
     * @return string
     */
    public function get_required_capability(): string {
        return 'moodle/user:viewdetails';
    }

    /**
     * User context of the caller: the current user is the token owner, set by local_mcp.
     *
     * @param array $arguments Arguments, not used.
     * @return context
     */
    public function resolve_context(array $arguments): context {
        global $USER;
        return $this->user_context((int)$USER->id);
    }

    /**
     * Describe the caller.
     *
     * @param array $arguments Arguments.
     * @param authenticated_identity $identity Caller.
     * @return array
     */
    public function execute(array $arguments, authenticated_identity $identity): array {
        global $CFG;
        $userid = (int)$identity->userid;
        $user = core_user::get_user($userid, '*', MUST_EXIST);
        $trainer = $this->access->anywhere($userid);
        $courses = $this->courses($userid);
        $categories = $this->access->course_creation_categories($userid, self::MAX_CATEGORIES);
        $offset = (int)($arguments['offset'] ?? 0);
        $limit = (int)($arguments['limit'] ?? self::DEFAULT_LIMIT);
        $next = $offset + $limit;
        // Only trainers see the server state of the tools.
        $health = $trainer ? ['tools_health' => tool_health::check()] : [];
        return [
            'wwwroot' => $CFG->wwwroot,
            'userid' => $userid,
            'fullname' => fullname($user),
            'username' => $user->username,
            'is_trainer' => $trainer,
            'access' => $trainer ? 'trainer' : 'none',
            'access_note' => $trainer
                ? 'Trainer access. Tools work only in courses with is_trainer_here=true, within the Moodle '
                    . 'permissions of this account in the given course.'
                : 'No trainer access. This connection is for trainers and consultants: no other tool is available '
                    . 'to this account. If that is unexpected, the wrong account may be connected.',
            'client_hint' => get_string($trainer ? 'clienthinttrainer' : 'clienthintnone', 'local_mcp4ccs'),
            'can_create_courses' => (bool)$categories,
            'course_categories' => array_map(fn($id) => preview_labels::category($id), $categories),
            'courses' => array_map(fn($course) => $this->course($course, $userid), array_slice($courses, $offset, $limit)),
            'total' => count($courses),
            'offset' => $offset,
            'next_offset' => $next < count($courses) ? $next : null,
        ] + $health;
    }

    /**
     * Courses with an active enrolment, and courses where the caller has the trainer capability but the
     * enrolment is suspended or has expired, so that the lost access can be explained.
     *
     * @param int $userid Caller.
     * @return stdClass[]
     */
    private function courses(int $userid): array {
        $active = enrol_get_users_courses($userid, true, 'id');
        $all = enrol_get_users_courses($userid, false, ['id', 'shortname', 'fullname'], 'fullname ASC, id ASC');
        return array_values(array_filter(
            $all,
            fn($course) => isset($active[$course->id]) || $this->has_read((int)$course->id, $userid)
        ));
    }

    /**
     * Whether the caller holds the trainer capability in the course.
     *
     * @param int $courseid Course id.
     * @param int $userid Caller.
     * @return bool
     */
    private function has_read(int $courseid, int $userid): bool {
        return $this->access->has_full_access($userid)
            || has_capability(trainer_access::COURSE_CAPABILITY, context_course::instance($courseid), $userid);
    }

    /**
     * One course of the caller.
     *
     * @param stdClass $course Course.
     * @param int $userid Caller.
     * @return array
     */
    private function course(stdClass $course, int $userid): array {
        $context = context_course::instance($course->id);
        $options = ['context' => $context, 'escape' => false];
        $roles = [];
        foreach (get_user_roles($context, $userid, false) as $assignment) {
            $role = (object)['id' => $assignment->roleid, 'name' => $assignment->name, 'shortname' => $assignment->shortname];
            $roles[$role->id] = role_get_name($role, $context, ROLENAME_ALIAS);
        }
        $groups = groups_get_all_groups($course->id, $userid, 0, 'g.id, g.name');
        return [
            'courseid' => (int)$course->id,
            'shortname' => format_string($course->shortname, true, $options),
            'fullname' => format_string($course->fullname, true, $options),
            'roles' => array_values($roles),
            'groups' => array_values(array_map(fn($group) => format_string($group->name, true, $options), $groups)),
            'has_read' => $this->has_read((int)$course->id, $userid),
            'is_trainer_here' => $this->access->in_course((int)$course->id, $userid),
        ];
    }
}
