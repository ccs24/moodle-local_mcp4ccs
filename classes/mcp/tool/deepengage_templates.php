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
use core_text;
use local_mcp4ccs\local\content_access;
use local_mcp4ccs\local\course_ref;
use local_mcp4ccs\local\preview_labels;
use local_mcp4ccs\local\text;
use local_mcp\read\tool\base_tool;
use local_mcp\security\authenticated_identity;
use stdClass;

/**
 * E-mail templates of mod_deepengage that a trainer can use in a course.
 *
 * Templates are global (deepengage_templates); the course only decides the language. A template without a
 * language fits every course. Available only when mod_deepengage is installed.
 */
final class deepengage_templates extends base_tool {
    /** @var int Characters of the body shown per template. */
    private const BODY_CHARS = 300;

    /** @var int Most templates returned. */
    private const MAX_TEMPLATES = 200;

    /**
     * Whether mod_deepengage is installed and enabled.
     *
     * @return bool
     */
    public static function available(): bool {
        global $DB;
        return \core_component::get_component_directory('mod_deepengage') !== null
            && class_exists(\mod_deepengage\manager::class)
            && (bool)$DB->get_field('modules', 'visible', ['name' => 'deepengage']);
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
            . 'language and templates without a language; all_languages=true lists every template. Templates are '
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
        $lang = self::course_language($course);
        $all = !empty($arguments['all_languages']);
        $templates = [];
        $total = 0;
        foreach ($DB->get_records('deepengage_templates', null, 'sortorder ASC, id ASC') as $template) {
            if (!$all && !self::fits($template, $lang)) {
                continue;
            }
            $total++;
            if (count($templates) < self::MAX_TEMPLATES) {
                $templates[] = self::summary($template);
            }
        }
        return [
            'course' => preview_labels::course($course),
            'course_language' => $lang,
            'all_languages' => $all,
            'templates' => $templates,
            'total' => $total,
            'truncated' => $total > count($templates),
        ];
    }

    /**
     * Language of the course, or the site language when the course does not force one.
     *
     * @param stdClass $course Course.
     * @return string
     */
    public static function course_language(stdClass $course): string {
        global $CFG;
        return (string)($course->lang ?: $CFG->lang);
    }

    /**
     * Whether a template fits the language: no language, the same language or the same base language (pl, pl_wp).
     *
     * @param stdClass $template Template record.
     * @param string $lang Course language.
     * @return bool
     */
    public static function fits(stdClass $template, string $lang): bool {
        $own = trim((string)$template->lang);
        return $own === '' || $own === $lang || strtok($own, '_') === strtok($lang, '_');
    }

    /**
     * Template as returned to the model.
     *
     * @param stdClass $template Template record.
     * @return array
     */
    public static function summary(stdClass $template): array {
        $html = in_array((int)$template->bodyformat, [(int)FORMAT_HTML, (int)FORMAT_MOODLE], true);
        $body = $html ? text::from_html((string)$template->body) : trim((string)$template->body);
        $excerpt = core_text::substr($body, 0, self::BODY_CHARS);
        return [
            'id' => (int)$template->id,
            'name' => trim((string)$template->name),
            'subject' => trim((string)$template->subject),
            'lang' => trim((string)$template->lang) ?: null,
            'body_start' => $excerpt,
            'body_truncated' => core_text::strlen($body) > self::BODY_CHARS,
        ];
    }
}
