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

use advanced_testcase;
use context_module;
use context_system;
use local_mcp4ccs\extract\manager;
use local_mcp4ccs\extract\result;
use local_mcp4ccs\task\extract_pending;
use stored_file;

/**
 * Text extractors, cache and the scheduled task.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers    \local_mcp4ccs\extract\manager
 * @covers    \local_mcp4ccs\extract\pdf
 * @covers    \local_mcp4ccs\extract\office
 * @covers    \local_mcp4ccs\extract\plain
 * @covers    \local_mcp4ccs\task\extract_pending
 */
final class extract_manager_test extends advanced_testcase {
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    /**
     * Store content as a file.
     *
     * @param string $name File name.
     * @param string $content Content.
     * @return stored_file
     */
    private function file(string $name, string $content): stored_file {
        static $item = 0;
        return get_file_storage()->create_file_from_string([
            'contextid' => context_system::instance()->id, 'component' => 'local_mcp4ccs', 'filearea' => 'test',
            'itemid' => ++$item, 'filepath' => '/', 'filename' => $name,
        ], $content);
    }

    /**
     * Extract a fixture.
     *
     * @param string $fixture Fixture name.
     * @return result
     */
    private function fixture(string $fixture): result {
        return (new manager())->get($this->file($fixture, file_get_contents(__DIR__ . '/fixtures/' . $fixture)));
    }

    public function test_pdf(): void {
        if (!is_executable('/usr/bin/pdftotext')) {
            $this->markTestSkipped('pdftotext not installed');
        }
        $r = $this->fixture('sample.pdf');
        $this->assertSame(result::OK, $r->status);
        $this->assertSame(2, $r->pages);
        $this->assertMatchesRegularExpression("/^\[Page 1\]\nFirst page.*\n\n\[Page 2\]\nSecond page about Champion$/s", $r->text);
    }

    public function test_pdf_without_text_needs_ocr(): void {
        if (!is_executable('/usr/bin/pdftotext')) {
            $this->markTestSkipped('pdftotext not installed');
        }
        $r = $this->fixture('scan.pdf');
        $this->assertSame(result::NEEDS_OCR, $r->status);
        $this->assertSame('', $r->text);
        $this->assertSame(1, $r->pages);
    }

    public function test_docx(): void {
        $r = $this->fixture('sample.docx');
        $this->assertSame(result::OK, $r->status);
        $this->assertSame(2, $r->pages);
        $this->assertSame("Zażółć gęślą jaźń\nKrok 1\tDiagnoza\nKomórka A", $r->text);
    }

    public function test_pptx_slides_in_presentation_order_with_notes(): void {
        $r = $this->fixture('sample.pptx');
        $this->assertSame(result::OK, $r->status);
        $this->assertSame(2, $r->pages);
        $this->assertSame("[Slide 1]\nAgenda szkolenia\nPunkt pierwszy\nPunkt drugi\n[Notes]\nNotatka prowadzącego"
            . "\n\n[Slide 2]\nPodsumowanie", $r->text);
    }

    public function test_xlsx(): void {
        $r = $this->fixture('sample.xlsx');
        $this->assertSame(result::OK, $r->status);
        $this->assertSame("[Sheet Lejek]\nEtap\tWartość\nKwalifikacja\t1500\tuwaga", $r->text);
    }

    public function test_odt_and_odp(): void {
        $odt = $this->fixture('sample.odt');
        $this->assertSame("Nagłówek\nPierwszy  akapit\tz tabulatorem\nDruga\nlinia", $odt->text);
        $odp = $this->fixture('sample.odp');
        $this->assertSame("[Slide 1]\nSlajd pierwszy\n[Notes]\nNotatka ODP\n\n[Slide 2]\nSlajd drugi", $odp->text);
    }

    public function test_plain_html_and_legacy_encoding(): void {
        $vtt = $this->fixture('turboscribe_sample.vtt');
        $this->assertSame(result::OK, $vtt->status);
        $this->assertStringStartsWith('WEBVTT', $vtt->text);
        $html = (new manager())->get($this->file(
            'a.html',
            '<h1>Tytuł</h1><p>Treść <strong>ważna</strong> <script>x()</script></p>'
        ));
        $this->assertStringContainsString('Treść', $html->text);
        $this->assertStringContainsString('Treść ważna', $html->text);
        $this->assertStringNotContainsString('<p>', $html->text);
        $cp1250 = (new manager())->get($this->file('stary.txt', \core_text::convert('Łódź', 'utf-8', 'windows-1250')));
        $this->assertSame('Łódź', $cp1250->text);
    }

