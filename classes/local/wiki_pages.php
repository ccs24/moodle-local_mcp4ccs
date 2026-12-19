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
 * Wiki (mod_wiki) access helpers.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\local;

use cm_info;
use core_text;
use local_mcp\exception\api_exception;
use stdClass;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/mod/wiki/locallib.php');

/**
 * Uses mod_wiki's own rules, as its external API does: wiki_get_visible_subwikis() and wiki_user_can_view()
 * (group mode, collaborative or individual wiki), wiki_get_page_list(), and wiki_refresh_cachedcontent()
 * when the rendered page is stale. These functions use the global $USER, set by local_mcp to the token owner.
 */
final class wiki_pages {
    /**
     * Wiki record of an activity.
     *
     * @param cm_info $cm Activity.
     * @return stdClass
     * @throws api_exception
     */
    public static function wiki(cm_info $cm): stdClass {
        if ($cm->modname !== 'wiki') {
            throw new api_exception(
                'invalid_params',
                400,
                'Not a Wiki activity.',
                ['path' => 'arguments.cmid', 'reason' => 'not a Wiki activity']
            );
        }
        return wiki_get_wiki($cm->instance);
    }

    /**
     * Existing subwikis the user can view, with their pages.
     *
     * @param cm_info $cm Activity.
     * @param stdClass $wiki Wiki.
     * @param int $userid User.
     * @return array
     */
    public static function subwikis(cm_info $cm, stdClass $wiki, int $userid): array {
        $out = [];
        foreach (wiki_get_visible_subwikis($wiki, $cm, $cm->context) as $subwiki) {
            if (empty($subwiki->id) || $subwiki->id <= 0 || !wiki_user_can_view($subwiki, $wiki)) {
                continue;
            }
            $first = wiki_get_first_page($subwiki->id);
            $pages = [];
            foreach (wiki_get_page_list($subwiki->id, 'title ASC') as $page) {
                $pages[] = [
                    'pageid' => (int)$page->id,
                    'title' => format_string($page->title, true, ['context' => $cm->context]),
                    'firstpage' => $first && (int)$first->id === (int)$page->id,
                    'timemodified' => (int)$page->timemodified,
                    'rawtitle' => (string)$page->title,
                ];
            }
            $out[] = [
                'subwikiid' => (int)$subwiki->id,
                'groupid' => (int)$subwiki->groupid,
                'group' => $subwiki->groupid ? (string)groups_get_group_name($subwiki->groupid) : null,
                'owner' => $wiki->wikimode === 'individual' ? ((int)$subwiki->userid === $userid ? 'self' : 'other') : null,
                'pages' => $pages,
            ];
        }
        return $out;
    }

    /**
     * A page the user can view, with refreshed rendered content.
     *
     * @param stdClass $wiki Wiki.
     * @param int $pageid Page id.
     * @return stdClass Page record.
     * @throws api_exception
     */
    public static function page(stdClass $wiki, int $pageid): stdClass {
        $page = wiki_get_page($pageid);
        $subwiki = $page ? wiki_get_subwiki($page->subwikiid) : null;
        if (!$page || !$subwiki || (int)$subwiki->wikiid !== (int)$wiki->id || !wiki_user_can_view($subwiki, $wiki)) {
            // One error for all cases: the caller must not learn that an inaccessible page exists.
            throw new api_exception('not_found', 404);
        }
        if ($page->timerendered + WIKI_REFRESH_CACHE_TIME < time() && ($content = wiki_refresh_cachedcontent($page))) {
            $page = $content['page'];
        }
        return $page;
    }

    /**
     * Subwikis the user can view, optionally only the one of a group.
     *
     * @param cm_info $cm Activity.
     * @param stdClass $wiki Wiki.
     * @param int $userid User.
     * @param int|null $groupid Group, or null for all visible subwikis.
     * @return array As subwikis().
     * @throws api_exception
     */
    public static function visible_subwikis(cm_info $cm, stdClass $wiki, int $userid, ?int $groupid): array {
        $subwikis = self::subwikis($cm, $wiki, $userid);
        if ($groupid === null) {
            return $subwikis;
        }
        $subwikis = array_values(array_filter($subwikis, fn(array $s) => $s['groupid'] === $groupid));
        if (!$subwikis) {
            // The same error whether the group does not exist, has no pages or cannot be viewed.
            throw new api_exception(
                'not_found',
                404,
                'No subwiki of this group can be viewed.',
                ['path' => 'arguments.groupid']
            );
        }
        return $subwikis;
    }

    /**
     * Pages of subwikis as one list, in the order of the subwikis, each with its subwiki.
     *
     * @param array $subwikis From subwikis().
     * @return array[] Page arrays with subwikiid and group added.
     */
    public static function flatten(array $subwikis): array {
        $pages = [];
        foreach ($subwikis as $subwiki) {
            foreach ($subwiki['pages'] as $page) {
                $pages[] = $page + ['subwikiid' => $subwiki['subwikiid'], 'group' => $subwiki['group']];
            }
        }
        return $pages;
    }

