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
 * Base of the tools that add an activity to a course section.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\mcp\tool;

use cm_info;
use context;
use local_mcp4ccs\local\course_ref;
use local_mcp4ccs\local\preview_labels;
use local_mcp\exception\api_exception;
use local_mcp\security\authenticated_identity;
use moodle_url;
use stdClass;

/**
 * Adds an activity through prepare_new_moduleinfo_data() and add_moduleinfo(), the path of the activity form, with the
 * defaults of the form. The course is named by courseid or shortname; the section must exist.
 */
abstract class activity_create_tool extends write_tool {
    /**
     * Module name, e.g. folder.
     *
     * @return string
     */
    abstract protected function module(): string;

    /**
     * Schema properties of the module.
     *
     * @return array
     */
    abstract protected function module_properties(): array;

    /**
     * Required properties of the module.
     *
     * @return string[]
     */
    abstract protected function module_required(): array;

    /**
     * Validate the module arguments and return what the preview shows about them. Must not change data.
     *
     * @param array $arguments Arguments.
     * @param stdClass $course Course.
     * @param context $context Course context.
     * @return array
     */
    abstract protected function check(array $arguments, stdClass $course, context $context): array;

    /**
     * Fill the module data as the activity form does.
     *
     * @param stdClass $info Module data.
     * @param array $arguments Arguments.
     * @param authenticated_identity $identity Caller.
     * @return void
     */
    abstract protected function configure(stdClass $info, array $arguments, authenticated_identity $identity): void;

    /**
     * Capabilities needed in the course context besides mod/<module>:addinstance.
     *
     * @param array $arguments Arguments.
     * @return string[]
     */
    protected function extra_capabilities(array $arguments): array {
        return [];
    }

    /**
     * Work after the activity exists, in the same transaction. Returns extra result fields.
     *
     * @param cm_info $cm New activity.
     * @param array $arguments Arguments.
     * @param authenticated_identity $identity Caller.
     * @return array
     */
    protected function after_create(cm_info $cm, array $arguments, authenticated_identity $identity): array {
        return [];
    }

    /**
     * Whether the section may also be named by section_name instead of its number.
     *
     * @return bool
     */
    protected function section_by_name(): bool {
        return false;
    }

    /**
     * Visibility the tool always uses, or null to take the visible argument.
     *
     * @return bool|null
     */
    protected function fixed_visibility(): ?bool {
        return null;
    }

    /**
     * Input schema.
     *
     * @return array
     */
    public function get_input_schema(): array {
        $properties = course_ref::properties() + [
            'section' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Section number, 0 is the top section.'],
        ];
        $required = ['section', 'name'];
        if ($this->section_by_name()) {
            $properties['section']['description'] .= ' Give section or section_name (exactly one).';
            $properties['section_name'] = ['type' => 'string', 'minLength' => 1, 'maxLength' => 255,
                'description' => 'Section name exactly as shown in the course (letter case ignored).'];
            $required = ['name'];
        }
        $properties += [
            'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
            'intro' => ['type' => 'string', 'description' => 'Description, HTML or plain text.'],
        ];
        if ($this->fixed_visibility() === null) {
            $properties['visible'] = ['type' => 'boolean', 'description' => 'Default: visible when the section is visible.'];
        }
        return $this->object_schema(
            $properties + $this->module_properties(),
            array_merge($required, $this->module_required())
        );
    }

    /**
     * Capability checked by local_mcp in the course context; the module capability is checked by the tool.
     *
     * @return string
     */
    public function get_required_capability(): string {
        return 'moodle/course:manageactivities';
    }

    /**
     * A new activity replaces nothing.
     *
     * @return bool
     */
    public function is_destructive(): bool {
        return false;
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
     * Preview.
     *
     * @param array $arguments Arguments.
     * @param authenticated_identity $identity Caller.
     * @return array
     */
    protected function describe(array $arguments, authenticated_identity $identity): array {
        [$course, $context, $section] = $this->target($arguments, (int)$identity->userid);
        return [
            'action' => 'create_' . $this->module(),
            'course' => preview_labels::course($course),
            'section' => $section,
            'name' => self::name($arguments),
            'module' => get_string('modulename', 'mod_' . $this->module()),
            'visible' => $this->visible($arguments, $course, $section['number']),
        ] + $this->check($arguments, $course, $context);
    }

    /**
     * Create the activity.
     *
     * @param array $arguments Arguments.
     * @param authenticated_identity $identity Caller.
     * @return array
     */
    public function execute(array $arguments, authenticated_identity $identity): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/modlib.php');
        [$course, $context, $section] = $this->target($arguments, (int)$identity->userid);
        $this->check($arguments, $course, $context);
        $transaction = $DB->start_delegated_transaction();
        [, , , , $info] = prepare_new_moduleinfo_data($course, $this->module(), $section['number']);
        $info->name = self::name($arguments);
        $intro = self::html($arguments['intro'] ?? '');
        $info->intro = $intro;
        $info->introformat = FORMAT_HTML;
        $info->introeditor = ['text' => $intro, 'format' => FORMAT_HTML, 'itemid' => $info->introeditor['itemid'] ?? 0];
        $info->showdescription = 0;
        $info->cmidnumber = '';
        $info->visible = (int)$this->visible($arguments, $course, $section['number']);
        $info->visibleoncoursepage = 1;
        $this->configure($info, $arguments, $identity);
        $result = add_moduleinfo($info, $course);
        $cmid = (int)$result->coursemodule;
        $extra = $this->after_create(get_fast_modinfo($course->id)->get_cm($cmid), $arguments, $identity);
        $transaction->allow_commit();
        return [
            'course' => preview_labels::course($course),
            'cmid' => $cmid,
            'url' => (new moodle_url('/mod/' . $this->module() . '/view.php', ['id' => $cmid]))->out(false),
        ] + $extra;
    }

