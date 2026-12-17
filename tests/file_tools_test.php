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

use context_module;
use local_mcp4ccs\local\fileid;
use stored_file;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/mcp_testcase.php');

/**
 * Tools mcp4ccs_file_list and mcp4ccs_file_read.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers    \local_mcp4ccs\mcp\tool\file_list
 * @covers    \local_mcp4ccs\mcp\tool\file_read
 * @covers    \local_mcp4ccs\local\file_source
 * @covers    \local_mcp4ccs\local\fileid
 */
final class file_tools_test extends mcp_testcase {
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
     * Add a file to an activity area.
     *
     * @param int $cmid Activity.
     * @param string $component Component.
     * @param string $area File area.
     * @param string $name File name.
     * @param string $content Content.
     * @param int $itemid Item id.
     * @return stored_file
     */
    private function add_file(
        int $cmid,
        string $component,
        string $area,
        string $name,
        string $content,
        int $itemid = 0
    ): stored_file {
        return get_file_storage()->create_file_from_string([
            'contextid' => context_module::instance($cmid)->id, 'component' => $component, 'filearea' => $area,
            'itemid' => $itemid, 'filepath' => '/', 'filename' => $name,
        ], $content);
    }

    /**
     * File resource containing a fixture.
     *
     * @param string $fixture Fixture file name.
     * @param array $options Module options.
     * @return \stdClass Module record with cmid.
     */
    private function resource(string $fixture, array $options = []): \stdClass {
        $this->setAdminUser();
        $resource = $this->getDataGenerator()->create_module('resource', ['course' => $this->course->id] + $options);
        get_file_storage()->delete_area_files(context_module::instance($resource->cmid)->id, 'mod_resource', 'content');
        $this->add_file(
            (int)$resource->cmid,
            'mod_resource',
            'content',
            $fixture,
            file_get_contents(__DIR__ . '/fixtures/' . $fixture)
        );
        return $resource;
    }

    public function test_list_and_read_pdf_resource(): void {
        global $DB;
        $resource = $this->resource('sample.pdf');

        $list = $this->call($this->student, 'mcp4ccs_file_list', ['cmid' => (int)$resource->cmid]);
        $this->assertSame((int)$resource->cmid, $list['cmid']);
        $this->assertCount(1, $list['files']);
        $file = $list['files'][0];
        $this->assertSame('sample.pdf', $file['filename']);
        $this->assertSame('application/pdf', $file['mimetype']);
        $this->assertTrue($file['text_available']);
        $this->assertSame('pending', $file['text_status']);

        $read = $this->call($this->student, 'mcp4ccs_file_read', ['fileid' => $file['fileid']]);
        $this->assertSame('ok', $read['status']);
        $this->assertSame(2, $read['pages']);
        $this->assertSame((int)$resource->cmid, $read['cmid']);
        $this->assertStringContainsString("[Page 1]\nFirst page about Solution Development Prompter", $read['text']);
        $this->assertStringContainsString("[Page 2]\nSecond page about Champion", $read['text']);
        $this->assertNull($read['next_offset']);
        $this->assertSame(1, $DB->count_records('local_mcp4ccs_extract'));

        $list = $this->call($this->student, 'mcp4ccs_file_list', ['cmid' => (int)$resource->cmid]);
        $this->assertSame('ok', $list['files'][0]['text_status']);
    }

    public function test_read_pagination(): void {
        $resource = $this->resource('sample.pdf');
        get_file_storage()->delete_area_files(context_module::instance($resource->cmid)->id, 'mod_resource', 'content');
        $this->add_file((int)$resource->cmid, 'mod_resource', 'content', 'long.txt', str_repeat('ą', 2500));
        $fileid = $this->call($this->student, 'mcp4ccs_file_list', ['cmid' => (int)$resource->cmid])['files'][0]['fileid'];

        $first = $this->call($this->student, 'mcp4ccs_file_read', ['fileid' => $fileid, 'limit' => 1000]);
        $this->assertSame(2500, $first['total']);
        $this->assertSame(1000, \core_text::strlen($first['text']));
        $this->assertSame(1000, $first['next_offset']);
        $last = $this->call($this->student, 'mcp4ccs_file_read', ['fileid' => $fileid, 'offset' => 2000, 'limit' => 1000]);
        $this->assertSame(500, \core_text::strlen($last['text']));
        $this->assertNull($last['next_offset']);
    }

