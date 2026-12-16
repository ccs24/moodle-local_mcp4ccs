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
 * Separate groups: content of group A must not reach a student of group B.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers    \local_mcp4ccs\local\data_entries
 * @covers    \local_mcp4ccs\local\wiki_pages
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
        $this->course = $gen->create_course();
        $this->groupa = $gen->create_group(['courseid' => $this->course->id, 'name' => 'Grupa A']);
        $this->groupb = $gen->create_group(['courseid' => $this->course->id, 'name' => 'Grupa B']);
        $this->studenta = (int)$gen->create_and_enrol($this->course, 'student')->id;
        $this->studentb = (int)$gen->create_and_enrol($this->course, 'student')->id;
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

        $this->assert_call_fails(
            'permission_denied',
            $this->studentb,
            'mcp4ccs_data_read',
            ['cmid' => $cmid, 'recordid' => $onlya]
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
        $this->assert_call_fails('permission_denied', $this->studentb, 'mcp4ccs_wiki_read', $args);
    }
}
