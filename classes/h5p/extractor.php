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
 * H5P text extraction with an answer filter.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\h5p;

use stored_file;
use ZipArchive;

/**
 * Reads h5p.json and content/content.json from a package (or the core h5p table) and collects texts.
 *
 * With the filter on, fields revealing solutions are dropped, answer markers in Blanks/DragText are
 * blanked, MarkTheWords markers removed, and answers whose order reveals the correct one are sorted.
 */
final class extractor {
    /** @var string[] Keys never containing learning content (settings, UI strings, media metadata). */
    private const SKIP = ['l10n', 'UI', 'i10n', 'a11y', 'behaviour', 'override', 'metadata', 'copyright',
        'overallFeedback', 'subContentId', 'library', 'path', 'mime', 'license', 'source', 'url', 'width', 'height',
        'contentType', 'extraTitle', 'texts', 'endGame'];

    /** @var string[] Keys revealing correct answers or answer-specific feedback. */
    private const ANSWER_KEYS = ['correct', 'isCorrect', 'correctAnswer', 'correctAnswers', 'tipsAndFeedback', 'feedback',
        'chosenFeedback', 'notChosenFeedback', 'solution', 'solutionText', 'sampleSolution', 'keywords',
        'correctElements'];

    /** @var array<string, string> Content types whose answer list order reveals the correct answer => key. */
    private const ORDERED_ANSWERS = ['H5P.SingleChoiceSet' => 'answers', 'H5P.Summary' => 'summary'];

    /** @var int Largest JSON part read (uncompressed). */
    private const MAX_JSON_BYTES = 16 * 1024 * 1024;

    /**
     * Extract from an .h5p file.
     *
     * @param stored_file $file Package.
     * @param bool $filter Remove answers.
     * @return array{library: string, title: string, text: string}|null Null when unreadable.
     */
    public static function from_file(stored_file $file, bool $filter): ?array {
        [$main, $content] = self::read_package($file) ?? self::read_deployed($file) ?? [null, null];
        if ($content === null) {
            return null;
        }
        return [
            'library' => (string)($main['mainLibrary'] ?? ''),
            'title' => (string)($main['title'] ?? ''),
            'text' => self::text($content, (string)($main['mainLibrary'] ?? ''), $filter),
        ];
    }

    /**
     * Texts of decoded content.json, with [Slide n] / [Chapter n] markers for presentations and books.
     *
     * @param array $content Decoded content.json.
     * @param string $library Main library machine name.
     * @param bool $filter Remove answers.
     * @return string
     */
    public static function text(array $content, string $library, bool $filter): string {
        $parts = [];
        if (isset($content['presentation']['slides']) && is_array($content['presentation']['slides'])) {
            foreach (array_values($content['presentation']['slides']) as $i => $slide) {
                $parts[] = self::section('[Slide ' . ($i + 1) . ']', $slide, $library, $filter);
            }
        } else if (isset($content['chapters']) && is_array($content['chapters'])) {
            foreach (array_values($content['chapters']) as $i => $chapter) {
                $title = is_array($chapter) ? trim((string)($chapter['metadata']['title'] ?? '')) : '';
                $parts[] = self::section(
                    '[Chapter ' . ($i + 1) . ($title !== '' ? ': ' . $title : '') . ']',
                    $chapter,
                    $library,
                    $filter
                );
            }
        } else {
            $parts[] = self::section('', $content, $library, $filter);
        }
        return trim(implode("\n\n", array_filter($parts, fn($p) => $p !== '')));
    }

    /**
     * One marked section of unique texts.
     *
     * @param string $marker Marker line or ''.
     * @param mixed $node JSON node.
     * @param string $library Library.
     * @param bool $filter Filter.
     * @return string
     */
    private static function section(string $marker, $node, string $library, bool $filter): string {
        $texts = [];
        self::walk($node, $library, $filter, '', $texts);
        $texts = array_values(array_unique($texts));
        return $marker === '' ? implode("\n", $texts) : $marker . "\n" . implode("\n", $texts);
    }

