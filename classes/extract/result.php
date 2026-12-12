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
 * Text extraction result.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\extract;

/**
 * Status, page count and text of one file.
 */
final class result {
    /** @var string Text extracted. */
    public const OK = 'ok';
    /** @var string Type not supported, or the document has no text. */
    public const NO_TEXT = 'no_text';
    /** @var string PDF without a text layer (scan); OCR is out of scope. */
    public const NEEDS_OCR = 'needs_ocr';
    /** @var string File larger than the configured limit; not cached. */
    public const TOO_LARGE = 'too_large';
    /** @var string Extraction failed; cached and retried after manager::ERROR_RETRY seconds. */
    public const ERROR = 'error';

    /**
     * Constructor.
     *
     * @param string $status One of the status constants.
     * @param string $text Extracted text, with page/slide markers.
     * @param int $pages Number of pages, slides or sheets.
     */
    public function __construct(
        /** @var string Status. */
        public readonly string $status,
        /** @var string Text. */
        public readonly string $text = '',
        /** @var int Pages. */
        public readonly int $pages = 0
    ) {
    }
}
