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
 * Tool mcp4ccs_recording_read.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\mcp\tool;

use context;
use context_module;
use local_mcp\read\tool\base_tool;
use local_mcp\security\authenticated_identity;
use local_mcp4ccs\local\text;
use local_mcp4ccs\local\content_access;
use local_mcp4ccs\recording\recording;
use local_mcp4ccs\recording\source_interface;
use local_mcp4ccs\recording\supervideo_source;

/**
 * Title, description, markers and transcript of a recorded session.
 */
final class recording_read extends base_tool {
    /** @var int Default characters of transcript per response. */
    public const DEFAULT_LIMIT = 20000;

    /**
     * Tool name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'mcp4ccs_recording_read';
    }

    /**
     * Tool title.
     *
     * @return string
     */
    public function get_title(): string {
        return 'Course: read recording transcript';
    }

    /**
     * Tool description for the model.
     *
     * @return string
     */
    public function get_description(): string {
        return 'Use to read what was said in a recorded session or course video: returns the title, description, '
            . 'markers (table of contents) and the transcript as "[mm:ss] text" lines. Several language tracks may '
            . 'exist; pass track to choose one from tracks. Long transcripts are paginated (offset, next_offset). '
            . 'status: ok, no_transcript, transcript_disabled (hidden by the teacher) or external_track.';
    }

    /**
     * Input schema.
     *
     * @return array
     */
    public function get_input_schema(): array {
        return $this->object_schema([
            'cmid' => ['type' => 'integer', 'minimum' => 1],
            'track' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Track id from tracks; default track if omitted.'],
            'offset' => ['type' => 'integer', 'minimum' => 0],
            'limit' => ['type' => 'integer', 'minimum' => 1000, 'maximum' => 100000,
                'description' => 'Characters, default ' . self::DEFAULT_LIMIT . '.'],
        ], ['cmid']);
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
     * Activity context.
     *
     * @param array $arguments Arguments.
     * @return context
     */
    public function resolve_context(array $arguments): context {
        return context_module::instance((int)$arguments['cmid'], MUST_EXIST);
    }

    /**
     * Sources in order of preference (SPEC 4.4).
     *
     * @return source_interface[]
     */
    public static function sources(): array {
        return [new supervideo_source()];
    }

    /**
     * Read the recording.
     *
     * @param array $arguments Arguments.
     * @param authenticated_identity $identity Caller.
     * @return array
     */
    public function execute(array $arguments, authenticated_identity $identity): array {
        $userid = (int)$identity->userid;
        $cm = content_access::require_cm((int)$arguments['cmid'], $userid);
        $recording = new recording(recording::NO_TRANSCRIPT);
        foreach (self::sources() as $source) {
            if ($source->supports($cm)) {
                $recording = $source->read($cm, $userid, $arguments);
                break;
            }
        }
        $intro = '';
        if (plugin_supports('mod', $cm->modname, FEATURE_MOD_INTRO, true)) {
            global $DB;
            $record = $DB->get_record($cm->modname, ['id' => $cm->instance], 'id, intro, introformat');
            $intro = $record ? text::from_html(format_module_intro($cm->modname, $record, $cm->id, false)) : '';
        }
        return [
            'cmid' => (int)$cm->id,
            'name' => content_access::name($cm),
            'url' => content_access::url($cm),
            'intro' => $intro,
            'status' => $recording->status,
            'markers' => $recording->markers,
            'tracks' => $recording->tracks,
            'track' => $recording->track,
        ] + content_access::paginate_text(
            $recording->transcript,
            (int)($arguments['offset'] ?? 0),
            (int)($arguments['limit'] ?? self::DEFAULT_LIMIT)
        );
    }
}