    /**
     * Course, context and existing section; checks the module capability.
     *
     * @param array $arguments Arguments.
     * @param int $userid Caller.
     * @return array{0: stdClass, 1: context, 2: array}
     * @throws api_exception
     */
    private function target(array $arguments, int $userid): array {
        $course = course_ref::course($arguments);
        $context = \context_course::instance($course->id);
        $capabilities = array_merge(['mod/' . $this->module() . ':addinstance'], $this->extra_capabilities($arguments));
        if (!has_all_capabilities($capabilities, $context, $userid)) {
            throw new api_exception('permission_denied', 403);
        }
        $number = $this->section_number($arguments, $course);
        $section = get_fast_modinfo($course)->get_section_info($number);
        if (!$section || $section->is_delegated()) {
            $last = count(get_fast_modinfo($course)->get_section_info_all()) - 1;
            throw self::invalid('section', "The course has no section $number. Sections are numbered 0 to $last.");
        }
        $label = ['number' => $number, 'name' => get_section_name($course, $section)];
        return [$course, $context, $label];
    }

    /**
     * Section number from section, or from section_name when the tool allows it.
     *
     * @param array $arguments Arguments.
     * @param stdClass $course Course.
     * @return int
     * @throws api_exception
     */
    private function section_number(array $arguments, stdClass $course): int {
        $byname = $this->section_by_name() && isset($arguments['section_name']);
        if ($byname === isset($arguments['section'])) {
            throw self::invalid('section', $this->section_by_name() ? 'Give section or section_name (exactly one).'
                : 'Give the section number.');
        }
        if (!$byname) {
            return (int)$arguments['section'];
        }
        $wanted = \core_text::strtolower(trim($arguments['section_name']));
        $found = [];
        $names = [];
        foreach (get_fast_modinfo($course)->get_section_info_all() as $info) {
            if ($info->is_delegated()) {
                continue;
            }
            $name = get_section_name($course, $info);
            $names[] = $info->section . ': ' . $name;
            if (\core_text::strtolower(trim($name)) === $wanted) {
                $found[] = (int)$info->section;
            }
        }
        if (count($found) === 1) {
            return $found[0];
        }
        $message = $found ? 'Several sections have this name (numbers ' . implode(', ', $found) . '). Give the number.'
            : 'The course has no section with this name. Sections: ' . implode('; ', $names) . '.';
        throw self::invalid('section_name', $message);
    }

    /**
     * Visibility: fixed by the tool, else the argument, else the visibility of the section, as in the activity form.
     *
     * @param array $arguments Arguments.
     * @param stdClass $course Course.
     * @param int $number Section number.
     * @return bool
     */
    private function visible(array $arguments, stdClass $course, int $number): bool {
        if ($this->fixed_visibility() !== null) {
            return $this->fixed_visibility();
        }
        if (isset($arguments['visible'])) {
            return (bool)$arguments['visible'];
        }
        return (bool)get_fast_modinfo($course)->get_section_info($number)->visible;
    }

    /**
     * Activity name.
     *
     * @param array $arguments Arguments.
     * @return string
     * @throws api_exception
     */
    private static function name(array $arguments): string {
        $name = trim(clean_param($arguments['name'], PARAM_TEXT));
        if ($name === '') {
            throw self::invalid('name', 'The activity has no name.');
        }
        return $name;
    }

    /**
     * HTML of a description. Text without tags keeps its line breaks.
     *
     * @param string $text Text.
     * @return string
     */
    public static function html(string $text): string {
        $text = trim($text);
        return preg_match('~</?[a-z][^>]*>~i', $text) ? clean_text($text, FORMAT_HTML) : nl2br(s($text));
    }

    /**
     * Error for an invalid argument.
     *
     * @param string $path Argument.
     * @param string $message Message for the user.
     * @return api_exception
     */
    public static function invalid(string $path, string $message): api_exception {
        return new api_exception('invalid_params', 400, $message, ['path' => $path, 'reason' => $message], $message);
    }
}
