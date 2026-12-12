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
 * H5P packages of an activity: h5pactivity package or content embedded in a Page or Book.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\h5p;

use cm_info;
use context;
use stored_file;

/**
 * Finds H5P packages. Embeds are recognised as @@PLUGINFILE@@/x.h5p and as pluginfile URLs (also inside
 * /h5p/embed.php?url=...). Only files of the activity itself, or content bank files in the activity's course
 * or its parent contexts, are resolved; anything else is listed as unresolved.
 */
final class embeds {
    /** @var string Pattern of an embed reference in decoded HTML. */
    private const PATTERN = '~@@PLUGINFILE@@/([^"\'<>\s?#]+?\.h5p)|/pluginfile\.php/(\d+)/([a-z0-9_]+)/([a-z0-9_]+)/'
        . '([^"\'<>\s?#]+?\.h5p)~i';

    /**
     * Activities this class handles.
     *
     * @param cm_info $cm Activity.
     * @return bool
     */
    public static function supports(cm_info $cm): bool {
        return in_array($cm->modname, ['h5pactivity', 'page', 'book'], true);
    }

    /**
     * Packages of the activity in reading order.
     *
     * @param cm_info $cm Activity the user may read.
     * @param int $userid User id.
     * @return array<int, array{index: int, location: string, filename: string, file: stored_file|null}>
     */
    public static function find(cm_info $cm, int $userid): array {
        global $DB;
        if ($cm->modname === 'h5pactivity') {
            $files = get_file_storage()->get_area_files($cm->context->id, 'mod_h5pactivity', 'package', 0, 'id', false);
            $file = reset($files) ?: null;
            return $file ? [['index' => 1, 'location' => 'package', 'filename' => $file->get_filename(), 'file' => $file]] : [];
        }
        $sources = [];
        if ($cm->modname === 'page') {
            $sources[] = ['content', 0, (string)$DB->get_field('page', 'content', ['id' => $cm->instance])];
        } else if ($cm->modname === 'book') {
            $conditions = ['bookid' => $cm->instance];
            if (!has_capability('mod/book:viewhiddenchapters', $cm->context, $userid)) {
                $conditions['hidden'] = 0;
            }
            foreach ($DB->get_records('book_chapters', $conditions, 'pagenum', 'id, title, content') as $chapter) {
                $sources[] = [format_string($chapter->title, true, ['context' => $cm->context]), (int)$chapter->id,
                    (string)$chapter->content];
            }
        }
        $out = [];
        foreach ($sources as [$location, $itemid, $html]) {
            $scan = rawurldecode(html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            preg_match_all(self::PATTERN, $scan, $matches, PREG_SET_ORDER);
            $seen = [];
            foreach ($matches as $m) {
                $file = !empty($m[1]) ? self::own_file($cm, $itemid, $m[1])
                    : self::pluginfile($cm, $itemid, (int)$m[2], $m[3], $m[4], $m[5]);
                $name = basename(!empty($m[1]) ? $m[1] : $m[5]);
                $key = $file ? $file->get_pathnamehash() : $m[0];
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $out[] = ['index' => count($out) + 1, 'location' => $location, 'filename' => $name, 'file' => $file];
            }
        }
        return $out;
    }

    /**
     * File in the activity's own area (page content or book chapter).
     *
     * @param cm_info $cm Activity.
     * @param int $itemid Item id (chapter id for books, 0 for pages).
     * @param string $relpath Path relative to the area.
     * @return stored_file|null
     */
    private static function own_file(cm_info $cm, int $itemid, string $relpath): ?stored_file {
        [$component, $area] = $cm->modname === 'book' ? ['mod_book', 'chapter'] : ['mod_page', 'content'];
        $dir = trim(dirname('/' . ltrim($relpath, '/')), '/');
        $filepath = $dir === '' ? '/' : '/' . $dir . '/';
        $file = get_file_storage()->get_file($cm->context->id, $component, $area, $itemid, $filepath, basename($relpath));
        return $file ?: null;
    }

    /**
     * Resolve a pluginfile reference, limited to the activity itself and to content bank in its course context tree.
     *
     * @param cm_info $cm Activity.
     * @param int $itemid Own item id.
     * @param int $contextid Context in the URL.
     * @param string $component Component in the URL.
     * @param string $area File area in the URL.
     * @param string $rest Remaining path (item id, folders, file name).
     * @return stored_file|null
     */
    private static function pluginfile(
        cm_info $cm,
        int $itemid,
        int $contextid,
        string $component,
        string $area,
        string $rest
    ): ?stored_file {
        $segments = explode('/', $rest);
        if ($component === 'contentbank' && $area === 'public' && count($segments) >= 2) {
            $context = context::instance_by_id($contextid, IGNORE_MISSING);
            $coursectx = $cm->context->get_course_context();
            $allowed = $context && ($context->id == $coursectx->id || in_array($context->id, $coursectx->get_parent_context_ids()));
            if (!$allowed) {
                return null;
            }
            $fileitem = (int)array_shift($segments);
            $filename = array_pop($segments);
            $filepath = $segments ? '/' . implode('/', $segments) . '/' : '/';
            return get_file_storage()->get_file($contextid, 'contentbank', 'public', $fileitem, $filepath, $filename) ?: null;
        }
        $own = $cm->modname === 'book' ? ['mod_book', 'chapter'] : ['mod_page', 'content'];
        if ($contextid == $cm->context->id && [$component, $area] === $own && count($segments) >= 2) {
            // The URL item id is the page revision or the chapter id; the stored item id is $itemid.
            array_shift($segments);
            return self::own_file($cm, $itemid, implode('/', $segments));
        }
        return null;
    }
}
