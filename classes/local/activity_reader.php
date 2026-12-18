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
 * Activity of a given type for a reading tool.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\local;

use cm_info;
use local_mcp\exception\api_exception;

/**
 * Loads the activity of a reading tool: by cmid, optionally checked against the course (courseid or shortname).
 *
 * A missing activity, an activity in another course and one the user cannot read give the same error.
 */
final class activity_reader {
    /**
     * Input properties: cmid and the optional course.
     *
     * @return array
     */
    public static function properties(): array {
        $course = course_ref::properties();
        $course['courseid']['description'] = 'Optional: course id, checked against the activity.';
        $course['shortname']['description'] = 'Optional: course short name as the user wrote it, checked against the activity.';
        return ['cmid' => ['type' => 'integer', 'minimum' => 1]] + $course;
    }

    /**
     * The activity, readable by the user.
     *
     * @param array $arguments Arguments with cmid and optionally courseid or shortname.
     * @param string $modname Expected module.
     * @param int $userid User.
     * @return cm_info
     * @throws api_exception
     */
    public static function load(array $arguments, string $modname, int $userid): cm_info {
        global $DB;
        $cmid = (int)$arguments['cmid'];
        if (!$DB->record_exists('course_modules', ['id' => $cmid])) {
            throw new api_exception('permission_denied', 403);
        }
        $cm = content_access::require_cm($cmid, $userid);
        if (course_ref::given($arguments) && course_ref::id($arguments) !== (int)$cm->course) {
            throw new api_exception('permission_denied', 403);
        }
        if ($cm->modname !== $modname) {
            $message = "The activity $cmid is not a " . get_string('modulename', 'mod_' . $modname) . ' activity.';
            throw new api_exception('invalid_params', 400, $message, ['path' => 'arguments.cmid', 'reason' => $message]);
        }
        return $cm;
    }
}
