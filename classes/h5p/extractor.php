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
 * Reads h5p.json and content/content.json from a package (or the core h5p table) and collects texts for a person.
 *
 * Fields are chosen by the semantics.json of each library (from the package or from the libraries deployed in
 * Moodle): only text and html fields are kept; select, boolean, number, media and nested library values, common
 * (UI) strings and settings groups are skipped. Without semantics a list of keys is skipped instead (SKIP,
 * FALLBACK_SKIP).
 *
 * With the filter on, fields revealing solutions are dropped, answer markers in Blanks/DragText are
 * blanked, MarkTheWords markers removed, and answers whose order reveals the correct one are sorted.
 * With the filter off, correct answers are marked with [correct].
 */
final class extractor {
    /** @var string[] Keys never containing learning content (settings, UI strings, media metadata). */
    private const SKIP = ['l10n', 'UI', 'i10n', 'a11y', 'behaviour', 'override', 'metadata', 'copyright',
        'overallFeedback', 'subContentId', 'library', 'path', 'mime', 'license', 'source', 'url', 'width', 'height',
        'contentType', 'extraTitle', 'texts', 'endGame'];

    /**
     * @var string[] Keys skipped only without semantics: values of select fields and UI strings seen in H5P content
     * (CoursePresentation go-to-slide buttons, heading tags, dialogs and buttons of question types).
     * Keys ending with Label or Button are UI strings too.
     */
    private const FALLBACK_SKIP = ['goToSlideType', 'buttonSize', 'hTag', 'confirmCheck', 'confirmRetry', 'checkAnswer',
        'tryAgain', 'showSolution', 'showSolutions', 'submitAnswer', 'feedbackHeader', 'feedbackIncludedWord',
        'feedbackMissedWord', 'remainingChars', 'messageSave', 'ariaYourResult', 'correctText', 'incorrectText',
        'answerIsCorrect', 'answerIsWrong', 'answeredCorrectly', 'answeredIncorrectly', 'dropZoneIndex', 'empty',
        'grabbed', 'cancelledDragging', 'resetDropTitle', 'inputHasTipLabel', 'displayType', 'alignment', 'mode',
        'type', 'color', 'backgroundColor', 'theme'];

    /** @var string[] Keys revealing correct answers or answer-specific feedback. */
    private const ANSWER_KEYS = ['correct', 'isCorrect', 'correctAnswer', 'correctAnswers', 'tipsAndFeedback', 'feedback',
        'chosenFeedback', 'notChosenFeedback', 'solution', 'solutionText', 'sampleSolution', 'keywords',
        'correctElements'];

    /** @var array<string, string[]> Content type => answer keys that hold content there (slide keywords are titles). */
    private const NOT_ANSWERS = ['H5P.CoursePresentation' => ['keywords']];

    /** @var array<string, string> Content types whose answer list order reveals the correct answer => key. */
    private const ORDERED_ANSWERS = ['H5P.SingleChoiceSet' => 'answers', 'H5P.Summary' => 'summary'];

    /** @var string[] Semantics field types holding text for a person. */
    private const TEXT_TYPES = ['text', 'html'];

    /** @var string Marker of a correct answer when answers are included. */
    private const CORRECT = '[correct] ';

    /** @var int Largest JSON part read (uncompressed). */
    private const MAX_JSON_BYTES = 16 * 1024 * 1024;

    /** @var int Most semantics files read from one package. */
    private const MAX_SEMANTICS = 200;

    /**
     * Extract from an .h5p file.
     *
     * @param stored_file $file Package.
     * @param bool $filter Remove answers.
     * @return array{library: string, title: string, text: string}|null Null when unreadable.
     */
    public static function from_file(stored_file $file, bool $filter): ?array {
        [$main, $content, $packaged] = self::read_package($file) ?? self::read_deployed($file) ?? [null, null, []];
        if ($content === null) {
            return null;
        }
        $library = (string)($main['mainLibrary'] ?? '');
        return [
            'library' => $library,
            'title' => (string)($main['title'] ?? ''),
            'text' => self::text($content, self::versioned($main), $filter, self::semantics_loader($packaged)),
        ];
    }

