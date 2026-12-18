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
 * Tool mcp4ccs_course_completion_set.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\mcp\tool;

use cm_info;
use completion_aggregation;
use completion_criteria_activity;
use completion_info;
use context;
use local_mcp4ccs\local\course_ref;
use local_mcp4ccs\local\preview_labels;
use local_mcp\exception\api_exception;
use local_mcp\security\authenticated_identity;
use stdClass;

/**
 * Sets the activities a participant must complete to complete the course, as the course completion page does.
 */
final class course_completion_set extends write_tool {
    /**
     * Aggregation methods by name. A method, not a class constant: completionlib.php is not loaded in every request,
     * and PHP evaluates class constants when the class is first instantiated.
     *
     * @return array<string, int>
     */
    private static function aggregations(): array {
        global $CFG;
        require_once($CFG->libdir . '/completionlib.php');
        return ['all' => COMPLETION_AGGREGATION_ALL, 'any' => COMPLETION_AGGREGATION_ANY];
    }

    /**
     * Tool name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'mcp4ccs_course_completion_set';
    }

    /**
     * Tool title.
     *
     * @return string
     */
    public function get_title(): string {
        return 'Course: set activities required for course completion';
    }

    /**
     * Tool description for the model.
     *
     * @return string
     */
    public function get_description(): string {
        return 'Use to set which activities (cmids) a participant must complete to complete the course, and whether all '
            . 'or any of them are needed. Replaces the current activity conditions; other conditions (date, grade, '
            . 'role, ...) stay. Course completion tracking and completion tracking of each activity must be on: turn '
            . 'them on first with set_course_completion_config and set_activity_completion. Refused once anybody has '
            . 'course completion data; that can only be unlocked in Moodle. ' . course_ref::HINT;
    }

