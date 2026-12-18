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

use context_course;
use context_module;
use local_mcp4ccs\h5p\extractor;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/mcp_testcase.php');

/**
 * Tool mcp4ccs_h5p_read and the H5P answer filter.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers    \local_mcp4ccs\mcp\tool\h5p_read
 * @covers    \local_mcp4ccs\h5p\extractor
 * @covers    \local_mcp4ccs\h5p\embeds
 */
final class h5p_read_test extends mcp_testcase {
    /** @var \stdClass */
    private $course;
    /** @var int */
    private $student;

    protected function setUp(): void {
        parent::setUp();
        $this->course = $this->getDataGenerator()->create_course();
        $this->student = (int)$this->create_reader($this->course)->id;
    }

    /**
     * Fixture content.json.
     *
     * @param string $name Fixture file.
     * @return array
     */
    private function content(string $name): array {
        $zip = new \ZipArchive();
        $zip->open(__DIR__ . '/fixtures/' . $name);
        $json = json_decode($zip->getFromName('content/content.json'), true);
        $zip->close();
        return $json;
    }

    /**
     * H5P activity with a fixture package.
     *
     * @param string $fixture Fixture.
     * @return \stdClass
     */
    private function activity(string $fixture): \stdClass {
        $this->setAdminUser();
        return $this->getDataGenerator()->create_module('h5pactivity', ['course' => $this->course->id,
            'name' => 'Ćwiczenie', 'packagefilepath' => 'local/mcp4ccs/tests/fixtures/' . $fixture]);
    }

    public function test_multichoice_filter(): void {
        $content = $this->content('h5p_multichoice.h5p');
        $filtered = extractor::text($content, 'H5P.MultiChoice', true);
        $this->assertSame("Kto jest Championem?\nOsoba z wpływem, która chce zmiany\nKażdy uprzejmy rozmówca", $filtered);
        $full = extractor::text($content, 'H5P.MultiChoice', false);
        $this->assertStringContainsString('Dobrze, to Champion', $full);
        $this->assertStringNotContainsString('Sprawdź', $full);
    }

    public function test_blanks_filter(): void {
        $content = $this->content('h5p_blanks.h5p');
        $this->assertSame(
            "Uzupełnij luki.\nRozmowę prowadzimy według ____.\nWartość mierzymy w ____.",
            extractor::text($content, 'H5P.Blanks', true)
        );
        $this->assertStringContainsString('*SDP*', extractor::text($content, 'H5P.Blanks', false));
    }

    public function test_questionset_filters_subcontent(): void {
        $text = extractor::text($this->content('h5p_questionset.h5p'), 'H5P.QuestionSet', true);
        $this->assertStringContainsString('Sprawdź wiedzę o procesie.', $text);
        $this->assertStringContainsString('Kto jest Championem?', $text);
        $this->assertStringContainsString('Rozmowę prowadzimy według ____.', $text);
        $this->assertStringContainsString('Lejek to prognoza.', $text);
        foreach (['SDP', 'złotych', 'Dobrze, to Champion', 'Prawda', 'Fałsz', 'Wstecz', 'Pokaż rozwiązanie'] as $leak) {
            $this->assertStringNotContainsString($leak, $text);
        }
    }

    public function test_other_types_and_markers(): void {
        $marks = ['textField' => '<p>Zaznacz: *Champion* i *Sponsor*</p>'];
        $this->assertSame('Zaznacz: Champion i Sponsor', extractor::text($marks, 'H5P.MarkTheWords', true));
        $drag = ['taskDescription' => 'Przeciągnij', 'textField' => 'Proces *CCS* jest *powtarzalny*.'];
        $this->assertSame("Przeciągnij\nProces ____ jest ____.", extractor::text($drag, 'H5P.DragText', true));
        $single = ['choices' => [['question' => 'Pytanie', 'answers' => ['Zła B', 'Dobra (pierwsza)', 'Zła A']]]];
        $single['choices'][0]['answers'] = ['Dobra (pierwsza)', 'Zła B', 'Zła A'];
        $this->assertSame("Pytanie\nDobra (pierwsza)\nZła A\nZła B", extractor::text($single, 'H5P.SingleChoiceSet', true));
        $slides = ['presentation' => ['slides' => [
            ['elements' => [['action' => ['library' => 'H5P.AdvancedText 1.1', 'params' => ['text' => '<h2>Agenda</h2>']]]]],
            ['elements' => [['action' => ['library' => 'H5P.AdvancedText 1.1', 'params' => ['text' => 'Wnioski']]]]],
        ]]];
        $this->assertSame("[Slide 1]\nAgenda\n\n[Slide 2]\nWnioski", extractor::text($slides, 'H5P.CoursePresentation', true));
    }

