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

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/mcp_testcase.php');

/**
 * mcp4ccs_lesson_read.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers    \local_mcp4ccs\mcp\tool\lesson_read
 */
final class lesson_read_test extends mcp_testcase {
    /** @var \stdClass */
    private $course;

    /** @var int Non-editing teacher: reads without mod/lesson:edit. */
    private $teacher;

    /** @var \stdClass Lesson. */
    private $lesson;

    /** @var \stdClass[] Pages by title. */
    private $pages = [];

    protected function setUp(): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/lesson/locallib.php');
        parent::setUp();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course(['shortname' => 'SBX-L']);
        $this->teacher = (int)$gen->create_and_enrol($this->course, 'teacher')->id;
        $this->setAdminUser();
        $this->lesson = $gen->create_module('lesson', ['course' => $this->course->id, 'name' => 'Lekcja CCS',
            'intro' => 'Opis lekcji', 'custom' => 0]);
        $lessongen = $gen->get_plugin_generator('mod_lesson');
        $this->pages['Wstęp'] = $lessongen->create_content($this->lesson, ['title' => 'Wstęp',
            'contents_editor' => ['text' => '<h2>Proces</h2><p>Treść <b>wstępu</b></p>', 'format' => FORMAT_HTML, 'itemid' => 0],
            'answer_editor' => [['text' => 'Dalej', 'format' => FORMAT_HTML]], 'jumpto' => [LESSON_NEXTPAGE]]);
        $this->pages['Podsumowanie'] = $lessongen->create_content($this->lesson, ['title' => 'Podsumowanie',
            'pageid' => $this->pages['Wstęp']->id,
            'answer_editor' => [['text' => 'Koniec', 'format' => FORMAT_HTML]], 'jumpto' => [LESSON_EOL]]);
        $this->pages['Pytanie'] = $lessongen->create_question_multichoice($this->lesson, ['title' => 'Pytanie',
            'pageid' => $this->pages['Wstęp']->id,
            'contents_editor' => ['text' => 'Kto decyduje?', 'format' => FORMAT_HTML, 'itemid' => 0],
            'answer_editor' => [['text' => 'Sponsor', 'format' => FORMAT_HTML], ['text' => 'Asystent', 'format' => FORMAT_HTML]],
            'response_editor' => [['text' => 'Tak', 'format' => FORMAT_HTML], ['text' => 'Nie', 'format' => FORMAT_HTML]],
            'jumpto' => [$this->pages['Podsumowanie']->id, LESSON_THISPAGE]]);
    }

    public function test_pages_in_order_with_named_jumps(): void {
        $r = $this->call($this->teacher, 'mcp4ccs_lesson_read', ['cmid' => (int)$this->lesson->cmid, 'shortname' => 'SBX-L']);
        $this->assertSame(['Lekcja CCS', 'Opis lekcji', 3, null], [$r['name'], $r['description'], $r['total_pages'],
            $r['next_offset']]);
        $this->assertSame(['Wstęp', 'Pytanie', 'Podsumowanie'], array_column($r['pages'], 'title'));
        [$intro, $question, $summary] = $r['pages'];

        $this->assertFalse($intro['is_question']);
        $this->assertSame(get_string('branchtable', 'lesson'), $intro['type']);
        $this->assertStringContainsString('Proces', $intro['content']);
        $this->assertStringContainsString('Treść wstępu', $intro['content']);
        $this->assertSame([['text' => 'Dalej', 'response' => '', 'jumps_to' => 'next page']], $intro['answers']);

        $this->assertTrue($question['is_question']);
        $this->assertSame('Kto decyduje?', $question['content']);
        $this->assertSame(['Sponsor', 'Tak', 'Podsumowanie', true], [$question['answers'][0]['text'],
            $question['answers'][0]['response'], $question['answers'][0]['jumps_to'], $question['answers'][0]['correct']]);
        $this->assertSame(['Asystent', 'this page', false], [$question['answers'][1]['text'],
            $question['answers'][1]['jumps_to'], $question['answers'][1]['correct']]);
        $this->assertSame('end of lesson', $summary['answers'][0]['jumps_to']);
        $this->assertSame((int)$this->pages['Pytanie']->id, $question['pageid']);
    }

    public function test_pagination(): void {
        $first = $this->call($this->teacher, 'mcp4ccs_lesson_read', ['cmid' => (int)$this->lesson->cmid, 'limit' => 2]);
        $this->assertSame(['Wstęp', 'Pytanie'], array_column($first['pages'], 'title'));
        $this->assertSame(2, $first['next_offset']);
        $rest = $this->call($this->teacher, 'mcp4ccs_lesson_read', ['cmid' => (int)$this->lesson->cmid, 'offset' => 2]);
        $this->assertSame(['Podsumowanie'], array_column($rest['pages'], 'title'));
        $this->assertNull($rest['next_offset']);
    }

    public function test_access(): void {
        $gen = $this->getDataGenerator();
        $student = (int)$gen->create_and_enrol($this->course, 'student')->id;
        $this->assertNotContains('mcp4ccs_lesson_read', $this->list_tools($student));
        $other = $gen->create_module('lesson', ['course' => $gen->create_course()->id]);
        $this->assert_same_failure(
            'permission_denied',
            $this->teacher,
            'mcp4ccs_lesson_read',
            ['cmid' => (int)$other->cmid],
            ['cmid' => 999999]
        );
        $page = $gen->create_module('page', ['course' => $this->course->id]);
        $this->assert_call_fails('invalid_params', $this->teacher, 'mcp4ccs_lesson_read', ['cmid' => (int)$page->cmid]);
    }
}
