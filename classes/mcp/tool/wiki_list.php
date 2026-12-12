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
        return 'Use to see which pages a Wiki activity has: returns the subwikis the user can view (per group, or the '
            . 'user\'s own in an individual wiki) with page titles and pageid for mcp4ccs_wiki_read.';
    }

    /**
     * Input schema.
     *
     * @return array
     */
    public function get_input_schema(): array {
        return $this->object_schema(['cmid' => ['type' => 'integer', 'minimum' => 1]], ['cmid']);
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
        return [
            'cmid' => (int)$cm->id,
            'name' => content_access::name($cm),
            'url' => content_access::url($cm),
            'mode' => $wiki->wikimode,
            'subwikis' => wiki_pages::subwikis($cm, $wiki, $userid),
        ];
    }
}
