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
 * Office Open XML and OpenDocument text extraction.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\extract;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use moodle_exception;
use ZipArchive;

/**
 * DOCX, PPTX, XLSX, ODT and ODP via ZipArchive and DOM. No macros or external resources are evaluated.
 */
final class office {
    /** @var int Largest XML part read from an archive, uncompressed (guards against zip bombs). */
    private const MAX_PART_BYTES = 64 * 1024 * 1024;

    /** @var array<string, string> XML namespaces. */
    private const NS = [
        'w' => 'http://schemas.openxmlformats.org/wordprocessingml/2006/main',
        'mc' => 'http://schemas.openxmlformats.org/markup-compatibility/2006',
        'a' => 'http://schemas.openxmlformats.org/drawingml/2006/main',
        'p' => 'http://schemas.openxmlformats.org/presentationml/2006/main',
        'r' => 'http://schemas.openxmlformats.org/officeDocument/2006/relationships',
        's' => 'http://schemas.openxmlformats.org/spreadsheetml/2006/main',
        'rel' => 'http://schemas.openxmlformats.org/package/2006/relationships',
        'ep' => 'http://schemas.openxmlformats.org/officeDocument/2006/extended-properties',
        'office' => 'urn:oasis:names:tc:opendocument:xmlns:office:1.0',
        'text' => 'urn:oasis:names:tc:opendocument:xmlns:text:1.0',
        'draw' => 'urn:oasis:names:tc:opendocument:xmlns:drawing:1.0',
        'presentation' => 'urn:oasis:names:tc:opendocument:xmlns:presentation:1.0',
    ];

    /**
     * Word document: paragraphs in order; page count from docProps/app.xml when present.
     *
     * @param string $path File path.
     * @return result
     */
    public static function docx(string $path): result {
        $zip = self::open($path);
        $xp = self::xml($zip, 'word/document.xml');
        $lines = [];
        foreach ($xp->query('//w:body//w:p[not(ancestor::w:p)]') as $p) {
            $lines[] = self::ooxml_text($xp, $p, 'w');
        }
        $pages = 1;
        if ($zip->locateName('docProps/app.xml') !== false) {
            $pages = max(1, (int)self::xml($zip, 'docProps/app.xml')->evaluate('string(//ep:Pages)'));
        }
        $zip->close();
        return self::result(self::join_lines($lines), $pages);
    }

    /**
     * PowerPoint: slides in presentation order, each with its speaker notes.
     *
     * @param string $path File path.
     * @return result
     */
    public static function pptx(string $path): result {
        $zip = self::open($path);
        $pres = self::xml($zip, 'ppt/presentation.xml');
        $rels = self::rels($zip, 'ppt/_rels/presentation.xml.rels', 'ppt');
        $parts = [];
        $n = 0;
        foreach ($pres->query('//p:sldIdLst/p:sldId') as $sld) {
            $target = $rels[$sld->getAttributeNS(self::NS['r'], 'id')]['target'] ?? null;
            if ($target === null || $zip->locateName($target) === false) {
                continue;
            }
            $n++;
            $slide = self::xml($zip, $target);
            $text = self::paragraphs($slide, '//p:cSld//a:p');
            $part = "[Slide $n]\n" . $text;
            $relsname = dirname($target) . '/_rels/' . basename($target) . '.rels';
            foreach (self::rels($zip, $relsname, dirname($target)) as $rel) {
                if (str_ends_with($rel['type'], '/notesSlide') && $zip->locateName($rel['target']) !== false) {
                    $notes = self::paragraphs(
                        self::xml($zip, $rel['target']),
                        '//p:sp[not(.//p:ph[@type="sldNum" or @type="sldImg" or @type="hdr" or @type="ftr" or @type="dt"])]//a:p'
                    );
                    if ($notes !== '') {
                        $part .= "\n[Notes]\n" . $notes;
                    }
                }
            }
            $parts[] = $part;
        }
        $zip->close();
        return self::result_with_markers($parts);
    }

