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
 * Whether the tools of this plugin are registered in the current request.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\local;

use local_mcp4ccs\mcp\provider;
use Throwable;

/**
 * Compares the tools this plugin should provide with those local_mcp registered in this request.
 *
 * local_mcp logs a failing provider only to the server error log and keeps no result. This check runs in the same
 * request as the MCP call, so it sees what the connector sees, and builds each missing tool again to name the error.
 */
final class tool_health {
    /** @var int Longest error message. */
    private const MAX_MESSAGE = 200;

    /**
     * Build one tool; null when it fails.
     *
     * @param string $class Tool class.
     * @return object|null
     */
    public static function build(string $class): ?object {
        return self::guard(fn() => new $class()) ?: null;
    }

    /**
     * Run a function; false when it throws.
     *
     * @param callable $function Function.
     * @return mixed
     */
    public static function guard(callable $function) {
        try {
            return $function();
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * Health of the tools of this plugin.
     *
     * @return array
     */
    public static function check(): array {
        $expected = [];
        foreach (array_merge(provider::read_classes(), provider::write_classes()) as $class) {
            $expected[self::name($class)] = $class;
        }
        $registered = array_merge(
            array_keys(self::guard(fn() => \local_mcp\read\registry::get_tools()) ?: []),
            array_keys(self::guard(fn() => \local_mcp\write\registry::get_tools()) ?: [])
        );
        $missing = [];
        foreach ($expected as $name => $class) {
            if (!in_array($name, $registered, true)) {
                $missing[] = ['tool' => $name] + self::failure($class);
            }
        }
        return [
            'status' => $missing ? 'missing_tools' : 'ok',
            'expected' => array_keys($expected),
            'expected_count' => count($expected),
            'registered_count' => count($expected) - count($missing),
            'missing' => $missing,
        ];
    }

    /**
     * Tool name of a class: mcp4ccs_ and the short class name.
     *
     * @param string $class Tool class.
     * @return string
     */
    public static function name(string $class): string {
        return 'mcp4ccs_' . substr($class, strrpos($class, '\\') + 1);
    }

    /**
     * Why a tool is missing: the error of building it, or a note when it builds.
     *
     * @param string $class Tool class.
     * @return array
     */
    private static function failure(string $class): array {
        try {
            $tool = new $class();
            $tool->get_name();
        } catch (Throwable $e) {
            return ['error_class' => get_class($e), 'message' => self::clean($e->getMessage())];
        }
        return ['error_class' => null, 'message' => 'The tool builds, but local_mcp did not register it (name conflict or not '
            . 'supported on this site). See tool_provider_failed in the server log.'];
    }

    /**
     * Error message without file paths, shortened.
     *
     * @param string $message Message.
     * @return string
     */
    public static function clean(string $message): string {
        global $CFG;
        $message = str_replace([$CFG->dirroot, $CFG->dataroot], '[path]', $message);
        $message = preg_replace('~(?:[A-Za-z]:)?(?:[/\\\\][\w.@-]+){2,}[/\\\\]?~', '[path]', $message);
        return shorten_text(trim(preg_replace('~\s+~', ' ', $message)), self::MAX_MESSAGE);
    }
}
