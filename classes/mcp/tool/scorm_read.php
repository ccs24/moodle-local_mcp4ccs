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
 * Tool mcp4ccs_scorm_read.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\mcp\tool;

use cm_info;
use context;
use local_mcp\read\tool\base_tool;
use local_mcp\security\authenticated_identity;
use local_mcp4ccs\local\activity_ref;
use local_mcp4ccs\local\activity_reader;
use local_mcp4ccs\local\content_access;
use local_mcp4ccs\local\preview_labels;
use local_mcp4ccs\local\text;
use stored_file;

/**
 * A SCORM package: its structure from imsmanifest.xml and the text of its HTML files.
 *
 * The structure comes from scorm_scoes, where Moodle stores the parsed imsmanifest.xml. Text is read from the
 * HTML files of the extracted package (file area content) without scripts and styles. JavaScript data files of
 * authoring tools (Articulate, iSpring) and binary files are not read; they are counted.
 */
final class scorm_read extends base_tool {
    /** @var int Default characters per response. */
    private const DEFAULT_LIMIT = 30000;

    /** @var int Most HTML files read. */
    private const MAX_FILES = 300;

    /** @var int Largest HTML file read, in bytes. */
    private const MAX_FILE_BYTES = 2 * 1024 * 1024;

    /** @var int Most bytes of HTML read in one call. */
    private const MAX_TOTAL_BYTES = 20 * 1024 * 1024;

    /** @var string[] Extensions of HTML files. */
    private const HTML = ['html', 'htm', 'xhtml'];

    /**
     * Tool name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'mcp4ccs_scorm_read';
    }

    /**
     * Tool title.
     *
     * @return string
     */
    public function get_title(): string {
        return 'SCORM: read';
    }

    /**
     * Tool description for the model.
     *
     * @return string
     */
    public function get_description(): string {
        return 'Use to read a SCORM package activity by cmid: name, description, structure (organizations and SCOs '
            . 'with titles in order, from imsmanifest.xml) and the text of the HTML files of the package, without '
            . 'scripts and styles. Text in JavaScript files of authoring tools (Articulate Storyline/Rise, iSpring) is '
            . 'not read: content_note says so. External packages (scormtype external or aiccurl) live outside Moodle: '
            . 'only the description and the source are returned. Text is paginated (offset, limit, next_offset).';
    }

    /**
     * Input schema.
     *
     * @return array
     */
    public function get_input_schema(): array {
        return $this->object_schema(activity_reader::properties() + [
            'offset' => ['type' => 'integer', 'minimum' => 0],
            'limit' => ['type' => 'integer', 'minimum' => 1000, 'maximum' => 100000,
                'description' => 'Characters of text, default ' . self::DEFAULT_LIMIT . '.'],
        ], ['cmid']);
    }

    /**
     * Capability checked by local_mcp.
     *
     * @return string
     */
    public function get_required_capability(): string {
        return content_access::READ_CAPABILITY;
    }

    /**
     * Activity context.
     *
     * @param array $arguments Arguments.
     * @return context
     */
    public function resolve_context(array $arguments): context {
        return activity_ref::context((int)$arguments['cmid']);
    }

