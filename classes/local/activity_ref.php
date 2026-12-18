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
 * Activity named by cmid in a WRITE tool.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\local;

use cm_info;
use context_module;
use local_mcp\exception\api_exception;

/**
 * Loads an activity of one module that the user can see. A missing activity fails like a hidden one.
 */
final class activity_ref {
    /**
     * Module context of an existing activity, for resolve_context().
     *
     * @param int $cmid Course module id.
     * @return context_module
     * @throws api_exception
     */
    public static function context(int $cmid): context_module {
        $context = context_module::instance($cmid, IGNORE_MISSING);
        if (!$context) {
            throw new api_exception('permission_denied', 403);
        }
        return $context;
    }

    /**
     * Activity of the module, available to the user.
     *
     * @param int $cmid Course module id.
     * @param string $modname Expected module.
     * @param int $userid User.
     * @return cm_info
     * @throws api_exception
     */
    public static function load(int $cmid, string $modname, int $userid): cm_info {
        global $DB;
        $courseid = $DB->get_field('course_modules', 'course', ['id' => $cmid]);
        if (!$courseid) {
            throw new api_exception('permission_denied', 403);
        }
        $cm = get_fast_modinfo($courseid, $userid)->get_cm($cmid);
        if (!$cm->uservisible || $cm->deletioninprogress) {
            throw new api_exception('permission_denied', 403);
        }
        if ($cm->modname !== $modname) {
            $message = "The activity $cmid is not a " . get_string('modulename', 'mod_' . $modname) . ' activity.';
            throw new api_exception('invalid_params', 400, $message, ['path' => 'cmid', 'reason' => $message], $message);
        }
        return $cm;
    }
}
