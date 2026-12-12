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
 * Recording source adapter contract.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\recording;

use cm_info;

/**
 * Adapter reading transcripts of one kind of video activity. Access is checked by the caller.
 */
interface source_interface {
    /**
     * Whether this adapter handles the activity (and its plugin is installed).
     *
     * @param cm_info $cm Activity.
     * @return bool
     */
    public function supports(cm_info $cm): bool;

    /**
     * Read the recording.
     *
     * @param cm_info $cm Activity the user may read.
     * @param int $userid User id.
     * @param array $options Options: track (int|null) selects a track.
     * @return recording
     */
    public function read(cm_info $cm, int $userid, array $options): recording;
}