    /**
     * Read the package.
     *
     * @param array $arguments Arguments.
     * @param authenticated_identity $identity Caller.
     * @return array
     */
    public function execute(array $arguments, authenticated_identity $identity): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/scorm/lib.php');
        $cm = activity_reader::load($arguments, 'scorm', (int)$identity->userid);
        $scorm = $DB->get_record('scorm', ['id' => $cm->instance], '*', MUST_EXIST);
        $response = [
            'course' => preview_labels::course(get_course($cm->course)),
            'cmid' => (int)$cm->id,
            'name' => content_access::name($cm),
            'url' => content_access::url($cm),
            'description' => text::from_html(format_module_intro('scorm', $scorm, $cm->id, false)),
            'scormtype' => (string)$scorm->scormtype,
            'version' => (string)$scorm->version,
            'structure' => $this->structure((int)$scorm->id, $cm),
        ];
        if (in_array($scorm->scormtype, [SCORM_TYPE_EXTERNAL, SCORM_TYPE_AICCURL], true)) {
            return $response + [
                'status' => 'external',
                'source' => (string)$scorm->reference,
                'content_note' => 'The package content is outside Moodle; only its description and structure are known.',
            ];
        }
        [$text, $stats] = $this->text($cm, $response['structure']);
        $note = null;
        if ($stats['javascript_files'] && \core_text::strlen($text) < 500) {
            $tool = $stats['authoring_tool'] ?? 'an authoring tool';
            $note = "Little text in HTML: the content is probably in JavaScript files of $tool, which are not read.";
        }
        return $response + [
            'status' => $text === '' ? 'no_text' : 'ok',
            'files' => $stats,
            'content_note' => $note,
        ] + content_access::paginate_text(
            $text,
            (int)($arguments['offset'] ?? 0),
            (int)($arguments['limit'] ?? self::DEFAULT_LIMIT)
        );
    }

    /**
     * Organizations and items in manifest order with their level.
     *
     * @param int $scormid SCORM id.
     * @param cm_info $cm Activity.
     * @return array
     */
    private function structure(int $scormid, cm_info $cm): array {
        global $DB;
        $levels = [];
        $out = [];
        foreach ($DB->get_records('scorm_scoes', ['scorm' => $scormid], 'sortorder, id') as $sco) {
            $level = $sco->parent === '/' ? 0 : ($levels[$sco->parent] ?? 0) + 1;
            $levels[$sco->identifier] = $level;
            $out[] = [
                'title' => format_string($sco->title, true, ['context' => $cm->context]),
                'level' => $level,
                'kind' => $sco->parent === '/' ? 'organization' : ((string)$sco->scormtype === 'sco' ? 'sco'
                    : ((string)$sco->launch !== '' ? 'asset' : 'item')),
                'launch' => (string)$sco->launch,
            ];
        }
        return $out;
    }

    /**
     * Text of the HTML files: launch files of the structure first, then the others by path.
     *
     * @param cm_info $cm Activity.
     * @param array $structure Structure.
     * @return array [text, stats]
     */
    private function text(cm_info $cm, array $structure): array {
        $files = get_file_storage()->get_area_files($cm->context->id, 'mod_scorm', 'content', 0, 'filepath, filename', false);
        $html = [];
        $stats = ['html_files' => 0, 'html_files_read' => 0, 'javascript_files' => 0, 'other_files' => 0,
            'authoring_tool' => null, 'truncated' => false];
        foreach ($files as $file) {
            $path = ltrim($file->get_filepath() . $file->get_filename(), '/');
            $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            $stats['authoring_tool'] ??= self::authoring_tool($path);
            if (in_array($extension, self::HTML, true)) {
                $stats['html_files']++;
                $html[$path] = $file;
            } else if ($extension === 'js') {
                $stats['javascript_files']++;
            } else {
                $stats['other_files']++;
            }
        }
        $order = [];
        foreach ($structure as $item) {
            $launch = strtok($item['launch'], '?#');
            if ($launch !== false && isset($html[$launch])) {
                $order[$launch] = $item['title'];
            }
        }
        foreach (array_keys($html) as $path) {
            $order[$path] ??= null;
        }
        $parts = [];
        $seen = [];
        $bytes = 0;
        foreach ($order as $path => $title) {
            /** @var stored_file $file */
            $file = $html[$path];
            if ($stats['html_files_read'] >= self::MAX_FILES || $bytes + $file->get_filesize() > self::MAX_TOTAL_BYTES) {
                $stats['truncated'] = true;
                break;
            }
            if ($file->get_filesize() > self::MAX_FILE_BYTES) {
                continue;
            }
            $bytes += $file->get_filesize();
            $stats['html_files_read']++;
            [$pagetitle, $body] = self::html_text($file->get_content());
            $hash = sha1($body);
            if ($body === '' || isset($seen[$hash])) {
                continue;
            }
            $seen[$hash] = true;
            $label = $title ?? $pagetitle;
            $parts[] = '[' . $path . ($label !== '' ? ': ' . $label : '') . "]\n" . $body;
        }
        return [implode("\n\n", $parts), $stats];
    }

    /**
     * Title and text of an HTML document without scripts, styles and markup.
     *
     * @param string $html HTML.
     * @return array [title, text]
     */
    public static function html_text(string $html): array {
        $title = preg_match('~<title[^>]*>(.*?)</title>~is', $html, $m)
            ? trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8')) : '';
        $html = preg_replace('~<(script|style|noscript|template|svg|head)\b[^>]*>.*?</\1\s*>~is', ' ', $html);
        $html = preg_replace('~<!--.*?-->~s', ' ', $html);
        if (preg_match('~<body\b[^>]*>(.*)</body~is', $html, $m)) {
            $html = $m[1];
        }
        return [$title, text::from_html(clean_text($html, FORMAT_HTML))];
    }

    /**
     * Authoring tool recognised by a file path of the package.
     *
     * @param string $path Path in the package.
     * @return string|null
     */
    private static function authoring_tool(string $path): ?string {
        $patterns = [
            '~^(story\.html|story_content/)~i' => 'Articulate Storyline',
            '~^scormcontent/~i' => 'Articulate Rise',
            '~ispring|^data/(player|slide\d+)\.js$~i' => 'iSpring',
            '~^(adapt|course/en/components\.json)~i' => 'Adapt',
        ];
        foreach ($patterns as $pattern => $tool) {
            if (preg_match($pattern, $path)) {
                return $tool;
            }
        }
        return null;
    }
}
