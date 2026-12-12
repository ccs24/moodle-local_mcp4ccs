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

$string['allowedtools'] = 'Allowed local_mcp tools for participants';
$string['allowedtools_desc'] = 'Tool names, one per line, that participants (users who are not admins, lack local/mcp4ccs:fullmcp and cannot update any course) may see and call in addition to the mcp4ccs_* tools. WRITE tools are never allowed for them.';
$string['extractfailed'] = 'Text extraction failed.';
$string['extracttimedout'] = 'Text extraction timed out.';
$string['extracttimeout'] = 'Extraction timeout (seconds)';
$string['extracttimeout_desc'] = 'Maximum run time of pdftotext for one file.';
$string['maxfilesize'] = 'Maximum file size for extraction (MB)';
$string['maxfilesize_desc'] = 'Larger files are listed with status too_large and their text is not extracted.';
$string['mcp4ccs:fullmcp'] = 'Use all MCP tools without the participant access policy';
$string['mcp4ccs:readcontent'] = 'Read activity content through MCP tools';
$string['pdftotextmissing'] = 'pdftotext is not available at the configured path.';
$string['pdftotextpath'] = 'Path to pdftotext';
$string['pdftotextpath_desc'] = 'pdftotext from poppler-utils, used to read PDF files.';
$string['pluginname'] = 'MCP for CCS';
$string['privacy:metadata'] = 'The MCP for CCS plugin does not store any personal data. It only reads course content for MCP tools provided by local_mcp.';
$string['taskextractpending'] = 'Extract text from new course files for MCP';