    /**
     * Texts of decoded content.json, with [Slide n] / [Chapter n] markers for presentations and books.
     *
     * @param array $content Decoded content.json.
     * @param string $library Main library machine name, optionally with its version ("H5P.MultiChoice 1.16").
     * @param bool $filter Remove answers.
     * @param callable|null $semantics fn(string $library): ?array, the decoded semantics.json of a library.
     * @return string
     */
    public static function text(array $content, string $library, bool $filter, ?callable $semantics = null): string {
        $fields = $semantics ? $semantics($library) : null;
        $walker = new self($filter, $semantics);
        $machine = (string)strtok($library, ' ');
        $parts = [];
        if (isset($content['presentation']['slides']) && is_array($content['presentation']['slides'])) {
            $slide = self::field_at($fields, ['presentation', 'slides'])['field'] ?? null;
            foreach (array_values($content['presentation']['slides']) as $i => $node) {
                $parts[] = $walker->section('[Slide ' . ($i + 1) . ']', $node, $machine, $slide);
            }
        } else if (isset($content['chapters']) && is_array($content['chapters'])) {
            $chapterfield = self::field_at($fields, ['chapters'])['field'] ?? null;
            foreach (array_values($content['chapters']) as $i => $chapter) {
                $title = is_array($chapter) ? trim((string)($chapter['metadata']['title'] ?? '')) : '';
                $parts[] = $walker->section(
                    '[Chapter ' . ($i + 1) . ($title !== '' ? ': ' . $title : '') . ']',
                    $chapter,
                    $machine,
                    $chapterfield
                );
            }
        } else {
            $parts[] = $walker->section('', $content, $machine, $fields === null ? null : ['type' => 'group', 'fields' => $fields]);
        }
        return trim(implode("\n\n", array_filter($parts, fn($p) => $p !== '')));
    }

    /** @var bool Remove answers. */
    private bool $filter;

    /** @var callable|null Semantics loader. */
    private $semantics;

    /** @var string[] Texts of the current section. */
    private array $texts = [];

    /**
     * Constructor.
     *
     * @param bool $filter Remove answers.
     * @param callable|null $semantics Semantics loader.
     */
    private function __construct(bool $filter, ?callable $semantics) {
        $this->filter = $filter;
        $this->semantics = $semantics;
    }

    /**
     * One marked section of unique texts.
     *
     * @param string $marker Marker line or ''.
     * @param mixed $node JSON node.
     * @param string $library Library.
     * @param array|null $field Semantics field of the node, null when unknown.
     * @return string
     */
    private function section(string $marker, $node, string $library, ?array $field): string {
        $this->texts = [];
        if ($field === null) {
            $this->walk($node, $library, '');
        } else {
            $this->field($field, $node, $library);
        }
        $texts = array_values(array_unique($this->texts));
        return $marker === '' ? implode("\n", $texts) : $marker . "\n" . implode("\n", $texts);
    }

    /**
     * Collect the texts of a value described by a semantics field.
     *
     * @param array $field Semantics field.
     * @param mixed $value Content value.
     * @param string $library Machine name of the content type the value belongs to.
     * @return void
     */
    private function field(array $field, $value, string $library): void {
        $name = (string)($field['name'] ?? '');
        if (!empty($field['common']) || in_array($name, self::SKIP, true) || $this->answer($name, $library)) {
            return;
        }
        $type = (string)($field['type'] ?? '');
        if (in_array($type, self::TEXT_TYPES, true)) {
            if (is_string($value) && !in_array($field['widget'] ?? '', ['colorSelector', 'none'], true)) {
                $this->add($value, $library);
            }
        } else if ($type === 'group' && is_array($field['fields'] ?? null)) {
            $this->group($field, $value, $library);
        } else if ($type === 'list' && is_array($value) && is_array($field['field'] ?? null)) {
            $items = array_values($value);
            if ($this->filter && (self::ORDERED_ANSWERS[$library] ?? null) === $name) {
                usort($items, fn($a, $b) => strcmp(is_string($a) ? $a : json_encode($a), is_string($b) ? $b : json_encode($b)));
            }
            foreach ($items as $i => $item) {
                $before = count($this->texts);
                $this->field($field['field'], $item, $library);
                if (!$this->filter && $i === 0 && (self::ORDERED_ANSWERS[$library] ?? null) === $name) {
                    $this->mark($before);
                }
            }
        } else if ($type === 'library' && is_array($value)) {
            $this->library($value);
        }
        // Other types (select, boolean, number, image, video, audio, file) are not text for a person.
    }

