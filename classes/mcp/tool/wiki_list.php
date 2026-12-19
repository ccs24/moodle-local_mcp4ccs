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
 * Tool mcp4ccs_wiki_list.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\mcp\tool;

use context;
use context_module;
use local_mcp\read\tool\base_tool;
use local_mcp\security\authenticated_identity;
use local_mcp4ccs\local\content_access;
use local_mcp4ccs\local\wiki_pages;

/**
 * Pages of a Wiki the user can view, per subwiki (group or individual).
 */
final class wiki_list extends base_tool {
    /** @var int Default pages per response. */
    public const DEFAULT_LIMIT = 100;

    /** @var int Maximum pages per response. */
    public const MAX_LIMIT = 200;

    /** @var string How to use a wiki as a knowledge base; also in the description of mcp4ccs_wiki_search. */
    public const METHOD = 'A wiki used as a knowledge base has one page per concept or step, titled with its name, '
        . 'opening with a 1-2 sentence summary and linking related pages as [[Title]]. Read this list or search with '
        . 'mcp4ccs_wiki_search first, then read only the pages you need with mcp4ccs_wiki_read (up to 10 at once, in '
        . 'Markdown). Do not read the whole wiki.';

    /**
     * Tool name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'mcp4ccs_wiki_list';
    }

    /**
     * Tool title.
     *
     * @return string
     */
    public function get_title(): string {
        return 'Course: list wiki pages';
    }

    /**
     * Tool description for the model.
     *
     * @return string
     */
    public function get_description(): string {
        return 'Use first to see what a Wiki activity contains, before reading pages: returns the table of contents of '
            . 'the subwikis the user can view (per group, or the user\'s own in an individual wiki). Each page has its '
            . 'pageid, title, a summary (its first paragraph, up to 300 characters), the titles of the wiki pages it '
            . 'links to, its length in characters and the time of its last change. ' . self::METHOD . ' Pages are '
            . 'paginated: offset, limit (default 100), next_offset. groupid limits the list to the subwiki of one group.';
    }

    /**
     * Input schema.
     *
     * @return array
     */
    public function get_input_schema(): array {
        return $this->object_schema([
            'cmid' => ['type' => 'integer', 'minimum' => 1],
            'groupid' => ['type' => 'integer', 'minimum' => 0,
                'description' => 'Only the subwiki of this group (0: the subwiki for all participants).'],
            'offset' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Number of pages to skip.'],
            'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_LIMIT,
                'description' => 'Pages per response, default ' . self::DEFAULT_LIMIT . '.'],
        ], ['cmid']);
    }

    /**
     * Capability checked by local_mcp.
     *
     * @return string
     */
    public function get_required_capability(): string {
        return content_access::READ_CAPABILITY;
    }

    /**
     * Activity context.
     *
     * @param array $arguments Arguments.
     * @return context
     */
    public function resolve_context(array $arguments): context {
        return context_module::instance((int)$arguments['cmid'], MUST_EXIST);
    }

    /**
     * List pages.
     *
     * @param array $arguments Arguments.
     * @param authenticated_identity $identity Caller.
     * @return array
     */
    public function execute(array $arguments, authenticated_identity $identity): array {
        $userid = (int)$identity->userid;
        $cm = content_access::require_cm((int)$arguments['cmid'], $userid);
        $wiki = wiki_pages::wiki($cm);
        $groupid = isset($arguments['groupid']) ? (int)$arguments['groupid'] : null;
        $subwikis = wiki_pages::visible_subwikis($cm, $wiki, $userid, $groupid);
        $all = wiki_pages::flatten($subwikis);
        $offset = min((int)($arguments['offset'] ?? 0), count($all));
        $limit = (int)($arguments['limit'] ?? self::DEFAULT_LIMIT);
        $slice = array_slice($all, $offset, $limit);
        $versions = wiki_pages::versions(array_column($slice, 'pageid'));
        $titles = array_column($all, 'rawtitle', 'pageid');
        $known = [];
        foreach ($all as $page) {
            $known[$page['subwikiid']][wiki_pages::fold($page['rawtitle'])] = $page['title'];
        }
        $entries = [];
        foreach ($slice as $page) {
            $text = wiki_pages::markdown($versions[$page['pageid']] ?? null, $titles);
            [$summary, $truncated] = wiki_pages::summary($text);
            $links = [];
            $missing = [];
            foreach (wiki_pages::link_titles($text) as $title) {
                $found = $known[$page['subwikiid']][wiki_pages::fold($title)] ?? null;
                if ($found === null) {
                    $missing[] = $title;
                } else if ($found !== $page['title']) {
                    $links[] = $found;
                }
            }
            $entries[$page['subwikiid']][] = [
                'pageid' => $page['pageid'],
                'title' => $page['title'],
                'firstpage' => $page['firstpage'],
                'summary' => $summary,
                'summary_truncated' => $truncated,
                'links' => $links,
                'missing_links' => $missing,
                'length' => \core_text::strlen($text),
                'timemodified' => $page['timemodified'],
            ];
        }
        $out = [];
        foreach ($subwikis as $subwiki) {
            $out[] = ['subwikiid' => $subwiki['subwikiid'], 'groupid' => $subwiki['groupid'], 'group' => $subwiki['group'],
                'owner' => $subwiki['owner'], 'page_count' => count($subwiki['pages']),
                'pages' => $entries[$subwiki['subwikiid']] ?? []];
        }
        $next = $offset + count($slice);
        return [
            'cmid' => (int)$cm->id,
            'name' => content_access::name($cm),
            'url' => content_access::url($cm),
            'mode' => $wiki->wikimode,
            'total_pages' => count($all),
            'offset' => $offset,
            'next_offset' => $next < count($all) ? $next : null,
            'subwikis' => $out,
        ];
    }
}
