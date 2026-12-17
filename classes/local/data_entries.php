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
 * Database (mod_data) entries for MCP tools.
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

require_once($CFG->dirroot . '/mod/data/lib.php');
require_once($CFG->dirroot . '/mod/data/locallib.php');

/**
 * Reads entries through mod_data's own logic (the internals behind mod_data_get_entries / mod_data_search_entries):
 * data_require_time_available(), data_search_entries() for lists (approval, group mode, required entries before
 * viewing others) and data_can_view_record() plus the required-entries rule for single entries.
 * Author names are never returned; values are plain text marked as untrusted content.
 * mod_data functions use the global $USER, which local_mcp sets to the token owner.
 */
final class data_entries {
    /**
     * Database record and checks common to both tools.
     *
     * @param cm_info $cm Activity the user may read.
     * @param int $userid User.
     * @return stdClass Database record.
     * @throws api_exception
     */
    public static function database(cm_info $cm, int $userid): stdClass {
        global $DB;
        if ($cm->modname !== 'data') {
            throw new api_exception(
                'invalid_params',
                400,
                'Not a Database activity.',
                ['path' => 'arguments.cmid', 'reason' => 'not a Database activity']
            );
        }
        if (!has_capability('mod/data:viewentry', $cm->context, $userid)) {
            throw new api_exception('permission_denied', 403);
        }
        $data = $DB->get_record('data', ['id' => $cm->instance], '*', MUST_EXIST);
        [$available] = data_get_time_availability_status($data, self::can_manage($cm, $userid), $cm->context);
        if (!$available) {
            throw new api_exception('permission_denied', 403);
        }
        return $data;
    }

    /**
     * Visible entries, paginated.
     *
     * @param cm_info $cm Activity.
     * @param stdClass $data Database.
     * @param string $search Simple search text.
     * @param int $page Page (0-based).
     * @param int $perpage Entries per page.
     * @return array{0: stdClass[], 1: int} Records and total count.
     */
    public static function search(cm_info $cm, stdClass $data, string $search, int $page, int $perpage): array {
        $group = groups_get_activity_groupmode($cm) ? (int)groups_get_activity_group($cm) : 0;
        [$records, , $totalcount] = data_search_entries(
            $data,
            $cm,
            $cm->context,
            'list',
            $group,
            $search,
            null,
            null,
            $page,
            $perpage
        );
        return [array_values($records), (int)$totalcount];
    }

    /**
     * One entry the user may view.
     *
     * @param cm_info $cm Activity.
     * @param stdClass $data Database.
     * @param int $recordid Entry id.
     * @param int $userid User.
     * @return stdClass
     * @throws api_exception
     */
    public static function record(cm_info $cm, stdClass $data, int $recordid, int $userid): stdClass {
        global $DB;
        $record = $DB->get_record('data_records', ['id' => $recordid, 'dataid' => $data->id]);
        if (!$record || !self::can_view($cm, $data, $record, $userid)) {
            // One error for both cases: the caller must not learn that an inaccessible entry exists.
            throw new api_exception('not_found', 404);
        }
        return $record;
    }

    /**
     * Whether the user may view an entry: approval, group mode and required entries.
     *
     * @param cm_info $cm Activity.
     * @param stdClass $data Database.
     * @param stdClass $record Entry.
     * @param int $userid User.
     * @return bool
     */
    private static function can_view(cm_info $cm, stdClass $data, stdClass $record, int $userid): bool {
        $canmanage = self::can_manage($cm, $userid);
        $group = groups_get_activity_groupmode($cm) ? (int)groups_get_activity_group($cm) : 0;
        $visible = data_can_view_record($data, $record, $group, $canmanage)
            && (!$record->groupid || groups_group_visible($record->groupid, $cm->get_course(), $cm));
        $own = (int)$record->userid === $userid;
        return $visible && ($own || !data_get_entries_left_to_view($data, data_numentries($data, $userid), $canmanage));
    }

    /**
     * Field names and types.
     *
     * @param stdClass $data Database.
     * @return array<int, array{name: string, type: string, description: string}>
     */
    public static function fields(stdClass $data): array {
        global $DB;
        $out = [];
        foreach ($DB->get_records('data_fields', ['dataid' => $data->id], 'id') as $field) {
            $out[(int)$field->id] = ['name' => $field->name, 'type' => $field->type,
                'description' => (string)$field->description];
        }
        return $out;
    }

    /**
     * Entry as field name => plain text value. Files and pictures give file names only.
     *
     * @param stdClass $data Database.
     * @param stdClass $record Entry.
     * @return array
     */
    public static function values(stdClass $data, stdClass $record): array {
        global $DB;
        $contents = $DB->get_records('data_content', ['recordid' => $record->id], '', 'fieldid, id, content, content1');
        $values = [];
        foreach ($DB->get_records('data_fields', ['dataid' => $data->id], 'id') as $fieldrecord) {
            $content = $contents[$fieldrecord->id] ?? null;
            if ($content === null || $content->content === null || $content->content === '') {
                continue;
            }
            $field = data_get_field($fieldrecord, $data);
            $raw = $field->text_export_supported() ? (string)$field->export_text_value($content) : (string)$content->content;
            $raw = match ($fieldrecord->type) {
                'date' => userdate((int)$content->content, get_string('strftimedate', 'langconfig')),
                'checkbox', 'multimenu' => str_replace('##', ', ', $raw),
                default => $raw,
            };
            $values[$fieldrecord->name] = text::from_html($raw);
        }
        return $values;
    }

    /**
     * Entry as returned by the tools.
     *
     * @param stdClass $data Database.
     * @param stdClass $record Entry.
     * @return array
     */
    public static function export(stdClass $data, stdClass $record): array {
        return [
            'recordid' => (int)$record->id,
            'timecreated' => (int)$record->timecreated,
            'timemodified' => (int)$record->timemodified,
            'fields' => (object)self::values($data, $record),
        ];
    }

    /**
     * Whether the user manages entries.
     *
     * @param cm_info $cm Activity.
     * @param int $userid User.
     * @return bool
     */
    private static function can_manage(cm_info $cm, int $userid): bool {
        return has_capability('mod/data:manageentries', $cm->context, $userid);
    }
}
