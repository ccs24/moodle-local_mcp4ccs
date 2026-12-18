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

use local_mcp4ccs\mcp\tool\deepengage_templates;

/**
 * mcp4ccs_deepengage_templates.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers    \local_mcp4ccs\mcp\tool\deepengage_templates
 * @covers    \local_mcp4ccs\mcp\provider
 */
final class deepengage_templates_test extends mcp_testcase {
    /** @var string */
    private const TOOL = 'mcp4ccs_deepengage_templates';

    /** @var \stdClass Polish course. */
    private $course;

    /** @var int Editing teacher. */
    private $teacher;

    /** @var int[] Template ids by key. */
    private $ids = [];

    protected function setUp(): void {
        parent::setUp();
        if (!deepengage_templates::available()) {
            $this->markTestSkipped('mod_deepengage is not installed.');
        }
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course(['shortname' => 'SBX-DE', 'lang' => 'pl']);
        $this->teacher = (int)$gen->create_and_enrol($this->course, 'editingteacher')->id;
        $this->ids = [
            'pl' => $this->template('Przypomnienie 1', 'pl', '<h2>Cześć {firstname}</h2><p>' . str_repeat('Tekst ', 80) . '</p>'),
            'en' => $this->template('Reminder 1', 'en', '<p>Hello</p>'),
            'any' => $this->template('Uniwersalny', '', '<p>Dla każdego</p>'),
        ];
    }

    /**
     * Template record. No generator exists for mod_deepengage; templates hold no personal data.
     *
     * @param string $subject Subject.
     * @param string $lang Language or ''.
     * @param string $body HTML body.
     * @return int
     */
    private function template(string $subject, string $lang, string $body): int {
        global $DB;
        return (int)$DB->insert_record('deepengage_templates', (object) [
            'name' => 'N ' . $subject, 'lang' => $lang, 'subject' => $subject, 'body' => $body,
            'bodyformat' => FORMAT_HTML, 'sortorder' => count($this->ids), 'timecreated' => time(), 'timemodified' => time(),
        ]);
    }

    public function test_course_language_by_default(): void {
        $result = $this->call($this->teacher, self::TOOL, ['shortname' => 'SBX-DE']);
        $this->assertSame('pl', $result['course_language']);
        $this->assertSame([$this->ids['pl'], $this->ids['any']], array_column($result['templates'], 'id'));
        $this->assertSame(2, $result['total']);
        $this->assertFalse($result['language_fallback']);
        $first = $result['templates'][0];
        $this->assertSame('Przypomnienie 1', $first['subject']);
        $this->assertSame('pl', $first['lang']);
        $this->assertStringStartsWith('Cześć {firstname}', $first['body_start']);
        $this->assertStringNotContainsString('<', $first['body_start']);
        $this->assertSame(300, \core_text::strlen($first['body_start']));
        $this->assertTrue($first['body_truncated']);
        $this->assertNull($result['templates'][1]['lang']);
        $this->assertFalse($result['templates'][1]['body_truncated']);
        $this->assertArrayHasKey('content_warning', $result);
    }

    public function test_all_languages(): void {
        $result = $this->call($this->teacher, self::TOOL, ['courseid' => (int)$this->course->id, 'all_languages' => true]);
        $this->assertSame(array_values($this->ids), array_column($result['templates'], 'id'));
    }

    public function test_base_language_fits(): void {
        $this->assertTrue(\local_mcp4ccs\local\deepengage::fits((object)['lang' => 'pl'], 'pl_wp'));
        $this->assertTrue(\local_mcp4ccs\local\deepengage::fits((object)['lang' => ' '], 'en'));
        $this->assertFalse(\local_mcp4ccs\local\deepengage::fits((object)['lang' => 'en'], 'pl'));
    }

    public function test_participant_and_other_trainer_are_refused(): void {
        $gen = $this->getDataGenerator();
        $student = (int)$gen->create_and_enrol($this->course, 'student')->id;
        $other = $gen->create_course(['shortname' => 'SBX-OTHER']);
        $foreign = (int)$gen->create_and_enrol($other, 'editingteacher')->id;

        $this->assertNotContains(self::TOOL, $this->list_tools($student));
        $this->assert_call_fails('permission_denied', $student, self::TOOL, ['shortname' => 'SBX-DE']);
        $this->assertContains(self::TOOL, $this->list_tools($foreign));
        $this->assert_same_failure(
            'permission_denied',
            $foreign,
            self::TOOL,
            ['shortname' => 'SBX-DE'],
            ['shortname' => 'SBX-NONE']
        );
    }

    public function test_language_fallback_lists_all_templates(): void {
        global $DB;
        $DB->delete_records_select('deepengage_templates', 'lang <> :pl', ['pl' => 'pl']);
        $this->getDataGenerator()->create_course(['shortname' => 'SBX-EN', 'lang' => 'en']);
        $this->getDataGenerator()->enrol_user(
            $this->teacher,
            $DB->get_field('course', 'id', ['shortname' => 'SBX-EN']),
            'editingteacher'
        );

        $result = $this->call($this->teacher, self::TOOL, ['shortname' => 'SBX-EN']);
        $this->assertTrue($result['language_fallback']);
        $this->assertTrue($result['all_languages']);
        $this->assertSame([$this->ids['pl']], array_column($result['templates'], 'id'));
        $this->assertStringContainsString('(en)', $result['note']);

        $fitting = $this->call($this->teacher, self::TOOL, ['shortname' => 'SBX-DE']);
        $this->assertFalse($fitting['language_fallback']);
        $this->assertArrayNotHasKey('note', $fitting);
    }

    public function test_disabled_module_hides_the_tool_and_health_stays_ok(): void {
        global $DB;
        $this->assertContains(self::TOOL, $this->list_tools($this->teacher));
        $DB->set_field('modules', 'visible', 0, ['name' => 'deepengage']);

        $this->assertFalse(deepengage_templates::available());
        $this->assertNotContains(self::TOOL, $this->list_tools($this->teacher));
        $health = $this->call($this->teacher, 'mcp4ccs_whoami', [])['tools_health'];
        $this->assertSame('ok', $health['status']);
        $this->assertNotContains(self::TOOL, $health['expected']);
    }
}
