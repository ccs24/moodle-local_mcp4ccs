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
 * Tool mcp4ccs_deepengage_create.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\mcp\tool;

use cm_info;
use context;
use local_mcp4ccs\local\course_ref;
use local_mcp4ccs\local\deepengage;
use local_mcp\security\authenticated_identity;
use stdClass;

/**
 * Adds a DeepEngage activity (e-mail reminders about the next activities of its section), always hidden.
 *
 * mod_deepengage 0.1.2 holds reminders back while the activity is hidden, so nobody gets an e-mail from a setup the
 * trainer has not checked yet. The trigger is always section_available; the form no longer offers another.
 */
final class deepengage_create extends activity_create_tool {
    /** @var int Most templates in one activity. */
    private const MAX_TEMPLATES = 20;

    /**
     * Whether mod_deepengage 0.1.2 or later is installed and enabled.
     *
     * @return bool
     */
    public static function available(): bool {
        return deepengage::available();
    }

    /**
     * Tool name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'mcp4ccs_deepengage_create';
    }

    /**
     * Tool title.
     *
     * @return string
     */
    public function get_title(): string {
        return 'Create a DeepEngage activity (e-mail reminders), hidden';
    }

    /**
     * Tool description for the model.
     *
     * @return string
     */
    public function get_description(): string {
        return 'Use to add DeepEngage to a course section: e-mail reminders to each learner about the first activity of '
            . 'the section (with completion) that they have not completed. Add it at the end of building the section. '
            . 'The activity is always created hidden; reminders start only after the trainer unhides it, the first '
            . 'start_delay after that. Timers as {value, unit} with unit hours or days: start_delay (first reminder, '
            . 'default 3 days), next_activity_delay (after completing an activity, default 7 days), reminder_interval '
            . '(between reminders about the same activity, default 1 day). templates: the e-mail templates in the order '
            . 'they are sent, by id or exact subject, from mcp4ccs_deepengage_templates (at least one). stats_mode: '
            . implode(', ', deepengage::STATS_MODES) . ' (default anonymous). ' . course_ref::HINT;
    }

    /**
     * Module name.
     *
     * @return string
     */
    protected function module(): string {
        return 'deepengage';
    }

    /**
     * The section may be named.
     *
     * @return bool
     */
    protected function section_by_name(): bool {
        return true;
    }

    /**
     * Always hidden.
     *
     * @return bool|null
     */
    protected function fixed_visibility(): ?bool {
        return false;
    }

    /**
     * Schema properties of DeepEngage.
     *
     * @return array
     */
    protected function module_properties(): array {
        $timer = fn(string $text) => $this->object_schema([
            'value' => ['type' => 'integer', 'minimum' => 1],
            'unit' => ['type' => 'string', 'enum' => array_keys(deepengage::UNITS)],
        ], ['value', 'unit']) + ['description' => $text];
        return [
            'start_delay' => $timer('First reminder after the activity becomes visible. Default 3 days.'),
            'next_activity_delay' => $timer('First reminder about the next activity after completing one. Default 7 days.'),
            'reminder_interval' => $timer('Between reminders about the same activity. Default 1 day.'),
            'templates' => ['type' => 'array', 'minItems' => 1, 'maxItems' => self::MAX_TEMPLATES,
                'description' => 'E-mail templates in the order they are sent: each by id or by exact subject.',
                'items' => $this->object_schema([
                    'id' => ['type' => 'integer', 'minimum' => 1],
                    'subject' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                ])],
            'stats_mode' => ['type' => 'string', 'enum' => deepengage::STATS_MODES,
                'description' => 'What learners see about their progress compared with others. Default anonymous.'],
        ];
    }

    /**
     * Required properties.
     *
     * @return string[]
     */
    protected function module_required(): array {
        return ['templates'];
    }

    /**
     * Validate and describe the settings.
     *
     * @param array $arguments Arguments.
     * @param stdClass $course Course.
     * @param context $context Course context.
     * @return array
     */
    protected function check(array $arguments, stdClass $course, context $context): array {
        $timers = [];
        foreach (array_keys(deepengage::TIMERS) as $timer) {
            $timers[$timer] = format_time(deepengage::seconds($arguments, $timer));
        }
        $templates = deepengage::templates($arguments['templates'] ?? []);
        return [
            'timers' => $timers,
            'templates' => array_map(fn($t) => ['id' => (int)$t->id, 'subject' => trim((string)$t->subject),
                'lang' => trim((string)$t->lang) ?: null], $templates),
            'stats_mode' => $arguments['stats_mode'] ?? 'anonymous',
            'enrolled_learners' => count_enrolled_users($context, 'mod/deepengage:bereminded'),
            'note' => 'The activity will be created hidden. Reminders start only after it is unhidden (with its section '
                . 'visible and available): the first one ' . $timers['start_delay'] . ' after unhiding.',
        ];
    }

    /**
     * Fill the module data as the settings form does.
     *
     * @param stdClass $info Module data.
     * @param array $arguments Arguments.
     * @param authenticated_identity $identity Caller.
     * @return void
     */
    protected function configure(stdClass $info, array $arguments, authenticated_identity $identity): void {
        foreach (array_keys(deepengage::TIMERS) as $timer) {
            $info->$timer = deepengage::seconds($arguments, $timer);
        }
        $info->template_ids = array_map(fn($t) => (int)$t->id, deepengage::templates($arguments['templates']));
        $info->stats_mode = $arguments['stats_mode'] ?? 'anonymous';
        $info->start_trigger = 'section_available';
        $info->start_deepengage = 0;
        $info->completionallactivities = 1;
    }

    /**
     * Report that the activity is hidden.
     *
     * @param cm_info $cm New activity.
     * @param array $arguments Arguments.
     * @param authenticated_identity $identity Caller.
     * @return array
     */
    protected function after_create(cm_info $cm, array $arguments, authenticated_identity $identity): array {
        return ['visible' => (bool)$cm->visible, 'note' => 'Hidden. Check the settings, then unhide the activity '
            . '(show_activity or the course page) to start the reminders.'];
    }
}
