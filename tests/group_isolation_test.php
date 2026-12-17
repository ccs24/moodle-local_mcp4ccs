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

use stdClass;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/mcp_testcase.php');

/**
 * Separate groups: content of group A must not reach a user of group B who has no access to all groups.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers    \local_mcp4ccs\local\data_entries
 * @covers    \local_mcp4ccs\local\wiki_pages
 * @covers    \local_mcp4ccs\mcp\access_policy
 */
final class group_isolation_test extends mcp_testcase {
    /** @var stdClass Course. */
    private stdClass $course;

    /** @var stdClass Group A. */
    private stdClass $groupa;

    /** @var stdClass Group B. */
    private stdClass $groupb;

    /** @var int Student of group A. */
    private int $studenta;

    /** @var int Student of group B. */
    private int $studentb;

    /**
     * Course with two groups and one student in each.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $gen = $this->getDataGenerator();
        // Groups are set on the activities only, not on the course.
        $this->course = $gen->create_course(['groupmode' => NOGROUPS, 'groupmodeforce' => 0]);
        $this->groupa = $gen->create_group(['courseid' => $this->course->id, 'name' => 'Grupa A']);
        $this->groupb = $gen->create_group(['courseid' => $this->course->id, 'name' => 'Grupa B']);
        $this->studenta = (int)$this->create_reader($this->course)->id;
        $this->studentb = (int)$this->create_reader($this->course)->id;
        $gen->create_group_member(['groupid' => $this->groupa->id, 'userid' => $this->studenta]);
        $gen->create_group_member(['groupid' => $this->groupb->id, 'userid' => $this->studentb]);
    }

    /**
     * Database with an entry for all participants and one for group A, added by an admin.
     *
     * @return array{0: int, 1: int, 2: int} Course module id, common entry id, group A entry id.
     */
    private function database(): array {
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $data = $gen->create_module('data', ['course' => $this->course->id, 'groupmode' => SEPARATEGROUPS]);
        $datagen = $gen->get_plugin_generator('mod_data');
        $field = $datagen->create_field((object)['name' => 'Firma', 'type' => 'text'], $data)->field->id;
        $common = (int)$datagen->create_entry($data, [$field => 'Wpis wspólny'], 0);
        $onlya = (int)$datagen->create_entry($data, [$field => 'Wpis grupy A'], (int)$this->groupa->id);
        return [(int)$data->cmid, $common, $onlya];
    }

    /**
     * The list shows the group A entry to student A only.
     *
     * @return void
     */
    public function test_data_list_hides_other_group(): void {
        [$cmid, $common, $onlya] = $this->database();

        $lista = $this->call($this->studenta, 'mcp4ccs_data_list', ['cmid' => $cmid]);
        $this->assertEqualsCanonicalizing([$common, $onlya], array_column($lista['entries'], 'recordid'));

        $listb = $this->call($this->studentb, 'mcp4ccs_data_list', ['cmid' => $cmid]);
        $this->assertSame([$common], array_column($listb['entries'], 'recordid'));
        $this->assertSame(1, $listb['total']);

        $search = $this->call($this->studentb, 'mcp4ccs_data_list', ['cmid' => $cmid, 'search' => 'grupy A']);
        $this->assertSame([], $search['entries']);
    }

    /**
     * Reading the group A entry by id is refused to student B.
     *
     * @return void
     */
    public function test_data_read_denies_other_group(): void {
        [$cmid, , $onlya] = $this->database();

        $read = $this->call($this->studenta, 'mcp4ccs_data_read', ['cmid' => $cmid, 'recordid' => $onlya]);
        $this->assertSame('Wpis grupy A', $read['entry']['fields']->Firma);

        $this->assert_same_failure(
            'not_found',
            $this->studentb,
            'mcp4ccs_data_read',
            ['cmid' => $cmid, 'recordid' => $onlya],
            ['cmid' => $cmid, 'recordid' => $onlya + 1000]
        );
    }

    /**
     * An entry for all participants is readable by id in every group, as it is in the list.
     *
     * @return void
     */
    public function test_data_read_allows_common_entry(): void {
        [$cmid, $common] = $this->database();
        $read = $this->call($this->studentb, 'mcp4ccs_data_read', ['cmid' => $cmid, 'recordid' => $common]);
        $this->assertSame('Wpis wspólny', $read['entry']['fields']->Firma);
    }

    /**
     * Pages of the group A subwiki are neither listed nor readable for student B.
     *
     * @return void
     */
    public function test_wiki_hides_other_group(): void {
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $wiki = $gen->create_module('wiki', ['course' => $this->course->id, 'groupmode' => SEPARATEGROUPS,
            'wikimode' => 'collaborative', 'firstpagetitle' => 'Start']);
        $page = $gen->get_plugin_generator('mod_wiki')->create_page(
            $wiki,
            ['title' => 'Strona grupy A', 'group' => $this->groupa->id]
        );
        $cmid = (int)$wiki->cmid;
        $args = ['cmid' => $cmid, 'pageid' => (int)$page->id];

        $lista = $this->call($this->studenta, 'mcp4ccs_wiki_list', ['cmid' => $cmid]);
        $this->assertSame(['Grupa A'], array_column($lista['subwikis'], 'group'));
        $this->assertSame('Strona grupy A', $this->call($this->studenta, 'mcp4ccs_wiki_read', $args)['title']);

        $listb = $this->call($this->studentb, 'mcp4ccs_wiki_list', ['cmid' => $cmid]);
        $this->assertSame([], $listb['subwikis']);
        $missing = ['pageid' => $args['pageid'] + 1000] + $args;
        $this->assert_same_failure('not_found', $this->studentb, 'mcp4ccs_wiki_read', $args, $missing);
    }