    /**
     * Collect the texts of a group; a group with one field is stored without the group level.
     *
     * @param array $field Semantics group.
     * @param mixed $value Content value.
     * @param string $library Content type.
     * @return void
     */
    private function group(array $field, $value, string $library): void {
        $fields = array_values($field['fields']);
        if (count($fields) === 1 && !(is_array($value) && array_key_exists($fields[0]['name'] ?? '', $value))) {
            $this->field($fields[0], $value, $library);
            return;
        }
        if (!is_array($value)) {
            return;
        }
        $before = count($this->texts);
        foreach ($fields as $child) {
            if (array_key_exists($child['name'] ?? '', $value)) {
                $this->field($child, $value[$child['name']], $library);
            }
        }
        if ($this->filter || !array_key_exists('correct', $value)) {
            return;
        }
        $correct = $value['correct'];
        if ($correct === true) {
            $this->mark($before);
        } else if (is_string($correct) && $correct !== '' && count($this->texts) > $before) {
            $this->texts[] = self::CORRECT . 'answer: ' . $correct;
        }
    }

    /**
     * Collect the texts of a nested content type, by its semantics when known.
     *
     * @param array $value {library, params}.
     * @return void
     */
    private function library(array $value): void {
        if (!is_string($value['library'] ?? null) || !is_array($value['params'] ?? null)) {
            return;
        }
        $machine = (string)strtok($value['library'], ' ');
        $fields = $this->semantics ? ($this->semantics)($value['library']) : null;
        if ($fields === null) {
            $this->walk($value['params'], $machine, 'params');
        } else {
            $this->group(['type' => 'group', 'fields' => $fields], $value['params'], $machine);
        }
    }

    /**
     * Whether a key is removed by the answer filter.
     *
     * @param string $key Key.
     * @param string $library Content type.
     * @return bool
     */
    private function answer(string $key, string $library): bool {
        return $this->filter && in_array($key, self::ANSWER_KEYS, true)
            && !in_array($key, self::NOT_ANSWERS[$library] ?? [], true);
    }

    /**
     * Mark the first text collected from a position as correct.
     *
     * @param int $index Index of the first text of the answer.
     * @return void
     */
    private function mark(int $index): void {
        if (isset($this->texts[$index])) {
            $this->texts[$index] = self::CORRECT . $this->texts[$index];
        }
    }

    /**
     * Collect strings recursively without semantics, skipping known keys.
     *
     * @param mixed $node Node.
     * @param string $library Machine name of the content type the node belongs to.
     * @param string $key Key of the node in its parent.
     * @return void
     */
    private function walk($node, string $library, string $key): void {
        if (is_string($node)) {
            $this->add($node, $library);
            return;
        }
        if (!is_array($node)) {
            return;
        }
        if (isset($node['library'], $node['params']) && is_string($node['library']) && is_array($node['params'])) {
            $this->library($node);
            return;
        }
        if ($this->filter && (self::ORDERED_ANSWERS[$library] ?? null) === $key && array_is_list($node)) {
            usort($node, fn($a, $b) => strcmp(is_string($a) ? $a : json_encode($a), is_string($b) ? $b : json_encode($b)));
        }
        $before = count($this->texts);
        foreach ($node as $childkey => $child) {
            $childkey = (string)$childkey;
            if (
                in_array($childkey, self::SKIP, true) || in_array($childkey, self::FALLBACK_SKIP, true)
                    || preg_match('~[a-z](Label|Button)$~', $childkey)
                    || $this->answer($childkey, $library)
            ) {
                continue;
            }
            $this->walk($child, $library, $childkey);
        }
        if (!$this->filter && ($node['correct'] ?? null) === true) {
            $this->mark($before);
        }
    }

    /**
     * Add the plain text of one string.
     *
     * @param string $value Raw string (often HTML).
     * @param string $library Content type.
     * @return void
     */
    private function add(string $value, string $library): void {
        $text = self::clean($value, $library, $this->filter);
        if ($text !== '') {
            $this->texts[] = $text;
        }
    }

