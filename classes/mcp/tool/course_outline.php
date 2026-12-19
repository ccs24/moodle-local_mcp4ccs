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
 * Tool mcp4ccs_course_outline.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\mcp\tool;

use cm_info;
use context;
use course_modinfo;
use local_mcp4ccs\local\content_access;
use local_mcp4ccs\local\course_ref;
use local_mcp4ccs\local\preview_labels;
use local_mcp4ccs\local\text;
use local_mcp\read\tool\base_tool;
use local_mcp\security\authenticated_identity;
use section_info;
use stdClass;

/**
 * The course as the user sees it: sections, activities, their descriptions and label text.
 */
final class course_outline extends base_tool {
    /** @var array<string, string> Module name => tool that reads its content (takes cmid). */
    public const READ_TOOLS = [
        'page' => 'page_get_content',
        'book' => 'book_list_chapters',
        'forum' => 'forum_list_discussions',
        'assign' => 'get_assignment',
        'resource' => 'mcp4ccs_file_list',
        'folder' => 'mcp4ccs_file_list',
        'supervideo' => 'mcp4ccs_recording_read',
        'h5pactivity' => 'mcp4ccs_h5p_read',
        'data' => 'mcp4ccs_data_list',
        'glossary' => 'mcp4ccs_glossary_read',
        'wiki' => 'mcp4ccs_wiki_list',
        'quiz' => 'get_quiz',
        'lesson' => 'mcp4ccs_lesson_read',
        'scorm' => 'mcp4ccs_scorm_read',
    ];

    /** @var array<string, string> Module name => note shown instead of read_with: the module has nothing to read. */
    public const NO_CONTENT = [
        'deepengage' => 'E-mail reminders, no content to read.',
    ];

    /** @var array<string, string> Module name => hint added to read_with. */
    public const READ_HINTS = [
        'wiki' => 'Table of contents with page summaries; to find pages on a topic use mcp4ccs_wiki_search with the '
            . 'same cmid, then read chosen pages with mcp4ccs_wiki_read.',
    ];

    /** @var array<string, string> Module name => capability its read tool needs beyond viewing the activity. */
    private const READ_TOOL_CAPABILITIES = [];

    /** @var int Default number of top-level sections per response. */
    private const DEFAULT_LIMIT = 50;

    /**
     * Tool name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'mcp4ccs_course_outline';
    }

    /**
     * Tool title.
     *
     * @return string
     */
    public function get_title(): string {
        return 'Course: outline';
    }

    /**
     * Tool description for the model.
     *
     * @return string
     */
    public function get_description(): string {
        return 'Use first to understand a course: returns its sections with summaries and the activities the user '
            . 'can access (name, type, cmid, description as text, label text). Activities that are still locked '
            . 'appear with available=false and the unlock condition. Where an activity has readable content, '
            . 'read_with names the tool to call with its cmid; content_note marks activities with nothing to read. '
            . 'Paginated by sections (offset, limit). '
            . course_ref::HINT;
    }