    /**
     * Collect strings recursively.
     *
     * @param mixed $node Node.
     * @param string $library Machine name of the content type the node belongs to.
     * @param bool $filter Filter answers.
     * @param string $key Key of the node in its parent.
     * @param string[] $texts Collected texts.
     * @return void
     */
    private static function walk($node, string $library, bool $filter, string $key, array &$texts): void {
        if (is_string($node)) {
            $text = self::clean($node, $library, $filter);
            if ($text !== '') {
                $texts[] = $text;
            }
            return;
        }
        if (!is_array($node)) {
            return;
        }
        if (isset($node['library'], $node['params']) && is_string($node['library']) && is_array($node['params'])) {
            $library = strtok($node['library'], ' ');
            self::walk($node['params'], $library, $filter, 'params', $texts);
            return;
        }
        if ($filter && (self::ORDERED_ANSWERS[$library] ?? null) === $key && array_is_list($node)) {
            $sorted = $node;
            usort($sorted, fn($a, $b) => strcmp(is_string($a) ? $a : json_encode($a), is_string($b) ? $b : json_encode($b)));
            $node = $sorted;
        }
        foreach ($node as $childkey => $child) {
            $childkey = (string)$childkey;
            if (in_array($childkey, self::SKIP, true) || ($filter && in_array($childkey, self::ANSWER_KEYS, true))) {
                continue;
            }
            self::walk($child, $library, $filter, $childkey, $texts);
        }
    }

    /**
     * Plain text of one string; answer markers handled when filtering.
     *
     * @param string $value Raw string (often HTML).
     * @param string $library Content type.
     * @param bool $filter Filter answers.
     * @return string
     */
    private static function clean(string $value, string $library, bool $filter): string {
        if ($filter && in_array($library, ['H5P.Blanks', 'H5P.DragText'], true)) {
            $value = preg_replace('/\*[^*\n]+\*/u', '____', $value);
        } else if ($filter && $library === 'H5P.MarkTheWords') {
            $value = preg_replace('/\*([^*\n]+)\*/u', '$1', $value);
        }
        $text = html_entity_decode(
            strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>', '</li>'], "\n", $value)),
            ENT_QUOTES | ENT_HTML5,
            'UTF-8'
        );
        $text = trim(preg_replace("/[ \t\x{00A0}]+/u", ' ', preg_replace("/\n\s*\n+/", "\n", $text)));
        if (preg_match('~^(https?:)?//\S+$|^#[0-9a-f]{3,8}$~i', $text)) {
            return '';
        }
        return $text;
    }

    /**
     * Read h5p.json and content.json from the package.
     *
     * @param stored_file $file Package.
     * @return array|null [h5p.json, content.json] or null.
     */
    private static function read_package(stored_file $file): ?array {
        $path = make_request_directory() . '/package.h5p';
        $file->copy_content_to($path);
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return null;
        }
        $main = self::json_part($zip, 'h5p.json');
        $content = self::json_part($zip, 'content/content.json');
        $zip->close();
        @unlink($path);
        return $content === null ? null : [$main ?? [], $content];
    }

    /**
     * Decode a JSON part of the package.
     *
     * @param ZipArchive $zip Archive.
     * @param string $name Part.
     * @return array|null
     */
    private static function json_part(ZipArchive $zip, string $name): ?array {
        $stat = $zip->statName($name);
        if ($stat === false || $stat['size'] > self::MAX_JSON_BYTES) {
            return null;
        }
        $data = json_decode((string)$zip->getFromName($name), true);
        return is_array($data) ? $data : null;
    }

    /**
     * Fallback: content deployed by core H5P (table h5p).
     *
     * @param stored_file $file Package.
     * @return array|null
     */
    private static function read_deployed(stored_file $file): ?array {
        global $DB;
        $h5p = \core_h5p\api::get_content_from_pathnamehash($file->get_pathnamehash());
        $content = $h5p ? json_decode((string)$h5p->jsoncontent, true) : null;
        if (!is_array($content)) {
            return null;
        }
        $library = $DB->get_field('h5p_libraries', 'machinename', ['id' => $h5p->mainlibraryid]);
        return [['mainLibrary' => (string)$library, 'title' => ''], $content];
    }
}
