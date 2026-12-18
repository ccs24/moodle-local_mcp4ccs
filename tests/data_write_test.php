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

use local_mcp\exception\api_exception;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/mcp_testcase.php');

/**
 * Tool mcp4ccs_data_create.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers    \local_mcp4ccs\mcp\tool\data_create
 * @covers    \local_mcp4ccs\local\data_fields
 */
final class data_write_test extends mcp_testcase {
    /** @var \stdClass */
    private $course;

    /** @var int Editing teacher. */
    private $teacher;

    protected function setUp(): void {
        parent::setUp();
        $this->course = $this->getDataGenerator()->create_course(['shortname' => 'SBX-D', 'numsections' => 2]);
        $this->teacher = (int)$this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher')->id;
    }

    /**
     * Fields of every supported type.
     *
     * @return array
     */
    private static function all_fields(): array {
        return [
            ['name' => 'Firma', 'type' => 'text', 'required' => true, 'description' => 'Nazwa klienta'],
            ['name' => 'Opis', 'type' => 'textarea'],
            ['name' => 'Obrót', 'type' => 'number'],
            ['name' => 'Strona', 'type' => 'url'],
            ['name' => 'Data', 'type' => 'date'],
            ['name' => 'Branża', 'type' => 'menu', 'options' => ['IT', 'Produkcja', 'Usługi']],
            ['name' => 'Etap', 'type' => 'radiobutton', 'options' => ['Nowy', 'Aktywny']],
            ['name' => 'Kanały', 'type' => 'checkbox', 'options' => ['Telefon', 'E-mail', 'Spotkanie']],
            ['name' => 'Role', 'type' => 'multimenu', 'options' => ['CFO', 'CEO', 'CIO']],
        ];
    }

    /**
     * Arguments of data_create.
     *
     * @param array $extra Extra arguments.
     * @return array
     */
    private function create_args(array $extra = []): array {
        return $extra + ['shortname' => 'SBX-D', 'section' => 1, 'name' => 'Konta', 'fields' => self::all_fields()];
    }

    /**
     * Create a Database through the tool.
     *
     * @param array $extra Extra arguments.
     * @return array Result.
     */
    private function create_database(array $extra = []): array {
        [, $result] = $this->write($this->teacher, 'mcp4ccs_data_create', $this->create_args($extra));
        return $result;
    }

    /**
     * Message of a failed call.
     *
     * @param string $code Expected code.
     * @param int $userid User.
     * @param string $tool Tool.
     * @param array $args Arguments.
     * @return string
     */
    private function failure(string $code, int $userid, string $tool, array $args): string {
        try {
            $this->call($userid, $tool, $args, 'write');
        } catch (api_exception $e) {
            $this->assertSame($code, $e->machinecode);
            return $e->get_public_message();
        }
        $this->fail("Expected $code from $tool");
    }

    public function test_data_create(): void {
        global $DB;
        $pending = $this->call($this->teacher, 'mcp4ccs_data_create', $this->create_args(), 'write');
        $preview = $pending['preview'];
        $this->assertSame('SBX-D', $preview['course']['shortname']);
        $this->assertSame(1, $preview['section']['number']);
        $this->assertSame(array_column(self::all_fields(), 'type'), array_column($preview['fields'], 'type'));
        $this->assertTrue($preview['fields'][0]['required']);
        $this->assertSame(['IT', 'Produkcja', 'Usługi'], $preview['fields'][5]['options']);
        $this->assertFalse($preview['approval']);
        $this->assertSame(0, $DB->count_records('data'));

        $result = $this->create_database();
        $this->assertCount(9, $result['fields']);
        $cm = get_fast_modinfo($this->course->id)->get_cm($result['cmid']);
        $this->assertSame(['data', 'Konta', 1], [$cm->modname, $cm->name, (int)$cm->sectionnum]);
        $data = $DB->get_record('data', ['id' => $cm->instance]);
        $this->assertSame('0', (string)$data->approval);
        $this->assertSame('', (string)$data->addtemplate);
        $menu = $DB->get_record('data_fields', ['dataid' => $data->id, 'name' => 'Branża']);
        $this->assertSame("IT\nProdukcja\nUsługi", $menu->param1);
        $textarea = $DB->get_record('data_fields', ['dataid' => $data->id, 'name' => 'Opis']);
        $this->assertSame(['60', '35'], [(string)$textarea->param2, (string)$textarea->param3]);

        $list = $this->call($this->teacher, 'mcp4ccs_data_list', ['cmid' => $result['cmid']]);
        $this->assertSame(array_column(self::all_fields(), 'name'), array_column($list['fields'], 'name'));
        $this->assertSame(0, $list['total']);

        // An entry added by the Moodle API with the new fields.
        $fields = $DB->get_records_menu('data_fields', ['dataid' => $data->id], '', 'name, id');
        $this->setUser($this->teacher);
        $this->getDataGenerator()->get_plugin_generator('mod_data')->create_entry($data, [
            $fields['Firma'] => 'Lumetra', $fields['Opis'] => 'Nowy CFO', $fields['Obrót'] => '12', $fields['Strona'] => '',
            $fields['Data'] => '01-02-2026', $fields['Branża'] => 'IT', $fields['Etap'] => 'Nowy',
            $fields['Kanały'] => ['Telefon'], $fields['Role'] => ['CFO'],
        ]);
        $list = $this->call($this->teacher, 'mcp4ccs_data_list', ['cmid' => $result['cmid']]);
        $this->assertSame('Lumetra', $list['entries'][0]['fields']->Firma);
    }

    public function test_data_create_refusals(): void {
        global $DB;
        $args = $this->create_args(['fields' => [['name' => 'Plik', 'type' => 'file']]]);
        $message = $this->failure('invalid_params', $this->teacher, 'mcp4ccs_data_create', $args);
        $this->assertStringContainsString('text, textarea, number, url, date, menu, radiobutton, checkbox, multimenu', $message);

        $args = $this->create_args(['fields' => [['name' => 'Firma', 'type' => 'text'], ['name' => 'FIRMA', 'type' => 'url']]]);
        $this->assertStringContainsString('FIRMA', $this->failure('invalid_params', $this->teacher, 'mcp4ccs_data_create', $args));
        foreach ([[], [' '], ['IT', 'IT']] as $options) {
            $args = $this->create_args(['fields' => [['name' => 'Branża', 'type' => 'menu', 'options' => $options]]]);
            $this->assert_call_fails('invalid_params', $this->teacher, 'mcp4ccs_data_create', $args, 'write');
        }

        $teacher = (int)$this->getDataGenerator()->create_and_enrol($this->course, 'teacher')->id;
        $this->assert_call_fails('permission_denied', $teacher, 'mcp4ccs_data_create', $this->create_args(), 'write');
        $other = $this->getDataGenerator()->create_course(['shortname' => 'SBX-OTHER']);
        $this->getDataGenerator()->enrol_user($this->teacher, $other->id, 'student');
        $this->assert_call_fails(
            'permission_denied',
            $this->teacher,
            'mcp4ccs_data_create',
            $this->create_args(['shortname' => 'SBX-OTHER']),
            'write'
        );
        $this->assertSame(0, $DB->count_records('data'));
        $this->assertSame(0, $DB->count_records('data_fields'));
    }
}
