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
 * Tools mcp4ccs_data_list and mcp4ccs_data_read.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers    \local_mcp4ccs\mcp\tool\data_list
 * @covers    \local_mcp4ccs\mcp\tool\data_read
 * @covers    \local_mcp4ccs\local\data_entries
 */
final class data_tools_test extends mcp_testcase {
    /** @var \stdClass */
    private $course;
    /** @var \stdClass */
    private $student;
    /** @var \stdClass */
    private $author;
    /** @var \stdClass */
    private $data;
    /** @var array Field ids by name. */
    private $fields = [];

    protected function setUp(): void {
        parent::setUp();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->student = $this->create_reader($this->course);
        $this->author = $this->create_reader($this->course, ['firstname' => 'Zofia', 'lastname' => 'Autorska']);
    }

    /**
     * Database with fields Firma (text), Opis (textarea), Branże (checkbox).
     *
     * @param array $options Instance options.
     * @return void
     */
    private function database(array $options = []): void {
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $this->data = $gen->create_module('data', ['course' => $this->course->id, 'name' => 'Studia przypadków'] + $options);
        $datagen = $gen->get_plugin_generator('mod_data');
        foreach ([['Firma', 'text'], ['Opis', 'textarea'], ['Branże', 'checkbox']] as [$name, $type]) {
            $record = (object)['name' => $name, 'type' => $type];
            if ($type === 'checkbox') {
                $record->param1 = "IT\nProdukcja\nHandel";
            }
            $this->fields[$name] = $datagen->create_field($record, $this->data)->field->id;
        }
    }

    /**
     * Entry by a user.
     *
     * @param \stdClass $user Author.
     * @param string $firma Company.
     * @param array $options Generator options (approved).
     * @return int Record id.
     */
    private function entry(\stdClass $user, string $firma, array $options = []): int {
        return $this->getDataGenerator()->get_plugin_generator('mod_data')->create_entry($this->data, [
            $this->fields['Firma'] => $firma,
            $this->fields['Opis'] => '<p>Klient z <b>problemem</b> lejka</p>',
            $this->fields['Branże'] => ['IT', 'Handel'],
        ], 0, [], $options, (int)$user->id);
    }

    public function test_list_search_and_read(): void {
        $this->database();
        $first = $this->entry($this->author, 'Alfa');
        $this->entry($this->author, 'Beta');
        $this->entry($this->author, 'Gamma');

        $list = $this->call((int)$this->student->id, 'mcp4ccs_data_list', ['cmid' => (int)$this->data->cmid]);
        $this->assertSame(3, $list['total']);
        $this->assertSame(['Firma', 'Opis', 'Branże'], array_column($list['fields'], 'name'));
        $entry = array_values(array_filter($list['entries'], fn($e) => $e['recordid'] === $first))[0];
        $this->assertEquals(
            (object)['Firma' => 'Alfa', 'Opis' => 'Klient z problemem lejka', 'Branże' => 'IT, Handel'],
            $entry['fields']
        );
        $this->assertStringNotContainsString('Autorska', json_encode($list));

        $search = $this->call((int)$this->student->id, 'mcp4ccs_data_list', ['cmid' => (int)$this->data->cmid, 'search' => 'Beta']);
        $this->assertSame(1, $search['total']);
        $this->assertSame('Beta', $search['entries'][0]['fields']->Firma);

        $paged = $this->call((int)$this->student->id, 'mcp4ccs_data_list', ['cmid' => (int)$this->data->cmid, 'limit' => 2]);
        $this->assertCount(2, $paged['entries']);
        $this->assertSame(2, $paged['next_offset']);

        $read = $this->call((int)$this->student->id, 'mcp4ccs_data_read', ['cmid' => (int)$this->data->cmid, 'recordid' => $first]);
        $this->assertSame('Alfa', $read['entry']['fields']->Firma);
        $this->assertSame('Studia przypadków', $read['name']);
    }

