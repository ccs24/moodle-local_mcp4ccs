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
 * HTML to plain text conversion.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\local;

/**
 * Like local_mcp's untrusted_content::text(), but keeps the letter case: Moodle's html_to_text()
 * upper-cases <b>, <strong>, <th> and headings, which changes the meaning of names and terms.
 */
final class text {
    /**
     * Plain text of HTML.
     *
     * @param string $html HTML (already formatted by Moodle where needed).
     * @return string
     */
    public static function from_html(string $html): string {
        $html = preg_replace('~</?(?:b|strong)(?:\s[^>]*)?>~i', '', $html);
        $html = preg_replace('~<(/?)th\b~i', '<$1td', $html);
        $html = preg_replace('~<(/?)h[1-6]\b~i', '<$1p', $html);
        return trim(html_to_text($html, 0, false));
    }
}
