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

use local_mcp4ccs\local\markdown;

/**
 * HTML to Markdown.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers    \local_mcp4ccs\local\markdown
 */
final class markdown_test extends \basic_testcase {
    public function test_elements(): void {
        $html = '<h2>Proces  CCS</h2>
            <p>Pierwszy <strong>akapit</strong> z <em>kursywą</em>, <b>b</b>, <i>i</i> i [[Sponsor]].</p>
            <ul><li>Jeden<ul><li>Pod a</li><li>Pod <strong>b</strong></li></ul></li><li><p>Dwa</p></li></ul>
            <ol start="3"><li>Trzy</li><li>Cztery<ol><li>Zagnieżdżony</li></ol></li></ol>
            <table><thead><tr><th>Rola</th><th>Opis | uwagi</th></tr></thead>
            <tbody><tr><td>Sponsor</td><td><p>Decyduje</p></td></tr><tr><td>Champion</td></tr></tbody></table>
            <p>Zobacz <a href="https://customercentric.pl/a b">stronę</a>, <a href="https://x.pl">https://x.pl</a>,
            stronę <a href="https://moodle/mod/wiki/view.php?pageid=7">listy</a> i <a href="/inne.php">tekst</a>.<br>
            Obraz: <img src="@@PLUGINFILE@@/d.png" alt="Diagram procesu">, bez opisu: <img src="x.png">.</p>
            <script>alert(1)</script><style>p{}</style>
            <div><span>Zwykły</span> tekst <code>kod</code></div>';
        $expected = "## Proces CCS\n\n"
            . "Pierwszy **akapit** z *kursywą*, **b**, *i* i [[Sponsor]].\n\n"
            . "- Jeden\n  - Pod a\n  - Pod **b**\n- Dwa\n\n"
            . "3. Trzy\n4. Cztery\n   1. Zagnieżdżony\n\n"
            . "| Rola | Opis \\| uwagi |\n| --- | --- |\n| Sponsor | Decyduje |\n| Champion |  |\n\n"
            . "Zobacz [stronę](https://customercentric.pl/a%20b), <https://x.pl>, stronę [[Lista celów|listy]] i tekst.\n"
            . "Obraz: Diagram procesu, bez opisu: .\n\n"
            . "Zwykły tekst kod";
        $mapper = fn(string $href) => str_contains($href, 'pageid=7') ? 'Lista celów' : null;
        $this->assertSame($expected, markdown::from_html($html, $mapper));
    }

    public function test_empty_and_plain(): void {
        $this->assertSame('', markdown::from_html(''));
        $this->assertSame('', markdown::from_html('<p> </p><script>x</script>'));
        $this->assertSame('Sam tekst & znak', markdown::from_html('Sam tekst &amp; znak'));
        $this->assertSame("A\n\nB", markdown::from_html('<p>A</p><p></p><p>B</p>'));
    }
}
