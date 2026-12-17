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
 * MCP access policy: trainers only.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\mcp;

use context;
use context_course;
use context_module;
use local_mcp\exception\api_exception;
use local_mcp\extension\access_policy_interface;
use local_mcp4ccs\local\hidden_tools;
use local_mcp4ccs\local\trainer_access;
use local_mcp4ccs\mcp\tool\whoami;

/**
 * MCP is for trainers, and only in the courses they train in.
 *
 * Trainers (see trainer_access) see every tool except the administrative ones in the setting hiddentools;
 * everybody else only mcp4ccs_whoami. A call that concerns a
 * course also requires trainer status in that course, for the tools of every plugin. Calls in the system,
 * category or user context are left to the Moodle capabilities local_mcp checks on every call. The policy
 * only ever removes access, and never from users with full access.
 */
class access_policy implements access_policy_interface {
    /** @var trainer_access Trainer status. */
    private trainer_access $access;

    /**
     * Constructor.
     *
     * @param trainer_access|null $access Trainer status, replaceable in tests.
     */
    public function __construct(?trainer_access $access = null) {
        $this->access = $access ?? new trainer_access();
    }

    /**
     * Whether a tool appears in tools/list for the user.
     *
     * @param int $userid User id.
     * @param string $tool Tool name.
     * @param bool $write Whether the tool is a WRITE tool.
     * @return bool
     */
    public function tool_visible(int $userid, string $tool, bool $write): bool {
        if (!$write && in_array($tool, self::public_tools(), true)) {
            return true;
        }
        return $this->access->has_full_access($userid)
            || ($this->is_trainer($userid) && !in_array($tool, hidden_tools::names(), true));
    }

    /**
     * Deny tools hidden from the user and calls that concern a course where the user is not a trainer.
     *
     * @param int $userid User id.
     * @param string $tool Tool name.
     * @param bool $write Whether the tool is a WRITE tool.
     * @param context $context Resolved tool context.
     * @param array $args Tool arguments.
     * @return void
     * @throws api_exception
     */
    public function authorize_tool(int $userid, string $tool, bool $write, context $context, array $args): void {
        if (!$this->tool_visible($userid, $tool, $write)) {
            throw new api_exception('permission_denied', 403);
        }
        if ($this->access->has_full_access($userid)) {
            return;
        }
        foreach (self::courses($context, $args) as $courseid) {
            if (!$this->access->in_course($courseid, $userid)) {
                throw new api_exception('permission_denied', 403);
            }
        }
    }

    /**
     * Whether the user is a trainer in general, see trainer_access::anywhere().
     *
     * @param int $userid User id.
     * @return bool
     */
    public function is_trainer(int $userid): bool {
        return $this->access->anywhere($userid);
    }

    /**
     * Names of the tools available to everybody. Taken from this plugin's provider, not matched by prefix,
     * so that another plugin cannot expose a tool by naming it mcp4ccs_*.
     *
     * @return string[]
     */
    public static function public_tools(): array {
        $public = array_filter((new provider())->get_read_tools(), fn($tool) => $tool instanceof whoami);
        return array_values(array_map(fn($tool) => $tool->get_name(), $public));
    }

    /**
     * Courses a call concerns: the one the resolved context belongs to, and those named in the arguments.
     *
     * The arguments matter for tools that touch a second course, e.g. copy_activity_images resolves the
     * destination and takes the source as sourcecmid. Ids that do not exist are left to the tool to report.
     *
     * @param context $context Resolved tool context.
     * @param array $args Tool arguments.
     * @return int[]
     */
    private static function courses(context $context, array $args): array {
        $contexts = [$context];
        foreach ($args as $name => $value) {
            if (!preg_match('/(courseid|contextid|cmids?)$/', (string)$name)) {
                continue;
            }
            foreach ((array)$value as $id) {
                if (!is_int($id) || $id <= 0) {
                    continue;
                }
                $contexts[] = match (true) {
                    str_ends_with($name, 'contextid') => context::instance_by_id($id, IGNORE_MISSING),
                    // The site course as an argument means the whole site: get_course resolves the system context.
                    str_ends_with($name, 'courseid') => $id === (int)SITEID ? false
                        : context_course::instance($id, IGNORE_MISSING),
                    default => context_module::instance($id, IGNORE_MISSING),
                };
            }
        }
        $courses = [];
        foreach (array_filter($contexts) as $item) {
            $course = $item->get_course_context(false);
            if ($course) {
                $courses[(int)$course->instanceid] = (int)$course->instanceid;
            }
        }
        return array_values($courses);
    }
}
