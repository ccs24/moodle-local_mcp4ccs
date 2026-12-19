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
 * Tool mcp4ccs_wiki_read.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\mcp\tool;

use context;
use context_module;
use local_mcp\exception\api_exception;
use local_mcp\read\tool\base_tool;
use local_mcp\security\authenticated_identity;
use local_mcp4ccs\local\content_access;
use local_mcp4ccs\local\text;
use local_mcp4ccs\local\wiki_pages;

/**
 * Text of wiki pages: one page by pageid, paginated by characters, or up to MAX_PAGES pages by title or pageid within
 * MAX_CHARS characters. Markdown by default; format html returns the plain text and the HTML source for editing.
 */
final class wiki_read extends base_tool {
    /** @var int Default characters per response for one page. */
    public const DEFAULT_LIMIT = 20000;

    /** @var int Maximum characters per response. */
    public const MAX_CHARS = 30000;

    /** @var int Maximum pages per call. */
    public const MAX_PAGES = 10;

    /**
     * Tool name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'mcp4ccs_wiki_read';
    }

    /**
     * Tool title.
     *
     * @return string
     */
    public function get_title(): string {
        return 'Course: read wiki pages';
    }

    /**
     * Tool description for the model.
     *
     * @return string
     */
    public function get_description(): string {
        return 'Use to read Wiki pages chosen from mcp4ccs_wiki_list or mcp4ccs_wiki_search. pages: up to '
            . self::MAX_PAGES . ' page titles or pageids in one call; or pageid for one page, with offset and limit for '
            . 'long pages. format markdown (default) gives the text to read, with links to other wiki pages as '
            . '[[Title]]. format html gives plain text plus the HTML source to edit the page. Each page has its version: '
            . 'pass it as expected_version to mcp4ccs_wiki_save_page. A call returns at most ' . self::MAX_CHARS
            . ' characters: pages that do not fit are listed in not_returned; read them in another call.';
    }

