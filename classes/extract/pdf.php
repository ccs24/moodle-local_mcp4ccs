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
 * PDF text extraction with pdftotext.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\extract;

use moodle_exception;

/**
 * Runs pdftotext (poppler-utils) with an argument array, never through a shell, and splits pages on form feeds.
 */
final class pdf {
    /**
     * Extract text from a PDF.
     *
     * @param string $path Path of a temporary copy of the PDF.
     * @param string $binary Path of pdftotext.
     * @param int $timeout Seconds before the process is killed.
     * @return result
     * @throws moodle_exception When pdftotext is missing, fails or times out.
     */
    public static function extract(string $path, string $binary, int $timeout): result {
        if (!is_executable($binary)) {
            throw new moodle_exception('pdftotextmissing', 'local_mcp4ccs');
        }
        $out = $path . '.txt';
        self::run([$binary, '-layout', '-enc', 'UTF-8', $path, $out], max(1, $timeout));
        $raw = is_readable($out) ? (string)file_get_contents($out) : '';
        @unlink($out);

        $pages = explode("\f", $raw);
        // The text ends with a form feed after the last page.
        if (count($pages) > 1 && trim(end($pages)) === '') {
            array_pop($pages);
        }
        $parts = [];
        $hastext = false;
        foreach ($pages as $i => $page) {
            $page = rtrim($page);
            $hastext = $hastext || trim($page) !== '';
            $parts[] = '[Page ' . ($i + 1) . "]\n" . $page;
        }
        if (!$hastext) {
            return new result(result::NEEDS_OCR, '', count($pages));
        }
        return new result(result::OK, implode("\n\n", $parts), count($pages));
    }

    /**
     * Run a command with a timeout.
     *
     * @param string[] $command Command and arguments.
     * @param int $timeout Seconds.
     * @return void
     * @throws moodle_exception On non-zero exit or timeout.
     */
    private static function run(array $command, int $timeout): void {
        $null = ['file', '/dev/null', 'w'];
        $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => $null, 2 => $null], $pipes);
        if (!is_resource($process)) {
            throw new moodle_exception('extractfailed', 'local_mcp4ccs');
        }
        $deadline = microtime(true) + $timeout;
        do {
            $status = proc_get_status($process);
            if (!$status['running']) {
                proc_close($process);
                if ($status['exitcode'] !== 0) {
                    throw new moodle_exception('extractfailed', 'local_mcp4ccs');
                }
                return;
            }
            usleep(50000);
        } while (microtime(true) < $deadline);
        proc_terminate($process, 9);
        proc_close($process);
        throw new moodle_exception('extracttimedout', 'local_mcp4ccs');
    }
}
