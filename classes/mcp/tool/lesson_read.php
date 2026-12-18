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
 * Tool mcp4ccs_lesson_read.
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

/**
 * A whole Lesson in one call: pages in navigation order with their text, answers and jumps named by page title.
 */
final class lesson_read extends base_tool {
    /** @var int Default pages per response. */
    private const DEFAULT_LIMIT = 30;

    /** @var int Most characters of page text per response; the first page is always returned. */
    private const MAX_CHARS = 60000;

    /** @var int Most characters of one page. */
    private const MAX_PAGE_CHARS = 15000;

    /** @var int Most characters of one answer or response. */
    private const MAX_ANSWER_CHARS = 2000;

    /**
     * Tool name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'mcp4ccs_lesson_read';
    }

    /**
     * Tool title.
     *
     * @return string
     */
    public function get_title(): string {
        return 'Lesson: read';
    }

    /**
     * Tool description for the model.
     *
     * @return string
     */
    public function get_description(): string {
        return 'Use to read a whole Lesson activity (mod_lesson) by cmid: pages in navigation order with title, type '
            . 'and text, and for each page its answers or buttons with the response, score, whether the answer is '
            . 'correct and jumps_to (title of the target page or next page, end of lesson, ...). Paginated by pages '
            . '(offset, limit); next_offset is set when pages remain. For a single page with ids, local_mcp '
            . 'lesson_get_page also works.';
    }

    /**
     * Input schema.
     *
     * @return array
     */
    public function get_input_schema(): array {
        return $this->object_schema(activity_reader::properties() + [
            'offset' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Index of the first page, default 0.'],
            'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100,
                'description' => 'Pages, default ' . self::DEFAULT_LIMIT . '; fewer when the text is long.'],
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
     * Read the lesson.
     *
     * @param array $arguments Arguments.
     * @param authenticated_identity $identity Caller.
     * @return array
     */
    public function execute(array $arguments, authenticated_identity $identity): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/lesson/locallib.php');
        $cm = activity_reader::load($arguments, 'lesson', (int)$identity->userid);
        $lesson = new \lesson($DB->get_record('lesson', ['id' => $cm->instance], '*', MUST_EXIST), $cm);
        $pages = $lesson->load_all_pages();
        $ordered = $this->order($pages);
        $titles = array_map(fn($page) => format_string($page->properties()->title, true, ['context' => $cm->context]), $pages);
        $offset = (int)($arguments['offset'] ?? 0);
        $limit = (int)($arguments['limit'] ?? self::DEFAULT_LIMIT);
        $out = [];
        $chars = 0;
        foreach (array_slice($ordered, $offset, $limit) as $pageid) {
            $page = $this->page($pages[$pageid], $lesson, $cm, $titles);
            $size = \core_text::strlen($page['content']);
            if ($out && $chars + $size > self::MAX_CHARS) {
                break;
            }
            $chars += $size;
            $out[] = $page;
        }
        $next = $offset + count($out);
        return [
            'course' => preview_labels::course(get_course($cm->course)),
            'cmid' => (int)$cm->id,
            'name' => content_access::name($cm),
            'url' => content_access::url($cm),
            'description' => text::from_html(format_module_intro('lesson', $lesson->properties(), $cm->id, false)),
            'pages' => $out,
            'total_pages' => count($ordered),
            'offset' => $offset,
            'next_offset' => $next < count($ordered) ? $next : null,
        ];
    }

    /**
     * Page ids in navigation order; pages outside the chain follow at the end.
     *
     * @param \lesson_page[] $pages Pages by id.
     * @return int[]
     */
    private function order(array $pages): array {
        $ordered = [];
        $current = 0;
        foreach ($pages as $page) {
            if (!(int)$page->prevpageid) {
                $current = (int)$page->id;
                break;
            }
        }
        while ($current && isset($pages[$current]) && !isset($ordered[$current])) {
            $ordered[$current] = $current;
            $current = (int)$pages[$current]->nextpageid;
        }
        foreach (array_keys($pages) as $id) {
            $ordered[$id] = (int)$id;
        }
        return array_values($ordered);
    }

    /**
     * One page.
     *
     * @param \lesson_page $page Page.
     * @param \lesson $lesson Lesson.
     * @param cm_info $cm Activity.
     * @param string[] $titles Page titles by id.
     * @return array
     */
    private function page(\lesson_page $page, \lesson $lesson, cm_info $cm, array $titles): array {
        // Raw fields: lesson_page::get_contents() needs $PAGE->cm.
        $properties = $page->properties();
        $html = file_rewrite_pluginfile_urls(
            (string)$properties->contents,
            'pluginfile.php',
            $cm->context->id,
            'mod_lesson',
            'page_contents',
            $page->id
        );
        $format = (int)($properties->contentsformat ?? FORMAT_HTML);
        $content = text::from_html(format_text($html, $format, ['context' => $cm->context, 'filter' => false]));
        $question = (int)$page->type === \lesson_page::TYPE_QUESTION;
        $answers = [];
        foreach ($page->get_answers() as $answer) {
            $answer = $answer->properties();
            $item = [
                'text' => $this->short($answer->answer, (int)$answer->answerformat, $cm),
                'response' => $this->short((string)$answer->response, (int)$answer->responseformat, $cm),
                'jumps_to' => $this->jump((int)$answer->jumpto, $titles),
            ];
            if ($question) {
                $item['score'] = (int)$answer->score;
                $item['correct'] = $lesson->custom ? (int)$answer->score > 0
                    : $lesson->jumpto_is_correct($page->id, (int)$answer->jumpto);
            }
            if ($item['text'] !== '' || $item['response'] !== '' || $question) {
                $answers[] = $item;
            }
        }
        return [
            'pageid' => (int)$page->id,
            'title' => $titles[$page->id],
            'type' => (string)$page->typestring,
            'is_question' => $question,
            'content' => \core_text::substr($content, 0, self::MAX_PAGE_CHARS),
            'content_truncated' => \core_text::strlen($content) > self::MAX_PAGE_CHARS,
            'answers' => $answers,
        ];
    }

    /**
     * Plain text of an answer or response, shortened.
     *
     * @param string|null $value Value.
     * @param int $format Format.
     * @param cm_info $cm Activity.
     * @return string
     */
    private function short(?string $value, int $format, cm_info $cm): string {
        $value = (string)$value;
        if ($value === '' || $value === LESSON_OTHER_ANSWERS) {
            return $value === LESSON_OTHER_ANSWERS ? 'Any other answer' : '';
        }
        $plain = text::from_html(format_text($value, $format ?: FORMAT_MOODLE, ['context' => $cm->context, 'filter' => false]));
        return \core_text::substr($plain, 0, self::MAX_ANSWER_CHARS);
    }

    /**
     * Target of a jump, by page title or by its meaning.
     *
     * @param int $jumpto Jump value.
     * @param string[] $titles Page titles by id.
     * @return string
     */
    private function jump(int $jumpto, array $titles): string {
        $special = [
            LESSON_THISPAGE => 'this page',
            LESSON_NEXTPAGE => 'next page',
            LESSON_PREVIOUSPAGE => 'previous page',
            LESSON_EOL => 'end of lesson',
            LESSON_UNSEENBRANCHPAGE => 'unseen question within a content page',
            LESSON_RANDOMPAGE => 'random question within a content page',
            LESSON_RANDOMBRANCH => 'random content page',
            LESSON_CLUSTERJUMP => 'unseen question within a cluster',
        ];
        return $special[$jumpto] ?? $titles[$jumpto] ?? 'page not found';
    }
}