    /**
     * Input schema.
     *
     * @return array
     */
    public function get_input_schema(): array {
        return $this->object_schema([
            'cmid' => ['type' => 'integer', 'minimum' => 1],
            'pageid' => ['type' => 'integer', 'minimum' => 1, 'description' => 'One page. Or give pages.'],
            'pages' => ['type' => 'array', 'minItems' => 1, 'maxItems' => self::MAX_PAGES,
                'items' => ['anyOf' => [
                    ['type' => 'integer', 'minimum' => 1],
                    ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                ]],
                'description' => 'Page titles (exact, case does not matter) or pageids. Or give pageid.'],
            'groupid' => ['type' => 'integer', 'minimum' => 0,
                'description' => 'Group of the subwiki, when a title exists in the subwikis of several groups.'],
            'format' => ['type' => 'string', 'enum' => ['markdown', 'html'],
                'description' => 'markdown (default) to read; html for the plain text and the HTML source to edit.'],
            'offset' => ['type' => 'integer', 'minimum' => 0, 'description' => 'With pageid: first character.'],
            'limit' => ['type' => 'integer', 'minimum' => 1000, 'maximum' => self::MAX_CHARS,
                'description' => 'With pageid: characters per response, default ' . self::DEFAULT_LIMIT . '.'],
            'include_html' => ['type' => 'boolean',
                'description' => 'Also return the HTML source of the page, to edit it with mcp4ccs_wiki_save_page.'],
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
     * Read the pages.
     *
     * @param array $arguments Arguments.
     * @param authenticated_identity $identity Caller.
     * @return array
     * @throws api_exception
     */
    public function execute(array $arguments, authenticated_identity $identity): array {
        if (isset($arguments['pageid']) === isset($arguments['pages'])) {
            throw activity_create_tool::invalid('pages', 'Give exactly one of pageid or pages.');
        }
        $userid = (int)$identity->userid;
        $cm = content_access::require_cm((int)$arguments['cmid'], $userid);
        $wiki = wiki_pages::wiki($cm);
        $html = ($arguments['format'] ?? 'markdown') === 'html';
        $source = $html || !empty($arguments['include_html']);
        $groupid = isset($arguments['groupid']) ? (int)$arguments['groupid'] : null;
        $visible = wiki_pages::flatten(wiki_pages::visible_subwikis($cm, $wiki, $userid, $groupid));
        $titles = array_column($visible, 'rawtitle', 'pageid');
        $out = ['cmid' => (int)$cm->id, 'name' => content_access::name($cm), 'url' => content_access::url($cm),
            'format' => $html ? 'html' : 'markdown'];

        if (isset($arguments['pageid'])) {
            $page = wiki_pages::page($wiki, (int)$arguments['pageid']);
            $limit = min((int)($arguments['limit'] ?? self::DEFAULT_LIMIT), self::MAX_CHARS);
            $entry = $this->entry($cm, $page, $html, $source, $titles);
            $text = content_access::paginate_text($entry['text'], (int)($arguments['offset'] ?? 0), $limit);
            unset($entry['text']);
            return $out + $entry + $text;
        }

        $pages = [];
        $notreturned = [];
        $budget = self::MAX_CHARS;
        foreach (array_values(array_unique($arguments['pages'], SORT_REGULAR)) as $ref) {
            try {
                $page = wiki_pages::page($wiki, $this->pageid($ref, $visible));
            } catch (api_exception $e) {
                $pages[] = ['ref' => $ref, 'error' => $e->machinecode, 'message' => $e->get_public_message()];
                continue;
            }
            if ($budget <= 0) {
                $notreturned[] = $ref;
                continue;
            }
            $entry = $this->entry($cm, $page, $html, $source, $titles);
            $length = \core_text::strlen($entry['text']);
            if ($length > $budget && $budget < self::MAX_CHARS) {
                // Does not fit after other pages: the caller reads it in the next call.
                $notreturned[] = $ref;
                continue;
            }
            $slice = content_access::paginate_text($entry['text'], 0, $budget);
            unset($entry['text']);
            $pages[] = ['ref' => $ref] + $entry + ['text' => $slice['text'], 'total' => $slice['total'],
                'truncated' => $slice['next_offset'] !== null, 'next_offset' => $slice['next_offset']];
            $budget -= \core_text::strlen($slice['text']);
        }
        return $out + [
            'pages' => $pages,
            'not_returned' => $notreturned,
            'note' => $notreturned ? 'These pages did not fit in ' . self::MAX_CHARS . ' characters: read them in '
                . 'another call.' : null,
        ];
    }

    /**
     * Page id of a title or id; titles are matched exactly, without regard to case, among the pages the user can view.
     *
     * @param int|string $ref Title or pageid.
     * @param array[] $visible Pages from wiki_pages::flatten().
     * @return int
     * @throws api_exception
     */
    private function pageid($ref, array $visible): int {
        if (is_int($ref)) {
            return $ref;
        }
        $wanted = wiki_pages::fold(trim($ref));
        $found = array_values(array_filter($visible, fn(array $p) => wiki_pages::fold(trim($p['rawtitle'])) === $wanted));
        if (count($found) > 1) {
            $groups = array_map(fn(array $p) => $p['group'] ?? 'all participants', $found);
            throw new api_exception(
                'invalid_params',
                400,
                'Several subwikis have this page.',
                [
                'path' => 'arguments.groupid', 'groups' => $groups],
                'Several subwikis have this page: give groupid.'
            );
        }
        if (!$found) {
            throw new api_exception(
                'not_found',
                404,
                'No page with this title can be viewed.',
                [],
                'No page with this title can be viewed.'
            );
        }
        return (int)$found[0]['pageid'];
    }

    /**
     * Fields of one page.
     *
     * @param \cm_info $cm Activity.
     * @param \stdClass $page Page with refreshed content.
     * @param bool $html Plain text of the rendered page instead of Markdown.
     * @param bool $source Add the HTML source.
     * @param string[] $titles Titles of visible pages by id.
     * @return array
     */
    private function entry(\cm_info $cm, \stdClass $page, bool $html, bool $source, array $titles): array {
        $version = wiki_get_current_version($page->id);
        if ($html) {
            $rendered = format_text((string)$page->cachedcontent, FORMAT_HTML, ['context' => $cm->context, 'filter' => false]);
            $text = text::from_html($rendered);
        } else {
            $text = wiki_pages::markdown($version, $titles);
        }
        $entry = [
            'pageid' => (int)$page->id,
            'title' => format_string($page->title, true, ['context' => $cm->context]),
            'timemodified' => (int)$page->timemodified,
            'version' => (int)$version->version,
        ];
        if ($source) {
            $entry += ['source_format' => $version->contentformat, 'html' => (string)$version->content];
        }
        return $entry + ['text' => $text];
    }
}
