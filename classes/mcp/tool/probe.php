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
 * M0 verification tool: minimal read tool checking discovery and permissions.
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
use moodle_url;

/**
 * Return basic metadata of one activity the user can see. Temporary tool for stage M0.
 */
final class probe extends base_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'mcp4ccs_probe';
    }

    /**
     * Tool title.
     *
     * @return string
     */
    public function get_title(): string {
        return 'CCS: activity probe';
    }

    /**
     * Tool description for the model.
     *
     * @return string
     */
    public function get_description(): string {
        return 'Diagnostic tool. Use only to check that CCS course tools are available: '
            . 'returns the name, type and URL of one course activity identified by cmid.';
    }

    /**
     * Input schema.
     *
     * @return array
     */
    public function get_input_schema(): array {
        return $this->object_schema(['cmid' => ['type' => 'integer', 'minimum' => 1]], ['cmid']);
    }

    /**
     * Capability checked by local_mcp in the resolved context.
     *
     * @return string
     */
    public function get_required_capability(): string {
        return 'local/mcp4ccs:readcontent';
    }

    /**
     * Module context of the requested activity.
     *
     * @param array $arguments Tool arguments.
     * @return context
     */
    public function resolve_context(array $arguments): context {
        return context_module::instance((int)$arguments['cmid'], MUST_EXIST);
    }

    /**
     * Return activity metadata after visibility and module view checks.
     *
     * @param array $arguments Tool arguments.
     * @param authenticated_identity $identity Caller.
     * @return array
     */
    public function execute(array $arguments, authenticated_identity $identity): array {
        $cmid = (int)$arguments['cmid'];
        [$course, $cm] = get_course_and_cm_from_cmid($cmid);
        $cm = get_fast_modinfo($course, $identity->userid)->get_cm($cmid);
        $context = context_module::instance($cmid);
        if (!$cm->uservisible || !has_capability('mod/' . $cm->modname . ':view', $context, $identity->userid)) {
            throw new api_exception('permission_denied', 403);
        }
        $url = $cm->url ?? new moodle_url('/course/view.php', ['id' => $course->id]);
        return [
            'cmid' => (int)$cm->id,
            'name' => format_string($cm->name, true, ['context' => $context]),
            'modname' => $cm->modname,
            'url' => $url->out(false),
        ];
    }
}
