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
 * Tool mcp4ccs_file_read.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\mcp\tool;

use context;
use local_mcp\exception\api_exception;
use local_mcp\read\tool\base_tool;
use local_mcp\security\authenticated_identity;
use local_mcp4ccs\extract\manager;
use local_mcp4ccs\extract\result;
use local_mcp4ccs\local\content_access;
use local_mcp4ccs\local\file_source;
use local_mcp4ccs\local\fileid;
use local_mcp4ccs\mcp\access_policy;

/**
 * Reads the text of a course file, paginated, with [Page n] / [Slide n] / [Sheet name] markers.
 */
final class file_read extends base_tool {
    /** @var int Default characters per response. */
    public const DEFAULT_LIMIT = 20000;

    /**
     * Tool name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'mcp4ccs_file_read';
    }

    /**
     * Tool title.
     *
     * @return string
     */
    public function get_title(): string {
        return 'Course: read file text';
    }

    /**
     * Tool description for the model.
     *
     * @return string
     */
    public function get_description(): string {
        return 'Use to read the text of a course file (PDF, Word, PowerPoint with speaker notes, Excel, text) by the '
            . 'fileid from mcp4ccs_file_list. Long texts are paginated: call again with offset=next_offset until '
            . 'next_offset is null. status is ok, no_text, needs_ocr (scanned PDF), too_large or error.';
    }

    /**
     * Input schema.
     *
     * @return array
     */
    public function get_input_schema(): array {
        return $this->object_schema([
            'fileid' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 4096],
            'offset' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Character offset, default 0.'],
            'limit' => ['type' => 'integer', 'minimum' => 1000, 'maximum' => 100000,
                'description' => 'Characters, default ' . self::DEFAULT_LIMIT . '.'],
        ], ['fileid']);
    }

    /**
     * Capability checked by local_mcp in the activity context.
     *
     * @return string
     */
    public function get_required_capability(): string {
        return content_access::READ_CAPABILITY;
    }

    /**
     * Activity context of the file.
     *
     * Invalid ids and ids of files in activities the caller cannot read get the same error. The check is made
     * here because local_mcp would otherwise answer permission_denied for an existing activity. The current
     * user is the token owner, set by local_mcp. Callers without trainer access are always denied.
     *
     * @param array $arguments Arguments.
     * @return context
     * @throws api_exception
     */
    public function resolve_context(array $arguments): context {
        global $USER;
        if (!(new access_policy())->is_trainer((int)$USER->id)) {
            throw new api_exception('permission_denied', 403);
        }
        $data = fileid::decode((string)$arguments['fileid']);
        $context = $data ? context::instance_by_id($data['contextid'], IGNORE_MISSING) : false;
        if (!$context || $context->contextlevel != CONTEXT_MODULE) {
            throw new api_exception('not_found', 404);
        }
        try {
            content_access::require_cm((int)$context->instanceid, (int)$USER->id);
        } catch (api_exception $denied) {
            throw new api_exception('not_found', 404);
        }
        return $context;
    }

    /**
     * Read the file text.
     *
     * @param array $arguments Arguments.
     * @param authenticated_identity $identity Caller.
     * @return array
     */
    public function execute(array $arguments, authenticated_identity $identity): array {
        $userid = (int)$identity->userid;
        $data = fileid::decode((string)$arguments['fileid']);
        if (!$data) {
            throw new api_exception('not_found', 404);
        }
        $context = context::instance_by_id($data['contextid'], MUST_EXIST);
        $cm = content_access::require_cm((int)$context->instanceid, $userid);
        $file = get_file_storage()->get_file(
            $data['contextid'],
            $data['component'],
            $data['filearea'],
            $data['itemid'],
            $data['filepath'],
            $data['filename']
        );
        if (!$file || !file_source::is_allowed($cm, $file, $userid)) {
            throw new api_exception('not_found', 404);
        }

        $extracted = (new manager())->get($file);
        $page = content_access::paginate_text(
            $extracted->status === result::OK ? $extracted->text : '',
            (int)($arguments['offset'] ?? 0),
            (int)($arguments['limit'] ?? self::DEFAULT_LIMIT)
        );
        return [
            'cmid' => (int)$cm->id,
            'name' => content_access::name($cm),
            'url' => content_access::url($cm),
            'filename' => $file->get_filename(),
            'mimetype' => (string)$file->get_mimetype(),
            'status' => $extracted->status,
            'pages' => $extracted->pages,
        ] + $page;
    }
}