    public function test_utf16_with_bom(): void {
        $text = "Zażółć gęślą jaźń\r\nDruga linia";
        $le = "\xFF\xFE" . \core_text::convert($text, 'utf-8', 'utf-16le');
        $be = "\xFE\xFF" . \core_text::convert($text, 'utf-8', 'utf-16be');
        $expected = "Zażółć gęślą jaźń\nDruga linia";
        $this->assertSame($expected, (new manager())->get($this->file('le.txt', $le))->text);
        $this->assertSame($expected, (new manager())->get($this->file('be.csv', $be))->text);
        // UTF-8 BOM is stripped.
        $this->assertSame('Łódź', (new manager())->get($this->file('bom.txt', "\xEF\xBB\xBFŁódź"))->text);
    }

    public function test_unsupported_and_broken_files(): void {
        $this->assertSame(result::NO_TEXT, (new manager())->get($this->file('obraz.png', 'binary'))->status);
        $this->assertSame(result::ERROR, (new manager())->get($this->file('zepsuty.docx', 'not a zip'))->status);
    }

    public function test_cache_by_contenthash(): void {
        global $DB;
        $manager = new class extends manager {
            /** @var int */
            public $runs = 0;
            /**
             * Count extractor runs.
             *
             * @param stored_file $file File.
             * @param string $format Format.
             * @return result
             */
            protected function extract(stored_file $file, string $format): result {
                $this->runs++;
                return parent::extract($file, $format);
            }
        };
        $a = $this->file('a.txt', 'ta sama treść');
        $b = $this->file('b.txt', 'ta sama treść');
        $this->assertSame('ta sama treść', $manager->get($a)->text);
        $this->assertSame('ta sama treść', $manager->get($b)->text);
        $this->assertSame(1, $manager->runs);
        $row = $DB->get_record('local_mcp4ccs_extract', ['contenthash' => $a->get_contenthash()]);
        $this->assertSame(result::OK, $row->status);
        $this->assertSame('ta sama treść', $row->text);
    }

    public function test_errors_are_retried_after_delay(): void {
        global $DB;
        set_config('pdftotextpath', '/nonexistent/pdftotext', 'local_mcp4ccs');
        $file = $this->file('a.pdf', file_get_contents(__DIR__ . '/fixtures/sample.pdf'));
        $this->assertSame(result::ERROR, (new manager())->get($file)->status);
        $this->assertSame('pending', manager::predicted_status($file));

        if (!is_executable('/usr/bin/pdftotext')) {
            return;
        }
        set_config('pdftotextpath', '/usr/bin/pdftotext', 'local_mcp4ccs');
        $this->assertSame(result::ERROR, (new manager())->get($file)->status, 'Cached error before the retry delay');
        $DB->set_field('local_mcp4ccs_extract', 'timeextracted', time() - manager::ERROR_RETRY - 1);
        $this->assertSame(result::OK, (new manager())->get($file)->status);
    }

    public function test_too_large_is_not_cached(): void {
        global $DB;
        set_config('maxfilesize', 1, 'local_mcp4ccs');
        $file = $this->file('duzy.txt', str_repeat('a', 1024 * 1024 + 1));
        $this->assertSame(result::TOO_LARGE, manager::predicted_status($file));
        $this->assertSame(result::TOO_LARGE, (new manager())->get($file)->status);
        $this->assertSame(0, $DB->count_records('local_mcp4ccs_extract'));
    }

    public function test_scheduled_task_extracts_course_files_only(): void {
        global $DB;
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $resource = $this->getDataGenerator()->create_module('resource', ['course' => $course->id]);
        $context = context_module::instance($resource->cmid);
        get_file_storage()->delete_area_files($context->id, 'mod_resource', 'content');
        $docx = get_file_storage()->create_file_from_string(
            ['contextid' => $context->id, 'component' => 'mod_resource',
            'filearea' => 'content', 'itemid' => 0, 'filepath' => '/', 'filename' => 'sample.docx'],
            file_get_contents(__DIR__ . '/fixtures/sample.docx')
        );
        $other = $this->file('nie-z-kursu.txt', 'pomijany');

        ob_start();
        (new extract_pending())->execute();
        ob_end_clean();

        $this->assertSame(result::OK, $DB->get_field(
            'local_mcp4ccs_extract',
            'status',
            ['contenthash' => $docx->get_contenthash()]
        ));
        $this->assertFalse($DB->record_exists('local_mcp4ccs_extract', ['contenthash' => $other->get_contenthash()]));
    }
}
