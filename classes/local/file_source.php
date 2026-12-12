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
 * File areas exposed by the file tools.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\local;

use cm_info;
use stored_file;

/**
 * Which file areas of which activities may be listed and read, and which items in them the user can see.
 */
final class file_source {
    /** @var array<string, string[]> File areas per module name. */
    public const AREAS = [
        'resource' => ['content'],
        'folder' => ['content'],
        'page' => ['content', 'intro'],
        'book' => ['chapter', 'intro'],
        'label' => ['intro'],
        'assign' => ['introattachment'],
    ];

    /**
     * Files of an activity the user may read. The caller must have checked content_access::can_read().
     *
     * @param cm_info $cm Activity.
     * @param int $userid User id.
     * @return stored_file[]
     */
    public static function files_for_cm(cm_info $cm, int $userid): array {
        $files = [];
        $fs = get_file_storage();
        foreach (self::AREAS[$cm->modname] ?? [] as $area) {
            $allowed = self::allowed_itemids($cm, $area, $userid);
            if ($allowed === []) {
                continue;
            }
            $areafiles = $fs->get_area_files(
                $cm->context->id,
                'mod_' . $cm->modname,
                $area,
                false,
                'itemid, filepath, filename',
                false
            );
            foreach ($areafiles as $file) {
                if ($allowed === null || in_array((int)$file->get_itemid(), $allowed, true)) {
                    $files[] = $file;
                }
            }
        }
        return $files;
    }

    /**
     * Whether a stored file belongs to an area of the activity that the user may read.
     *
     * @param cm_info $cm Activity.
     * @param stored_file $file File.
     * @param int $userid User id.
     * @return bool
     */
    public static function is_allowed(cm_info $cm, stored_file $file, int $userid): bool {
        if (
            $file->is_directory() || (int)$file->get_contextid() !== (int)$cm->context->id
                || $file->get_component() !== 'mod_' . $cm->modname
                || !in_array($file->get_filearea(), self::AREAS[$cm->modname] ?? [], true)
        ) {
            return false;
        }
        $allowed = self::allowed_itemids($cm, $file->get_filearea(), $userid);
        return $allowed === null || in_array((int)$file->get_itemid(), $allowed, true);
    }

    /**
     * Item ids the user may see in an area: null means all, [] means none.
     *
     * @param cm_info $cm Activity.
     * @param string $area File area.
     * @param int $userid User id.
     * @return int[]|null
     */
    private static function allowed_itemids(cm_info $cm, string $area, int $userid): ?array {
        global $DB;
        if ($cm->modname === 'book' && $area === 'chapter') {
            $conditions = ['bookid' => $cm->instance];
            if (!has_capability('mod/book:viewhiddenchapters', $cm->context, $userid)) {
                $conditions['hidden'] = 0;
            }
            return array_map('intval', array_keys($DB->get_records('book_chapters', $conditions, '', 'id')));
        }
        if ($cm->modname === 'assign') {
            // Mirror assign::show_intro(): with "always show description" off, attachments appear
            // only from the "allow submissions from" date.
            $assign = $DB->get_record('assign', ['id' => $cm->instance], 'alwaysshowdescription, allowsubmissionsfromdate');
            if (
                !$assign->alwaysshowdescription && $assign->allowsubmissionsfromdate > time()
                    && !has_capability('moodle/course:manageactivities', $cm->context, $userid)
            ) {
                return [];
            }
            return null;
        }
        return null;
    }
}
