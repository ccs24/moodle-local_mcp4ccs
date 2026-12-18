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
 * mcp4ccs_scorm_read.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers    \local_mcp4ccs\mcp\tool\scorm_read
 * @covers    \local_mcp4ccs\local\activity_reader
 */
final class scorm_read_test extends mcp_testcase {
    /** @var \stdClass */
    private $course;

    /** @var int Editing teacher. */
    private $teacher;

    /** @var \stdClass SCORM activity. */
    private $scorm;

    protected function setUp(): void {
        parent::setUp();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course(['shortname' => 'SBX-S']);
        $this->teacher = (int)$gen->create_and_enrol($this->course, 'editingteacher')->id;
        $this->setAdminUser();
        $this->scorm = $gen->create_module('scorm', ['course' => $this->course->id, 'name' => 'Golf',
            'intro' => '<p>Kurs o golfie</p>', 'packagefilepath' => 'mod/scorm/tests/packages/RuntimeMinimumCalls_SCORM12.zip']);
    }

    public function test_structure_and_text(): void {
        $r = $this->call($this->teacher, 'mcp4ccs_scorm_read', ['cmid' => (int)$this->scorm->cmid, 'shortname' => 'sbx-s']);
        $this->assertSame('SBX-S', $r['course']['shortname']);
        $this->assertSame(['Golf', 'Kurs o golfie', 'local', 'ok'], [$r['name'], $r['description'], $r['scormtype'], $r['status']]);
        $titles = array_column($r['structure'], 'title');
        $this->assertSame('Golf Explained - Minimum Run-time Calls', $titles[0]);
        $this->assertSame('organization', $r['structure'][0]['kind']);
        $playing = array_search('Playing the Game', $titles);
        $this->assertSame(array_search('How to Play', $titles), $playing + 1);
        $this->assertLessThan(array_search('Etiquette', $titles), $playing);
        $this->assertSame(1, $r['structure'][$playing]['level']);
        $this->assertSame(['sco', 2], [$r['structure'][$playing + 1]['kind'], $r['structure'][$playing + 1]['level']]);

        $this->assertStringContainsString('[Playing/Playing.html: How to Play]', $r['text']);
        $this->assertStringContainsString('Every round of golf is based on playing a number of holes', $r['text']);
        foreach (['<script', '<p>', 'function ', '@import', 'scormfunctions.js'] as $leak) {
            $this->assertStringNotContainsString($leak, $r['text']);
        }
        $this->assertGreaterThan(0, $r['files']['javascript_files']);
        $this->assertSame($r['files']['html_files'], $r['files']['html_files_read']);
        $this->assertNull($r['content_note']);
        $this->assertSame(30000, $r['next_offset'], 'Default limit');
    }

    public function test_text_is_paginated(): void {
        $first = $this->call($this->teacher, 'mcp4ccs_scorm_read', ['cmid' => (int)$this->scorm->cmid, 'limit' => 1000]);
        $this->assertSame(1000, \core_text::strlen($first['text']));
        $this->assertSame(1000, $first['next_offset']);
        $this->assertGreaterThan(1000, $first['total']);
        $next = $this->call($this->teacher, 'mcp4ccs_scorm_read', ['cmid' => (int)$this->scorm->cmid, 'offset' => 1000,
            'limit' => 1000]);
        $this->assertSame(1000, $next['offset']);
    }

    public function test_external_package(): void {
        global $DB;
        $DB->update_record('scorm', ['id' => $this->scorm->id, 'scormtype' => 'external',
            'reference' => 'https://example.com/golf/imsmanifest.xml']);
        $r = $this->call($this->teacher, 'mcp4ccs_scorm_read', ['cmid' => (int)$this->scorm->cmid]);
        $this->assertSame(
            ['external', 'external', 'https://example.com/golf/imsmanifest.xml'],
            [$r['scormtype'], $r['status'], $r['source']]
        );
        $this->assertSame('Kurs o golfie', $r['description']);
        $this->assertStringContainsString('outside Moodle', $r['content_note']);
        $this->assertArrayNotHasKey('text', $r);
    }

    public function test_access_errors_are_the_same(): void {
        $gen = $this->getDataGenerator();
        $other = $gen->create_course(['shortname' => 'OBCY']);
        $foreign = $gen->create_module('scorm', ['course' => $other->id]);
        $this->assert_same_failure(
            'permission_denied',
            $this->teacher,
            'mcp4ccs_scorm_read',
            ['cmid' => (int)$foreign->cmid],
            ['cmid' => 999999]
        );
        $this->assert_same_failure(
            'permission_denied',
            $this->teacher,
            'mcp4ccs_scorm_read',
            ['cmid' => (int)$this->scorm->cmid, 'shortname' => 'OBCY'],
            ['cmid' => 999999, 'shortname' => 'SBX-S']
        );
        $page = $gen->create_module('page', ['course' => $this->course->id]);
        $this->assert_call_fails('invalid_params', $this->teacher, 'mcp4ccs_scorm_read', ['cmid' => (int)$page->cmid]);
    }

    public function test_participant_does_not_see_tool(): void {
        $student = (int)$this->getDataGenerator()->create_and_enrol($this->course, 'student')->id;
        $this->assertNotContains('mcp4ccs_scorm_read', $this->list_tools($student));
        $this->assertContains('mcp4ccs_scorm_read', $this->list_tools($this->teacher));
        $this->assert_call_fails('permission_denied', $student, 'mcp4ccs_scorm_read', ['cmid' => (int)$this->scorm->cmid]);
    }

    public function test_html_text_without_scripts_and_styles(): void {
        [$title, $text] = mcp\tool\scorm_read::html_text('<html><head><title>Lekcja 1</title><style>p{color:red}</style>'
            . '<script>var a = "<p>sekret</p>";</script></head><body><h1>Wstęp</h1><!-- uwaga --><p>Treść <b>Champion</b>'
            . '</p><noscript>Włącz JS</noscript><script type="text/javascript">alert(1)</script></body></html>');
        $this->assertSame('Lekcja 1', $title);
        $this->assertStringContainsString('Wstęp', $text);
        $this->assertStringContainsString('Treść Champion', $text);
        foreach (['color', 'sekret', 'alert', 'uwaga', 'Włącz JS'] as $leak) {
            $this->assertStringNotContainsString($leak, $text);
        }
    }
}
