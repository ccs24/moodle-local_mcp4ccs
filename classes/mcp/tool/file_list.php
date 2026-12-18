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
 * Tool mcp4ccs_file_list.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\mcp\tool;

use cm_info;
use context;
use context_module;
use local_mcp4ccs\extract\manager;
use local_mcp4ccs\extract\result;
use local_mcp4ccs\local\content_access;
use local_mcp4ccs\local\course_ref;
use local_mcp4ccs\local\file_source;
use local_mcp4ccs\local\fileid;
use local_mcp4ccs\local\preview_labels;
use local_mcp\exception\api_exception;
use local_mcp\read\tool\base_tool;
use local_mcp\security\authenticated_identity;

/**
 * Lists course files whose text can be read with mcp4ccs_file_read.
 */
final class file_list extends base_tool {
    /** @var int Default number of files per response. */
    private const DEFAULT_LIMIT = 100;

    /**
     * Tool name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'mcp4ccs_file_list';
    }

    /**
     * Tool title.
     *
     * @return string
     */
    public function get_title(): string {
        return 'Course: list files';
    }

    /**
     * Tool description for the model.
     *
     * @return string
     */
    public function get_description(): string {
        return 'Use to find course materials stored as files (PDF, Word, PowerPoint, Excel, text): files of File and '
            . 'Folder resources, files embedded in Pages, Books and labels, and assignment description attachments. '
            . 'Give exactly one of courseid or shortname (whole course) or cmid (one activity). Each file has a fileid for '
            . 'mcp4ccs_file_read; text_available says whether its text can be read.';
    }

    /**
     * Input schema. Exactly one of courseid/cmid is checked in resolve_context().
     *
     * @return array
     */
    public function get_input_schema(): array {
        return $this->object_schema(course_ref::properties() + [
            'cmid' => ['type' => 'integer', 'minimum' => 1],
            'offset' => ['type' => 'integer', 'minimum' => 0],
            'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500,
                'description' => 'Default ' . self::DEFAULT_LIMIT . '.'],
        ]);
    }

    /**
     * Capability checked by local_mcp.
     *
     * @return string
     */
    public function get_required_capability(): string {
        return content_access::READ_CAPABILITY;
    }

    /**
     * Module context for cmid, course context for courseid.
     *
     * @param array $arguments Arguments.
     * @return context
     * @throws api_exception
     */
    public function resolve_context(array $arguments): context {
        $hascourse = course_ref::given($arguments);
        if ($hascourse === isset($arguments['cmid'])) {
            throw new api_exception(
                'invalid_params',
                400,
                'Give exactly one of courseid, shortname or cmid.',
                ['path' => 'arguments', 'reason' => 'exactly one of courseid, shortname, cmid']
            );
        }
        return $hascourse ? course_ref::context($arguments)
            : context_module::instance((int)$arguments['cmid'], MUST_EXIST);
    }

    /**
     * List files.
     *
     * @param array $arguments Arguments.
     * @param authenticated_identity $identity Caller.
     * @return array
     */
    public function execute(array $arguments, authenticated_identity $identity): array {
        $userid = (int)$identity->userid;
        $response = [];
        if (isset($arguments['cmid'])) {
            $cm = content_access::require_cm((int)$arguments['cmid'], $userid);
            $cms = [$cm];
            $response = ['course' => preview_labels::course($cm->get_course()), 'cmid' => (int)$cm->id,
                'name' => content_access::name($cm), 'url' => content_access::url($cm)];
        } else {
            $course = course_ref::course($arguments);
            content_access::require_course($course, $userid);
            $cms = array_filter(
                get_fast_modinfo($course, $userid)->get_cms(),
                fn(cm_info $cm) => isset(file_source::AREAS[$cm->modname]) && content_access::can_read($cm, $userid)
            );
            $response = ['course' => preview_labels::course($course), 'courseid' => (int)$course->id];
        }

        $files = [];
        foreach ($cms as $cm) {
            foreach (file_source::files_for_cm($cm, $userid) as $file) {
                $files[] = [$cm, $file];
            }
        }
        $offset = (int)($arguments['offset'] ?? 0);
        $limit = (int)($arguments['limit'] ?? self::DEFAULT_LIMIT);
        $out = [];
        foreach (array_slice($files, $offset, $limit) as [$cm, $file]) {
            $status = manager::predicted_status($file);
            $out[] = [
                'fileid' => fileid::encode($file),
                'filename' => $file->get_filename(),
                'filepath' => $file->get_filepath(),
                'mimetype' => (string)$file->get_mimetype(),
                'filesize' => (int)$file->get_filesize(),
                'cmid' => (int)$cm->id,
                'activity' => content_access::name($cm),
                'text_available' => in_array($status, [result::OK, 'pending'], true),
                'text_status' => $status,
            ];
        }
        $next = $offset + $limit;
        return $response + [
            'files' => $out,
            'total' => count($files),
            'offset' => $offset,
            'next_offset' => $next < count($files) ? $next : null,
        ];
    }
}
