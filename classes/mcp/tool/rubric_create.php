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
 * Tool mcp4ccs_rubric_create.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\mcp\tool;

use assign;
use context;
use context_module;
use gradingform_controller;
use gradingform_rubric_controller;
use local_mcp\exception\api_exception;
use local_mcp\security\authenticated_identity;
use local_mcp4ccs\local\assign_grading;
use local_mcp4ccs\local\preview_labels;
use stdClass;

/**
 * Creates the rubric of an assignment and makes it the grading method, the way the rubric editor does.
 */
final class rubric_create extends write_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'mcp4ccs_rubric_create';
    }

    /**
     * Tool title.
     *
     * @return string
     */
    public function get_title(): string {
        return 'Assignment: create rubric';
    }

    /**
     * Tool description for the model.
     *
     * @return string
     */
    public function get_description(): string {
        return 'Use to create the grading rubric of an assignment (cmid): criteria with levels and points. The rubric '
            . 'becomes the grading method of the assignment. Never replaces an existing rubric or marking guide. '
            . 'Moodle scales the rubric points to the maximum grade of the assignment; the preview shows how. '
            . 'Then grade with mcp4ccs_rubric_grade.';
    }

    /**
     * Input schema.
     *
     * @return array
     */
    public function get_input_schema(): array {
        $options = [];
        foreach (array_keys(self::default_options()) as $option) {
            $options[$option] = ['type' => 'boolean'];
        }
        return $this->object_schema([
            'cmid' => ['type' => 'integer', 'minimum' => 1],
            'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
            'description' => ['type' => 'string', 'description' => 'Optional description of the rubric.'],
            'criteria' => ['type' => 'array', 'minItems' => 1, 'items' => $this->object_schema([
                'description' => ['type' => 'string', 'minLength' => 1],
                'levels' => ['type' => 'array', 'minItems' => 2, 'items' => $this->object_schema([
                    'definition' => ['type' => 'string', 'minLength' => 1],
                    'score' => ['type' => 'number', 'minimum' => 0],
                ], ['definition', 'score'])],
            ], ['description', 'levels'])],
            'options' => $this->object_schema($options) + ['description' => 'Rubric options, default as in the Moodle '
                . 'rubric editor (all true). lockzeropoints: a rubric with 0 points gives grade 0.'],
        ], ['cmid', 'name', 'criteria']);
    }

    /**
     * Capability checked by local_mcp in the module context.
     *
     * @return string
     */
    public function get_required_capability(): string {
        return 'moodle/grade:managegradingforms';
    }

    /**
     * Only a new rubric is created.
     *
     * @return bool
     */
    public function is_destructive(): bool {
        return false;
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
     * Rubric table and how it maps to the grade.
     *
     * @param array $arguments Arguments.
     * @param authenticated_identity $identity Caller.
     * @return array
     */
    protected function describe(array $arguments, authenticated_identity $identity): array {
        [$assign, $cm] = $this->target($arguments, (int)$identity->userid);
        $definition = $this->definition($arguments);
        [$min, $max] = self::points_range($definition->rubric['criteria']);
        $criteria = [];
        foreach (array_values($definition->rubric['criteria']) as $criterion) {
            $criteria[] = ['description' => $criterion['description'], 'levels' => array_values(array_map(
                fn($level) => ['definition' => $level['definition'], 'score' => (float)$level['score']],
                $criterion['levels']
            ))];
        }
        return [
            'action' => 'create_rubric',
            'course' => preview_labels::course($assign->get_course()),
            'assignment' => preview_labels::activity($cm),
            'assignment_max_grade' => assign_grading::format_grade($assign, (float)$assign->get_instance()->grade),
            'rubric' => ['name' => $definition->name, 'criteria' => $criteria, 'options' => $definition->rubric['options']],
            'min_points' => $min,
            'max_points' => $max,
            'grade_conversion' => $this->conversion($assign, $definition->rubric['options'], $min, $max),
        ];
    }

    /**
     * Save the rubric and make it the grading method.
     *
     * @param array $arguments Arguments.
     * @param authenticated_identity $identity Caller.
     * @return array
     */
    public function execute(array $arguments, authenticated_identity $identity): array {
        [$assign] = $this->target($arguments, (int)$identity->userid);
        $definition = $this->definition($arguments);
        $manager = assign_grading::manager($assign);
        $manager->set_active_method('rubric');
        /** @var gradingform_rubric_controller $controller */
        $controller = $manager->get_controller('rubric');
        $controller->update_definition($definition, (int)$identity->userid);
        $saved = $controller->get_definition(true);
        $scores = $controller->get_min_max_score();
        return [
            'definitionid' => (int)$saved->id,
            'criteria' => count($saved->rubric_criteria),
            'max_points' => (float)$scores['maxscore'],
            'ready' => $controller->is_form_available(),
            'manage_url' => assign_grading::manage_url($assign),
        ];
    }

    /**
     * Assignment that has no advanced grading form yet.
     *
     * @param array $arguments Arguments.
     * @param int $userid Caller.
     * @return array{0: assign, 1: \cm_info}
     * @throws api_exception
     */
    private function target(array $arguments, int $userid): array {
        [$assign, $cm] = assign_grading::load((int)$arguments['cmid'], $userid);
        if ((float)$assign->get_instance()->grade == 0) {
            throw new api_exception('grading_disabled', 409, '', [], 'The assignment has grade type None. Set a '
                . 'maximum grade before creating a rubric.');
        }
        $manager = assign_grading::manager($assign);
        foreach (array_keys($manager->get_available_methods(false)) as $method) {
            if ($manager->get_controller($method)->is_form_defined()) {
                $name = get_string('pluginname', 'gradingform_' . $method);
                throw new api_exception('grading_form_exists', 409, '', ['method' => $method], "The assignment already has "
                    . "a grading form ($name). It is not replaced; change it in Moodle: " . assign_grading::manage_url($assign));
            }
        }
        return [$assign, $cm];
    }

    /**
     * Validated definition in the format of the rubric editor.
     *
     * @param array $arguments Arguments.
     * @return stdClass
     * @throws api_exception
     */
    private function definition(array $arguments): stdClass {
        $criteria = [];
        foreach (array_values($arguments['criteria']) as $i => $criterion) {
            $number = $i + 1;
            $description = trim(clean_param($criterion['description'], PARAM_TEXT));
            if ($description === '') {
                throw self::invalid("criteria/$i/description", "Criterion $number has no description.");
            }
            $levels = [];
            $scores = [];
            foreach (array_values($criterion['levels']) as $j => $level) {
                $definition = trim(clean_param($level['definition'], PARAM_TEXT));
                $score = (float)$level['score'];
                if ($definition === '') {
                    throw self::invalid("criteria/$i/levels/$j/definition", "Level " . ($j + 1) . " of criterion $number "
                        . "has no description.");
                }
                if (in_array($score, $scores, true)) {
                    throw self::invalid("criteria/$i/levels/$j/score", "Criterion $number has two levels with $score points. "
                        . "Points must differ within a criterion.");
                }
                $scores[] = $score;
                $levels['NEWID' . $j] = ['definition' => $definition, 'score' => $score];
            }
            uasort($levels, fn($a, $b) => $a['score'] <=> $b['score']);
            $criteria['NEWID' . $i] = ['description' => $description, 'sortorder' => $number, 'levels' => $levels];
        }
        $options = self::default_options();
        foreach ((array)($arguments['options'] ?? []) as $name => $value) {
            $options[$name] = (int)(bool)$value;
        }
        $name = trim(clean_param($arguments['name'], PARAM_TEXT));
        if ($name === '') {
            throw self::invalid('name', 'The rubric has no name.');
        }
        return (object)[
            'name' => $name,
            'description_editor' => ['text' => clean_text($arguments['description'] ?? '', FORMAT_HTML), 'format' => FORMAT_HTML],
            'status' => gradingform_controller::DEFINITION_STATUS_READY,
            'rubric' => ['criteria' => $criteria, 'options' => $options],
        ];
    }

    /**
     * Options of a new rubric in the Moodle rubric editor.
     *
     * @return array<string, int>
     */
    private static function default_options(): array {
        global $CFG;
        require_once($CFG->dirroot . '/grade/grading/form/rubric/lib.php');
        return gradingform_rubric_controller::get_default_options();
    }

    /**
     * Lowest and highest points of the rubric.
     *
     * @param array $criteria Criteria of the definition.
     * @return float[]
     */
    private static function points_range(array $criteria): array {
        $min = $max = 0.0;
        foreach ($criteria as $criterion) {
            $scores = array_column($criterion['levels'], 'score');
            $min += min($scores);
            $max += max($scores);
        }
        return [$min, $max];
    }

    /**
     * How the rubric points turn into the grade, with an example.
     *
     * @param assign $assign Assignment.
     * @param array $options Rubric options.
     * @param float $min Lowest points.
     * @param float $max Highest points.
     * @return string
     */
    private function conversion(assign $assign, array $options, float $min, float $max): string {
        $top = assign_grading::format_grade($assign, assign_grading::rubric_grade(
            $assign,
            $max,
            $min,
            $max,
            (bool)$options['lockzeropoints']
        ));
        $half = assign_grading::format_grade($assign, assign_grading::rubric_grade(
            $assign,
            $max / 2,
            $min,
            $max,
            (bool)$options['lockzeropoints']
        ));
        $rule = $options['lockzeropoints']
            ? 'grade = points / max points × max grade'
            : 'the range from min to max points is spread over the whole grade range';
        return "Moodle scales the points to the assignment grade: $rule. $max points give $top, " . ($max / 2)
            . " points give $half.";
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
