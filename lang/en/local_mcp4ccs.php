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
 * English strings for local_mcp4ccs.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['clienthintnone'] = 'You do not have trainer access. If you have just been given a teacher role in a course, refresh the list of tools in your connector or connect it again.';
$string['clienthinttrainer'] = 'If you miss tools you expect (for example after being enrolled in a new course or after a plugin update), refresh the list of tools in your connector.';
$string['extractfailed'] = 'Text extraction failed.';
$string['extracttimedout'] = 'Text extraction timed out.';
$string['extracttimeout'] = 'Extraction timeout (seconds)';
$string['extracttimeout_desc'] = 'Maximum run time of pdftotext for one file.';
$string['hiddentools_extra'] = 'Tools hidden from trainers in addition';
$string['hiddentools_extra_desc'] = 'MCP tool names, one per line, hidden from trainers in addition to the default list. Trainers do not see hidden tools and cannot call them. Site administrators and users with local/mcp4ccs:fullmcp are not affected. The default list always applies and is updated with the plugin: {$a}';
$string['hiddentools_shown'] = 'Default tools shown to trainers';
$string['hiddentools_shown_desc'] = 'Names from the default list, one per line, that trainers should see anyway. Names outside the default list have no effect here.';
$string['maxfilesize'] = 'Maximum file size for extraction (MB)';
$string['maxfilesize_desc'] = 'Larger files are listed with status too_large and their text is not extracted.';
$string['mcp4ccs:fullmcp'] = 'Use all MCP tools without being a trainer in any course';
$string['mcp4ccs:read'] = 'Use MCP as a trainer: read course content and use all MCP tools';
$string['mcp4ccs:readcontent'] = 'Read activity content through MCP tools';
$string['pdftotextmissing'] = 'pdftotext is not available at the configured path.';
$string['pdftotextpath'] = 'Path to pdftotext';
$string['pdftotextpath_desc'] = 'pdftotext from poppler-utils, used to read PDF files.';
$string['pluginname'] = 'MCP for CCS';
$string['privacy:metadata'] = 'The MCP for CCS plugin does not store any personal data. It only reads and changes Moodle content for MCP tools provided through local_mcp.';
$string['taskextractpending'] = 'Extract text from new course files for MCP';
