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
                ];
            }
            $out[] = [
                'subwikiid' => (int)$subwiki->id,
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
}
