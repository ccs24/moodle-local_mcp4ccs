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
 * WebVTT parser for transcripts.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\recording;

use local_mcp4ccs\extract\plain;

/**
 * Turns WebVTT into cues and "[mm:ss] text" lines.
 *
 * NOTE, STYLE and REGION blocks are skipped, cue settings ignored, markup removed and
 * voice spans (<v Name>) become a "Name: " prefix.
 */
final class vtt_parser {
    /** @var string Timing line: start --> end, optional cue settings. */
    private const TIMING = '/^\s*((?:\d+:)?\d{1,2}:\d{2}[.,]\d{1,3})\s+-->\s+((?:\d+:)?\d{1,2}:\d{2}[.,]\d{1,3})(?:\s.*)?$/';

    /**
     * Parse WebVTT into cues.
     *
     * @param string $vtt File content (UTF-8, UTF-16 with BOM or Windows-1250).
     * @return array<int, array{start: float, end: float, speaker: string|null, text: string}>
     */
    public static function parse(string $vtt): array {
        $vtt = plain::utf8($vtt);
        $blocks = preg_split("/\n[ \t]*\n/", trim($vtt));
        $cues = [];
        foreach ($blocks as $index => $block) {
            $lines = explode("\n", trim($block));
            if ($index === 0 && str_starts_with($lines[0], 'WEBVTT')) {
                // Header block; a cue cannot share it.
                continue;
            }
            if (preg_match('/^(NOTE|STYLE|REGION)(\s|$)/', $lines[0])) {
                continue;
            }
            // Optional cue identifier before the timing line.
            if (!preg_match(self::TIMING, $lines[0]) && isset($lines[1]) && preg_match(self::TIMING, $lines[1])) {
                array_shift($lines);
            }
            if (!preg_match(self::TIMING, array_shift($lines), $m)) {
                continue;
            }
            [$speaker, $text] = self::clean(implode("\n", $lines));
            if ($text === '') {
                continue;
            }
            $cues[] = [
                'start' => self::seconds($m[1]),
                'end' => self::seconds($m[2]),
                'speaker' => $speaker,
                'text' => $text,
            ];
        }
        return $cues;
    }

    /**
     * Cues as transcript lines "[mm:ss] Speaker: text" ([h:mm:ss] from one hour).
     *
     * @param array $cues Cues from parse().
     * @return string
     */
    public static function to_text(array $cues): string {
        $lines = [];
        foreach ($cues as $cue) {
            $lines[] = '[' . self::timestamp($cue['start']) . '] '
                . ($cue['speaker'] !== null ? $cue['speaker'] . ': ' : '') . $cue['text'];
        }
        return implode("\n", $lines);
    }

    /**
     * Format seconds as mm:ss or h:mm:ss.
     *
     * @param float $seconds Seconds.
     * @return string
     */
    public static function timestamp(float $seconds): string {
        $s = (int)floor($seconds);
        $h = intdiv($s, 3600);
        $m = intdiv($s % 3600, 60);
        return $h > 0 ? sprintf('%d:%02d:%02d', $h, $m, $s % 60) : sprintf('%02d:%02d', $m, $s % 60);
    }

    /**
     * Seconds of a VTT timestamp ([hh:]mm:ss.ttt).
     *
     * @param string $time Timestamp.
     * @return float
     */
    private static function seconds(string $time): float {
        $parts = array_reverse(explode(':', str_replace(',', '.', $time)));
        return (float)$parts[0] + 60 * (int)($parts[1] ?? 0) + 3600 * (int)($parts[2] ?? 0);
    }

    /**
     * Remove markup from cue text and extract the first voice name.
     *
     * @param string $text Cue payload.
     * @return array{0: string|null, 1: string}
     */
    private static function clean(string $text): array {
        $speaker = null;
        if (preg_match('/<v(?:\.[^\s>]+)*\s+([^>]+)>/', $text, $m)) {
            $speaker = trim($m[1]);
        }
        $text = preg_replace('/<[^>]*>/', '', $text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace(["\u{200E}", "\u{200F}", "\u{00A0}"], ['', '', ' '], $text);
        $text = trim(preg_replace('/\s+/u', ' ', $text));
        return [$speaker !== '' ? $speaker : null, $text];
    }
}