    /**
     * Field reached by a path of group/list names in semantics.
     *
     * @param array|null $fields Semantics.
     * @param string[] $path Field names.
     * @return array|null
     */
    private static function field_at(?array $fields, array $path): ?array {
        $field = null;
        foreach ($path as $name) {
            $children = $field === null ? $fields : ($field['fields'] ?? null);
            $field = null;
            foreach ((array)$children as $child) {
                if (($child['name'] ?? null) === $name) {
                    $field = $child;
                    break;
                }
            }
            if ($field === null) {
                return null;
            }
        }
        return $field;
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
     * Main library with its version from h5p.json, e.g. "H5P.MultiChoice 1.16".
     *
     * @param array $main Decoded h5p.json.
     * @return string
     */
    private static function versioned(array $main): string {
        $library = (string)($main['mainLibrary'] ?? '');
        foreach ((array)($main['preloadedDependencies'] ?? []) as $dependency) {
            if (($dependency['machineName'] ?? null) === $library && isset($dependency['majorVersion'])) {
                return $library . ' ' . (int)$dependency['majorVersion'] . '.' . (int)($dependency['minorVersion'] ?? 0);
            }
        }
        return $library;
    }

    /**
     * Semantics loader: the package first, then libraries deployed in Moodle (table h5p_libraries).
     *
     * @param array $packaged "Machine major.minor" => decoded semantics.json.
     * @return callable
     */
    public static function semantics_loader(array $packaged): callable {
        $cache = [];
        return function (string $library) use ($packaged, &$cache): ?array {
            if (!array_key_exists($library, $cache)) {
                $cache[$library] = $packaged[$library] ?? self::packaged_major($packaged, $library)
                    ?? self::deployed_semantics($library);
            }
            return $cache[$library];
        };
    }

    /**
     * Packaged semantics of the same machine name and major version (or any version when none is given).
     *
     * @param array $packaged Packaged semantics.
     * @param string $library "Machine major.minor" or "Machine".
     * @return array|null
     */
    private static function packaged_major(array $packaged, string $library): ?array {
        [$machine, $version] = array_pad(explode(' ', $library, 2), 2, '');
        $major = $version === '' ? null : (int)$version;
        $found = null;
        foreach ($packaged as $key => $semantics) {
            [$name, $v] = explode(' ', $key, 2);
            if ($name === $machine && ($major === null || (int)$v === $major)) {
                $found = $semantics;
            }
        }
        return $found;
    }

    /**
     * Semantics of a library deployed in Moodle: same major version, highest minor.
     *
     * @param string $library "Machine major.minor" or "Machine".
     * @return array|null
     */
    private static function deployed_semantics(string $library): ?array {
        global $DB;
        [$machine, $version] = array_pad(explode(' ', $library, 2), 2, '');
        $params = ['machinename' => $machine];
        $where = 'machinename = :machinename';
        if ($version !== '') {
            $where .= ' AND majorversion = :major';
            $params['major'] = (int)$version;
        }
        $records = $DB->get_records_select(
            'h5p_libraries',
            $where,
            $params,
            'majorversion DESC, minorversion DESC',
            'id, semantics',
            0,
            1
        );
        $record = reset($records);
        $semantics = $record ? json_decode((string)$record->semantics, true) : null;
        return is_array($semantics) ? $semantics : null;
    }

    /**
     * Read h5p.json, content.json and the semantics of the packaged libraries.
     *
     * @param stored_file $file Package.
     * @return array|null [h5p.json, content.json, semantics] or null.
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
        $semantics = [];
        for ($i = 0; $i < $zip->numFiles && count($semantics) < self::MAX_SEMANTICS; $i++) {
            $name = (string)$zip->getNameIndex($i);
            if (preg_match('~^([A-Za-z0-9._]+)-(\d+)\.(\d+)/semantics\.json$~', $name, $m)) {
                $decoded = self::json_part($zip, $name);
                if ($decoded !== null) {
                    $semantics[$m[1] . ' ' . (int)$m[2] . '.' . (int)$m[3]] = $decoded;
                }
            }
        }
        $zip->close();
        @unlink($path);
        return $content === null ? null : [$main ?? [], $content, $semantics];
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
        $library = $DB->get_record('h5p_libraries', ['id' => $h5p->mainlibraryid], 'machinename, majorversion, minorversion');
        $main = $library ? ['mainLibrary' => $library->machinename, 'title' => '', 'preloadedDependencies' => [[
            'machineName' => $library->machinename, 'majorVersion' => $library->majorversion,
            'minorVersion' => $library->minorversion]]] : ['mainLibrary' => '', 'title' => ''];
        return [$main, $content, []];
    }
}
