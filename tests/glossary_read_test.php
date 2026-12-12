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

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/mcp_testcase.php');

/**
 * Tool mcp4ccs_glossary_read.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers    \local_mcp4ccs\mcp\tool\glossary_read
 */
final class glossary_read_test extends mcp_testcase {
    /** @var \stdClass */
    private $course;
    /** @var int */
    private $student;
    /** @var \stdClass */
    private $glossary;

    protected function setUp(): void {
        parent::setUp();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->student = (int)$gen->create_and_enrol($this->course, 'student')->id;
        $author = $gen->create_and_enrol($this->course, 'student', ['firstname' => 'Ewa', 'lastname' => 'Autorka']);
        $this->setAdminUser();
        $this->glossary = $gen->create_module('glossary', ['course' => $this->course->id, 'name' => 'Słownik CCS']);
        $glossarygen = $gen->get_plugin_generator('mod_glossary');
        $glossarygen->create_content($this->glossary, ['concept' => 'SDP', 'userid' => $author->id,
            'definition' => '<p>Solution Development <strong>Prompter</strong></p>'], ['Prompter']);
        $glossarygen->create_content($this->glossary, ['concept' => 'Champion', 'userid' => $author->id,
            'definition' => 'Osoba z wpływem i potrzebą zmiany.']);
        $glossarygen->create_content($this->glossary, ['concept' => 'Niezatwierdzony', 'approved' => 0,
            'userid' => $author->id, 'definition' => 'Szkic']);
    }

    public function test_approved_entries_alphabetically(): void {
        $cmid = (int)$this->glossary->cmid;
        $r = $this->call($this->student, 'mcp4ccs_glossary_read', ['cmid' => $cmid]);
        $this->assertSame('Słownik CCS', $r['name']);
        $this->assertSame(2, $r['total']);
        $this->assertSame(['Champion', 'SDP'], array_column($r['entries'], 'concept'));
        $this->assertSame(['Prompter'], $r['entries'][1]['aliases']);
        $this->assertSame('Solution Development Prompter', $r['entries'][1]['definition']);
        $this->assertStringNotContainsString('Autorka', json_encode($r));
        $this->assertNull($r['next_offset']);
    }

    public function test_search_and_pagination(): void {
        $cmid = (int)$this->glossary->cmid;
        $byalias = $this->call($this->student, 'mcp4ccs_glossary_read', ['cmid' => $cmid, 'search' => 'prompt']);
        $this->assertSame(['SDP'], array_column($byalias['entries'], 'concept'));
        $bydef = $this->call($this->student, 'mcp4ccs_glossary_read', ['cmid' => $cmid, 'search' => 'wpływem']);
        $this->assertSame(['Champion'], array_column($bydef['entries'], 'concept'));
        $this->assertSame(0, $this->call(
            $this->student,
            'mcp4ccs_glossary_read',
            ['cmid' => $cmid, 'search' => 'Szkic']
        )['total']);

        $page = $this->call($this->student, 'mcp4ccs_glossary_read', ['cmid' => $cmid, 'limit' => 1]);
        $this->assertCount(1, $page['entries']);
        $this->assertSame(1, $page['next_offset']);
    }

    public function test_access_checks(): void {
        $cmid = (int)$this->glossary->cmid;
        global $DB;
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'student']);
        assign_capability('local/mcp4ccs:readcontent', CAP_PROHIBIT, $roleid, context_module::instance($this->glossary->cmid)->id);
        $this->assert_call_fails('permission_denied', $this->student, 'mcp4ccs_glossary_read', ['cmid' => $cmid]);
        unassign_capability('local/mcp4ccs:readcontent', $roleid, context_module::instance($this->glossary->cmid)->id);

        set_coursemodule_visible($this->glossary->cmid, 0);
        $this->assert_call_fails('permission_denied', $this->student, 'mcp4ccs_glossary_read', ['cmid' => $cmid]);

        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id]);
        $this->assert_call_fails('invalid_params', $this->student, 'mcp4ccs_glossary_read', ['cmid' => (int)$page->cmid]);
    }
}
