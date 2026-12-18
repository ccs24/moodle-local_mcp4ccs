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
 * Assignment grading helpers shared by the grading tools.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\local;

use assign;
use cm_info;
use context_module;
use gradingform_controller;
use grading_manager;
use local_mcp\exception\api_exception;
use moodle_url;
use stdClass;

/**
 * Loads assignments for grading and answers the questions the grading page answers: which method grades the
 * assignment, which participants the grader may see, which submissions need grading.
 */
final class assign_grading {
    /** @var string Grading area of assignment submissions. */
    public const AREA = 'submissions';

    /**
     * Assignment of an activity the user can see.
     *
     * @param int $cmid Course module id.
     * @param int $userid Grader.
     * @return array{0: assign, 1: cm_info}
     * @throws api_exception
     */
    public static function load(int $cmid, int $userid): array {
        global $CFG;
        require_once($CFG->dirroot . '/mod/assign/locallib.php');
        [$course, $cm] = get_course_and_cm_from_cmid($cmid, 'assign');
        $cm = get_fast_modinfo($course, $userid)->get_cm($cm->id);
        if (!$cm->uservisible) {
            throw new api_exception('permission_denied', 403);
        }
        return [new assign(context_module::instance($cm->id), $cm, $course), $cm];
    }

    /**
     * Grading manager of the submissions area.
     *
     * @param assign $assign Assignment.
     * @return grading_manager
     */
    public static function manager(assign $assign): grading_manager {
        global $CFG;
        require_once($CFG->dirroot . '/grade/grading/lib.php');
        return get_grading_manager($assign->get_context(), 'mod_assign', self::AREA);
    }

    /**
     * Grading method in use: simple, or the advanced method whose form is ready.
     *
     * @param assign $assign Assignment.
     * @return string
     */
    public static function method(assign $assign): string {
        $manager = self::manager($assign);
        $method = $manager->get_active_method();
        return $method && $manager->get_controller($method)->is_form_available() ? $method : 'simple';
    }

    /**
     * Ready rubric of the assignment.
     *
     * @param assign $assign Assignment.
     * @return \gradingform_rubric_controller
     * @throws api_exception
     */
    public static function rubric(assign $assign): gradingform_controller {
        if (self::method($assign) !== 'rubric') {
            throw new api_exception('rubric_not_active', 409, '', [], 'This assignment is not graded with a ready rubric. '
                . 'Create one with mcp4ccs_rubric_create.');
        }
        return self::manager($assign)->get_controller('rubric');
    }

    /**
     * Groups whose members the grader may see, or null for everybody.
     *
     * The grading page shows one selected group; without a session the grader sees all groups allowed to them.
     *
     * @param assign $assign Assignment.
     * @param int $userid Grader.
     * @return int[]|null
     */
    public static function allowed_groups(assign $assign, int $userid): ?array {
        $cm = $assign->get_course_module();
        if (
            groups_get_activity_groupmode($cm) != SEPARATEGROUPS
                || has_capability('moodle/site:accessallgroups', $assign->get_context(), $userid)
        ) {
            return null;
        }
        return array_map('intval', array_keys(groups_get_activity_allowed_groups($cm, $userid)));
    }

    /**
     * Names of the groups the grader may see in this assignment, by id: the grader's own groups in separate groups
     * mode without moodle/site:accessallgroups, otherwise all groups of the course (of the activity's grouping).
     *
     * @param assign $assign Assignment.
     * @param int $userid Grader.
     * @return array<int, string>
     */
    public static function visible_groups(assign $assign, int $userid): array {
        $cm = $assign->get_course_module();
        $allowed = self::allowed_groups($assign, $userid);
        $groups = groups_get_all_groups($assign->get_course()->id, 0, (int)$cm->groupingid, 'g.id, g.name');
        $names = [];
        foreach ($groups as $group) {
            if ($allowed === null || in_array((int)$group->id, $allowed, true)) {
                $names[(int)$group->id] = format_string(
                    $group->name,
                    true,
                    ['context' => $assign->get_context(), 'escape' => false]
                );
            }
        }
        return $names;
    }

