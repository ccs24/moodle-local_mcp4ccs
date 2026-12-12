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
 * Tool mcp4ccs_glossary_read.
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

/**
 * Approved glossary entries: concept, aliases and definition, without authors.
 */
final class glossary_read extends base_tool {
    /** @var int Default entries per response. */
    private const DEFAULT_LIMIT = 50;

    /**
     * Tool name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'mcp4ccs_glossary_read';
    }

    /**
     * Tool title.
     *
     * @return string
     */
    public function get_title(): string {
        return 'Course: read glossary';
    }

    /**
     * Tool description for the model.
     *
     * @return string
     */
    public function get_description(): string {
        return 'Use to look up course terminology: returns approved entries of a Glossary activity (concept, aliases, '
            . 'definition as text), alphabetically. search matches concept, alias or definition. Paginated (offset, limit).';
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
            'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200,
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
     * Read entries.
     *
     * Entries of a main glossary include those exported from secondary glossaries (sourceglossaryid),
     * as on the glossary page. Only approved entries are returned, including the user's own.
     *
     * @param array $arguments Arguments.
     * @param authenticated_identity $identity Caller.
     * @return array
     */
    public function execute(array $arguments, authenticated_identity $identity): array {
        global $DB;
        $cm = content_access::require_cm((int)$arguments['cmid'], (int)$identity->userid);
        if ($cm->modname !== 'glossary') {
            throw new api_exception(
                'invalid_params',
                400,
                'Not a Glossary activity.',
                ['path' => 'arguments.cmid', 'reason' => 'not a Glossary activity']
            );
        }
        $params = ['g1' => $cm->instance, 'g2' => $cm->instance];
        $where = '(e.glossaryid = :g1 OR e.sourceglossaryid = :g2) AND e.approved = 1';
        $search = trim((string)($arguments['search'] ?? ''));
        if ($search !== '') {
            $like = '%' . $DB->sql_like_escape($search) . '%';
            $where .= ' AND (' . $DB->sql_like('e.concept', ':s1', false) . ' OR ' . $DB->sql_like('e.definition', ':s2', false)
                . ' OR EXISTS (SELECT 1 FROM {glossary_alias} a WHERE a.entryid = e.id AND '
                . $DB->sql_like('a.alias', ':s3', false) . '))';
            $params += ['s1' => $like, 's2' => $like, 's3' => $like];
        }
        $total = $DB->count_records_sql("SELECT COUNT(1) FROM {glossary_entries} e WHERE $where", $params);
        $offset = (int)($arguments['offset'] ?? 0);
        $limit = (int)($arguments['limit'] ?? self::DEFAULT_LIMIT);
        $entries = $DB->get_records_sql("SELECT e.id, e.concept, e.definition, e.definitionformat
                                            FROM {glossary_entries} e
                                           WHERE $where
                                        ORDER BY e.concept, e.id", $params, $offset, $limit);
        $aliases = [];
        if ($entries) {
            [$insql, $inparams] = $DB->get_in_or_equal(array_keys($entries));
            foreach ($DB->get_records_select('glossary_alias', "entryid $insql", $inparams, 'alias') as $alias) {
                $aliases[$alias->entryid][] = $alias->alias;
            }
        }
        $out = [];
        foreach ($entries as $entry) {
            $definition = format_text(
                $entry->definition,
                $entry->definitionformat,
                ['context' => $cm->context, 'filter' => false]
            );
            $out[] = [
                'entryid' => (int)$entry->id,
                'concept' => format_string($entry->concept, true, ['context' => $cm->context]),
                'aliases' => $aliases[$entry->id] ?? [],
                'definition' => text::from_html($definition),
            ];
        }
        return [
            'cmid' => (int)$cm->id,
            'name' => content_access::name($cm),
            'url' => content_access::url($cm),
            'entries' => $out,
            'total' => $total,
            'offset' => $offset,
            'next_offset' => $offset + $limit < $total ? $offset + $limit : null,
        ];
    }
}
