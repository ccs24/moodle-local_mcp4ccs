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
 * Readable labels for previews of WRITE tools.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\local;

use cm_info;
use context;
use context_course;
use context_coursecat;
use core_course_category;
use core_user;
use stdClass;

/**
 * Describes the objects a WRITE tool is about to change by name, so that the user can check the preview.
 *
 * Every preview of a mcp4ccs WRITE tool uses these labels instead of bare ids.
 */
final class preview_labels {
    /**
     * Category with the names of its visible parents.
     *
     * @param int $categoryid Category id.
     * @return array{id: int, name: string}
     */
    public static function category(int $categoryid): array {
        $category = core_course_category::get($categoryid, MUST_EXIST, true);
        $names = [];
        foreach ([...$category->get_parents(), $categoryid] as $id) {
            $item = (int)$id === $categoryid ? $category : core_course_category::get($id, IGNORE_MISSING);
            if ($item) {
                $names[] = self::plain($item->name, context_coursecat::instance($id));
            }
        }
        return ['id' => $categoryid, 'name' => implode(' / ', $names)];
    }

    /**
     * Course.
     *
     * @param stdClass $course Course record.
     * @return array{id: int, fullname: string, shortname: string}
     */
    public static function course(stdClass $course): array {
        $context = context_course::instance($course->id);
        return [
            'id' => (int)$course->id,
            'fullname' => self::plain($course->fullname, $context),
            'shortname' => self::plain($course->shortname, $context),
        ];
    }

    /**
     * User.
     *
     * @param int $userid User id.
     * @param context|null $context Context that decides whether the full name may be shown.
     * @return array{id: int, fullname: string}
     */
    public static function user(int $userid, ?context $context = null): array {
        $override = $context !== null && has_capability('moodle/site:viewfullnames', $context);
        return ['id' => $userid, 'fullname' => fullname(core_user::get_user($userid, '*', MUST_EXIST), $override)];
    }

    /**
     * Activity.
     *
     * @param cm_info $cm Activity.
     * @return array{cmid: int, name: string, type: string}
     */
    public static function activity(cm_info $cm): array {
        return ['cmid' => (int)$cm->id, 'name' => self::plain($cm->name, $cm->context), 'type' => $cm->modname];
    }

    /**
     * Role, with the name used in the course when a course context is given.
     *
     * @param int $roleid Role id.
     * @param context|null $context Context.
     * @return array{id: int, name: string}
     */
    public static function role(int $roleid, ?context $context = null): array {
        global $DB;
        $role = $DB->get_record('role', ['id' => $roleid], '*', MUST_EXIST);
        return ['id' => $roleid, 'name' => role_get_name($role, $context, ROLENAME_ALIAS)];
    }

    /**
     * Formatted name without HTML escaping.
     *
     * @param string $name Raw name.
     * @param context $context Context.
     * @return string
     */
    private static function plain(string $name, context $context): string {
        return format_string($name, true, ['context' => $context, 'escape' => false]);
    }
}
