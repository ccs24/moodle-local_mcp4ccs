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
 * Group of a write in an activity with groups.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\local;

use cm_info;
use local_mcp4ccs\mcp\tool\activity_create_tool;
use local_mcp\exception\api_exception;

/**
 * Chooses the group of a new entry or page. The module decides who may write in a group; without a groupid the only
 * group the user may write in is used, else the user must choose.
 */
final class activity_groups {
    /**
     * Group id and its name, or 0 and null when the activity has no groups or the write is for all participants.
     *
     * @param cm_info $cm Activity.
     * @param int|null $groupid Argument.
     * @param callable $canuse Function (int $groupid): bool of the module.
     * @return array{0: int, 1: ?string}
     * @throws api_exception
     */
    public static function choose(cm_info $cm, ?int $groupid, callable $canuse): array {
        $mode = groups_get_activity_groupmode($cm);
        if ($mode == NOGROUPS) {
            if ($groupid) {
                throw activity_create_tool::invalid('groupid', 'The activity does not use groups. Omit groupid.');
            }
            return [0, null];
        }
        $groups = groups_get_all_groups($cm->course, 0, $cm->groupingid);
        if ($groupid !== null) {
            if ($groupid !== 0 && !isset($groups[$groupid])) {
                throw activity_create_tool::invalid('groupid', "The activity has no group $groupid. "
                    . self::list($groups, $canuse));
            }
            if (!$canuse($groupid)) {
                throw new api_exception('permission_denied', 403, 'You cannot write in this group.');
            }
            return [$groupid, $groupid ? format_string($groups[$groupid]->name) : null];
        }
        $usable = array_filter($groups, fn($group) => $canuse((int)$group->id));
        if (count($usable) === 1) {
            $group = reset($usable);
            return [(int)$group->id, format_string($group->name)];
        }
        if (!$usable && $canuse(0)) {
            return [0, null];
        }
        if (!$usable) {
            throw new api_exception('permission_denied', 403, 'You are in no group of this activity.');
        }
        throw activity_create_tool::invalid('groupid', 'The activity uses groups. Give groupid. ' . self::list($groups, $canuse));
    }

    /**
     * Groups the user may write in.
     *
     * @param array $groups Groups.
     * @param callable $canuse Check.
     * @return string
     */
    private static function list(array $groups, callable $canuse): string {
        $names = [];
        foreach ($groups as $group) {
            if ($canuse((int)$group->id)) {
                $names[] = $group->id . ' ' . format_string($group->name);
            }
        }
        if ($canuse(0)) {
            $names[] = '0 all participants';
        }
        return $names ? 'You can write in: ' . implode(', ', $names) . '.' : 'You can write in no group.';
    }
}
