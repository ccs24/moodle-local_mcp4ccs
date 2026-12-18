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
 * Tool mcp4ccs_wiki_create.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\mcp\tool;

use cm_info;
use context;
use local_mcp4ccs\local\course_ref;
use local_mcp4ccs\local\wiki_write;
use local_mcp\security\authenticated_identity;
use moodle_url;
use stdClass;

/**
 * Adds a Wiki activity with HTML pages and, optionally, the content of its first page. Without content the first page
 * is made by the first person who opens the wiki, as in Moodle.
 */
final class wiki_create extends activity_create_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'mcp4ccs_wiki_create';
    }

    /**
     * Tool title.
     *
     * @return string
     */
    public function get_title(): string {
        return 'Create a Wiki activity';
    }

    /**
     * Description.
     *
     * @return string
     */
    public function get_description(): string {
        return 'Use to add a Wiki activity to a course section. mode: collaborative (one wiki for all, default) or '
            . 'individual (each person has an own wiki). firstpagetitle is the title of the start page. firstpagecontent '
            . '(HTML) fills the start page now: in a collaborative wiki for everybody, in an individual wiki only in your '
            . 'own wiki. Without it, the start page is made by the first person who opens the wiki. Add or change pages '
            . 'with mcp4ccs_wiki_save_page. ' . course_ref::HINT;
    }

    /**
     * Module name.
     *
     * @return string
     */
    protected function module(): string {
        return 'wiki';
    }

    /**
     * Module properties.
     *
     * @return array
     */
    protected function module_properties(): array {
        return [
            'mode' => ['type' => 'string', 'enum' => ['collaborative', 'individual']],
            'firstpagetitle' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
            'firstpagecontent' => ['type' => 'string', 'description' => 'HTML of the start page.'],
        ];
    }

    /**
     * Required module properties.
     *
     * @return string[]
     */
    protected function module_required(): array {
        return ['firstpagetitle'];
    }

    /**
     * Page capabilities when the first page is written.
     *
     * @param array $arguments Arguments.
     * @return string[]
     */
    protected function extra_capabilities(array $arguments): array {
        return isset($arguments['firstpagecontent']) ? ['mod/wiki:createpage', 'mod/wiki:editpage'] : [];
    }

    /**
     * Mode and first page.
     *
     * @param array $arguments Arguments.
     * @param stdClass $course Course.
     * @param context $context Course context.
     * @return array
     */
    protected function check(array $arguments, stdClass $course, context $context): array {
        $title = wiki_write::title($arguments['firstpagetitle'], 'firstpagetitle');
        $content = null;
        if (isset($arguments['firstpagecontent'])) {
            $content = wiki_write::html($arguments['firstpagecontent'], 'firstpagecontent');
            if ($course->groupmode != NOGROUPS) {
                throw self::invalid('firstpagecontent', 'New activities in this course use groups, so each group has '
                    . 'its own start page. Create the wiki without firstpagecontent, then write the start page of a '
                    . 'group with mcp4ccs_wiki_save_page and groupid.');
            }
        }
        $mode = $arguments['mode'] ?? 'collaborative';
        return [
            'mode' => $mode,
            'firstpage' => [
                'title' => $title,
                'created' => $content !== null,
                'subwiki' => $content === null ? null : ($mode === 'individual' ? 'your individual wiki' : 'shared'),
                'content_start' => $content === null ? null : wiki_write::excerpt($content),
                'note' => $content === null ? 'The start page is made by the first person who opens the wiki.' : null,
            ],
        ];
    }

    /**
     * Wiki settings with the defaults of its form; pages are HTML.
     *
     * @param stdClass $info Module data.
     * @param array $arguments Arguments.
     * @param authenticated_identity $identity Caller.
     * @return void
     */
    protected function configure(stdClass $info, array $arguments, authenticated_identity $identity): void {
        $info->wikimode = $arguments['mode'] ?? 'collaborative';
        $info->firstpagetitle = wiki_write::title($arguments['firstpagetitle'], 'firstpagetitle');
        $info->defaultformat = wiki_write::FORMAT;
        $info->forceformat = 0;
        $info->editbegin = 0;
        $info->editend = 0;
    }

    /**
     * Write the first page.
     *
     * @param cm_info $cm New activity.
     * @param array $arguments Arguments.
     * @param authenticated_identity $identity Caller.
     * @return array
     */
    protected function after_create(cm_info $cm, array $arguments, authenticated_identity $identity): array {
        if (!isset($arguments['firstpagecontent'])) {
            return ['pageid' => null];
        }
        wiki_write::require_lib();
        $userid = (int)$identity->userid;
        $wiki = wiki_get_wiki($cm->instance);
        [$subwiki] = wiki_write::subwiki($cm, $wiki, null, null, $userid);
        $page = wiki_write::create_page(
            $subwiki,
            $wiki->firstpagetitle,
            wiki_write::html($arguments['firstpagecontent'], 'firstpagecontent'),
            $userid
        );
        return [
            'pageid' => (int)$page->id,
            'page_url' => (new moodle_url('/mod/wiki/view.php', ['pageid' => $page->id]))->out(false),
        ];
    }
}