    public function test_h5pactivity_read_and_answers_permission(): void {
        $activity = $this->activity('h5p_multichoice.h5p');
        $r = $this->call($this->student, 'mcp4ccs_h5p_read', ['cmid' => (int)$activity->cmid]);
        $this->assertSame('ok', $r['status']);
        $this->assertSame('H5P.MultiChoice', $r['library']);
        $this->assertSame('Champion', $r['title']);
        $this->assertFalse($r['answers_included']);
        $this->assertStringNotContainsString('Dobrze, to Champion', $r['text']);
        $this->assertArrayNotHasKey('embeds', $r);

        $this->assert_call_fails(
            'permission_denied',
            $this->student,
            'mcp4ccs_h5p_read',
            ['cmid' => (int)$activity->cmid, 'include_answers' => true]
        );
        $teacher = (int)$this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher')->id;
        $full = $this->call($teacher, 'mcp4ccs_h5p_read', ['cmid' => (int)$activity->cmid, 'include_answers' => true]);
        $this->assertTrue($full['answers_included']);
        $this->assertStringContainsString('Dobrze, to Champion', $full['text']);
    }

    public function test_page_embeds(): void {
        $this->setAdminUser();
        $coursectx = context_course::instance($this->course->id);
        $fs = get_file_storage();
        $fs->create_file_from_pathname(['contextid' => $coursectx->id, 'component' => 'contentbank', 'filearea' => 'public',
            'itemid' => 77, 'filepath' => '/', 'filename' => 'luki.h5p'], __DIR__ . '/fixtures/h5p_blanks.h5p');
        $othercourse = $this->getDataGenerator()->create_course();
        $otherctx = context_course::instance($othercourse->id);
        $fs->create_file_from_pathname(['contextid' => $otherctx->id, 'component' => 'contentbank', 'filearea' => 'public',
            'itemid' => 78, 'filepath' => '/', 'filename' => 'obcy.h5p'], __DIR__ . '/fixtures/h5p_blanks.h5p');
        $wwwroot = 'https://example.com';
        $content = '<p>Wstęp</p><div class="h5p-placeholder" contenteditable="false">@@PLUGINFILE@@/quiz.h5p</div>'
            . '<iframe src="' . $wwwroot . '/h5p/embed.php?url=' . rawurlencode($wwwroot . '/pluginfile.php/' . $coursectx->id
                . '/contentbank/public/77/luki.h5p') . '"></iframe>'
            . '<div class="h5p-placeholder">' . $wwwroot . '/pluginfile.php/' . $otherctx->id
            . '/contentbank/public/78/obcy.h5p</div>';
        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id, 'content' => $content]);
        $fs->create_file_from_pathname(
            ['contextid' => context_module::instance($page->cmid)->id, 'component' => 'mod_page',
            'filearea' => 'content', 'itemid' => 0, 'filepath' => '/', 'filename' => 'quiz.h5p'],
            __DIR__ . '/fixtures/h5p_questionset.h5p'
        );

        $list = $this->call($this->student, 'mcp4ccs_h5p_read', ['cmid' => (int)$page->cmid]);
        $this->assertSame('choose_embed', $list['status']);
        $this->assertSame(['quiz.h5p', 'luki.h5p', 'obcy.h5p'], array_column($list['embeds'], 'filename'));
        $this->assertSame([true, true, false], array_column($list['embeds'], 'readable'));

        $quiz = $this->call($this->student, 'mcp4ccs_h5p_read', ['cmid' => (int)$page->cmid, 'embed' => 1]);
        $this->assertSame('H5P.QuestionSet', $quiz['library']);
        $this->assertStringContainsString('Lejek to prognoza.', $quiz['text']);
        $luki = $this->call($this->student, 'mcp4ccs_h5p_read', ['cmid' => (int)$page->cmid, 'embed' => 2]);
        $this->assertStringContainsString('według ____', $luki['text']);
        $foreign = $this->call($this->student, 'mcp4ccs_h5p_read', ['cmid' => (int)$page->cmid, 'embed' => 3]);
        $this->assertSame('unreadable', $foreign['status']);
        $this->assert_call_fails('invalid_params', $this->student, 'mcp4ccs_h5p_read', ['cmid' => (int)$page->cmid, 'embed' => 9]);
    }

    public function test_book_hidden_chapter_and_access(): void {
        global $DB;
        $this->setAdminUser();
        $book = $this->getDataGenerator()->create_module('book', ['course' => $this->course->id]);
        $bookgen = $this->getDataGenerator()->get_plugin_generator('mod_book');
        $visible = $bookgen->create_chapter(['bookid' => $book->id, 'title' => 'Rozdział 1',
            'content' => '<div class="h5p-placeholder">@@PLUGINFILE@@/a.h5p</div>']);
        $hidden = $bookgen->create_chapter(['bookid' => $book->id, 'title' => 'Ukryty', 'hidden' => 1,
            'content' => '<div class="h5p-placeholder">@@PLUGINFILE@@/b.h5p</div>']);
        $ctx = context_module::instance($book->cmid);
        foreach ([[$visible, 'a.h5p'], [$hidden, 'b.h5p']] as [$chapter, $name]) {
            get_file_storage()->create_file_from_pathname(
                ['contextid' => $ctx->id, 'component' => 'mod_book',
                'filearea' => 'chapter', 'itemid' => $chapter->id, 'filepath' => '/', 'filename' => $name],
                __DIR__ . '/fixtures/h5p_multichoice.h5p'
            );
        }
        $r = $this->call($this->student, 'mcp4ccs_h5p_read', ['cmid' => (int)$book->cmid]);
        $this->assertSame('ok', $r['status'], 'A single embed is read directly');
        $this->assertSame([['index' => 1, 'location' => 'Rozdział 1', 'filename' => 'a.h5p', 'readable' => true]], $r['embeds']);

        $roleid = $DB->get_field('role', 'id', ['shortname' => 'student']);
        assign_capability('local/mcp4ccs:readcontent', CAP_PROHIBIT, $roleid, $ctx->id);
        $this->assert_call_fails('permission_denied', $this->student, 'mcp4ccs_h5p_read', ['cmid' => (int)$book->cmid]);
    }

    public function test_hidden_activity_and_unsupported_type(): void {
        $activity = $this->activity('h5p_blanks.h5p');
        set_coursemodule_visible($activity->cmid, 0);
        $this->assert_call_fails('permission_denied', $this->student, 'mcp4ccs_h5p_read', ['cmid' => (int)$activity->cmid]);
        $forum = $this->getDataGenerator()->create_module('forum', ['course' => $this->course->id]);
        $this->assert_call_fails('invalid_params', $this->student, 'mcp4ccs_h5p_read', ['cmid' => (int)$forum->cmid]);
    }

    public function test_semantics_keep_only_text_for_a_person(): void {
        $this->setAdminUser();
        $activity = $this->getDataGenerator()->create_module('h5pactivity', ['course' => $this->course->id,
            'packagefilepath' => 'h5p/tests/fixtures/multiple-choice-2-6.h5p']);
        $teacher = (int)$this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher')->id;
        $filtered = $this->call($teacher, 'mcp4ccs_h5p_read', ['cmid' => (int)$activity->cmid])['text'];
        $full = $this->call($teacher, 'mcp4ccs_h5p_read', ['cmid' => (int)$activity->cmid, 'include_answers' => true])['text'];
        foreach ([$filtered, $full] as $text) {
            $this->assertStringContainsString('Correct one', $text);
            $this->assertStringContainsString('Wrong one', $text);
            foreach (['Check', 'Retry', 'Show solution', 'You got', 'auto'] as $leak) {
                $this->assertStringNotContainsString($leak, $text);
            }
        }
        $this->assertStringNotContainsString('[correct]', $filtered);
        $this->assertStringContainsString("[correct] Correct one\nWrong one", $full);
    }

    public function test_presentation_without_technical_keys(): void {
        $content = ['presentation' => ['slides' => [
            ['elements' => [
                ['x' => 1, 'goToSlideType' => 'specified', 'goToSlide' => 2, 'buttonSize' => 'big',
                    'action' => ['library' => 'H5P.AdvancedText 1.1', 'params' => ['text' => '<h2>Proces CCS</h2>']]],
                ['action' => ['library' => 'H5P.MultiChoice 1.16', 'params' => ['question' => '<p>Kto decyduje?</p>',
                    'answers' => [['text' => 'Sponsor', 'correct' => true], ['text' => 'Asystent', 'correct' => false]],
                    'behaviour' => ['type' => 'auto'], 'UI' => ['checkAnswerButton' => 'Sprawdź']]]],
                ['action' => ['library' => 'H5P.GoToSlide 1.3', 'params' => ['title' => 'Dalej', 'goToSlideType' => 'next']]],
            ], 'keywords' => [['main' => 'Wstęp']]],
        ]], 'l10n' => ['slide' => 'Slajd'], 'override' => ['activeSurface' => false]];
        $semantics = [
            'H5P.CoursePresentation 1.26' => [['name' => 'presentation', 'type' => 'group', 'fields' => [
                ['name' => 'slides', 'type' => 'list', 'field' => ['name' => 'slide', 'type' => 'group', 'fields' => [
                    ['name' => 'elements', 'type' => 'list', 'field' => ['name' => 'element', 'type' => 'group', 'fields' => [
                        ['name' => 'x', 'type' => 'number'],
                        ['name' => 'action', 'type' => 'library'],
                        ['name' => 'goToSlideType', 'type' => 'select'],
                        ['name' => 'buttonSize', 'type' => 'select'],
                    ]]],
                    ['name' => 'keywords', 'type' => 'list', 'field' => ['name' => 'keyword', 'type' => 'group',
                        'fields' => [['name' => 'main', 'type' => 'text']]]],
                ]]],
            ]], ['name' => 'l10n', 'type' => 'group', 'common' => true, 'fields' => [['name' => 'slide', 'type' => 'text']]]],
            'H5P.AdvancedText 1.1' => [['name' => 'text', 'type' => 'text', 'widget' => 'html']],
            'H5P.GoToSlide 1.3' => [['name' => 'title', 'type' => 'text'], ['name' => 'goToSlideType', 'type' => 'select']],
            'H5P.MultiChoice 1.16' => [['name' => 'question', 'type' => 'text'], ['name' => 'answers', 'type' => 'list',
                'field' => ['name' => 'answer', 'type' => 'group', 'fields' => [['name' => 'text', 'type' => 'text'],
                ['name' => 'correct', 'type' => 'boolean']]]], ['name' => 'behaviour', 'type' => 'group',
                'fields' => [['name' => 'type', 'type' => 'select']]], ['name' => 'UI', 'type' => 'group', 'common' => true,
                'fields' => [['name' => 'checkAnswerButton', 'type' => 'text']]]],
        ];
        $loader = fn(string $library) => $semantics[$library] ?? null;
        $expected = "[Slide 1]\nProces CCS\nKto decyduje?\nSponsor\nAsystent\nDalej\nWstęp";
        $this->assertSame($expected, extractor::text($content, 'H5P.CoursePresentation 1.26', true, $loader));
        $this->assertSame(
            str_replace('Sponsor', '[correct] Sponsor', $expected),
            extractor::text($content, 'H5P.CoursePresentation 1.26', false, $loader)
        );
        // Without semantics the list of keys gives the same text.
        $fallback = extractor::text($content, 'H5P.CoursePresentation', true);
        $this->assertSame($expected, $fallback);
        foreach (['specified', 'big', 'next', 'auto', 'Sprawdź', 'Slajd'] as $leak) {
            $this->assertStringNotContainsString($leak, $fallback);
        }
    }
}
