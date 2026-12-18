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
 * Tool mcp4ccs_grading_queue.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\mcp\tool;

use context;
use core_user;
use local_mcp4ccs\local\assign_grading;
use local_mcp4ccs\local\content_access;
use local_mcp4ccs\local\course_ref;
use local_mcp4ccs\local\preview_labels;
use local_mcp\exception\api_exception;
use local_mcp\read\tool\base_tool;
use local_mcp\security\authenticated_identity;

/**
 * Submissions waiting for grading in all assignments of a course that the caller grades.
 */
final class grading_queue extends base_tool {
    /** @var int Assignments per response by default. */
    private const DEFAULT_LIMIT = 50;

    /** @var int Most submissions listed per assignment. */
    private const MAX_SUBMISSIONS = 100;

    /**
     * Tool name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'mcp4ccs_grading_queue';
    }

    /**
     * Tool title.
     *
     * @return string
     */
    public function get_title(): string {
        return 'Course: grading queue';
    }

    /**
     * Tool description for the model.
     *
     * @return string
     */
    public function get_description(): string {
        return 'Use to see what waits for grading in a course: every assignment the user grades, with its grading method '
            . '(simple, rubric, ...), marking workflow and the submissions that need grading (userid, name, submission '
            . 'time, workflow state, visible groups), oldest first. Respects separate groups like the grading page. Pass '
            . 'submission_timemodified as expected_timemodified to mcp4ccs_rubric_grade. Paginated by assignments. '
            . course_ref::HINT;
    }

    /**
     * Input schema.
     *
     * @return array
     */
    public function get_input_schema(): array {
        return $this->object_schema(course_ref::properties() + [
            'offset' => ['type' => 'integer', 'minimum' => 0],
            'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200,
                'description' => 'Assignments, default ' . self::DEFAULT_LIMIT . '.'],
        ]);
    }

    /**
     * The plugin read capability; assignments are then filtered by mod/assign:grade.
     *
     * @return string
     */
    public function get_required_capability(): string {
        return content_access::READ_CAPABILITY;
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
     * Build the queue.
     *
     * @param array $arguments Arguments.
     * @param authenticated_identity $identity Caller.
     * @return array
     */
    public function execute(array $arguments, authenticated_identity $identity): array {
        $userid = (int)$identity->userid;
        $course = course_ref::course($arguments);
        content_access::require_course($course, $userid);
        $assignments = [];
        foreach (get_fast_modinfo($course, $userid)->get_instances_of('assign') as $cm) {
            if ($cm->uservisible && has_capability('mod/assign:grade', $cm->context, $userid)) {
                $assignments[] = $this->assignment((int)$cm->id, $userid);
            }
        }
        usort($assignments, fn($a, $b) => [$a['oldest'] ?? PHP_INT_MAX, $a['cmid']] <=> [$b['oldest'] ?? PHP_INT_MAX, $b['cmid']]);
        $offset = (int)($arguments['offset'] ?? 0);
        $limit = (int)($arguments['limit'] ?? self::DEFAULT_LIMIT);
        $next = $offset + $limit;
        return [
            'course' => preview_labels::course($course),
            'assignments' => array_map(function ($item) {
                unset($item['oldest']);
                return $item;
            }, array_slice($assignments, $offset, $limit)),
            'total' => count($assignments),
            'need_grading_total' => array_sum(array_column($assignments, 'need_grading')),
            'offset' => $offset,
            'next_offset' => $next < count($assignments) ? $next : null,
        ];
    }

    /**
     * One assignment with its submissions that need grading.
     *
     * @param int $cmid Course module id.
     * @param int $userid Grader.
     * @return array
     */
    private function assignment(int $cmid, int $userid): array {
        [$assign, $cm] = assign_grading::load($cmid, $userid);
        $instance = $assign->get_instance();
        $item = preview_labels::activity($cm) + [
            'url' => (new \moodle_url('/mod/assign/view.php', ['id' => $cmid, 'action' => 'grading']))->out(false),
            'duedate' => $instance->duedate ? userdate($instance->duedate) : null,
            'grading_method' => assign_grading::method($assign),
            'marking_workflow' => (bool)$instance->markingworkflow,
        ];
        try {
            assign_grading::require_supported($assign);
        } catch (api_exception $unsupported) {
            return $item + ['need_grading' => null, 'submissions' => [], 'oldest' => null,
                'note' => $unsupported->get_public_message()];
        }
        $queue = assign_grading::need_grading($assign, assign_grading::allowed_groups($assign, $userid), self::MAX_SUBMISSIONS);
        $override = has_capability('moodle/site:viewfullnames', $assign->get_context(), $userid);
        $groups = $this->groups(assign_grading::visible_groups($assign, $userid), array_column($queue['rows'], 'userid'));
        $submissions = [];
        foreach ($queue['rows'] as $row) {
            $submissions[] = [
                'userid' => (int)$row->userid,
                'fullname' => fullname(core_user::get_user($row->userid), $override),
                'submission_timemodified' => (int)$row->timemodified,
                'submitted' => userdate($row->timemodified),
                'workflowstate' => $instance->markingworkflow ? ($row->workflowstate ?: 'notmarked') : null,
                'groups' => $groups[(int)$row->userid] ?? [],
            ];
        }
        return $item + [
            'need_grading' => $queue['total'],
            'submissions' => $submissions,
            'submissions_truncated' => $queue['total'] > count($submissions),
            'oldest' => $submissions ? $submissions[0]['submission_timemodified'] : null,
        ];
    }

    /**
     * Names of the visible groups of each participant.
     *
     * @param string[] $visible Visible group names by group id.
     * @param int[] $userids Participants.
     * @return array<int, string[]> Group names by user id.
     */
    private function groups(array $visible, array $userids): array {
        global $DB;
        if (!$visible || !$userids) {
            return [];
        }
        [$gsql, $params] = $DB->get_in_or_equal(array_keys($visible), SQL_PARAMS_NAMED, 'g');
        [$usql, $uparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'u');
        $result = [];
        $records = $DB->get_recordset_select(
            'groups_members',
            "groupid $gsql AND userid $usql",
            $params + $uparams,
            'groupid',
            'id, groupid, userid'
        );
        foreach ($records as $record) {
            $result[(int)$record->userid][] = $visible[(int)$record->groupid];
        }
        $records->close();
        foreach ($result as &$names) {
            sort($names);
        }
        return $result;
    }
}
