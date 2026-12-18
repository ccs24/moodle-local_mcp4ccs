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
 * Tool mcp4ccs_data_add_entry.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\mcp\tool;

use cm_info;
use context;
use local_mcp4ccs\local\activity_groups;
use local_mcp4ccs\local\activity_ref;
use local_mcp4ccs\local\data_fields;
use local_mcp4ccs\local\preview_labels;
use local_mcp\exception\api_exception;
use local_mcp\security\authenticated_identity;
use moodle_url;
use stdClass;

/**
 * Adds an entry to a Database by the path of the entry form (mod/data/edit.php).
 */
final class data_add_entry extends write_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'mcp4ccs_data_add_entry';
    }

    /**
     * Tool title.
     *
     * @return string
     */
    public function get_title(): string {
        return 'Add an entry to a Database activity';
    }

    /**
     * Description.
     *
     * @return string
     */
    public function get_description(): string {
        return 'Use to add one entry to a Database activity. values maps field names (see mcp4ccs_data_list) to values: '
            . 'text; a number for number fields; an address starting with https:// for url; YYYY-MM-DD for date; one '
            . 'option for menu and radiobutton; a list of options for checkbox and multimenu. Required fields must be '
            . 'given. groupid: group of the entry when the Database uses groups. The preview tells whether the entry '
            . 'needs approval.';
    }

    /**
     * Input schema.
     *
     * @return array
     */
    public function get_input_schema(): array {
        return $this->object_schema([
            'cmid' => ['type' => 'integer', 'minimum' => 1],
            'values' => ['type' => 'object', 'description' => 'Field name => value; a list for checkbox and multimenu.'],
            'groupid' => ['type' => 'integer', 'minimum' => 0],
        ], ['cmid', 'values']);
    }

    /**
     * Capability checked by local_mcp in the activity context.
     *
     * @return string
     */
    public function get_required_capability(): string {
        return 'mod/data:writeentry';
    }

    /**
     * A new entry replaces nothing.
     *
     * @return bool
     */
    public function is_destructive(): bool {
        return false;
    }

    /**
     * Activity context.
     *
     * @param array $arguments Arguments.
     * @return context
     */
    public function resolve_context(array $arguments): context {
        return activity_ref::context((int)$arguments['cmid']);
    }

    /**
     * Preview.
     *
     * @param array $arguments Arguments.
     * @param authenticated_identity $identity Caller.
     * @return array
     */
    protected function describe(array $arguments, authenticated_identity $identity): array {
        [$cm, $data, , , $groupname, $preview] = $this->prepare($arguments, (int)$identity->userid);
        return [
            'action' => 'add_database_entry',
            'course' => preview_labels::course($cm->get_course()),
            'database' => preview_labels::activity($cm),
            'group' => $groupname,
            'values' => $preview,
            'needs_approval' => self::needs_approval($data, $cm),
        ];
    }

    /**
     * Add the entry.
     *
     * @param array $arguments Arguments.
     * @param authenticated_identity $identity Caller.
     * @return array
     */
    public function execute(array $arguments, authenticated_identity $identity): array {
        global $DB;
        [$cm, $data, $fields, $groupid, , , $record] = $this->prepare($arguments, (int)$identity->userid);
        $processed = data_process_submission($data, $fields, $record);
        if (!$processed->validated) {
            $messages = array_merge($processed->generalnotifications, array_map(
                fn($name, $notes) => "$name: " . implode(' ', $notes),
                array_keys($processed->fieldnotifications),
                $processed->fieldnotifications
            ));
            throw self::invalid('values', 'Moodle refused the entry: ' . implode(' ', $messages));
        }
        $transaction = $DB->start_delegated_transaction();
        $recordid = (int)data_add_record($data, $groupid);
        data_add_fields_contents_to_new_record($data, $cm->context, $recordid, $fields, $record, $processed);
        $transaction->allow_commit();
        // The flag only matters when the Database requires approval.
        $approved = empty($data->approval) || (bool)$DB->get_field('data_records', 'approved', ['id' => $recordid]);
        return [
            'course' => preview_labels::course($cm->get_course()),
            'database' => preview_labels::activity($cm),
            'recordid' => $recordid,
            'approved' => $approved,
            'url' => (new moodle_url('/mod/data/view.php', ['d' => $data->id, 'rid' => $recordid]))->out(false),
        ];
    }

    /**
     * Activity, Database, fields, group and form data; checks access like the entry form.
     *
     * @param array $arguments Arguments.
     * @param int $userid Caller.
     * @return array{0: cm_info, 1: stdClass, 2: stdClass[], 3: int, 4: ?string, 5: array, 6: stdClass}
     * @throws api_exception
     */
    private function prepare(array $arguments, int $userid): array {
        global $DB;
        data_fields::require_lib();
        $cm = activity_ref::load((int)$arguments['cmid'], 'data', $userid);
        $data = $DB->get_record('data', ['id' => $cm->instance], '*', MUST_EXIST);
        $fields = $DB->get_records('data_fields', ['dataid' => $data->id], 'id');
        if (!$fields) {
            throw self::invalid('cmid', 'The Database has no fields yet.');
        }
        $mode = groups_get_activity_groupmode($cm);
        [$groupid, $groupname] = activity_groups::choose(
            $cm,
            isset($arguments['groupid']) ? (int)$arguments['groupid'] : null,
            fn(int $group) => data_user_can_add_entry($data, $group, $mode, $cm->context)
        );
        if (!data_user_can_add_entry($data, $groupid, $mode, $cm->context)) {
            throw new api_exception('permission_denied', 403, 'You cannot add entries to this Database now.');
        }
        $values = is_array($arguments['values']) ? $arguments['values'] : (array)$arguments['values'];
        [$record, $preview] = data_fields::entry($fields, $values);
        return [$cm, $data, $fields, $groupid, $groupname, $preview, $record];
    }

    /**
     * Whether the entry will wait for approval: data_add_record() approves entries of users who may approve.
     *
     * @param stdClass $data Database.
     * @param cm_info $cm Activity.
     * @return bool
     */
    private static function needs_approval(stdClass $data, cm_info $cm): bool {
        return !empty($data->approval) && !has_capability('mod/data:approve', $cm->context);
    }

    /**
     * Error for an invalid argument.
     *
     * @param string $path Argument.
     * @param string $message Message.
     * @return api_exception
     */
    private static function invalid(string $path, string $message): api_exception {
        return activity_create_tool::invalid($path, $message);
    }
}