    /**
     * Current versions of pages, one query.
     *
     * @param int[] $pageids Pages.
     * @return stdClass[] Version records by page id.
     */
    public static function versions(array $pageids): array {
        global $DB;
        if (!$pageids) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal(array_values($pageids), SQL_PARAMS_NAMED);
        $sql = "SELECT v.pageid, v.content, v.contentformat, v.version
                  FROM {wiki_versions} v
                  JOIN (SELECT pageid, MAX(version) AS maxversion
                          FROM {wiki_versions}
                         WHERE pageid $in
                      GROUP BY pageid) m ON m.pageid = v.pageid AND m.maxversion = v.version";
        $out = [];
        foreach ($DB->get_recordset_sql($sql, $params) as $version) {
            $out[(int)$version->pageid] = $version;
        }
        return $out;
    }

    /**
     * Markdown of a page version. HTML pages are converted; their links to pages of this wiki become [[Title]]. Pages
     * in the creole or nwiki format are wiki markup already and are returned as they are.
     *
     * @param stdClass|null $version Version record (content, contentformat), null for a page without content.
     * @param string[] $titles Titles of the wiki pages the user can view, by page id.
     * @return string
     */
    public static function markdown(?stdClass $version, array $titles): string {
        if (!$version || trim((string)$version->content) === '') {
            return '';
        }
        if ($version->contentformat !== 'html') {
            return trim(str_replace("\r\n", "\n", (string)$version->content));
        }
        $mapper = function (string $href) use ($titles): ?string {
            if (preg_match('~/mod/wiki/view\.php\?(?:[^#]*&(?:amp;)?)?pageid=(\d+)~', $href, $m)) {
                return $titles[(int)$m[1]] ?? null;
            }
            return null;
        };
        return markdown::from_html((string)$version->content, $mapper);
    }

    /**
     * Summary of a page: its first paragraph that is not a heading, as plain text.
     *
     * @param string $markdown Page Markdown.
     * @param int $max Maximum characters.
     * @return array{0: string, 1: bool} Summary and whether it was shortened.
     */
    public static function summary(string $markdown, int $max = 300): array {
        $first = '';
        foreach (preg_split("/\n\s*\n/", $markdown) as $block) {
            $block = trim($block);
            if ($block !== '' && !preg_match('/^(#{1,6}\s|---$|\|)/', $block)) {
                $first = $block;
                break;
            }
        }
        $first = trim(preg_replace('/\s+/u', ' ', str_replace('**', '', $first)));
        if (core_text::strlen($first) <= $max) {
            return [$first, false];
        }
        $cut = core_text::substr($first, 0, $max - 1);
        $space = core_text::strrpos($cut, ' ');
        if ($space !== false && $space > $max / 2) {
            $cut = core_text::substr($cut, 0, $space);
        }
        return [rtrim($cut, " ,;:") . '…', true];
    }

    /**
     * Titles of the wiki links [[Title]], [[Title|text]] and [[Title#section]] in a text, in order, without repeats.
     *
     * @param string $text Markdown or wiki markup.
     * @return string[]
     */
    public static function link_titles(string $text): array {
        preg_match_all('/\[\[([^\[\]]+?)\]\]/u', $text, $matches);
        $titles = [];
        foreach ($matches[1] as $link) {
            $title = trim(preg_replace('/[|#].*$/su', '', $link));
            if ($title !== '' && !preg_match('~^(https?|s?ftp)://~i', $title)) {
                $titles[self::fold($title)] ??= $title;
            }
        }
        return array_values($titles);
    }

    /**
     * Text for matching: lower case, Latin letters without diacritics. Each character stays one character, so
     * positions in the folded text are positions in the original.
     *
     * @param string $text Text.
     * @return string
     */
    public static function fold(string $text): string {
        static $map = null;
        if ($map === null) {
            $map = [];
            $groups = ['a' => 'ąàáâãäåā', 'c' => 'ćçčĉ', 'd' => 'ďđ', 'e' => 'ęèéêëěē', 'g' => 'ğĝ', 'i' => 'ìíîïī',
                'l' => 'łľĺ', 'n' => 'ńñň', 'o' => 'óòôõöőō', 'r' => 'řŕ', 's' => 'śšşŝ', 't' => 'ťţ',
                'u' => 'ùúûüůűū', 'y' => 'ýÿ', 'z' => 'źżž'];
            foreach ($groups as $base => $letters) {
                foreach (preg_split('//u', $letters, -1, PREG_SPLIT_NO_EMPTY) as $letter) {
                    $map[$letter] = $base;
                }
            }
        }
        return strtr(core_text::strtolower($text), $map);
    }
}
