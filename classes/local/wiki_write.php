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
 * Wiki pages written through MCP.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\local;

use cm_info;
use core_text;
use local_mcp4ccs\mcp\tool\activity_create_tool;
use local_mcp\exception\api_exception;
use stdClass;

/**
 * Subwiki choice and page writes by the path of the wiki editor: wiki_create_page() makes the page with an empty
 * version 0, wiki_save_page() adds each saved version. Pages are HTML. In individual wikis only the caller's own
 * subwiki is written.
 *
 * Uses the global $USER, which local_mcp sets to the token owner, as the wiki library does.
 */
final class wiki_write {
    /** @var string Page format. */
    public const FORMAT = 'html';

    /**
     * Load the wiki library.
     *
     * @return void
     */
    public static function require_lib(): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/wiki/locallib.php');
    }

    /**
     * Subwiki of the write; id -1 when it does not exist yet (it is created on save, as in Moodle).
     *
     * @param cm_info $cm Activity.
     * @param stdClass $wiki Wiki.
     * @param int|null $groupid Argument.
     * @param int|null $ownerid Argument: owner of an individual subwiki.
     * @param int $userid Caller.
     * @return array{0: stdClass, 1: array} Subwiki and its label.
     * @throws api_exception
     */
    public static function subwiki(cm_info $cm, stdClass $wiki, ?int $groupid, ?int $ownerid, int $userid): array {
        $individual = $wiki->wikimode === 'individual';
        if ($ownerid !== null && $ownerid !== $userid) {
            if ($individual) {
                throw new api_exception('permission_denied', 403, 'Editing another person\'s individual wiki is not '
                    . 'supported. Only your own subwiki can be written.');
            }
            throw activity_create_tool::invalid('userid', 'This is a collaborative wiki. Omit userid.');
        }
        $owner = $individual ? $userid : 0;
        [$groupid, $groupname] = activity_groups::choose(
            $cm,
            $groupid,
            fn(int $group) => wiki_user_can_edit(self::draft($wiki, $group, $owner))
        );
        $subwiki = wiki_get_subwiki_by_group($wiki->id, $groupid, $owner) ?: self::draft($wiki, $groupid, $owner);
        if (!wiki_user_can_view($subwiki, $wiki) || !wiki_user_can_edit($subwiki)) {
            throw new api_exception('permission_denied', 403);
        }
        $label = ['group' => $groupname, 'owner' => $individual ? 'self' : null,
            'subwiki' => $individual ? 'your individual wiki' : ($groupname === null ? 'shared' : "group $groupname")];
        return [$subwiki, $label];
    }

    /**
     * Subwiki that may not exist yet.
     *
     * @param stdClass $wiki Wiki.
     * @param int $groupid Group.
     * @param int $userid Owner, 0 in collaborative wikis.
     * @return stdClass
     */
    private static function draft(stdClass $wiki, int $groupid, int $userid): stdClass {
        return (object)['id' => -1, 'wikiid' => $wiki->id, 'groupid' => $groupid, 'userid' => $userid];
    }

    /**
     * Create the subwiki if needed, then a new page with its first saved version.
     *
     * @param stdClass $subwiki Subwiki, id -1 when it does not exist.
     * @param string $title Title.
     * @param string $html Content.
     * @param int $userid Caller.
     * @return stdClass Page.
     */
    public static function create_page(stdClass $subwiki, string $title, string $html, int $userid): stdClass {
        $swid = $subwiki->id > 0 ? (int)$subwiki->id
            : (int)wiki_add_subwiki($subwiki->wikiid, $subwiki->groupid, $subwiki->userid);
        $page = wiki_get_page(wiki_create_page($swid, $title, self::FORMAT, $userid));
        self::save($page, $html, $userid);
        return wiki_get_page($page->id);
    }

    /**
     * Save a new version of a page and drop the caller's own locks on it, as the editor does after saving.
     *
     * @param stdClass $page Page.
     * @param string $html Content.
     * @param int $userid Caller.
     * @return void
     * @throws api_exception
     */
    public static function save(stdClass $page, string $html, int $userid): void {
        if (!wiki_save_page($page, $html, $userid)) {
            throw new api_exception('permission_denied', 403, 'Moodle did not save the page.');
        }
        wiki_delete_locks($page->id, $userid);
    }

    /**
     * Active lock of another user on the page.
     *
     * @param int $pageid Page.
     * @param int $userid Caller.
     * @return void
     * @throws api_exception
     */
    public static function require_unlocked(int $pageid, int $userid): void {
        global $DB;
        $locks = $DB->get_records_select(
            'wiki_locks',
            'pageid = ? AND lockedat > ? AND userid <> ?',
            [$pageid, time(), $userid],
            'lockedat DESC',
            '*',
            0,
            1
        );
        if (!$locks) {
            return;
        }
        $lock = reset($locks);
        $who = fullname(\core_user::get_user($lock->userid));
        $until = userdate($lock->lockedat, get_string('strftimedatetime', 'langconfig'));
        $message = "The page is being edited by $who until $until. Try again later.";
        throw new api_exception('page_locked', 409, $message, ['locked_by' => $who, 'until' => (int)$lock->lockedat], $message);
    }

    /**
     * Page HTML from the argument; text without tags keeps its line breaks.
     *
     * @param string $content Content.
     * @param string $path Argument path.
     * @return string
     * @throws api_exception
     */
    public static function html(string $content, string $path): string {
        $html = activity_create_tool::html($content);
        if (trim(html_to_text($html, 0, false)) === '' && !preg_match('~<(img|video|audio|iframe|table)~i', $html)) {
            throw activity_create_tool::invalid($path, 'The page content is empty.');
        }
        return $html;
    }

    /**
     * HTML of Markdown content, by markdown_to_html(). Wiki links [[Title]] are plain text for Markdown and stay in
     * the HTML, where the wiki turns them into page links as when typed in the editor.
     *
     * @param string $markdown Markdown.
     * @return string
     */
    public static function markdown_html(string $markdown): string {
        return trim((string)markdown_to_html(str_replace("\r\n", "\n", $markdown)));
    }

    /**
     * Start of a content for the preview.
     *
     * @param string $html Content.
     * @return string
     */
    public static function excerpt(string $html): string {
        return shorten_text(trim(html_to_text($html, 0, false)), 300);
    }

    /**
     * Length of a content in characters.
     *
     * @param string $html Content.
     * @return int
     */
    public static function length(string $html): int {
        return core_text::strlen($html);
    }

    /**
     * Page title from the argument.
     *
     * @param string $title Title.
     * @param string $path Argument path.
     * @return string
     * @throws api_exception
     */
    public static function title(string $title, string $path): string {
        $title = trim(clean_param($title, PARAM_TEXT));
        if ($title === '') {
            throw activity_create_tool::invalid($path, 'The page has no title.');
        }
        return $title;
    }
}
