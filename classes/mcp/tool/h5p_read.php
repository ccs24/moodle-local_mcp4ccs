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
 * Tool mcp4ccs_h5p_read.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\mcp\tool;

use cm_info;
use context;
use context_module;
use local_mcp\exception\api_exception;
use local_mcp\read\tool\base_tool;
use local_mcp\security\authenticated_identity;
use local_mcp4ccs\h5p\embeds;
use local_mcp4ccs\h5p\extractor;
use local_mcp4ccs\local\content_access;

/**
 * Texts of interactive H5P content, without the answers.
 */
final class h5p_read extends base_tool {
    /** @var int Default characters per response. */
    public const DEFAULT_LIMIT = 20000;

    /**
     * Tool name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'mcp4ccs_h5p_read';
    }

    /**
     * Tool title.
     *
     * @return string
     */
    public function get_title(): string {
        return 'Course: read H5P content';
    }

    /**
     * Tool description for the model.
     *
     * @return string
     */
    public function get_description(): string {
        return 'Use to read the texts of interactive H5P content (presentations, quizzes, interactive books): an H5P '
            . 'activity by cmid, or H5P embedded in a Page or Book by cmid plus embed (index from embeds). Correct '
            . 'answers and answer feedback are removed; do not try to reconstruct them for the learner.';
    }

    /**
     * Input schema.
     *
     * @return array
     */
    public function get_input_schema(): array {
        return $this->object_schema([
            'cmid' => ['type' => 'integer', 'minimum' => 1],
            'embed' => ['type' => 'integer', 'minimum' => 1, 'description' => 'For a Page or Book: index from embeds.'],
            'include_answers' => ['type' => 'boolean',
                'description' => 'Teachers only (mod/h5pactivity:reviewattempts): keep answers.'],
            'offset' => ['type' => 'integer', 'minimum' => 0],
            'limit' => ['type' => 'integer', 'minimum' => 1000, 'maximum' => 100000],
        ], ['cmid']);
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
     * Activity context.
     *
     * @param array $arguments Arguments.
     * @return context
     */
    public function resolve_context(array $arguments): context {
        return context_module::instance((int)$arguments['cmid'], MUST_EXIST);
    }

    /**
     * Read H5P texts.
     *
     * @param array $arguments Arguments.
     * @param authenticated_identity $identity Caller.
     * @return array
     */
    public function execute(array $arguments, authenticated_identity $identity): array {
        $userid = (int)$identity->userid;
        $cm = content_access::require_cm((int)$arguments['cmid'], $userid);
        if (!embeds::supports($cm)) {
            throw new api_exception(
                'invalid_params',
                400,
                'Not an H5P activity, Page or Book.',
                ['path' => 'arguments.cmid', 'reason' => 'unsupported activity type']
            );
        }
        $includeanswers = !empty($arguments['include_answers']);
        if ($includeanswers && !self::can_see_answers($cm, $userid)) {
            throw new api_exception('permission_denied', 403);
        }
        $found = embeds::find($cm, $userid);
        $response = [
            'cmid' => (int)$cm->id,
            'name' => content_access::name($cm),
            'url' => content_access::url($cm),
        ];
        if ($cm->modname !== 'h5pactivity') {
            $response['embeds'] = array_map(fn($e) => ['index' => $e['index'], 'location' => $e['location'],
                'filename' => $e['filename'], 'readable' => $e['file'] !== null], $found);
        }
        $index = (int)($arguments['embed'] ?? (count($found) === 1 ? 1 : 0));
        if ($index === 0) {
            // Several embeds (or none): the caller chooses one from the list.
            return $response + ['status' => $found ? 'choose_embed' : 'no_h5p', 'answers_included' => false];
        }
        $entry = $found[$index - 1] ?? null;
        if ($entry === null) {
            throw new api_exception(
                'invalid_params',
                400,
                'Unknown embed.',
                ['path' => 'arguments.embed', 'reason' => 'not one of the listed embeds']
            );
        }
        $data = $entry['file'] ? extractor::from_file($entry['file'], !$includeanswers) : null;
        if ($data === null) {
            return $response + ['embed' => $index, 'status' => 'unreadable', 'answers_included' => false];
        }
        return $response + [
            'embed' => $index,
            'library' => $data['library'],
            'title' => $data['title'],
            'status' => $data['text'] === '' ? 'no_text' : 'ok',
            'answers_included' => $includeanswers,
        ] + content_access::paginate_text(
            $data['text'],
            (int)($arguments['offset'] ?? 0),
            (int)($arguments['limit'] ?? self::DEFAULT_LIMIT)
        );
    }

    /**
     * Whether the user may switch the answer filter off.
     *
     * @param cm_info $cm Activity.
     * @param int $userid User.
     * @return bool
     */
    private static function can_see_answers(cm_info $cm, int $userid): bool {
        $context = $cm->modname === 'h5pactivity' ? $cm->context : $cm->context->get_course_context();
        return has_capability('mod/h5pactivity:reviewattempts', $context, $userid);
    }
}
