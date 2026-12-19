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
 * MCP tool provider, discovered automatically by local_mcp.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\mcp;

use local_mcp4ccs\local\tool_health;
use local_mcp4ccs\mcp\tool\course_completion_set;
use local_mcp4ccs\mcp\tool\course_create;
use local_mcp4ccs\mcp\tool\course_outline;
use local_mcp4ccs\mcp\tool\data_add_entry;
use local_mcp4ccs\mcp\tool\data_create;
use local_mcp4ccs\mcp\tool\data_list;
use local_mcp4ccs\mcp\tool\data_read;
use local_mcp4ccs\mcp\tool\deepengage_create;
use local_mcp4ccs\mcp\tool\deepengage_templates;
use local_mcp4ccs\mcp\tool\file_list;
use local_mcp4ccs\mcp\tool\file_read;
use local_mcp4ccs\mcp\tool\folder_create;
use local_mcp4ccs\mcp\tool\glossary_read;
use local_mcp4ccs\mcp\tool\grading_queue;
use local_mcp4ccs\mcp\tool\h5p_read;
use local_mcp4ccs\mcp\tool\lesson_read;
use local_mcp4ccs\mcp\tool\recording_read;
use local_mcp4ccs\mcp\tool\rubric_create;
use local_mcp4ccs\mcp\tool\rubric_grade;
use local_mcp4ccs\mcp\tool\scorm_read;
use local_mcp4ccs\mcp\tool\supervideo_create;
use local_mcp4ccs\mcp\tool\user_find;
use local_mcp4ccs\mcp\tool\whoami;
use local_mcp4ccs\mcp\tool\wiki_create;
use local_mcp4ccs\mcp\tool\wiki_list;
use local_mcp4ccs\mcp\tool\wiki_read;
use local_mcp4ccs\mcp\tool\wiki_save_page;
use local_mcp4ccs\mcp\tool\wiki_search;
use local_mcp\extension\read_provider_interface;
use local_mcp\extension\write_provider_interface;

/**
 * Registers the MCP tools of this plugin. WRITE tools extend write_tool.
 *
 * Each tool is built on its own: a tool that fails to build is left out and the others stay available. The failure is
 * reported by mcp4ccs_whoami (tools_health); local_mcp would otherwise drop every tool of the provider.
 */
final class provider implements read_provider_interface, write_provider_interface {
    /** @var string[] READ tool classes. A class with a static available() is listed only when it returns true. */
    public const READ_TOOLS = [
        whoami::class,
        course_outline::class,
        file_list::class,
        file_read::class,
        recording_read::class,
        h5p_read::class,
        scorm_read::class,
        lesson_read::class,
        data_list::class,
        data_read::class,
        glossary_read::class,
        wiki_list::class,
        wiki_read::class,
        wiki_search::class,
        user_find::class,
        grading_queue::class,
        deepengage_templates::class,
    ];

    /** @var string[] WRITE tool classes, filtered like READ_TOOLS (supervideo_create, deepengage_create). */
    public const WRITE_TOOLS = [
        course_create::class,
        rubric_create::class,
        rubric_grade::class,
        folder_create::class,
        course_completion_set::class,
        data_create::class,
        data_add_entry::class,
        wiki_create::class,
        wiki_save_page::class,
        supervideo_create::class,
        deepengage_create::class,
    ];

    /** @var array|null Tool classes replaced by a test: ['read' => [...], 'write' => [...]]. */
    private static ?array $testclasses = null;

    /**
     * Read tools exposed to local_mcp.
     *
     * @return \local_mcp\read\tool_interface[]
     */
    public function get_read_tools(): array {
        return array_values(array_filter(array_map([tool_health::class, 'build'], self::read_classes())));
    }

    /**
     * Write tools exposed to local_mcp.
     *
     * @return \local_mcp\write\tool_interface[]
     */
    public function get_write_tools(): array {
        return array_values(array_filter(array_map([tool_health::class, 'build'], self::write_classes())));
    }

    /**
     * READ tool classes.
     *
     * @return string[]
     */
    public static function read_classes(): array {
        return self::installed(self::$testclasses['read'] ?? self::READ_TOOLS);
    }

    /**
     * WRITE tool classes expected on this site.
     *
     * @return string[]
     */
    public static function write_classes(): array {
        return self::installed(self::$testclasses['write'] ?? self::WRITE_TOOLS);
    }

    /**
     * Leave out tools whose module is missing: classes with a static available() that returns false or fails.
     *
     * @param string[] $classes Tool classes.
     * @return string[]
     */
    private static function installed(array $classes): array {
        return array_values(array_filter($classes, fn($class) => !method_exists($class, 'available')
            || tool_health::guard(fn() => $class::available())));
    }

    /**
     * Replace the tool classes in a test; null restores them.
     *
     * @param array|null $classes ['read' => [...], 'write' => [...]].
     * @return void
     */
    public static function set_tool_classes_for_testing(?array $classes): void {
        if (!defined('PHPUNIT_TEST') || !PHPUNIT_TEST) {
            throw new \coding_exception('Only for tests.');
        }
        self::$testclasses = $classes;
    }
}
