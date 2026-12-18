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
 * Tool mcp4ccs_folder_create.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\mcp\tool;

use context;
use context_user;
use core_user;
use local_mcp4ccs\local\course_ref;
use local_mcp\course\activity_upload;
use local_mcp\exception\api_exception;
use local_mcp\security\authenticated_identity;
use stdClass;

/**
 * Adds a Folder with files to a course section.
 */
final class folder_create extends activity_create_tool {
    /** @var int Most files in one call. */
    private const MAX_FILES = 50;

    /**
     * Tool name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'mcp4ccs_folder_create';
    }

    /**
     * Tool title.
     *
     * @return string
     */
    public function get_title(): string {
        return 'Course: add folder with files';
    }

    /**
     * Tool description for the model.
     *
     * @return string
     */
    public function get_description(): string {
        return 'Use to add a Folder activity with files to a course section. Each file is {filename, file_base64} as in '
            . 'resource_create_activity. Files travel in the call as Base64, so keep them small: up to a few MB in all. Larger '
            . 'files the trainer uploads in Moodle in the browser. File names must be unique; each file must fit the upload '
            . 'limit of the course. '
            . 'display: page (own page, default) or inline (on the course page). ' . course_ref::HINT;
    }

    /**
     * Folder properties.
     *
     * @return array
     */
    protected function module_properties(): array {
        return [
            'files' => ['type' => 'array', 'minItems' => 1, 'maxItems' => self::MAX_FILES, 'items' => $this->object_schema([
                'filename' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                'file_base64' => ['type' => 'string', 'minLength' => 1, 'description' => 'Base64 bytes or a Base64 data URI.'],
            ], ['filename', 'file_base64'])],
            'display' => ['type' => 'string', 'enum' => ['page', 'inline']],
        ];
    }

    /**
     * Required folder properties.
     *
     * @return string[]
     */
    protected function module_required(): array {
        return ['files'];
    }

    /**
     * Module name.
     *
     * @return string
     */
    protected function module(): string {
        return 'folder';
    }

    /**
     * Validate the files and describe them.
     *
     * @param array $arguments Arguments.
     * @param stdClass $course Course.
     * @param context $context Course context.
     * @return array
     */
    protected function check(array $arguments, stdClass $course, context $context): array {
        $files = [];
        $total = 0;
        foreach ($this->decode($arguments, $course, $context) as [$name, $binary]) {
            $files[] = ['filename' => $name, 'size' => display_size(strlen($binary)), 'bytes' => strlen($binary)];
            $total += strlen($binary);
        }
        return [
            'display' => $this->display($arguments, $course) ? 'inline' : 'page',
            'files' => $files,
            'total_size' => display_size($total),
        ];
    }

    /**
     * Folder fields and draft area with the files.
     *
     * @param stdClass $info Module data.
     * @param array $arguments Arguments.
     * @param authenticated_identity $identity Caller.
     * @return void
     */
    protected function configure(stdClass $info, array $arguments, authenticated_identity $identity): void {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');
        $course = get_course($info->course);
        $config = get_config('folder');
        $info->display = $this->display($arguments, $course);
        $info->showexpanded = (int)($config->showexpanded ?? 1);
        $info->showdownloadfolder = 1;
        $info->forcedownload = 1;
        $info->revision = 1;
        $userid = (int)$identity->userid;
        $draftid = file_get_unused_draft_itemid();
        $author = fullname(core_user::get_user($userid));
        foreach ($this->decode($arguments, $course, \context_course::instance($course->id)) as [$name, $binary]) {
            get_file_storage()->create_file_from_string([
                'contextid' => context_user::instance($userid)->id, 'component' => 'user', 'filearea' => 'draft',
                'itemid' => $draftid, 'filepath' => '/', 'filename' => $name, 'userid' => $userid,
                'license' => $CFG->sitedefaultlicense ?? 'allrightsreserved', 'author' => $author,
            ], $binary);
        }
        $info->files = $draftid;
    }

    /**
     * Decode the files and check names and sizes.
     *
     * @param array $arguments Arguments.
     * @param stdClass $course Course.
     * @param context $context Course context.
     * @return array<int, array{0: string, 1: string}>
     * @throws api_exception
     */
    private function decode(array $arguments, stdClass $course, context $context): array {
        global $CFG;
        $limit = (int)get_user_max_upload_file_size($context, $CFG->maxbytes, $course->maxbytes);
        $result = [];
        $names = [];
        foreach (array_values($arguments['files']) as $i => $file) {
            try {
                [$name, $binary] = activity_upload::decode($file['file_base64'], $file['filename']);
            } catch (api_exception $e) {
                throw self::invalid("files/$i", 'File "' . $file['filename'] . '": invalid name or Base64 content, or '
                    . 'larger than 40 MB.');
            }
            $key = \core_text::strtolower($name);
            if (isset($names[$key])) {
                throw self::invalid("files/$i/filename", "Two files are named \"$name\". File names in a folder must differ.");
            }
            $names[$key] = true;
            if ($limit > 0 && strlen($binary) > $limit) {
                throw self::invalid("files/$i", "File \"$name\" has " . display_size(strlen($binary)) . '; the upload limit of '
                    . 'this course is ' . display_size($limit) . '.');
            }
            $result[] = [$name, $binary];
        }
        return $result;
    }

    /**
     * Display mode: inline when asked, page otherwise; page in formats without a course page view.
     *
     * @param array $arguments Arguments.
     * @param stdClass $course Course.
     * @return int FOLDER_DISPLAY_*
     */
    private function display(array $arguments, stdClass $course): int {
        global $CFG;
        require_once($CFG->dirroot . '/mod/folder/lib.php');
        $inline = ($arguments['display'] ?? 'page') === 'inline' && course_get_format($course)->has_view_page();
        return $inline ? FOLDER_DISPLAY_INLINE : FOLDER_DISPLAY_PAGE;
    }
}
