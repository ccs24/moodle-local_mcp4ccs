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
 * Tool mcp4ccs_data_list.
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
use local_mcp4ccs\local\data_entries;

/**
 * Entries of a Database activity as field => value pairs.
 */
final class data_list extends base_tool {
    /** @var int Default entries per response. */
    private const DEFAULT_LIMIT = 20;

    /**
     * Tool name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'mcp4ccs_data_list';
    }

    /**
     * Tool title.
     *
     * @return string
     */
    public function get_title(): string {
        return 'Course: list Database entries';
    }

    /**
     * Tool description for the model.
     *
     * @return string
     */
    public function get_description(): string {
        return 'Use to browse or search a Database activity (shared collections such as case studies or examples): '
            . 'returns the fields and the entries the user may see as field => value pairs, without author names. '
            . 'search filters by text; paginated with offset (a multiple of limit) and next_offset.';
    }

    /**
     * Input schema.
     *
     * @return array
     */
    public function get_input_schema(): array {
        return $this->object_schema([
            'cmid' => ['type' => 'integer', 'minimum' => 1],
            'search' => ['type' => 'string', 'maxLength' => 255],
            'offset' => ['type' => 'integer', 'minimum' => 0],
            'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100,
                'description' => 'Default ' . self::DEFAULT_LIMIT . '.'],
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
     * List entries.
     *
     * @param array $arguments Arguments.
     * @param authenticated_identity $identity Caller.
     * @return array
     */
    public function execute(array $arguments, authenticated_identity $identity): array {
        $userid = (int)$identity->userid;
        $cm = content_access::require_cm((int)$arguments['cmid'], $userid);
        $data = data_entries::database($cm, $userid);
        $limit = (int)($arguments['limit'] ?? self::DEFAULT_LIMIT);
        $page = intdiv((int)($arguments['offset'] ?? 0), $limit);
        [$records, $total] = data_entries::search($cm, $data, trim((string)($arguments['search'] ?? '')), $page, $limit);
        $offset = $page * $limit;
        return [
            'cmid' => (int)$cm->id,
            'name' => content_access::name($cm),
            'url' => content_access::url($cm),
            'fields' => array_values(data_entries::fields($data)),
            'entries' => array_map(fn($r) => data_entries::export($data, $r), $records),
            'total' => $total,
            'offset' => $offset,
            'next_offset' => $offset + $limit < $total ? $offset + $limit : null,
        ];
    }
}
