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

namespace local_mcp4ccs;

use local_mcp4ccs\recording\vtt_parser;

/**
 * WebVTT parser.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers    \local_mcp4ccs\recording\vtt_parser
 */
final class vtt_parser_test extends \basic_testcase {
    public function test_turboscribe_file(): void {
        $cues = vtt_parser::parse(file_get_contents(__DIR__ . '/fixtures/turboscribe_sample.vtt'));
        $this->assertCount(24, $cues);
        $this->assertEqualsWithDelta(0.52, $cues[0]['start'], 0.001);
        $this->assertEqualsWithDelta(14.28, $cues[0]['end'], 0.001);
        $this->assertNull($cues[0]['speaker']);
        $this->assertStringStartsWith('Witam, panowie są już po spotkaniu', $cues[0]['text']);

        $lines = explode("\n", vtt_parser::to_text($cues));
        $this->assertCount(24, $lines);
        $this->assertStringStartsWith('[00:00] Witam, panowie', $lines[0]);
        $this->assertSame('[00:57] Dziękuję, a co to zmienia strategicznie?', $lines[4]);
        $this->assertSame('[03:22] Dzięki!', $lines[23]);
    }

    public function test_blocks_markup_and_speakers(): void {
        $vtt = "\xEF\xBB\xBFWEBVTT - Kind: captions\r\n\r\n"
            . "STYLE\r\n::cue { color: red }\r\n\r\n"
            . "REGION\r\nid:fred width:40%\r\n\r\n"
            . "NOTE To jest komentarz\r\nw dwóch liniach\r\n\r\n"
            . "intro\r\n00:01.000 --> 00:04.000 align:start position:10%\r\n"
            . "<v.loud Anna Nowak>Dzień <b>dobry</b>,\r\nwitam &amp; zapraszam</v>\r\n\r\n"
            . "1:02:03.500 --> 1:02:05.000\r\n<c.yellow>Po</c> <00:02:04.000>godzinie &lt;3&gt;\r\n\r\n"
            . "00:00:10.000 --> 00:00:11.000\r\n<i></i>\r\n\r\n"
            . "bez czasu\r\ntylko tekst\r\n";
        $cues = vtt_parser::parse($vtt);
        $this->assertCount(2, $cues);
        $this->assertSame('Anna Nowak', $cues[0]['speaker']);
        $this->assertSame('Dzień dobry, witam & zapraszam', $cues[0]['text']);
        $this->assertEqualsWithDelta(3723.5, $cues[1]['start'], 0.001);
        $this->assertSame(
            "[00:01] Anna Nowak: Dzień dobry, witam & zapraszam\n[1:02:03] Po godzinie <3>",
            vtt_parser::to_text($cues)
        );
    }

    public function test_empty_and_invalid_input(): void {
        $this->assertSame([], vtt_parser::parse(''));
        $this->assertSame([], vtt_parser::parse("WEBVTT\n\nNOTE tylko notatka\n"));
        $this->assertSame([], vtt_parser::parse('to nie jest VTT'));
    }
}