    /**
     * Whether the grader may grade this participant: a participant of the assignment, in an allowed group.
     *
     * @param assign $assign Assignment.
     * @param int $userid Participant.
     * @param int $graderid Grader.
     * @return bool
     */
    public static function can_grade_participant(assign $assign, int $userid, int $graderid): bool {
        if (!$assign->get_participant($userid)) {
            return false;
        }
        $groups = self::allowed_groups($assign, $graderid);
        if ($groups === null) {
            return true;
        }
        foreach ($groups as $groupid) {
            if (groups_is_member($groupid, $userid)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Refuse assignments whose grading these tools do not support.
     *
     * @param assign $assign Assignment.
     * @return void
     * @throws api_exception
     */
    public static function require_supported(assign $assign): void {
        $instance = $assign->get_instance();
        if ($instance->teamsubmission) {
            throw new api_exception('unsupported_assignment', 409, '', [], 'Group submissions are not supported. '
                . 'Grade this assignment in Moodle.');
        }
        if ($assign->is_blind_marking()) {
            throw new api_exception('unsupported_assignment', 409, '', [], 'Anonymous submissions are not supported. '
                . 'Grade this assignment in Moodle.');
        }
        if ($assign->is_using_multiple_marking()) {
            throw new api_exception('unsupported_assignment', 409, '', [], 'Grading by several markers is not supported. '
                . 'Grade this assignment in Moodle.');
        }
    }

    /**
     * Submissions that need grading, by the rule of assign::count_submissions_need_grading_with_groups(): submitted,
     * latest attempt, active enrolment, and not graded since the last change. Oldest first.
     *
     * @param assign $assign Assignment.
     * @param int[]|null $groups Allowed groups, null for everybody.
     * @param int $limit Most rows.
     * @return array{rows: stdClass[], total: int}
     */
    public static function need_grading(assign $assign, ?array $groups, int $limit): array {
        global $DB;
        if ($groups === []) {
            return ['rows' => [], 'total' => 0];
        }
        $total = $assign->count_submissions_need_grading_with_groups($groups ?? []);
        if (!$total) {
            return ['rows' => [], 'total' => 0];
        }
        [$esql, $params] = get_enrolled_sql($assign->get_context(), '', $groups ?? [], true);
        $params += ['assignid' => $assign->get_instance()->id, 'submitted' => ASSIGN_SUBMISSION_STATUS_SUBMITTED];
        $scale = $assign->get_instance()->grade < 0 ? ' OR g.grade = ' . ASSIGN_GRADE_NOT_SET : '';
        $rows = $DB->get_records_sql(
            "SELECT s.userid, s.timemodified, f.workflowstate
               FROM {assign_submission} s
          LEFT JOIN {assign_grades} g
                    ON g.assignment = s.assignment AND g.userid = s.userid AND g.attemptnumber = s.attemptnumber
               JOIN ($esql) e ON e.id = s.userid
          LEFT JOIN {assign_user_flags} f ON f.assignment = s.assignment AND f.userid = s.userid
              WHERE s.assignment = :assignid AND s.status = :submitted AND s.latest = 1 AND s.timemodified IS NOT NULL
                    AND (s.timemodified >= g.timemodified OR g.timemodified IS NULL OR g.grade IS NULL $scale)
           ORDER BY s.timemodified ASC, s.userid ASC",
            $params,
            0,
            $limit
        );
        return ['rows' => array_values($rows), 'total' => $total];
    }

    /**
     * URL of the advanced grading management page.
     *
     * @param assign $assign Assignment.
     * @return string
     */
    public static function manage_url(assign $assign): string {
        global $DB;
        $areaid = $DB->get_field('grading_areas', 'id', ['contextid' => $assign->get_context()->id,
            'component' => 'mod_assign', 'areaname' => self::AREA]);
        return (new moodle_url('/grade/grading/manage.php', ['areaid' => $areaid]))->out(false);
    }

    /**
     * How Moodle turns rubric points into the assignment grade.
     *
     * Same formula as gradingform_rubric_instance::get_grade(), for previews before an instance exists.
     *
     * @param assign $assign Assignment.
     * @param float $points Points of the filling.
     * @param float $minpoints Lowest possible points.
     * @param float $maxpoints Highest possible points.
     * @param bool $lockzeropoints Rubric option lockzeropoints.
     * @return float|null Grade, null when the rubric cannot give one.
     */
    public static function rubric_grade(
        assign $assign,
        float $points,
        float $minpoints,
        float $maxpoints,
        bool $lockzeropoints
    ): ?float {
        $range = array_keys(make_grades_menu($assign->get_instance()->grade));
        if ($maxpoints <= $minpoints || !$range) {
            return null;
        }
        sort($range);
        [$mingrade, $maxgrade] = [(float)reset($range), (float)end($range)];
        $decimals = $assign->get_instance()->grade > 0;
        if ($lockzeropoints) {
            $grade = max($mingrade, $points / $maxpoints * $maxgrade);
            return $decimals ? $grade : round($grade);
        }
        $offset = ($points - $minpoints) / ($maxpoints - $minpoints) * ($maxgrade - $mingrade);
        return ($decimals ? $offset : round($offset)) + $mingrade;
    }

    /**
     * Grade as text: points with two decimals, or the scale item.
     *
     * @param assign $assign Assignment.
     * @param float|null $grade Grade, null or negative for none.
     * @return string|null
     */
    public static function format_grade(assign $assign, ?float $grade): ?string {
        if ($grade === null || $grade < 0) {
            return null;
        }
        if ($assign->get_instance()->grade >= 0) {
            return format_float($grade, 2);
        }
        $text = html_entity_decode(strip_tags($assign->display_grade($grade, false)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(str_replace("\u{00A0}", ' ', $text));
    }
}
