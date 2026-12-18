<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace local_mcp4ccs;

/**
 * Class constants of the plugin use no global constants.
 *
 * PHP evaluates class constants when the class is first instantiated. A global constant from a library
 * that the request has not loaded (for example COMPLETION_* from completionlib.php) then throws an Error,
 * and local_mcp drops every tool of the provider. PHPUnit loads these libraries, so only this check finds it.
 *
 * @package    local_mcp4ccs
 * @copyright  2026 CCS Poland
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class class_constants_test extends \basic_testcase {
    /** @var string[] Global constants defined by PHP itself or always by Moodle setup. */
    private const ALWAYS_DEFINED = ['PARAM_', 'MUST_EXIST', 'IGNORE_MISSING', 'IGNORE_MULTIPLE', 'SITEID', 'PHP_', 'E_',
        'MATCH_', 'JSON_', 'SORT_', 'PREG_', 'ENT_', 'ARRAY_FILTER_', 'COUNT_', 'DIRECTORY_SEPARATOR', 'CONTEXT_', 'HOURSECS',
        'DAYSECS', 'MINSECS', 'WEEKSECS', 'YEARSECS', 'NULL', 'TRUE', 'FALSE'];

    /**
     * No class constant of the plugin refers to a global constant from an optional library.
     *
     * @return void
     */
    public function test_class_constants_use_no_library_constants(): void {
        $dir = \core_component::get_component_directory('local_mcp4ccs') . '/classes';
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            foreach (self::constant_references(file_get_contents($file->getPathname())) as $name) {
                $found[] = substr($file->getPathname(), strlen($dir) + 1) . ': ' . $name;
            }
        }
        $this->assertSame([], $found);
    }

    /**
     * Global constants used in the expressions of class constants.
     *
     * @param string $code PHP code.
     * @return string[]
     */
    private static function constant_references(string $code): array {
        $tokens = token_get_all($code);
        $names = [];
        $inconst = false;
        $previous = null;
        foreach ($tokens as $token) {
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            if (is_array($token) && $token[0] === T_CONST) {
                $inconst = true;
                $afterassign = false;
            } else if ($inconst && $token === ';') {
                $inconst = false;
            } else if ($inconst && $token === '=') {
                $afterassign = true;
            } else if (
                $inconst && $afterassign && is_array($token) && $token[0] === T_STRING
                    && preg_match('/^[A-Z][A-Z0-9_]*$/', $token[1])
                    && !(is_array($previous) && $previous[0] === T_DOUBLE_COLON)
            ) {
                $always = false;
                foreach (self::ALWAYS_DEFINED as $prefix) {
                    $always = $always || str_starts_with($token[1], $prefix);
                }
                if (!$always) {
                    $names[] = $token[1];
                }
            }
            $previous = $token;
        }
        return $names;
    }
}
