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
 * Tool mcp4ccs_wiki_save_page.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\mcp\tool;

use context;
use local_mcp4ccs\local\activity_ref;
use local_mcp4ccs\local\preview_labels;
use local_mcp4ccs\local\wiki_write;
use local_mcp\exception\api_exception;
use local_mcp\security\authenticated_identity;
use moodle_url;

/**
 * Creates a wiki page or saves a new version of it. A new version replaces the shown content; earlier versions stay in
 * the page history. Edits need the version the caller read, so a change made in between is never overwritten.
 */
final class wiki_save_page extends write_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'mcp4ccs_wiki_save_page';
    }

    /**
     * Tool title.
     *
     * @return string
     */
    public function get_title(): string {
        return 'Create or edit a wiki page';
    }

    /**
     * Description.
     *
     * @return string
     */
    public function get_description(): string {
        return 'Use to add a page to a Wiki activity or to save a new version of a page. content is the whole new page '
            . 'in HTML, or in Markdown with content_format markdown (links to other wiki pages as [[Title]]). If no page '
            . 'has this title, it is created. If it exists, its content is replaced and the old '
            . 'content stays in the page history: first read the page with mcp4ccs_wiki_read and pass its version as '
            . 'expected_version; to add text, send the old content with the addition. groupid: group of the page when '
            . 'the wiki uses groups. In individual wikis only your own wiki is written.';
    }

    /**
     * Input schema.
     *
     * @return array
     */
    public function get_input_schema(): array {
        return $this->object_schema([
            'cmid' => ['type' => 'integer', 'minimum' => 1],
            'title' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
            'content' => ['type' => 'string', 'minLength' => 1,
                'description' => 'Whole page, in HTML or, with content_format markdown, in Markdown.'],
            'content_format' => ['type' => 'string', 'enum' => ['html', 'markdown'],
                'description' => 'Format of content: html (default) or markdown. The page is stored as HTML.'],
            'groupid' => ['type' => 'integer', 'minimum' => 0],
            'userid' => ['type' => 'integer', 'minimum' => 1,
                'description' => 'Owner of an individual wiki. Only your own id is accepted.'],
            'expected_version' => ['type' => 'integer', 'minimum' => 0,
                'description' => 'Version of the existing page, from mcp4ccs_wiki_read.'],
        ], ['cmid', 'title', 'content']);
    }

    /**
     * Capability checked by local_mcp in the activity context; creating a page also needs mod/wiki:createpage.
     *
     * @return string
     */
    public function get_required_capability(): string {
        return 'mod/wiki:editpage';
    }

    /**
     * A new version replaces the content shown.
     *
     * @return bool
     */
    public function is_destructive(): bool {
        return true;
    }

    /**
     * Activity context.
     *
     * @param array $arguments Arguments.
     * @return context
     */
    public function resolve_context(array $arguments): context {
        return activity_ref::context((int)$arguments['cmid']);
    }

    /**
     * Preview.
     *
     * @param array $arguments Arguments.
     * @param authenticated_identity $identity Caller.
     * @return array
     */
    protected function describe(array $arguments, authenticated_identity $identity): array {
        $target = $this->target($arguments, (int)$identity->userid);
        return [
            'action' => $target['page'] ? 'new_version' : 'create_page',
            'course' => preview_labels::course($target['cm']->get_course()),
            'wiki' => preview_labels::activity($target['cm']),
            'subwiki' => $target['label'],
            'title' => $target['title'],
            'current_version' => $target['version'] ? (int)$target['version']->version : null,
            'content_format' => $target['markdown'] === null ? 'html' : 'markdown',
            'new_content_start' => $target['markdown'] === null ? wiki_write::excerpt($target['html'])
                : shorten_text(trim($target['markdown']), 300),
            'characters_before' => $target['version'] ? wiki_write::length((string)$target['version']->content) : 0,
            'characters_after' => wiki_write::length($target['html']),
        ];
    }

    /**
     * Save the page.
     *
     * @param array $arguments Arguments.
     * @param authenticated_identity $identity Caller.
     * @return array
     */
    public function execute(array $arguments, authenticated_identity $identity): array {
        global $DB;
        $userid = (int)$identity->userid;
        $target = $this->target($arguments, $userid);
        $transaction = $DB->start_delegated_transaction();
        if ($target['page']) {
            wiki_write::save($target['page'], $target['html'], $userid);
            $page = wiki_get_page($target['page']->id);
        } else {
            $page = wiki_write::create_page($target['subwiki'], $target['title'], $target['html'], $userid);
        }
        $transaction->allow_commit();
        return [
            'course' => preview_labels::course($target['cm']->get_course()),
            'wiki' => preview_labels::activity($target['cm']),
            'pageid' => (int)$page->id,
            'title' => $page->title,
            'version' => (int)wiki_get_current_version($page->id)->version,
            'url' => (new moodle_url('/mod/wiki/view.php', ['pageid' => $page->id]))->out(false),
        ];
    }

    /**
     * Activity, subwiki, page and checks shared by the preview and the save.
     *
     * @param array $arguments Arguments.
     * @param int $userid Caller.
     * @return array
     * @throws api_exception
     */
    private function target(array $arguments, int $userid): array {
        wiki_write::require_lib();
        $cm = activity_ref::load((int)$arguments['cmid'], 'wiki', $userid);
        $wiki = wiki_get_wiki($cm->instance);
        [$subwiki, $label] = wiki_write::subwiki(
            $cm,
            $wiki,
            isset($arguments['groupid']) ? (int)$arguments['groupid'] : null,
            isset($arguments['userid']) ? (int)$arguments['userid'] : null,
            $userid
        );
        $title = wiki_write::title($arguments['title'], 'title');
        $markdown = ($arguments['content_format'] ?? 'html') === 'markdown' ? (string)$arguments['content'] : null;
        $html = wiki_write::html($markdown === null ? $arguments['content'] : wiki_write::markdown_html($markdown), 'content');
        $page = $subwiki->id > 0 ? wiki_get_page_by_title($subwiki->id, $title) : false;
        $expected = isset($arguments['expected_version']) ? (int)$arguments['expected_version'] : null;
        $version = null;
        if ($page) {
            $version = wiki_get_current_version($page->id);
            if ($expected === null) {
                throw activity_create_tool::invalid('expected_version', "The page \"$title\" exists. Read it with "
                    . 'mcp4ccs_wiki_read and pass its version as expected_version.');
            }
            if ((int)$version->version !== $expected) {
                $message = "The page \"$title\" has changed since it was read: it is at version {$version->version}, not "
                    . "$expected. Read it again with mcp4ccs_wiki_read.";
                throw new api_exception('page_changed', 409, $message, ['current_version' => (int)$version->version], $message);
            }
            if ($version->contentformat !== wiki_write::FORMAT) {
                throw activity_create_tool::invalid('title', "The page \"$title\" uses the {$version->contentformat} format. "
                    . 'Only HTML pages can be edited through MCP.');
            }
            wiki_write::require_unlocked((int)$page->id, $userid);
        } else {
            if ($expected !== null) {
                throw activity_create_tool::invalid('title', "The wiki has no page \"$title\" here. Check the title, or omit "
                    . 'expected_version to create the page.');
            }
            if (!has_capability('mod/wiki:createpage', $cm->context)) {
                throw new api_exception('permission_denied', 403, 'You cannot create pages in this wiki.');
            }
        }
        return ['cm' => $cm, 'subwiki' => $subwiki, 'label' => $label, 'title' => $page ? $page->title : $title,
            'html' => $html, 'markdown' => $markdown, 'page' => $page ?: null, 'version' => $version];
    }
}
