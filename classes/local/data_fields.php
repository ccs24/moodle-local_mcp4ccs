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
 * Fields of a Database activity written through MCP.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\local;

use core_text;
use local_mcp4ccs\mcp\tool\activity_create_tool;
use local_mcp\exception\api_exception;
use stdClass;

/**
 * Field definitions as the field page of the Database builds them, and entry values as the entry form sends them.
 */
final class data_fields {
    /** @var string[] Supported field types. */
    public const TYPES = ['text', 'textarea', 'number', 'url', 'date', 'menu', 'radiobutton', 'checkbox', 'multimenu'];

    /** @var string[] Types with a list of options. */
    public const OPTION_TYPES = ['menu', 'radiobutton', 'checkbox', 'multimenu'];

    /** @var string[] Types that take several values. */
    public const MULTI_TYPES = ['checkbox', 'multimenu'];

    /**
     * Load the Database libraries.
     *
     * @return void
     */
    public static function require_lib(): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/data/lib.php');
        require_once($CFG->dirroot . '/mod/data/locallib.php');
    }

    /**
     * Validate field definitions and return them normalised: name, type, description, required, options.
     *
     * @param array $fields Field arguments.
     * @return array[]
     * @throws api_exception
     */
    public static function definitions(array $fields): array {
        $out = [];
        $seen = [];
        foreach (array_values($fields) as $i => $field) {
            $path = "fields/$i";
            $name = trim(clean_param((string)($field['name'] ?? ''), PARAM_TEXT));
            if ($name === '') {
                throw activity_create_tool::invalid("$path/name", 'A field has no name.');
            }
            $key = core_text::strtolower($name);
            if (isset($seen[$key])) {
                throw activity_create_tool::invalid("$path/name", "Two fields are named \"$name\". Field names must differ "
                    . '(case is ignored).');
            }
            $seen[$key] = true;
            $type = (string)($field['type'] ?? '');
            if (!in_array($type, self::TYPES, true)) {
                throw activity_create_tool::invalid("$path/type", "The field \"$name\" has the type \"$type\", which is not "
                    . 'supported. Supported types: ' . implode(', ', self::TYPES) . '. File, picture and map fields are added '
                    . 'in Moodle in the browser.');
            }
            $options = self::options($field['options'] ?? null, $type, $name, "$path/options");
            $out[] = [
                'name' => $name,
                'type' => $type,
                'description' => trim(clean_param((string)($field['description'] ?? ''), PARAM_TEXT)),
                'required' => !empty($field['required']),
                'options' => $options,
            ];
        }
        return $out;
    }

    /**
     * Options of a field.
     *
     * @param mixed $options Argument.
     * @param string $type Type.
     * @param string $name Field name.
     * @param string $path Argument path.
     * @return string[]
     * @throws api_exception
     */
    private static function options($options, string $type, string $name, string $path): array {
        if (!in_array($type, self::OPTION_TYPES, true)) {
            if (!empty($options)) {
                throw activity_create_tool::invalid($path, "The field \"$name\" ($type) takes no options.");
            }
            return [];
        }
        $out = [];
        foreach ((array)$options as $option) {
            $option = trim(str_replace(["\r", "\n"], ' ', clean_param((string)$option, PARAM_TEXT)));
            if ($option === '') {
                throw activity_create_tool::invalid($path, "The field \"$name\" has an empty option.");
            }
            if (in_array($option, $out, true)) {
                throw activity_create_tool::invalid($path, "The field \"$name\" has the option \"$option\" twice.");
            }
            $out[] = $option;
        }
        if (!$out) {
            throw activity_create_tool::invalid($path, "The field \"$name\" ($type) needs at least one option.");
        }
        return $out;
    }

    /**
     * Input of the field page for a definition, with the defaults of its form.
     *
     * @param array $definition Normalised definition.
     * @return stdClass
     */
    public static function field_input(array $definition): stdClass {
        $input = (object)[
            'name' => $definition['name'],
            'description' => $definition['description'],
            'required' => $definition['required'] ? 1 : 0,
        ];
        if ($definition['options']) {
            $input->param1 = implode("\n", $definition['options']);
        }
        if ($definition['type'] === 'textarea') {
            $input->param2 = 60;
            $input->param3 = 35;
            $input->param4 = 1;
            $input->param5 = 0;
        }
        return $input;
    }

    /**
     * Entry values as the entry form sends them, validated per field.
     *
     * @param stdClass[] $fields Field records of the Database.
     * @param array $values Field name => value.
     * @return array{0: stdClass, 1: array} Form data and the preview of the values.
     * @throws api_exception
     */
    public static function entry(array $fields, array $values): array {
        $byname = [];
        foreach ($fields as $field) {
            $byname[core_text::strtolower($field->name)] = $field;
        }
        $given = [];
        foreach ($values as $name => $value) {
            $key = core_text::strtolower(trim((string)$name));
            if (!isset($byname[$key])) {
                throw activity_create_tool::invalid("values/$name", "The Database has no field \"$name\". Fields: "
                    . implode(', ', array_map(fn($f) => $f->name, $fields)) . '.');
            }
            $given[(int)$byname[$key]->id] = $value;
        }
        $record = new stdClass();
        $preview = [];
        foreach ($fields as $field) {
            $id = (int)$field->id;
            $value = $given[$id] ?? null;
            $empty = $value === null || $value === '' || $value === [];
            if (!in_array($field->type, self::TYPES, true)) {
                if (!$empty || $field->required) {
                    throw activity_create_tool::invalid("values/{$field->name}", "The field \"{$field->name}\" ({$field->type}) "
                        . 'cannot be filled through MCP. Add the entry in Moodle in the browser.');
                }
                continue;
            }
            if ($empty) {
                if ($field->required) {
                    throw activity_create_tool::invalid("values/{$field->name}", "The field \"{$field->name}\" is required.");
                }
                continue;
            }
            $preview[] = ['field' => $field->name, 'type' => $field->type,
                'value' => self::fill($record, $field, $value)];
        }
        if (!$preview) {
            throw activity_create_tool::invalid('values', 'The entry has no values.');
        }
        return [$record, $preview];
    }

    /**
     * Put one value into the form data.
     *
     * @param stdClass $record Form data.
     * @param stdClass $field Field record.
     * @param mixed $value Value.
     * @return string|string[] Value shown in the preview.
     * @throws api_exception
     */
    private static function fill(stdClass $record, stdClass $field, $value) {
        $id = (int)$field->id;
        $name = $field->name;
        $path = "values/$name";
        $options = array_map('trim', explode("\n", (string)$field->param1));
        if (in_array($field->type, self::MULTI_TYPES, true)) {
            $list = array_values(array_unique(array_map(fn($v) => trim((string)$v), is_array($value) ? $value : [$value])));
            foreach ($list as $item) {
                if (!in_array($item, $options, true)) {
                    throw activity_create_tool::invalid($path, "\"$item\" is not an option of \"$name\". Options: "
                        . implode(', ', $options) . '.');
                }
            }
            $record->{"field_$id"} = $list;
            return $list;
        }
        if (!is_scalar($value)) {
            throw activity_create_tool::invalid($path, "The field \"$name\" takes one value.");
        }
        $text = trim((string)$value);
        switch ($field->type) {
            case 'number':
                if (!is_numeric($text)) {
                    throw activity_create_tool::invalid($path, "\"$text\" is not a number (field \"$name\").");
                }
                $record->{"field_$id"} = $text;
                return $text;
            case 'url':
                if (!preg_match('~^https?://~i', $text) || clean_param($text, PARAM_URL) !== $text) {
                    throw activity_create_tool::invalid($path, "\"$text\" is not a web address starting with http:// or "
                        . "https:// (field \"$name\").");
                }
                $record->{"field_{$id}_0"} = $text;
                return $text;
            case 'date':
                if (!preg_match('~^(\d{4})-(\d{2})-(\d{2})$~', $text, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
                    throw activity_create_tool::invalid($path, "\"$text\" is not a date in the form YYYY-MM-DD (field \"$name\").");
                }
                $record->{"field_{$id}_day"} = (int)$m[3];
                $record->{"field_{$id}_month"} = (int)$m[2];
                $record->{"field_{$id}_year"} = (int)$m[1];
                return $text;
            case 'menu':
            case 'radiobutton':
                if (!in_array($text, $options, true)) {
                    throw activity_create_tool::invalid($path, "\"$text\" is not an option of \"$name\". Options: "
                        . implode(', ', $options) . '.');
                }
                $record->{"field_$id"} = $text;
                return $text;
            case 'textarea':
                $html = activity_create_tool::html($text);
                $record->{"field_$id"} = $html;
                $record->{"field_{$id}_content1"} = FORMAT_HTML;
                return shorten_text(html_to_text($html, 0, false), 200);
            default:
                $record->{"field_$id"} = $text;
                return $text;
        }
    }
}
