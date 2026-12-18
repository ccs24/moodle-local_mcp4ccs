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
 * Tool mcp4ccs_data_create.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\mcp\tool;

use cm_info;
use context;
use local_mcp4ccs\local\course_ref;
use local_mcp4ccs\local\data_fields;
use local_mcp\security\authenticated_identity;
use stdClass;

/**
 * Adds a Database activity with fields. Fields are added as on the fields page; the templates stay empty, so Moodle
 * uses its default templates, as after creating a Database in the browser.
 */
final class data_create extends activity_create_tool {
    /** @var int Most fields in one call. */
    private const MAX_FIELDS = 30;

    /**
     * Tool name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'mcp4ccs_data_create';
    }

    /**
     * Tool title.
     *
     * @return string
     */
    public function get_title(): string {
        return 'Create a Database activity with fields';
    }

    /**
     * Description.
     *
     * @return string
     */
    public function get_description(): string {
        return 'Use to add a Database activity with its fields to a course section. Field types: '
            . implode(', ', data_fields::TYPES) . '. menu, radiobutton, checkbox and multimenu need options. Field names '
            . 'must differ. approval: entries need approval by a teacher (default no). Add entries with '
            . 'mcp4ccs_data_add_entry. ' . course_ref::HINT;
    }

    /**
     * Module name.
     *
     * @return string
     */
    protected function module(): string {
        return 'data';
    }

    /**
     * Module properties.
     *
     * @return array
     */
    protected function module_properties(): array {
        return [
            'fields' => ['type' => 'array', 'minItems' => 1, 'maxItems' => self::MAX_FIELDS, 'items' => $this->object_schema([
                'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                'type' => ['type' => 'string', 'description' => 'One of: ' . implode(', ', data_fields::TYPES) . '.'],
                'description' => ['type' => 'string', 'maxLength' => 255],
                'required' => ['type' => 'boolean'],
                'options' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 100,
                    'description' => 'Options of menu, radiobutton, checkbox and multimenu.'],
            ], ['name', 'type'])],
            'approval' => ['type' => 'boolean', 'description' => 'Entries need approval. Default: false.'],
        ];
    }

    /**
     * Required module properties.
     *
     * @return string[]
     */
    protected function module_required(): array {
        return ['fields'];
    }

    /**
     * Template management is needed to add fields.
     *
     * @param array $arguments Arguments.
     * @return string[]
     */
    protected function extra_capabilities(array $arguments): array {
        return ['mod/data:managetemplates'];
    }

    /**
     * Validate the fields.
     *
     * @param array $arguments Arguments.
     * @param stdClass $course Course.
     * @param context $context Course context.
     * @return array
     */
    protected function check(array $arguments, stdClass $course, context $context): array {
        return [
            'fields' => data_fields::definitions($arguments['fields']),
            'approval' => !empty($arguments['approval']),
        ];
    }

    /**
     * Database settings with the defaults of its form.
     *
     * @param stdClass $info Module data.
     * @param array $arguments Arguments.
     * @param authenticated_identity $identity Caller.
     * @return void
     */
    protected function configure(stdClass $info, array $arguments, authenticated_identity $identity): void {
        $info->approval = empty($arguments['approval']) ? 0 : 1;
        $info->manageapproved = 1;
        $info->comments = 0;
        $info->requiredentries = 0;
        $info->requiredentriestoview = 0;
        $info->maxentries = 0;
        $info->timeavailablefrom = 0;
        $info->timeavailableto = 0;
        $info->timeviewfrom = 0;
        $info->timeviewto = 0;
        $info->rssarticles = 0;
        $info->assessed = 0;
    }

    /**
     * Add the fields as the fields page does.
     *
     * @param cm_info $cm New activity.
     * @param array $arguments Arguments.
     * @param authenticated_identity $identity Caller.
     * @return array
     */
    protected function after_create(cm_info $cm, array $arguments, authenticated_identity $identity): array {
        global $DB;
        data_fields::require_lib();
        $fields = [];
        foreach (data_fields::definitions($arguments['fields']) as $definition) {
            $data = $DB->get_record('data', ['id' => $cm->instance], '*', MUST_EXIST);
            $input = data_fields::field_input($definition);
            $field = data_get_field_new($definition['type'], $data);
            $errors = $field->validate($input);
            if ($errors) {
                throw self::invalid('fields', "The field \"{$definition['name']}\": " . implode(' ', $errors));
            }
            $field->define_field($input);
            $field->insert_field();
            data_append_new_field_to_templates($data, $input->name);
            $fields[] = ['id' => (int)$field->field->id, 'name' => $definition['name'], 'type' => $definition['type']];
        }
        return ['fields' => $fields];
    }
}
