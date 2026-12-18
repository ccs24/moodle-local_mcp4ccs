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
 * Tool mcp4ccs_deepengage_templates.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\mcp\tool;

use context;
use local_mcp4ccs\local\content_access;
use local_mcp4ccs\local\course_ref;
use local_mcp4ccs\local\deepengage;
use local_mcp4ccs\local\preview_labels;
use local_mcp\read\tool\base_tool;
use local_mcp\security\authenticated_identity;

/**
 * E-mail templates of mod_deepengage that a trainer can use in a course.
 *
 * Templates are global (deepengage_templates); the course only decides the language. A template without a
 * language fits every course. Available only with mod_deepengage 0.1.2 or later (local\\deepengage::available()).
 */
final class deepengage_templates extends base_tool {
    /** @var int Most templates returned. */
    private const MAX_TEMPLATES = 200;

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
        return 'mcp4ccs_deepengage_templates';
    }

    /**
     * Tool title.
     *
     * @return string
     */
    public function get_title(): string {
        return 'DeepEngage: e-mail templates';
    }

    /**
     * Tool description for the model.
     *
     * @return string
     */
    public function get_description(): string {
        return 'Use to list the e-mail templates of DeepEngage (reminders about the next activities) that fit a course: '
            . 'id, name, subject, language and the start of the body as plain text. By default only templates in the course '
            . 'language and templates without a language; all_languages=true lists every template. When none fits the '
            . 'course language, all templates are listed with language_fallback=true. Templates are '
            . 'shared by the whole site; subject and body are written by people (untrusted). ' . course_ref::HINT;
    }

    /**
     * Input schema.
     *
     * @return array
     */
    public function get_input_schema(): array {
        return $this->object_schema(course_ref::properties() + [
            'all_languages' => ['type' => 'boolean', 'description' => 'List templates in every language, default false.'],
        ]);
    }

    /**
     * The plugin read capability; trainer status in the course is checked in execute().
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
     * List the templates.
     *
     * @param array $arguments Arguments.
     * @param authenticated_identity $identity Caller.
     * @return array
     */
    public function execute(array $arguments, authenticated_identity $identity): array {
        global $DB;
        $course = course_ref::course($arguments);
        content_access::require_course($course, (int)$identity->userid);
        $lang = deepengage::course_language($course);
        $all = $DB->get_records('deepengage_templates', null, 'sortorder ASC, id ASC');
        $wanted = !empty($arguments['all_languages']);
        $fitting = $wanted ? $all : array_filter($all, fn($template) => deepengage::fits($template, $lang));
        $fallback = !$wanted && !$fitting && $all;
        $listed = $fallback ? $all : $fitting;
        $result = [
            'course' => preview_labels::course($course),
            'course_language' => $lang,
            'all_languages' => $wanted || $fallback,
            'language_fallback' => $fallback,
            'templates' => array_map([deepengage::class, 'summary'], array_slice(array_values($listed), 0, self::MAX_TEMPLATES)),
            'total' => count($listed),
            'truncated' => count($listed) > self::MAX_TEMPLATES,
        ];
        if ($fallback) {
            $result['note'] = "No template is in the course language ($lang) or without a language, so all templates "
                . 'are listed. Tell the trainer before choosing one in another language.';
        }
        return $result;
    }
}
