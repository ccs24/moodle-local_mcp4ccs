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
 * Recording read result.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\recording;

/**
 * What a source knows about one recording: status, tracks, markers and transcript.
 */
final class recording {
    /** @var string Transcript returned. */
    public const OK = 'ok';
    /** @var string No readable transcript (no tracks, unsupported video source such as Vimeo, invalid file). */
    public const NO_TRANSCRIPT = 'no_transcript';
    /** @var string The teacher disabled the transcript in the activity; it is not shared. */
    public const TRANSCRIPT_DISABLED = 'transcript_disabled';
    /** @var string Selected track is an external URL; the server does not fetch remote files. */
    public const EXTERNAL_TRACK = 'external_track';

    /**
     * Constructor.
     *
     * @param string $status One of the status constants.
     * @param string $transcript Transcript as "[mm:ss] text" lines.
     * @param array $tracks Available tracks: id, label, language, kind, source, isdefault.
     * @param int|null $track Selected track id.
     * @param string[] $markers Table of contents as "[mm:ss] label" lines.
     */
    public function __construct(
        /** @var string Status. */
        public readonly string $status,
        /** @var string Transcript. */
        public readonly string $transcript = '',
        /** @var array Tracks. */
        public readonly array $tracks = [],
        /** @var int|null Selected track. */
        public readonly ?int $track = null,
        /** @var string[] Markers. */
        public readonly array $markers = []
    ) {
    }
}
