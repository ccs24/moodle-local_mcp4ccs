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

use local_mcp4ccs\mcp\tool\course_completion_set;
use local_mcp4ccs\mcp\tool\course_create;
use local_mcp4ccs\mcp\tool\course_outline;
use local_mcp4ccs\mcp\tool\data_add_entry;
use local_mcp4ccs\mcp\tool\data_create;
use local_mcp4ccs\mcp\tool\data_list;
use local_mcp4ccs\mcp\tool\data_read;
use local_mcp4ccs\mcp\tool\file_list;
use local_mcp4ccs\mcp\tool\file_read;
use local_mcp4ccs\mcp\tool\folder_create;
use local_mcp4ccs\mcp\tool\glossary_read;
use local_mcp4ccs\mcp\tool\grading_queue;
use local_mcp4ccs\mcp\tool\h5p_read;
use local_mcp4ccs\mcp\tool\recording_read;
use local_mcp4ccs\mcp\tool\rubric_create;
use local_mcp4ccs\mcp\tool\rubric_grade;
use local_mcp4ccs\mcp\tool\supervideo_create;
use local_mcp4ccs\mcp\tool\user_find;
use local_mcp4ccs\mcp\tool\whoami;
use local_mcp4ccs\mcp\tool\wiki_create;
use local_mcp4ccs\mcp\tool\wiki_list;
use local_mcp4ccs\mcp\tool\wiki_read;
use local_mcp4ccs\mcp\tool\wiki_save_page;
use local_mcp\extension\read_provider_interface;
use local_mcp\extension\write_provider_interface;

/**
 * Registers the MCP tools of this plugin. WRITE tools extend write_tool.
 */
final class provider implements read_provider_interface, write_provider_interface {
    /**
     * Read tools exposed to local_mcp.
     *
     * @return \local_mcp\read\tool_interface[]
     */
    public function get_read_tools(): array {
        return [
            new whoami(),
            new course_outline(),
            new file_list(),
            new file_read(),
            new recording_read(),
            new h5p_read(),
            new data_list(),
            new data_read(),
            new glossary_read(),
            new wiki_list(),
            new wiki_read(),
            new user_find(),
            new grading_queue(),
        ];
    }

    /**
     * WRITE tools exposed to local_mcp.
     *
     * @return \local_mcp\write\tool_interface[]
     */
    public function get_write_tools(): array {
        $tools = [
            new course_create(),
            new rubric_create(),
            new rubric_grade(),
            new folder_create(),
            new course_completion_set(),
            new data_create(),
            new data_add_entry(),
            new wiki_create(),
            new wiki_save_page(),
        ];
        if (supervideo_create::available()) {
            $tools[] = new supervideo_create();
        }
        return $tools;
    }
}
