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
 * Tool mcp4ccs_user_find.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\mcp\tool;

use context;
use context_course;
use core_text;
use core_user\fields;
use local_mcp4ccs\local\course_ref;
use local_mcp4ccs\local\preview_labels;
use local_mcp\read\tool\base_tool;
use local_mcp\security\authenticated_identity;
use local_mcp\security\untrusted_content;
use stdClass;

/**
 * Finds one person to enrol by exact e-mail address or username. Never lists or searches site users.
 */
final class user_find extends base_tool {
    /** @var int Shortest query that is looked up. */
    private const MIN_LENGTH = 3;

    /** @var int Most people returned: several accounts can share an e-mail address. */
    private const MAX_RESULTS = 5;

    /**
     * Tool name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'mcp4ccs_user_find';
    }

    /**
     * Tool title.
     *
     * @return string
     */
    public function get_title(): string {
        return 'Course: find a person to enrol';
    }

    /**
     * Tool description for the model.
     *
     * @return string
     */
    public function get_description(): string {
        return 'Use before enrol_user to get the userid of a person. The query must be the complete e-mail address or '
            . 'the complete username; names and fragments find nobody, so ask the user for the exact address. '
            . 'Returns whether the person is already enrolled in the course and with which roles, and the roles '
            . 'the user may give in this course (roleid for enrol_user). ' . course_ref::HINT;
    }

    /**
     * Input schema.
     *
     * @return array
     */
    public function get_input_schema(): array {
        return $this->object_schema(course_ref::properties() + [
            'query' => ['type' => 'string', 'description' => 'Complete e-mail address or username.'],
        ], ['query']);
    }

    /**
     * The permission Moodle requires for manual enrolment.
     *
     * @return string
     */
    public function get_required_capability(): string {
        return 'enrol/manual:enrol';
    }

    /**
     * Course context.
     *
     * @param array $arguments Arguments.
     * @return context
     */
    public function resolve_context(array $arguments): context {
        return course_ref::context($arguments);
    }

    /**
     * Look the person up.
     *
     * @param array $arguments Arguments.
     * @param authenticated_identity $identity Caller.
     * @return array
     */
    public function execute(array $arguments, authenticated_identity $identity): array {
        $context = course_ref::context($arguments);
        $query = trim($arguments['query']);
        $identityfields = fields::get_identity_fields($context);
        $users = core_text::strlen($query) < self::MIN_LENGTH ? [] : $this->find($query, $context);
        $roles = get_assignable_roles($context, ROLENAME_ALIAS, false, (int)$identity->userid);
        return [
            'course' => preview_labels::course(get_course($context->instanceid)),
            'courseid' => (int)$context->instanceid,
            'users' => array_map(fn($user) => $this->user($user, $context, $identityfields), array_values($users)),
            'assignable_roles' => array_map(
                fn($id, $name) => ['id' => (int)$id, 'name' => $name],
                array_keys($roles),
                $roles
            ),
            'note' => $users ? null : 'Nobody found. Only a complete e-mail address or username of an active account matches.',
        ];
    }

    /**
     * Active accounts with exactly this e-mail address or username, ignoring case.
     *
     * @param string $query Trimmed query.
     * @param context_course $context Course context, decides which identity fields are loaded.
     * @return stdClass[]
     */
    private function find(string $query, context_course $context): array {
        global $CFG, $DB;
        $sql = fields::for_identity($context)->with_name()->including('id')->get_sql('u', true, '', '', false);
        $match = $DB->sql_equal('u.email', ':email', false) . ' OR u.username = :username';
        return $DB->get_records_sql(
            "SELECT {$sql->selects}
               FROM {user} u {$sql->joins}
              WHERE ($match) AND u.deleted = 0 AND u.suspended = 0 AND u.confirmed = 1 AND u.id <> :guest
           ORDER BY u.lastname, u.firstname, u.id",
            $sql->params + ['email' => $query, 'username' => core_text::strtolower($query), 'guest' => (int)$CFG->siteguest],
            0,
            self::MAX_RESULTS
        );
    }

    /**
     * One person.
     *
     * @param stdClass $user User with name and identity fields.
     * @param context_course $context Course context.
     * @param string[] $identityfields Identity fields the caller may see here.
     * @return array
     */
    private function user(stdClass $user, context_course $context, array $identityfields): array {
        $roles = [];
        foreach (get_user_roles($context, $user->id, false) as $assignment) {
            $roles[$assignment->roleid] = preview_labels::role((int)$assignment->roleid, $context)['name'];
        }
        $identity = [];
        foreach ($identityfields as $field) {
            $identity[$field] = untrusted_content::text((string)$user->$field);
        }
        return [
            'userid' => (int)$user->id,
            'fullname' => fullname($user, has_capability('moodle/site:viewfullnames', $context)),
            'identity' => (object)$identity,
            'enrolled' => is_enrolled($context, $user->id),
            'enrolment_active' => is_enrolled($context, $user->id, '', true),
            'roles' => array_values($roles),
        ];
    }
}