    public function test_course_listing_covers_areas_and_respects_visibility(): void {
        global $DB;
        $gen = $this->getDataGenerator();
        $this->resource('sample.docx', ['name' => 'Materiał']);
        $page = $gen->create_module('page', ['course' => $this->course->id]);
        $this->add_file((int)$page->cmid, 'mod_page', 'content', 'osadzony.txt', 'tekst');
        $assign = $gen->create_module('assign', ['course' => $this->course->id, 'alwaysshowdescription' => 1]);
        $this->add_file((int)$assign->cmid, 'mod_assign', 'introattachment', 'instrukcja.txt', 'instrukcja');
        $this->add_file((int)$assign->cmid, 'mod_assign', 'submission_files', 'praca-innej-osoby.txt', 'x');
        $book = $gen->create_module('book', ['course' => $this->course->id]);
        $bookgen = $gen->get_plugin_generator('mod_book');
        $visible = $bookgen->create_chapter(['bookid' => $book->id]);
        $hiddench = $bookgen->create_chapter(['bookid' => $book->id, 'hidden' => 1]);
        $this->add_file((int)$book->cmid, 'mod_book', 'chapter', 'rozdzial.txt', 'a', (int)$visible->id);
        $this->add_file((int)$book->cmid, 'mod_book', 'chapter', 'ukryty-rozdzial.txt', 'b', (int)$hiddench->id);
        $hidden = $this->resource('sample.pptx');
        set_coursemodule_visible($hidden->cmid, 0);
        $prohibited = $this->resource('sample.xlsx');
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'student']);
        assign_capability('local/mcp4ccs:readcontent', CAP_PROHIBIT, $roleid, context_module::instance($prohibited->cmid)->id);

        $list = $this->call($this->student, 'mcp4ccs_file_list', ['courseid' => (int)$this->course->id]);
        $names = array_column($list['files'], 'filename');
        sort($names);
        $this->assertSame(['instrukcja.txt', 'osadzony.txt', 'rozdzial.txt', 'sample.docx'], $names);
        $this->assertSame(4, $list['total']);

        $paged = $this->call($this->student, 'mcp4ccs_file_list', ['courseid' => (int)$this->course->id, 'limit' => 3]);
        $this->assertCount(3, $paged['files']);
        $this->assertSame(3, $paged['next_offset']);
    }

    public function test_assign_attachments_hidden_before_submissions_open(): void {
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $this->course->id,
            'alwaysshowdescription' => 0, 'allowsubmissionsfromdate' => time() + DAYSECS]);
        $file = $this->add_file((int)$assign->cmid, 'mod_assign', 'introattachment', 'instrukcja.txt', 'x');
        $list = $this->call($this->student, 'mcp4ccs_file_list', ['cmid' => (int)$assign->cmid]);
        $this->assertSame([], $list['files']);
        $this->assert_call_fails('not_found', $this->student, 'mcp4ccs_file_read', ['fileid' => fileid::encode($file)]);
    }

    public function test_read_rejects_forged_and_foreign_ids(): void {
        $resource = $this->resource('sample.pdf');
        $fileid = $this->call($this->student, 'mcp4ccs_file_list', ['cmid' => (int)$resource->cmid])['files'][0]['fileid'];

        // Tampered signature.
        $this->assert_call_fails('not_found', $this->student, 'mcp4ccs_file_read', ['fileid' => $fileid . 'x']);
        // Tampered payload with the old signature.
        [$payload, $sig] = explode('.', $fileid);
        $this->assert_call_fails('not_found', $this->student, 'mcp4ccs_file_read', ['fileid' => 'A' . $payload . '.' . $sig]);
        // Valid id for a file outside the exposed areas.
        $submission = $this->add_file((int)$resource->cmid, 'mod_resource', 'intro', 'x.txt', 'x');
        $this->assert_call_fails('not_found', $this->student, 'mcp4ccs_file_read', ['fileid' => fileid::encode($submission)]);
        // A caller without trainer access is denied whatever the id is.
        $other = (int)$this->getDataGenerator()->create_user()->id;
        $this->assert_same_failure('permission_denied', $other, 'mcp4ccs_file_read', ['fileid' => $fileid], ['fileid' => 'x']);
    }

    public function test_missing_and_inaccessible_files_give_the_same_error(): void {
        $resource = $this->resource('sample.pdf');
        $hidden = $this->resource('sample.docx');
        $admin = (int)get_admin()->id;
        $id = fn($r) => $this->call($admin, 'mcp4ccs_file_list', ['cmid' => (int)$r->cmid])['files'][0]['fileid'];
        $visibleid = $id($resource);
        $hiddenid = $id($hidden);
        set_coursemodule_visible($hidden->cmid, 0);
        $removed = $this->add_file((int)$resource->cmid, 'mod_resource', 'content', 'usuniety.txt', 'x');
        $removedid = fileid::encode($removed);
        $removed->delete();

        // Deleted file in a readable activity, file in a hidden activity, malformed id.
        $this->assert_same_failure(
            'not_found',
            $this->student,
            'mcp4ccs_file_read',
            ['fileid' => $removedid],
            ['fileid' => $hiddenid]
        );
        $this->assert_same_failure('not_found', $this->student, 'mcp4ccs_file_read', ['fileid' => $hiddenid], ['fileid' => 'x']);
        // A trainer of another course.
        $other = (int)$this->create_reader($this->getDataGenerator()->create_course())->id;
        $this->assert_same_failure('not_found', $other, 'mcp4ccs_file_read', ['fileid' => $visibleid], ['fileid' => $removedid]);
    }

    public function test_hidden_activity_and_prohibited_readcontent(): void {
        global $DB;
        $resource = $this->resource('sample.pdf');
        $fileid = $this->call($this->student, 'mcp4ccs_file_list', ['cmid' => (int)$resource->cmid])['files'][0]['fileid'];

        set_coursemodule_visible($resource->cmid, 0);
        $this->assert_call_fails('permission_denied', $this->student, 'mcp4ccs_file_list', ['cmid' => (int)$resource->cmid]);
        $this->assert_call_fails('not_found', $this->student, 'mcp4ccs_file_read', ['fileid' => $fileid]);

        set_coursemodule_visible($resource->cmid, 1);
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'student']);
        assign_capability('local/mcp4ccs:readcontent', CAP_PROHIBIT, $roleid, context_module::instance($resource->cmid)->id);
        $this->assert_call_fails('not_found', $this->student, 'mcp4ccs_file_read', ['fileid' => $fileid]);
    }

    public function test_restricted_activity_is_denied(): void {
        set_config('enableavailability', 1);
        $availability = json_encode(['op' => '&', 'showc' => [true],
            'c' => [['type' => 'date', 'd' => '>=', 't' => time() + WEEKSECS]]]);
        $resource = $this->resource('sample.pdf', ['availability' => $availability]);
        $this->assert_call_fails('permission_denied', $this->student, 'mcp4ccs_file_list', ['cmid' => (int)$resource->cmid]);
    }

    public function test_list_requires_exactly_one_scope(): void {
        $this->assert_call_fails('invalid_params', $this->student, 'mcp4ccs_file_list', []);
        $resource = $this->resource('sample.pdf');
        $this->assert_call_fails(
            'invalid_params',
            $this->student,
            'mcp4ccs_file_list',
            ['courseid' => (int)$this->course->id, 'cmid' => (int)$resource->cmid]
        );
    }

    public function test_fileid_roundtrip(): void {
        $resource = $this->resource('sample.pdf');
        $file = get_file_storage()->get_area_files(
            context_module::instance($resource->cmid)->id,
            'mod_resource',
            'content',
            false,
            'id',
            false
        );
        $file = reset($file);
        $decoded = fileid::decode(fileid::encode($file));
        $this->assertSame((int)$file->get_contextid(), $decoded['contextid']);
        $this->assertSame('sample.pdf', $decoded['filename']);
        $this->assertNull(fileid::decode('garbage'));
    }
}
