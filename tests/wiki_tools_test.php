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
 * Tools mcp4ccs_wiki_list and mcp4ccs_wiki_read.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers    \local_mcp4ccs\mcp\tool\wiki_list
 * @covers    \local_mcp4ccs\mcp\tool\wiki_read
 * @covers    \local_mcp4ccs\local\wiki_pages
 */
final class wiki_tools_test extends mcp_testcase {
    /** @var \stdClass */
    private $course;

    protected function setUp(): void {
        parent::setUp();
        $this->course = $this->getDataGenerator()->create_course();
    }

    /**
     * Wiki activity.
     *
     * @param string $mode collaborative or individual.
     * @param int $groupmode Group mode.
     * @return \stdClass
     */
    private function wiki(string $mode, int $groupmode = NOGROUPS): \stdClass {
        $this->setAdminUser();
        return $this->getDataGenerator()->create_module('wiki', ['course' => $this->course->id, 'name' => 'Wiki zespołu',
            'wikimode' => $mode, 'firstpagetitle' => 'Start', 'groupmode' => $groupmode]);
    }

    public function test_collaborative_list_and_read(): void {
        $student = (int)$this->create_reader($this->course)->id;
        $wiki = $this->wiki('collaborative');
        $wikigen = $this->getDataGenerator()->get_plugin_generator('mod_wiki');
        $first = $wikigen->create_first_page($wiki, ['content' => '<p>Strona <b>startowa</b> zespołu</p>']);
        $wikigen->create_page($wiki, ['title' => 'Analiza', 'content' => str_repeat('słowo ', 500)]);

        $list = $this->call($student, 'mcp4ccs_wiki_list', ['cmid' => (int)$wiki->cmid]);
        $this->assertSame('collaborative', $list['mode']);
        $this->assertCount(1, $list['subwikis']);
        $this->assertNull($list['subwikis'][0]['group']);
        $this->assertSame(['Analiza', 'Start'], array_column($list['subwikis'][0]['pages'], 'title'));
        $this->assertSame([false, true], array_column($list['subwikis'][0]['pages'], 'firstpage'));

        $read = $this->call($student, 'mcp4ccs_wiki_read', ['cmid' => (int)$wiki->cmid, 'pageid' => (int)$first->id]);
        $this->assertSame('Start', $read['title']);
        $this->assertStringContainsString('Strona **startowa** zespołu', $read['text']);

        $analiza = $list['subwikis'][0]['pages'][0]['pageid'];
        $page = $this->call($student, 'mcp4ccs_wiki_read', ['cmid' => (int)$wiki->cmid, 'pageid' => $analiza, 'limit' => 1000]);
        $this->assertSame(1000, $page['next_offset']);
    }

    public function test_separate_groups(): void {
        $gen = $this->getDataGenerator();
        $student = (int)$this->create_reader($this->course)->id;
        $groupa = $gen->create_group(['courseid' => $this->course->id, 'name' => 'Zespół A']);
        $groupb = $gen->create_group(['courseid' => $this->course->id, 'name' => 'Zespół B']);
        $gen->create_group_member(['groupid' => $groupa->id, 'userid' => $student]);
        $wiki = $this->wiki('collaborative', SEPARATEGROUPS);
        $wikigen = $gen->get_plugin_generator('mod_wiki');
        $wikigen->create_page($wiki, ['title' => 'Strona A', 'group' => $groupa->id]);
        $pageb = $wikigen->create_page($wiki, ['title' => 'Strona B', 'group' => $groupb->id]);

        $list = $this->call($student, 'mcp4ccs_wiki_list', ['cmid' => (int)$wiki->cmid]);
        $this->assertSame(['Zespół A'], array_column($list['subwikis'], 'group'));
        $this->assertSame(['Strona A'], array_column($list['subwikis'][0]['pages'], 'title'));
        $this->assert_same_failure(
            'not_found',
            $student,
            'mcp4ccs_wiki_read',
            ['cmid' => (int)$wiki->cmid, 'pageid' => (int)$pageb->id],
            ['cmid' => (int)$wiki->cmid, 'pageid' => (int)$pageb->id + 1000]
        );
    }

    public function test_individual_wiki(): void {
        $gen = $this->getDataGenerator();
        $student = (int)$this->create_reader($this->course)->id;
        $other = (int)$this->create_reader($this->course)->id;
        $wiki = $this->wiki('individual');
        $wikigen = $gen->get_plugin_generator('mod_wiki');
        $wikigen->create_page($wiki, ['title' => 'Moje notatki', 'userid' => $student]);
        $foreign = $wikigen->create_page($wiki, ['title' => 'Cudze notatki', 'userid' => $other]);

        $list = $this->call($student, 'mcp4ccs_wiki_list', ['cmid' => (int)$wiki->cmid]);
        $this->assertSame(['self'], array_column($list['subwikis'], 'owner'));
        $this->assertSame(['Moje notatki'], array_column($list['subwikis'][0]['pages'], 'title'));
        $this->assert_same_failure(
            'not_found',
            $student,
            'mcp4ccs_wiki_read',
            ['cmid' => (int)$wiki->cmid, 'pageid' => (int)$foreign->id],
            ['cmid' => (int)$wiki->cmid, 'pageid' => (int)$foreign->id + 1000]
        );
    }

    public function test_access_checks(): void {
        global $DB;
        $student = (int)$this->create_reader($this->course)->id;
        $wiki = $this->wiki('collaborative');
        $page = $this->getDataGenerator()->get_plugin_generator('mod_wiki')->create_first_page($wiki);
        $cmid = (int)$wiki->cmid;
        $otherwiki = $this->wiki('collaborative');
        $otherpage = $this->getDataGenerator()->get_plugin_generator('mod_wiki')->create_first_page($otherwiki);

        // A page of another wiki cannot be read through this cmid.
        $this->assert_call_fails('not_found', $student, 'mcp4ccs_wiki_read', ['cmid' => $cmid, 'pageid' => (int)$otherpage->id]);

        $roleid = $DB->get_field('role', 'id', ['shortname' => 'student']);
        assign_capability('local/mcp4ccs:readcontent', CAP_PROHIBIT, $roleid, context_module::instance($wiki->cmid)->id);
        $this->assert_call_fails('permission_denied', $student, 'mcp4ccs_wiki_read', ['cmid' => $cmid, 'pageid' => (int)$page->id]);
        unassign_capability('local/mcp4ccs:readcontent', $roleid, context_module::instance($wiki->cmid)->id);

        set_coursemodule_visible($wiki->cmid, 0);
        $this->assert_call_fails('permission_denied', $student, 'mcp4ccs_wiki_list', ['cmid' => (int)$wiki->cmid]);

        $forum = $this->getDataGenerator()->create_module('forum', ['course' => $this->course->id]);
        $this->assert_call_fails('invalid_params', $student, 'mcp4ccs_wiki_list', ['cmid' => (int)$forum->cmid]);
    }
}