    /**
     * The setup checked on px24.pl: group mode on the activity only, no grouping, three entries for all
     * participants and one for group A. Student B and a student without a group get the same three.
     *
     * @return void
     */
    public function test_data_activity_group_mode_with_several_entries(): void {
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $nogroup = (int)$this->create_reader($this->course)->id;
        $data = $gen->create_module('data', ['course' => $this->course->id, 'groupmode' => SEPARATEGROUPS,
            'groupingid' => 0]);
        $datagen = $gen->get_plugin_generator('mod_data');
        $field = $datagen->create_field((object)['name' => 'Branża', 'type' => 'text'], $data)->field->id;
        $common = [];
        foreach (['Logistyka', 'Produkcja', 'Handel'] as $name) {
            $common[] = (int)$datagen->create_entry($data, [$field => $name], 0);
        }
        $onlya = (int)$datagen->create_entry($data, [$field => 'Farmacja'], (int)$this->groupa->id);
        $cmid = (int)$data->cmid;

        $lista = $this->call($this->studenta, 'mcp4ccs_data_list', ['cmid' => $cmid]);
        $this->assertEqualsCanonicalizing([...$common, $onlya], array_column($lista['entries'], 'recordid'));

        foreach ([$this->studentb, $nogroup] as $userid) {
            $context = \context_module::instance($cmid);
            $this->assertFalse(has_capability('moodle/site:accessallgroups', $context, $userid));
            $list = $this->call($userid, 'mcp4ccs_data_list', ['cmid' => $cmid]);
            $this->assertEqualsCanonicalizing($common, array_column($list['entries'], 'recordid'));
            $this->assertSame(3, $list['total']);

            $search = $this->call($userid, 'mcp4ccs_data_list', ['cmid' => $cmid, 'search' => 'Farmacja']);
            $this->assertSame([], $search['entries']);
            $this->assertSame(0, $search['total']);

            $args = ['cmid' => $cmid, 'recordid' => $onlya];
            $this->assert_call_fails('not_found', $userid, 'mcp4ccs_data_read', $args);
        }
    }

    /**
     * The local_mcp forum tools do not return group A discussions to others.
     *
     * @return void
     */
    public function test_forum_tools_hide_other_group(): void {
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $nogroup = (int)$this->create_reader($this->course)->id;
        $forum = $gen->create_module('forum', ['course' => $this->course->id, 'groupmode' => SEPARATEGROUPS]);
        $forumgen = $gen->get_plugin_generator('mod_forum');
        $record = ['course' => $this->course->id, 'forum' => $forum->id, 'userid' => $this->studenta];
        $onlya = $forumgen->create_discussion($record + ['name' => 'Wątek grupy A', 'groupid' => $this->groupa->id]);
        $common = $forumgen->create_discussion($record + ['name' => 'Wątek wspólny', 'groupid' => -1]);
        $forumgen->create_post(['discussion' => $onlya->id, 'userid' => $this->studenta, 'message' => 'Post grupy A']);
        $listargs = ['cmid' => (int)$forum->cmid];
        $postargs = ['discussionid' => (int)$onlya->id];

        $lista = $this->call($this->studenta, 'forum_list_discussions', $listargs);
        $this->assertEqualsCanonicalizing([(int)$onlya->id, (int)$common->id], array_column($lista['discussions'], 'id'));
        $this->assertCount(2, $this->call($this->studenta, 'forum_get_posts', $postargs)['posts']);

        foreach ([$this->studentb, $nogroup] as $userid) {
            $this->assertContains('forum_list_discussions', $this->list_tools($userid));
            $list = $this->call($userid, 'forum_list_discussions', $listargs);
            $this->assertSame([(int)$common->id], array_column($list['discussions'], 'id'));
            $this->assert_call_fails('permission_denied', $userid, 'forum_get_posts', $postargs);
        }
    }

    /**
     * A real non-editing teacher of group B has no access to all groups and does not get the group A entry.
     *
     * @return void
     */
    public function test_non_editing_teacher_is_limited_to_own_group(): void {
        [$cmid, $common, $onlya] = $this->database();
        $teacher = (int)$this->getDataGenerator()->create_and_enrol($this->course, 'teacher')->id;
        $this->getDataGenerator()->create_group_member(['groupid' => $this->groupb->id, 'userid' => $teacher]);

        $list = $this->call($teacher, 'mcp4ccs_data_list', ['cmid' => $cmid]);
        $this->assertSame([$common], array_column($list['entries'], 'recordid'));
        $this->assert_call_fails('not_found', $teacher, 'mcp4ccs_data_read', ['cmid' => $cmid, 'recordid' => $onlya]);
    }
}
