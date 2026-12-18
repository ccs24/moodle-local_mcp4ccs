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
use local_mcp\read\tool\base_tool;
use local_mcp\security\authenticated_identity;
use local_mcp4ccs\local\content_access;
use local_mcp4ccs\local\text;
use local_mcp4ccs\local\wiki_pages;

/**
 * Text of one wiki page.
 */
final class wiki_read extends base_tool {
    /** @var int Default characters per response. */
    public const DEFAULT_LIMIT = 20000;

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
        return 'Course: read wiki page';
    }

    /**
     * Tool description for the model.
     *
     * @return string
     */
    public function get_description(): string {
        return 'Use to read a Wiki page by pageid from mcp4ccs_wiki_list. Returns the page text and its version (pass '
            . 'it as expected_version to mcp4ccs_wiki_save_page); include_html adds the HTML source for editing. Long '
            . 'pages are paginated (offset, next_offset).';
    }

    /**
     * Input schema.
     *
     * @return array
     */
    public function get_input_schema(): array {
        return $this->object_schema([
            'cmid' => ['type' => 'integer', 'minimum' => 1],
            'pageid' => ['type' => 'integer', 'minimum' => 1],
            'offset' => ['type' => 'integer', 'minimum' => 0],
            'limit' => ['type' => 'integer', 'minimum' => 1000, 'maximum' => 100000],
            'include_html' => ['type' => 'boolean',
                'description' => 'Also return the HTML source of the page, to edit it with mcp4ccs_wiki_save_page.'],
        ], ['cmid', 'pageid']);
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
     * Read the page.
     *
     * @param array $arguments Arguments.
     * @param authenticated_identity $identity Caller.
     * @return array
     */
    public function execute(array $arguments, authenticated_identity $identity): array {
        $cm = content_access::require_cm((int)$arguments['cmid'], (int)$identity->userid);
        $wiki = wiki_pages::wiki($cm);
        $page = wiki_pages::page($wiki, (int)$arguments['pageid']);
        $html = format_text((string)$page->cachedcontent, FORMAT_HTML, ['context' => $cm->context, 'filter' => false]);
        $version = wiki_get_current_version($page->id);
        $source = [];
        if (!empty($arguments['include_html'])) {
            $source = ['format' => $version->contentformat, 'html' => (string)$version->content];
        }
        return [
            'cmid' => (int)$cm->id,
            'name' => content_access::name($cm),
            'url' => content_access::url($cm),
            'pageid' => (int)$page->id,
            'title' => format_string($page->title, true, ['context' => $cm->context]),
            'timemodified' => (int)$page->timemodified,
            'version' => (int)$version->version,
        ] + $source + content_access::paginate_text(
            text::from_html($html),
            (int)($arguments['offset'] ?? 0),
            (int)($arguments['limit'] ?? self::DEFAULT_LIMIT)
        );
    }
}
