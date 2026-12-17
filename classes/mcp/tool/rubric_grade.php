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
 * Tool mcp4ccs_rubric_grade.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\mcp\tool;

use assign;
use context;
use context_module;
use local_mcp\exception\api_exception;
use local_mcp\security\authenticated_identity;
use local_mcp4ccs\local\assign_grading;
use local_mcp4ccs\local\preview_labels;
use stdClass;

/**
 * Grades a submission with the rubric through assign::save_grade(), the path of the grading form in Moodle.
 */
final class rubric_grade extends write_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'mcp4ccs_rubric_grade';
    }

    /**
     * Tool title.
     *
     * @return string
     */
    public function get_title(): string {
        return 'Assignment: grade with rubric';
    }

    /**
     * Tool description for the model.
     *
     * @return string
     */
    public function get_description(): string {
        return 'Use to grade a submission in an assignment graded with a rubric. Choose one level for every criterion: '
            . 'criterion is its id or number (1, 2, ...), level is its id or its points. feedback is the overall comment. '
            . 'expected_timemodified is the submission time from mcp4ccs_grading_queue; if the submission has changed '
            . 'since, nothing is saved. Replaces an existing grade: the preview shows it. With marking workflow, '
            . 'workflowstate optionally sets the state; the grade reaches the gradebook when the state is released.';
    }

    /**
     * Input schema.
     *
     * @return array
     */
    public function get_input_schema(): array {
        return $this->object_schema([
            'cmid' => ['type' => 'integer', 'minimum' => 1],
            'userid' => ['type' => 'integer', 'minimum' => 1],
            'criteria' => ['type' => 'array', 'minItems' => 1, 'items' => $this->object_schema([
                'criterion' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Criterion id or number.'],
                'level' => ['type' => 'number', 'minimum' => 0, 'description' => 'Level id or points of the level.'],
                'remark' => ['type' => 'string'],
            ], ['criterion', 'level'])],
            'feedback' => ['type' => 'string', 'description' => 'Overall feedback comment. Omit to keep the current one.'],
            'expected_timemodified' => ['type' => 'integer', 'minimum' => 0,
                'description' => 'Submission time from the queue; 0 when there is no submission.'],
            'workflowstate' => ['type' => 'string', 'enum' => ['notmarked', 'inmarking', 'readyforreview', 'inreview',
                'readyforrelease', 'released'], 'description' => 'Only with marking workflow. Omit to keep the state.'],
        ], ['cmid', 'userid', 'criteria', 'expected_timemodified']);
    }

    /**
     * Capability checked by local_mcp in the module context.
     *
     * @return string
     */
    public function get_required_capability(): string {
        return 'mod/assign:grade';
    }

    /**
     * A grade may replace an existing one. local_mcp asks this before it knows the participant, so the tool always
     * says yes; the preview tells whether a grade is replaced.
     *
     * @return bool
     */
    public function is_destructive(): bool {
        return true;
    }

    /**
     * Module context.
     *
     * @param array $arguments Arguments.
     * @return context
     */
    public function resolve_context(array $arguments): context {
        return context_module::instance((int)$arguments['cmid'], MUST_EXIST);
    }

    /**
     * Chosen levels, resulting grade and what is replaced.
     *
     * @param array $arguments Arguments.
     * @param authenticated_identity $identity Caller.
     * @return array
     */
    protected function describe(array $arguments, authenticated_identity $identity): array {
        $plan = $this->plan($arguments, (int)$identity->userid);
        $assign = $plan->assign;
        $current = $assign->get_user_grade($plan->userid, false);
        $currentgrade = $current && $current->grade !== null ? (float)$current->grade : null;
        $flags = $assign->get_user_flags($plan->userid, false);
        $state = $flags->workflowstate ?? null;
        return [
            'action' => 'grade_with_rubric',
            'course' => preview_labels::course($assign->get_course()),
            'assignment' => preview_labels::activity($plan->cm),
            'participant' => preview_labels::user($plan->userid, $assign->get_context()),
            'submission_timemodified' => $plan->timemodified ? userdate($plan->timemodified) : null,
            'criteria' => $plan->summary,
            'points' => $plan->points,
            'max_points' => $plan->maxpoints,
            'grade' => assign_grading::format_grade($assign, $plan->grade),
            'replaces_grade' => assign_grading::format_grade($assign, $currentgrade),
            'feedback' => $plan->feedback,
            'workflow' => $assign->get_instance()->markingworkflow
                ? ['before' => $state ?: 'notmarked', 'after' => $plan->workflowstate ?? ($state ?: 'notmarked')] : null,
        ];
    }

    /**
     * Save the grade as the grading form does.
     *
     * @param array $arguments Arguments.
     * @param authenticated_identity $identity Caller.
     * @return array
     */
    public function execute(array $arguments, authenticated_identity $identity): array {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        $plan = $this->plan($arguments, (int)$identity->userid);
        $assign = $plan->assign;
        $data = (object)[
            'attemptnumber' => -1,
            'addattempt' => 0,
            'applytoall' => 0,
            'sendstudentnotifications' => (bool)$assign->get_instance()->sendstudentnotifications,
            'advancedgrading' => ['criteria' => $plan->filling],
        ];
        $comments = $assign->get_feedback_plugin_by_type('comments');
        if ($comments && $comments->is_enabled() && $comments->is_visible()) {
            $data->assignfeedbackcomments_editor = $plan->feedback === null
                ? self::current_feedback($assign, $plan->userid)
                : ['text' => $plan->feedbackhtml, 'format' => FORMAT_HTML, 'itemid' => 0];
        }
        if ($plan->workflowstate !== null) {
            $data->workflowstate = $plan->workflowstate;
        }
        $assign->save_grade($plan->userid, $data);

        $grade = $assign->get_user_grade($plan->userid, false);
        $flags = $assign->get_user_flags($plan->userid, false);
        $gradebook = grade_get_grades($assign->get_course()->id, 'mod', 'assign', $assign->get_instance()->id, $plan->userid);
        $book = $gradebook->items[0]->grades[$plan->userid] ?? null;
        return [
            'cmid' => (int)$plan->cm->id,
            'userid' => $plan->userid,
            'grade' => assign_grading::format_grade($assign, $grade ? (float)$grade->grade : null),
            'gradebook_grade' => $book && $book->grade !== null ? $book->str_grade : null,
            'workflowstate' => $assign->get_instance()->markingworkflow ? (($flags->workflowstate ?? '') ?: 'notmarked')
                : null,
        ];
    }

    /**
     * Validated grading plan, built the same way for the preview and the write.
     *
     * @param array $arguments Arguments.
     * @param int $graderid Grader.
     * @return stdClass
     * @throws api_exception
     */
    private function plan(array $arguments, int $graderid): stdClass {
        [$assign, $cm] = assign_grading::load((int)$arguments['cmid'], $graderid);
        assign_grading::require_supported($assign);
        $userid = (int)$arguments['userid'];
        if (!assign_grading::can_grade_participant($assign, $userid, $graderid)) {
            throw new api_exception('permission_denied', 403, '', [], 'This person is not a participant of the assignment '
                . 'that you may grade.');
        }
        $controller = assign_grading::rubric($assign);
        if ($assign->grading_disabled($userid) || $assign->grading_locked($userid)) {
            throw new api_exception('grade_locked', 409, '', [], 'The grade is locked in the gradebook or by the marking '
                . 'workflow state (ready for release or released). Change it in Moodle first.');
        }
        $submission = $assign->get_user_submission($userid, false);
        $timemodified = $submission ? (int)$submission->timemodified : 0;
        if ($timemodified !== (int)$arguments['expected_timemodified']) {
            throw new api_exception(
                'submission_changed',
                409,
                '',
                ['timemodified' => $timemodified],
                'The submission has changed since it was read. Read it again before grading.'
            );
        }

        $definition = $controller->get_definition();
        $options = $controller->get_options();
        $criteria = array_values($definition->rubric_criteria);
        $filling = [];
        $summary = [];
        $points = 0.0;
        $choices = array_values($arguments['criteria']);
        $byid = self::by_id($criteria, array_map(fn($c) => (int)$c['criterion'], $choices));
        foreach ($choices as $i => $choice) {
            $criterion = self::pick($criteria, (int)$choice['criterion'], $byid, "criteria/$i/criterion");
            $id = (int)$criterion['id'];
            if (isset($filling[$id])) {
                throw self::invalid("criteria/$i/criterion", 'The criterion "' . $criterion['description'] . '" is graded twice.');
            }
            $level = self::level($criterion, $choice['level'], "criteria/$i/level");
            $remark = trim(clean_param($choice['remark'] ?? '', PARAM_TEXT));
            if ($remark !== '' && empty($options['enableremarks'])) {
                throw self::invalid("criteria/$i/remark", 'This rubric does not allow remarks.');
            }
            $filling[$id] = ['levelid' => (int)$level['id'], 'remark' => $remark];
            $points += (float)$level['score'];
            $summary[] = ['criterion' => $criterion['description'], 'criterion_id' => $id, 'level' => $level['definition'],
                'level_id' => (int)$level['id'], 'points' => (float)$level['score'], 'remark' => $remark];
        }
        foreach ($criteria as $criterion) {
            if (!isset($filling[(int)$criterion['id']])) {
                throw self::invalid('criteria', 'The criterion "' . $criterion['description'] . '" has no level. Grade every '
                    . 'criterion once.');
            }
        }
        $scores = $controller->get_min_max_score();

        $workflowstate = $arguments['workflowstate'] ?? null;
        if ($workflowstate !== null) {
            if (!$assign->get_instance()->markingworkflow) {
                throw self::invalid('workflowstate', 'The assignment does not use marking workflow.');
            }
            if (!array_key_exists($workflowstate, $assign->get_marking_workflow_states_for_current_user())) {
                throw new api_exception('permission_denied', 403, '', [], "You may not set the workflow state $workflowstate.");
            }
        }
        $feedback = isset($arguments['feedback']) ? trim($arguments['feedback']) : null;
        $comments = $assign->get_feedback_plugin_by_type('comments');
        if ($feedback !== null && !($comments && $comments->is_enabled() && $comments->is_visible())) {
            throw self::invalid('feedback', 'Feedback comments are disabled in this assignment. Omit feedback or enable '
                . 'them in the assignment settings.');
        }
        return (object)[
            'assign' => $assign,
            'cm' => $cm,
            'userid' => $userid,
            'timemodified' => $timemodified,
            'filling' => $filling,
            'summary' => $summary,
            'points' => $points,
            'maxpoints' => (float)$scores['maxscore'],
            'grade' => assign_grading::rubric_grade(
                $assign,
                $points,
                (float)$scores['minscore'],
                (float)$scores['maxscore'],
                (bool)$options['lockzeropoints']
            ),
            'feedback' => $feedback,
            'feedbackhtml' => $feedback === null ? null : self::html($feedback),
            'workflowstate' => $workflowstate,
        ];
    }

    /**
     * Whether the call names criteria by id: when every value is an id and some value is not a valid number.
     * When the values are valid both ways and mean different criteria, the call is refused.
     *
     * @param array $criteria Criteria in rubric order.
     * @param int[] $values Values of the call.
     * @return bool
     * @throws api_exception
     */
    private static function by_id(array $criteria, array $values): bool {
        $ids = array_map(fn($c) => (int)$c['id'], $criteria);
        $allids = !array_diff($values, $ids);
        $allnumbers = !array_filter($values, fn($v) => $v < 1 || $v > count($criteria));
        if ($allids && $allnumbers && array_filter($values, fn($v) => $ids[$v - 1] !== $v)) {
            throw self::invalid('criteria', 'Criterion values are both ids and numbers of different criteria. Use the '
                . 'numbers 1 to ' . count($criteria) . ' in rubric order. ' . self::criteria_list($criteria));
        }
        return $allids && !$allnumbers;
    }

    /**
     * Criterion by id or by number.
     *
     * @param array $criteria Criteria in rubric order.
     * @param int $value Id or number.
     * @param bool $byid Values are ids.
     * @param string $path Argument path.
     * @return array
     * @throws api_exception
     */
    private static function pick(array $criteria, int $value, bool $byid, string $path): array {
        $found = $byid ? (array_values(array_filter($criteria, fn($c) => (int)$c['id'] === $value))[0] ?? null)
            : ($criteria[$value - 1] ?? null);
        if (!$found) {
            throw self::invalid($path, "The rubric has no criterion $value. " . self::criteria_list($criteria));
        }
        return $found;
    }

    /**
     * Criteria for messages.
     *
     * @param array $criteria Criteria in rubric order.
     * @return string
     */
    private static function criteria_list(array $criteria): string {
        $items = [];
        foreach ($criteria as $i => $criterion) {
            $items[] = ($i + 1) . '. "' . $criterion['description'] . '" (id ' . $criterion['id'] . ')';
        }
        return 'Criteria: ' . implode(', ', $items) . '.';
    }

    /**
     * Level of a criterion by id or by points. A value that is both an id and another level's points is refused.
     *
     * @param array $criterion Criterion.
     * @param float|int $value Id or points.
     * @param string $path Argument path.
     * @return array
     * @throws api_exception
     */
    private static function level(array $criterion, $value, string $path): array {
        $byid = $byscore = null;
        foreach ($criterion['levels'] as $id => $level) {
            if ((float)$id === (float)$value) {
                $byid = $level + ['id' => $id];
            }
            if ((float)$level['score'] === (float)$value) {
                $byscore = $level + ['id' => $id];
            }
        }
        if ($byid && $byscore && $byid['id'] !== $byscore['id']) {
            throw self::invalid($path, "The level $value of \"{$criterion['description']}\" is ambiguous: it is the id of "
                . 'one level and the points of another. Use the id. ' . self::levels_list($criterion));
        }
        $found = $byid ?? $byscore;
        if (!$found) {
            throw self::invalid($path, "\"{$criterion['description']}\" has no level $value. " . self::levels_list($criterion));
        }
        return $found;
    }

    /**
     * Levels of a criterion for messages.
     *
     * @param array $criterion Criterion.
     * @return string
     */
    private static function levels_list(array $criterion): string {
        $items = [];
        foreach ($criterion['levels'] as $id => $level) {
            $items[] = (float)$level['score'] . ' points (id ' . $id . ')';
        }
        return 'Levels: ' . implode(', ', $items) . '.';
    }

    /**
     * Current feedback comment, so that the comment is kept when the call does not change it.
     *
     * @param assign $assign Assignment.
     * @param int $userid Participant.
     * @return array Editor value without itemid: unchanged text is not saved again.
     */
    private static function current_feedback(assign $assign, int $userid): array {
        global $DB;
        $grade = $assign->get_user_grade($userid, false);
        $comment = $grade ? $DB->get_record('assignfeedback_comments', ['grade' => $grade->id]) : null;
        return ['text' => $comment ? $comment->commenttext : '', 'format' => $comment ? $comment->commentformat : FORMAT_HTML];
    }

    /**
     * Feedback as HTML. Text without tags keeps its line breaks.
     *
     * @param string $text Feedback.
     * @return string
     */
    private static function html(string $text): string {
        return preg_match('~</?[a-z][^>]*>~i', $text) ? clean_text($text, FORMAT_HTML) : nl2br(s($text));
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