    /**
     * Input schema.
     *
     * @return array
     */
    public function get_input_schema(): array {
        return $this->object_schema(course_ref::properties() + [
            'offset' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Index of the first section, default 0.'],
            'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200,
                'description' => 'Number of sections, default ' . self::DEFAULT_LIMIT . '.'],
        ]);
    }

    /**
     * Capability checked by local_mcp in the course context.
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
     * Build the outline.
     *
     * @param array $arguments Arguments.
     * @param authenticated_identity $identity Caller.
     * @return array
     */
    public function execute(array $arguments, authenticated_identity $identity): array {
        $userid = (int)$identity->userid;
        $course = course_ref::course($arguments);
        content_access::require_course($course, $userid);
        $modinfo = get_fast_modinfo($course, $userid);
        $intros = $this->load_intros($modinfo);

        $top = array_values(array_filter($modinfo->get_section_info_all(), fn($s) => !$s->is_delegated()));
        $offset = (int)($arguments['offset'] ?? 0);
        $limit = (int)($arguments['limit'] ?? self::DEFAULT_LIMIT);
        $sections = [];
        foreach (array_slice($top, $offset, $limit) as $section) {
            $item = $this->section($course, $modinfo, $section, $intros, $userid);
            if ($item !== null) {
                $sections[] = $item;
            }
        }
        $next = $offset + $limit;
        return [
            'course' => preview_labels::course($course),
            'courseid' => (int)$course->id,
            'name' => format_string($course->fullname, true, ['context' => \context_course::instance($course->id)]),
            'url' => (new \moodle_url('/course/view.php', ['id' => $course->id]))->out(false),
            'sections' => $sections,
            'total' => count($top),
            'offset' => $offset,
            'next_offset' => $next < count($top) ? $next : null,
        ];
    }

    /**
     * One section with its activities, or null when hidden from the user.
     *
     * @param stdClass $course Course.
     * @param course_modinfo $modinfo Modinfo for the user.
     * @param section_info $section Section.
     * @param array $intros Descriptions by cmid.
     * @param int $userid User id.
     * @return array|null
     */
    private function section(
        stdClass $course,
        course_modinfo $modinfo,
        section_info $section,
        array $intros,
        int $userid
    ): ?array {
        $context = \context_course::instance($course->id);
        $item = [
            'section' => (int)$section->section,
            'name' => get_section_name($course, $section),
        ];
        if (!$section->uservisible) {
            if (!$section->visible || empty($section->availableinfo)) {
                return null;
            }
            return $item + ['available' => false, 'availability' => $this->availability($section->availableinfo, $course)];
        }
        $summary = text::from_html(format_text(
            $section->summary,
            $section->summaryformat,
            ['context' => $context, 'noclean' => false]
        ));
        if ($summary !== '') {
            $item['summary'] = $summary;
        }
        $item['activities'] = [];
        foreach ($modinfo->sections[$section->section] ?? [] as $cmid) {
            $activity = $this->activity($course, $modinfo, $modinfo->get_cm($cmid), $intros, $userid);
            if ($activity !== null) {
                $item['activities'][] = $activity;
            }
        }
        return $item;
    }

    /**
     * One activity, or null when the user cannot see it or MCP access is prohibited there.
     *
     * @param stdClass $course Course.
     * @param course_modinfo $modinfo Modinfo for the user.
     * @param cm_info $cm Activity.
     * @param array $intros Descriptions by cmid.
     * @param int $userid User id.
     * @return array|null
     */
    private function activity(stdClass $course, course_modinfo $modinfo, cm_info $cm, array $intros, int $userid): ?array {
        if (!$cm->is_visible_on_course_page() || !has_capability(content_access::READ_CAPABILITY, $cm->context, $userid)) {
            return null;
        }
        $item = [
            'cmid' => (int)$cm->id,
            'name' => content_access::name($cm),
            'type' => $cm->modname,
            'typename' => $cm->get_module_type_name(),
            'url' => content_access::url($cm),
        ];
        if (!$cm->uservisible) {
            return $item + ['available' => false, 'availability' => $this->availability($cm->availableinfo, $course)];
        }
        $intro = $intros[$cm->id] ?? '';
        if ($cm->modname === 'label') {
            $item['text'] = $intro;
        } else if ($intro !== '') {
            $item['description'] = $intro;
        }
        if ($cm->modname === 'subsection') {
            $delegated = $modinfo->get_section_info_by_component('mod_subsection', $cm->instance);
            $sub = $delegated ? $this->section($course, $modinfo, $delegated, $intros, $userid) : null;
            $item['activities'] = $sub['activities'] ?? [];
            return $item;
        }
        $tool = self::READ_TOOLS[$cm->modname] ?? null;
        $capability = self::READ_TOOL_CAPABILITIES[$cm->modname] ?? null;
        if (
            $tool !== null && content_access::can_read($cm, $userid)
                && ($capability === null || has_capability($capability, $cm->context, $userid))
        ) {
            $item['read_with'] = ['tool' => $tool, 'arguments' => ['cmid' => (int)$cm->id]];
            if (isset(self::READ_HINTS[$cm->modname])) {
                $item['read_with']['hint'] = self::READ_HINTS[$cm->modname];
            }
        } else if (isset(self::NO_CONTENT[$cm->modname])) {
            $item['content_note'] = self::NO_CONTENT[$cm->modname];
        }
        return $item;
    }

    /**
     * Descriptions of all activities in the course as plain text, by cmid.
     *
     * @param course_modinfo $modinfo Modinfo.
     * @return array<int, string>
     */
    private function load_intros(course_modinfo $modinfo): array {
        global $DB;
        $intros = [];
        foreach ($modinfo->get_instances() as $modname => $instances) {
            if (!$instances || !plugin_supports('mod', $modname, FEATURE_MOD_INTRO, true)) {
                continue;
            }
            $records = $DB->get_records_list($modname, 'id', array_keys($instances), '', 'id, intro, introformat');
            foreach ($instances as $instanceid => $cm) {
                if (isset($records[$instanceid]) && $cm->uservisible) {
                    $html = format_module_intro($modname, $records[$instanceid], $cm->id, false);
                    $intros[$cm->id] = text::from_html($html);
                }
            }
        }
        return $intros;
    }

    /**
     * Availability conditions as text.
     *
     * @param mixed $info Value of availableinfo.
     * @param stdClass $course Course.
     * @return string
     */
    private function availability($info, stdClass $course): string {
        return text::from_html(\core_availability\info::format_info($info, $course));
    }
}