    /**
     * Excel: each sheet as tab-separated rows.
     *
     * @param string $path File path.
     * @return result
     */
    public static function xlsx(string $path): result {
        $zip = self::open($path);
        $shared = [];
        if ($zip->locateName('xl/sharedStrings.xml') !== false) {
            $ss = self::xml($zip, 'xl/sharedStrings.xml');
            foreach ($ss->query('//s:sst/s:si') as $si) {
                $text = '';
                foreach ($ss->query('.//s:t[not(ancestor::s:rPh)]', $si) as $t) {
                    $text .= $t->textContent;
                }
                $shared[] = $text;
            }
        }
        $book = self::xml($zip, 'xl/workbook.xml');
        $rels = self::rels($zip, 'xl/_rels/workbook.xml.rels', 'xl');
        $parts = [];
        foreach ($book->query('//s:sheets/s:sheet') as $sheet) {
            $target = $rels[$sheet->getAttributeNS(self::NS['r'], 'id')]['target'] ?? null;
            if ($target === null || $zip->locateName($target) === false) {
                continue;
            }
            $xp = self::xml($zip, $target);
            $rows = [];
            foreach ($xp->query('//s:sheetData/s:row') as $row) {
                $cells = [];
                foreach ($xp->query('s:c', $row) as $c) {
                    $type = $c->getAttribute('t');
                    $value = $xp->evaluate('string(s:v)', $c);
                    $cells[] = match ($type) {
                        's' => $shared[(int)$value] ?? '',
                        'inlineStr' => $xp->evaluate('string(s:is)', $c),
                        'b' => $value === '1' ? 'TRUE' : 'FALSE',
                        default => $value,
                    };
                }
                $line = rtrim(implode("\t", $cells));
                if (trim($line) !== '') {
                    $rows[] = $line;
                }
            }
            $parts[] = '[Sheet ' . $sheet->getAttribute('name') . "]\n" . implode("\n", $rows);
        }
        $zip->close();
        return self::result_with_markers($parts);
    }

    /**
     * OpenDocument text.
     *
     * @param string $path File path.
     * @return result
     */
    public static function odt(string $path): result {
        $zip = self::open($path);
        $xp = self::xml($zip, 'content.xml');
        $zip->close();
        $lines = [];
        $query = '//office:text//*[(self::text:p or self::text:h) and not(ancestor::text:p) and not(ancestor::text:h)]';
        foreach ($xp->query($query) as $p) {
            $lines[] = self::odf_text($p);
        }
        return self::result(self::join_lines($lines), 1);
    }

    /**
     * OpenDocument presentation: slides with speaker notes.
     *
     * @param string $path File path.
     * @return result
     */
    public static function odp(string $path): result {
        $zip = self::open($path);
        $xp = self::xml($zip, 'content.xml');
        $zip->close();
        $parts = [];
        foreach ($xp->query('//office:presentation/draw:page') as $i => $page) {
            $lines = [];
            foreach ($xp->query('.//text:p[not(ancestor::presentation:notes) and not(ancestor::text:p)]', $page) as $p) {
                $lines[] = self::odf_text($p);
            }
            $notes = [];
            foreach ($xp->query('.//presentation:notes//text:p[not(ancestor::text:p)]', $page) as $p) {
                $notes[] = self::odf_text($p);
            }
            $part = '[Slide ' . ($i + 1) . "]\n" . self::join_lines($lines);
            $notes = self::join_lines($notes);
            if ($notes !== '') {
                $part .= "\n[Notes]\n" . $notes;
            }
            $parts[] = $part;
        }
        return self::result_with_markers($parts);
    }

