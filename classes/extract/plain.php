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
 * Plain text and HTML extraction.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\extract;

/**
 * TXT, MD, CSV and VTT are returned as they are; HTML through local\text::from_html().
 */
final class plain {
    /**
     * Text file.
     *
     * @param string $path File path.
     * @return result
     */
    public static function text(string $path): result {
        return self::wrap(self::utf8((string)file_get_contents($path)));
    }

    /**
     * HTML file.
     *
     * @param string $path File path.
     * @return result
     */
    public static function html(string $path): result {
        return self::wrap(\local_mcp4ccs\local\text::from_html(self::utf8((string)file_get_contents($path))));
    }

    /**
     * Normalise to UTF-8 without BOM.
     *
     * Order: UTF-8 (with or without BOM), UTF-16 LE/BE recognised by BOM, otherwise Windows-1250 (Polish legacy files).
     *
     * @param string $data Raw bytes.
     * @return string
     */
    public static function utf8(string $data): string {
        if (str_starts_with($data, "\xEF\xBB\xBF")) {
            $data = substr($data, 3);
        } else if (str_starts_with($data, "\xFF\xFE")) {
            $data = \core_text::convert(substr($data, 2), 'utf-16le', 'utf-8');
        } else if (str_starts_with($data, "\xFE\xFF")) {
            $data = \core_text::convert(substr($data, 2), 'utf-16be', 'utf-8');
        }
        if (!mb_check_encoding($data, 'UTF-8')) {
            $data = \core_text::convert($data, 'windows-1250', 'utf-8');
        }
        return str_replace(["\r\n", "\r"], "\n", $data);
    }

    /**
     * Build a single-page result.
     *
     * @param string $text Text.
     * @return result
     */
    private static function wrap(string $text): result {
        $text = trim($text);
        return $text === '' ? new result(result::NO_TEXT, '', 1) : new result(result::OK, $text, 1);
    }
}