    /**
     * Input schema.
     *
     * @return array
     */
    public function get_input_schema(): array {
        return $this->object_schema(course_ref::properties() + [
            'activities' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 200,
                'items' => ['type' => 'integer', 'minimum' => 1], 'description' => 'cmids of the required activities.'],
            'aggregation' => ['type' => 'string', 'enum' => ['all', 'any'], 'description' => 'Default all.'],
        ], ['activities']);
    }

    /**
     * Capability checked by local_mcp in the course context.
     *
     * @return string
     */
    public function get_required_capability(): string {
        return 'moodle/course:update';
    }

    /**
     * Replaces the activity conditions.
     *
     * @return bool
     */
    public function is_destructive(): bool {
        return true;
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
     * Conditions before and after.
     *
     * @param array $arguments Arguments.
     * @param authenticated_identity $identity Caller.
     * @return array
     */
    protected function describe(array $arguments, authenticated_identity $identity): array {
        [$course, $completion, $cms] = $this->target($arguments);
        return [
            'action' => 'set_course_completion_activities',
            'course' => preview_labels::course($course),
            'before' => $this->state($course, $completion),
            'after' => [
                'activities' => array_map(fn(cm_info $cm) => preview_labels::activity($cm), $cms),
                'aggregation' => $arguments['aggregation'] ?? 'all',
            ],
            'other_conditions_unchanged' => $this->other_conditions($completion),
        ];
    }

    /**
     * Save the conditions.
     *
     * @param array $arguments Arguments.
     * @param authenticated_identity $identity Caller.
     * @return array
     */
    public function execute(array $arguments, authenticated_identity $identity): array {
        [$course, $completion, $cms] = $this->target($arguments);
        // As course/completion.php, but only for activity criteria: the other types keep their rows.
        foreach ($completion->get_criteria(COMPLETION_CRITERIA_TYPE_ACTIVITY) as $criterion) {
            $criterion->delete();
        }
        $data = (object)['id' => (int)$course->id, 'criteria_activity' => []];
        foreach ($cms as $cm) {
            $data->criteria_activity[(int)$cm->id] = 1;
        }
        (new completion_criteria_activity())->update_config($data);
        $aggregation = new completion_aggregation(['course' => (int)$course->id,
            'criteriatype' => COMPLETION_CRITERIA_TYPE_ACTIVITY]);
        $aggregation->setMethod(self::aggregations()[$arguments['aggregation'] ?? 'all']);
        $aggregation->save();
        \core\event\course_completion_updated::create(['courseid' => $course->id,
            'context' => \context_course::instance($course->id)])->trigger();
        return ['course' => preview_labels::course($course)] + $this->state($course, new completion_info($course));
    }

    /**
     * Course, completion and the activities, all checked.
     *
     * @param array $arguments Arguments.
     * @return array{0: stdClass, 1: completion_info, 2: cm_info[]}
     * @throws api_exception
     */
    private function target(array $arguments): array {
        global $CFG;
        require_once($CFG->libdir . '/completionlib.php');
        require_once($CFG->dirroot . '/completion/criteria/completion_criteria_activity.php');
        $course = course_ref::course($arguments);
        $completion = new completion_info($course);
        if (!$completion->is_enabled()) {
            throw new api_exception('completion_disabled', 409, '', [], 'Completion tracking is off in this course. Turn it '
                . 'on with set_course_completion_config first.');
        }
        if ($completion->is_course_locked()) {
            throw new api_exception('completion_locked', 409, '', [], 'Course completion conditions are locked because '
                . 'participants already have completion data. Unlocking deletes that data and is done in Moodle in the '
                . 'browser: Course > Course completion > Unlock criteria.');
        }
        $modinfo = get_fast_modinfo($course);
        $cms = [];
        $untracked = [];
        foreach (array_values(array_unique(array_map('intval', $arguments['activities']))) as $i => $cmid) {
            $cm = $modinfo->get_cms()[$cmid] ?? null;
            if (!$cm || $cm->deletioninprogress) {
                throw self::invalid("activities/$i", "Activity $cmid is not in this course.");
            }
            if ($cm->completion == COMPLETION_TRACKING_NONE) {
                $untracked[] = '"' . $cm->get_formatted_name() . "\" ($cmid)";
            }
            $cms[] = $cm;
        }
        if ($untracked) {
            throw self::invalid('activities', 'Completion tracking is off in: ' . implode(', ', $untracked)
                . '. Turn it on with set_activity_completion first.');
        }
        return [$course, $completion, $cms];
    }

    /**
     * Current activity conditions.
     *
     * @param stdClass $course Course.
     * @param completion_info $completion Completion.
     * @return array
     */
    private function state(stdClass $course, completion_info $completion): array {
        $modinfo = get_fast_modinfo($course);
        $activities = [];
        foreach ($completion->get_criteria(COMPLETION_CRITERIA_TYPE_ACTIVITY) as $criterion) {
            $cm = $modinfo->get_cms()[(int)$criterion->moduleinstance] ?? null;
            $activities[] = $cm ? preview_labels::activity($cm) : ['cmid' => (int)$criterion->moduleinstance, 'name' => null];
        }
        $method = (int)$completion->get_aggregation_method(COMPLETION_CRITERIA_TYPE_ACTIVITY);
        return ['activities' => $activities, 'aggregation' => array_search($method, self::aggregations(), true) ?: 'all'];
    }

    /**
     * Conditions of other types, which the tool keeps.
     *
     * @param completion_info $completion Completion.
     * @return string[]
     */
    private function other_conditions(completion_info $completion): array {
        $titles = [];
        foreach ($completion->get_criteria() as $criterion) {
            if ((int)$criterion->criteriatype !== COMPLETION_CRITERIA_TYPE_ACTIVITY) {
                $titles[] = trim(strip_tags($criterion->get_title() . ': ' . $criterion->get_title_detailed()));
            }
        }
        return $titles;
    }

    /**
     * Error for an invalid argument.
     *
     * @param string $path Argument.
     * @param string $message Message for the user.
     * @return api_exception
     */
    private static function invalid(string $path, string $message): api_exception {
        return new api_exception('invalid_params', 400, $message, ['path' => $path, 'reason' => $message], $message);
    }
}