    public function test_unapproved_entries_are_hidden(): void {
        $this->database(['approval' => 1]);
        $approved = $this->entry($this->author, 'Zatwierdzona', ['approved' => true]);
        $pending = $this->entry($this->author, 'Oczekująca', ['approved' => false]);

        $list = $this->call((int)$this->student->id, 'mcp4ccs_data_list', ['cmid' => (int)$this->data->cmid]);
        $this->assertSame([$approved], array_column($list['entries'], 'recordid'));
        $this->assert_same_failure(
            'not_found',
            (int)$this->student->id,
            'mcp4ccs_data_read',
            ['cmid' => (int)$this->data->cmid, 'recordid' => $pending],
            ['cmid' => (int)$this->data->cmid, 'recordid' => $pending + 1000]
        );
        // The author sees their own pending entry.
        $own = $this->call((int)$this->author->id, 'mcp4ccs_data_read', ['cmid' => (int)$this->data->cmid, 'recordid' => $pending]);
        $this->assertSame('Oczekująca', $own['entry']['fields']->Firma);
    }

    public function test_required_entries_before_viewing_others(): void {
        $this->database(['requiredentriestoview' => 1]);
        $other = $this->entry($this->author, 'Cudza');

        $list = $this->call((int)$this->student->id, 'mcp4ccs_data_list', ['cmid' => (int)$this->data->cmid]);
        $this->assertSame([], $list['entries']);
        $this->assert_same_failure(
            'not_found',
            (int)$this->student->id,
            'mcp4ccs_data_read',
            ['cmid' => (int)$this->data->cmid, 'recordid' => $other],
            ['cmid' => (int)$this->data->cmid, 'recordid' => $other + 1000]
        );

        $this->entry($this->student, 'Moja');
        $list = $this->call((int)$this->student->id, 'mcp4ccs_data_list', ['cmid' => (int)$this->data->cmid]);
        $this->assertSame(2, $list['total']);
    }

    public function test_access_checks(): void {
        global $DB;
        $this->database();
        $record = $this->entry($this->author, 'Alfa');
        $other = $this->getDataGenerator()->create_and_enrol($this->getDataGenerator()->create_course(), 'student');
        $this->assert_call_fails('permission_denied', (int)$other->id, 'mcp4ccs_data_list', ['cmid' => (int)$this->data->cmid]);

        $this->assert_call_fails(
            'not_found',
            (int)$this->student->id,
            'mcp4ccs_data_read',
            ['cmid' => (int)$this->data->cmid, 'recordid' => $record + 1000]
        );

        $roleid = $DB->get_field('role', 'id', ['shortname' => 'student']);
        assign_capability('local/mcp4ccs:readcontent', CAP_PROHIBIT, $roleid, context_module::instance($this->data->cmid)->id);
        $this->assert_call_fails(
            'permission_denied',
            (int)$this->student->id,
            'mcp4ccs_data_list',
            ['cmid' => (int)$this->data->cmid]
        );
        unassign_capability('local/mcp4ccs:readcontent', $roleid, context_module::instance($this->data->cmid)->id);

        set_coursemodule_visible($this->data->cmid, 0);
        $this->assert_call_fails(
            'permission_denied',
            (int)$this->student->id,
            'mcp4ccs_data_read',
            ['cmid' => (int)$this->data->cmid, 'recordid' => $record]
        );
    }

    public function test_closed_database_and_wrong_type(): void {
        $this->database(['timeavailablefrom' => time() + DAYSECS]);
        $this->assert_call_fails(
            'permission_denied',
            (int)$this->student->id,
            'mcp4ccs_data_list',
            ['cmid' => (int)$this->data->cmid]
        );
        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id]);
        $this->assert_call_fails('invalid_params', (int)$this->student->id, 'mcp4ccs_data_list', ['cmid' => (int)$page->cmid]);
    }
}