    /**
     * Open an archive.
     *
     * @param string $path File path.
     * @return ZipArchive
     * @throws moodle_exception
     */
    private static function open(string $path): ZipArchive {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new moodle_exception('extractfailed', 'local_mcp4ccs');
        }
        return $zip;
    }

    /**
     * Parse an XML part with network access disabled.
     *
     * @param ZipArchive $zip Archive.
     * @param string $name Part name.
     * @return DOMXPath
     * @throws moodle_exception
     */
    private static function xml(ZipArchive $zip, string $name): DOMXPath {
        $stat = $zip->statName($name);
        if ($stat === false || $stat['size'] > self::MAX_PART_BYTES) {
            throw new moodle_exception('extractfailed', 'local_mcp4ccs');
        }
        $data = $zip->getFromName($name);
        $doc = new DOMDocument();
        if ($data === false || !$doc->loadXML($data, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            throw new moodle_exception('extractfailed', 'local_mcp4ccs');
        }
        $xp = new DOMXPath($doc);
        foreach (self::NS as $prefix => $uri) {
            $xp->registerNamespace($prefix, $uri);
        }
        return $xp;
    }

    /**
     * Relationships of a part, by id, with targets resolved to archive paths.
     *
     * @param ZipArchive $zip Archive.
     * @param string $name Relationships part.
     * @param string $base Directory that relative targets start from.
     * @return array<string, array{target: string, type: string}>
     */
    private static function rels(ZipArchive $zip, string $name, string $base): array {
        if ($zip->locateName($name) === false) {
            return [];
        }
        $xp = self::xml($zip, $name);
        $out = [];
        foreach ($xp->query('//rel:Relationship') as $rel) {
            if ($rel->getAttribute('TargetMode') === 'External') {
                continue;
            }
            $target = $rel->getAttribute('Target');
            $path = str_starts_with($target, '/') ? ltrim($target, '/') : $base . '/' . $target;
            $out[$rel->getAttribute('Id')] = ['target' => self::normalise($path), 'type' => $rel->getAttribute('Type')];
        }
        return $out;
    }

    /**
     * Resolve "." and ".." segments of an archive path.
     *
     * @param string $path Path.
     * @return string
     */
    private static function normalise(string $path): string {
        $out = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                array_pop($out);
            } else if ($segment !== '.' && $segment !== '') {
                $out[] = $segment;
            }
        }
        return implode('/', $out);
    }

    /**
     * Join the text of DrawingML paragraphs matched by a query.
     *
     * @param DOMXPath $xp Document.
     * @param string $query Paragraph query.
     * @return string
     */
    private static function paragraphs(DOMXPath $xp, string $query): string {
        $lines = [];
        foreach ($xp->query($query) as $p) {
            $lines[] = self::ooxml_text($xp, $p, 'a');
        }
        return self::join_lines($lines);
    }

    /**
     * Text of one OOXML paragraph (w:p or a:p), skipping compatibility fallbacks.
     *
     * @param DOMXPath $xp Document.
     * @param DOMNode $p Paragraph.
     * @param string $ns Namespace prefix: w or a.
     * @return string
     */
    private static function ooxml_text(DOMXPath $xp, DOMNode $p, string $ns): string {
        $text = '';
        $query = ".//$ns:t[not(ancestor::mc:Fallback)] | .//$ns:tab[not(ancestor::mc:Fallback)]"
            . " | .//$ns:br[not(ancestor::mc:Fallback)]" . ($ns === 'w' ? ' | .//w:cr' : '');
        foreach ($xp->query($query, $p) as $node) {
            $text .= match ($node->localName) {
                't' => $node->textContent,
                'tab' => "\t",
                default => "\n",
            };
        }
        return $text;
    }

    /**
     * Text of an ODF paragraph, expanding spaces, tabs and line breaks.
     *
     * @param DOMNode $node Node.
     * @return string
     */
    private static function odf_text(DOMNode $node): string {
        $text = '';
        foreach ($node->childNodes as $child) {
            if ($child->nodeType === XML_TEXT_NODE || $child->nodeType === XML_CDATA_SECTION_NODE) {
                $text .= $child->nodeValue;
            } else if ($child instanceof DOMElement && $child->namespaceURI === self::NS['text']) {
                $text .= match ($child->localName) {
                    's' => str_repeat(' ', max(1, (int)$child->getAttributeNS(self::NS['text'], 'c'))),
                    'tab' => "\t",
                    'line-break' => "\n",
                    'note' => '',
                    default => self::odf_text($child),
                };
            } else if ($child instanceof DOMElement) {
                $text .= self::odf_text($child);
            }
        }
        return $text;
    }

    /**
     * Join non-empty lines.
     *
     * @param string[] $lines Lines.
     * @return string
     */
    private static function join_lines(array $lines): string {
        return trim(implode("\n", array_filter(array_map('rtrim', $lines), fn($l) => trim($l) !== '')));
    }

    /**
     * Result for marker-separated parts (slides, sheets).
     *
     * @param string[] $parts Parts with markers.
     * @return result
     */
    private static function result_with_markers(array $parts): result {
        $hastext = false;
        foreach ($parts as $part) {
            // A part with only its marker line has no text.
            $hastext = $hastext || str_contains(trim($part), "\n");
        }
        return $hastext ? new result(result::OK, implode("\n\n", $parts), count($parts))
            : new result(result::NO_TEXT, '', count($parts));
    }

    /**
     * Result for a flowing document.
     *
     * @param string $text Text.
     * @param int $pages Pages.
     * @return result
     */
    private static function result(string $text, int $pages): result {
        return $text === '' ? new result(result::NO_TEXT, '', $pages) : new result(result::OK, $text, $pages);
    }
}
