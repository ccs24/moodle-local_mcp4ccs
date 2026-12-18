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

use local_mcp4ccs\fixtures\broken_tool;
use local_mcp4ccs\mcp\provider;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/mcp_testcase.php');
require_once(__DIR__ . '/fixtures/broken_tool.php');

/**
 * tools_health of mcp4ccs_whoami.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers    \local_mcp4ccs\local\tool_health
 * @covers    \local_mcp4ccs\mcp\provider
 * @covers    \local_mcp4ccs\mcp\tool\whoami
 */
final class tool_health_test extends mcp_testcase {
    /** @var \stdClass */
    private $course;

    /** @var int Editing teacher. */
    private $teacher;

    protected function setUp(): void {
        parent::setUp();
        $this->course = $this->getDataGenerator()->create_course(['shortname' => 'SBX-H']);
        $this->teacher = (int)$this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher')->id;
    }

    protected function tearDown(): void {
        provider::set_tool_classes_for_testing(null);
        parent::tearDown();
    }

    public function test_all_tools_registered(): void {
        $health = $this->call($this->teacher, 'mcp4ccs_whoami', [])['tools_health'];
        $this->assertSame('ok', $health['status']);
        $this->assertSame([], $health['missing']);
        $this->assertSame($health['expected_count'], $health['registered_count']);
        $this->assertContains('mcp4ccs_whoami', $health['expected']);
        $this->assertContains('mcp4ccs_wiki_save_page', $health['expected']);
        $this->assertSame(
            \local_mcp4ccs\mcp\tool\supervideo_create::available(),
            in_array('mcp4ccs_supervideo_create', $health['expected'], true)
        );
        $listed = $this->list_tools($this->teacher);
        $this->assertSame([], array_diff($health['expected'], $listed));
    }

    public function test_tool_failing_to_build_is_reported_and_others_stay(): void {
        global $CFG;
        provider::set_tool_classes_for_testing(['read' => array_merge(provider::READ_TOOLS, [broken_tool::class]),
            'write' => provider::WRITE_TOOLS]);

        $listed = $this->list_tools($this->teacher);
        $this->assertContains('mcp4ccs_course_outline', $listed);
        $this->assertContains('mcp4ccs_folder_create', $listed);
        $this->assertNotContains('mcp4ccs_broken_tool', $listed);
        $outline = $this->call($this->teacher, 'mcp4ccs_course_outline', ['shortname' => 'SBX-H']);
        $this->assertSame('SBX-H', $outline['course']['shortname']);

        $health = $this->call($this->teacher, 'mcp4ccs_whoami', [])['tools_health'];
        $this->assertSame('missing_tools', $health['status']);
        $this->assertSame($health['expected_count'] - 1, $health['registered_count']);
        $this->assertCount(1, $health['missing']);
        $missing = $health['missing'][0];
        $this->assertSame(['mcp4ccs_broken_tool', 'Error'], [$missing['tool'], $missing['error_class']]);
        $this->assertStringContainsString('Undefined constant "COMPLETION_X"', $missing['message']);
        $this->assertStringNotContainsString($CFG->dirroot, $missing['message']);
        $this->assertStringNotContainsString('classes/x.php', $missing['message']);
        $this->assertStringNotContainsString('/', $missing['message']);
    }

    public function test_participant_does_not_see_tools_health(): void {
        $student = (int)$this->getDataGenerator()->create_and_enrol($this->course, 'student')->id;
        $result = $this->call($student, 'mcp4ccs_whoami', []);
        $this->assertFalse($result['is_trainer']);
        $this->assertArrayNotHasKey('tools_health', $result);
    }

    public function test_paths_are_removed_from_messages(): void {
        $this->assertSame('Cannot open [path] now', local\tool_health::clean("Cannot open /var/www/x/lib.php\n now"));
        $this->assertSame('Cannot open [path]', local\tool_health::clean('Cannot open C:\\moodle\\lib\\x.php'));
    }
}
