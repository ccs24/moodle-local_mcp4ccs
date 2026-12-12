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
 * mod_supervideo recording source.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\recording;

use cm_info;
use local_mcp\exception\api_exception;

/**
 * Transcripts from mod_supervideo caption tracks, through its own API only:
 *
 * - \mod_supervideo\caption\repository::playback() lists the tracks supervideo would play. It returns
 *   tracks only for the video sources it supports (today upload and link), so Vimeo and other sources
 *   yield no tracks and status no_transcript; this follows supervideo automatically once it adds Vimeo.
 * - \mod_supervideo\caption\repository::file() returns the validated VTT of a file track, or null.
 * - \mod_supervideo\util\marker_util::parse() reads the activity markers.
 *
 * transcriptenabled = 0 means the teacher hid the transcript: status transcript_disabled, no text.
 */
final class supervideo_source implements source_interface {
    /**
     * Whether supervideo with the caption API is installed and the activity is a supervideo.
     *
     * @param cm_info $cm Activity.
     * @return bool
     */
    public function supports(cm_info $cm): bool {
        return $cm->modname === 'supervideo' && self::available();
    }

    /**
     * Whether the installed mod_supervideo has the caption API.
     *
     * @return bool
     */
    public static function available(): bool {
        return class_exists('\mod_supervideo\caption\repository');
    }

    /**
     * Read tracks, markers and the selected transcript.
     *
     * @param cm_info $cm Activity.
     * @param int $userid User id.
     * @param array $options Options: track.
     * @return recording
     * @throws api_exception When the requested track does not exist.
     */
    public function read(cm_info $cm, int $userid, array $options): recording {
        global $DB;
        $activity = $DB->get_record('supervideo', ['id' => $cm->instance], '*', MUST_EXIST);
        $markers = $this->markers($activity->markers ?? null);
        if (empty($activity->transcriptenabled)) {
            return new recording(recording::TRANSCRIPT_DISABLED, '', [], null, $markers);
        }

        $playback = \mod_supervideo\caption\repository::playback($activity, $cm->context);
        $tracks = array_map(fn($t) => [
            'id' => (int)$t['id'], 'label' => $t['label'], 'language' => $t['language'], 'kind' => $t['kind'],
            'source' => $t['source'], 'isdefault' => (bool)$t['isdefault'],
        ], $playback['tracks']);
        if (!$tracks) {
            return new recording(recording::NO_TRANSCRIPT, '', [], null, $markers);
        }

        $selected = $this->select($tracks, isset($options['track']) ? (int)$options['track'] : null);
        if ($selected['source'] !== 'file') {
            return new recording(recording::EXTERNAL_TRACK, '', $tracks, $selected['id'], $markers);
        }
        $file = \mod_supervideo\caption\repository::file($cm, $cm->context, $selected['id']);
        $cues = $file ? vtt_parser::parse($file->get_content()) : [];
        if (!$cues) {
            return new recording(recording::NO_TRANSCRIPT, '', $tracks, $selected['id'], $markers);
        }
        return new recording(recording::OK, vtt_parser::to_text($cues), $tracks, $selected['id'], $markers);
    }

    /**
     * Requested track, else the default track, else the first one.
     *
     * @param array $tracks Tracks.
     * @param int|null $requested Requested id.
     * @return array
     * @throws api_exception
     */
    private function select(array $tracks, ?int $requested): array {
        if ($requested !== null) {
            foreach ($tracks as $track) {
                if ($track['id'] === $requested) {
                    return $track;
                }
            }
            throw new api_exception(
                'invalid_params',
                400,
                'Unknown track.',
                ['path' => 'arguments.track', 'reason' => 'not one of the listed tracks']
            );
        }
        foreach ($tracks as $track) {
            if ($track['isdefault']) {
                return $track;
            }
        }
        return reset($tracks);
    }

    /**
     * Markers as "[mm:ss] label" lines.
     *
     * @param string|null $definition Stored marker definition.
     * @return string[]
     */
    private function markers(?string $definition): array {
        if (!class_exists('\mod_supervideo\util\marker_util')) {
            return [];
        }
        return array_map(
            fn($m) => '[' . vtt_parser::timestamp((float)$m['time']) . '] ' . $m['label'],
            \mod_supervideo\util\marker_util::parse($definition)
        );
    }
}
