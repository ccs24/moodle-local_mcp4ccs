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

use local_mcp4ccs\local\deepengage;
use local_mcp\exception\api_exception;

/**
 * mcp4ccs_deepengage_create and the availability of the DeepEngage tools.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers    \local_mcp4ccs\mcp\tool\deepengage_create
 * @covers    \local_mcp4ccs\mcp\tool\activity_create_tool
 * @covers    \local_mcp4ccs\local\deepengage
 */
final class deepengage_create_test extends mcp_testcase {
    /** @var string */
    private const TOOL = 'mcp4ccs_deepengage_create';

    /** @var \stdClass */
    private $course;

    /** @var int Editing teacher. */
    private $teacher;

    /** @var \stdClass */
    private $student;

    /** @var \stdClass[] Templates. */
    private $templates;

    protected function setUp(): void {
        global $CFG, $DB;
        parent::setUp();
        if (!deepengage::available()) {
            $this->markTestSkipped('mod_deepengage 0.1.2 or later is not installed.');
        }
        $CFG->enablecompletion = 1;
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course(['shortname' => 'SBX-DE', 'enablecompletion' => 1, 'numsections' => 3]);
        $DB->set_field('course_sections', 'name', 'Golf+', ['course' => $this->course->id, 'section' => 2]);
        rebuild_course_cache($this->course->id, true);
        $this->teacher = (int)$gen->create_and_enrol($this->course, 'editingteacher')->id;
        $this->student = $gen->create_and_enrol($this->course, 'student');
        $gen->create_and_enrol($this->course, 'student');
        $degen = $gen->get_plugin_generator('mod_deepengage');
        $this->templates = [
            $degen->create_template(['subject' => 'Pierwsze przypomnienie', 'lang' => 'pl']),
            $degen->create_template(['subject' => 'Drugie przypomnienie', 'lang' => '']),
        ];
    }

    /**
     * Arguments of a valid call.
     *
     * @param array $override Changed arguments.
     * @return array
     */
    private function args(array $override = []): array {
        return $override + [
            'shortname' => 'SBX-DE',
            'section_name' => 'golf+',
            'name' => 'Przypomnienia Golf+',
            'start_delay' => ['value' => 2, 'unit' => 'days'],
            'reminder_interval' => ['value' => 12, 'unit' => 'hours'],
            'templates' => [['id' => (int)$this->templates[1]->id], ['subject' => 'Pierwsze przypomnienie']],
        ];
    }

    public function test_preview_names_everything_and_execute_creates_a_hidden_activity(): void {
        global $DB;
        $this->getDataGenerator()->create_module('page', ['course' => $this->course->id, 'section' => 2,
            'completion' => COMPLETION_TRACKING_MANUAL]);
        [$preview, $result] = $this->write($this->teacher, self::TOOL, $this->args());

        $this->assertSame('SBX-DE', $preview['course']['shortname']);
        $this->assertSame(['number' => 2, 'name' => 'Golf+'], $preview['section']);
        $this->assertFalse($preview['visible']);
        $this->assertSame(['start_delay' => format_time(2 * DAYSECS), 'next_activity_delay' => format_time(7 * DAYSECS),
            'reminder_interval' => format_time(12 * HOURSECS)], $preview['timers']);
        $this->assertSame(['Drugie przypomnienie', 'Pierwsze przypomnienie'], array_column($preview['templates'], 'subject'));
        $this->assertSame('anonymous', $preview['stats_mode']);
        $this->assertSame(2, $preview['enrolled_learners']);
        $this->assertStringContainsString('created hidden', $preview['note']);
        $this->assertStringContainsString(format_time(2 * DAYSECS) . ' after unhiding', $preview['note']);

        $cm = get_fast_modinfo($this->course)->get_cm($result['cmid']);
        $this->assertSame('deepengage', $cm->modname);
        $this->assertEquals(0, $cm->visible);
        $this->assertEquals(2, $cm->sectionnum);
        $this->assertFalse($result['visible']);
        $this->assertStringContainsString('/mod/deepengage/view.php?id=' . $result['cmid'], $result['url']);
        $record = $DB->get_record('deepengage', ['id' => $cm->instance]);
        $this->assertSame('Przypomnienia Golf+', $record->name);
        $this->assertEquals(2 * DAYSECS, $record->start_delay);
        $this->assertEquals(7 * DAYSECS, $record->next_activity_delay);
        $this->assertEquals(12 * HOURSECS, $record->reminder_interval);
        $this->assertSame('section_available', $record->start_trigger);
        $this->assertEquals(0, $record->start_deepengage);
        $this->assertSame('anonymous', $record->stats_mode);
        $this->assertEquals(1, $record->completionallactivities);
        $this->assertSame([(int)$this->templates[1]->id, (int)$this->templates[0]->id], json_decode($record->template_ids));
    }

    public function test_created_activity_sends_nothing_until_unhidden(): void {
        global $DB;
        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id, 'section' => 2,
            'completion' => COMPLETION_TRACKING_MANUAL]);
        [, $result] = $this->write($this->teacher, self::TOOL, $this->args());
        $instance = get_fast_modinfo($this->course)->get_cm($result['cmid'])->instance;
        $sink = $this->redirectEmails();
        $age = function (int $seconds) use ($DB, $instance): void {
            $DB->execute(
                'UPDATE {deepengage_state} SET activated_at = activated_at - ? WHERE deepengageid = ?',
                [$seconds, $instance]
            );
        };
        $run = function () use ($sink): int {
            ob_start();
            \mod_deepengage\manager::process_all();
            ob_end_clean();
            return $sink->count();
        };

        $age(60 * DAYSECS);
        $this->assertSame(0, $run());
        set_coursemodule_visible($result['cmid'], 1);
        $age(2 * DAYSECS - HOURSECS);
        $this->assertSame(0, $run());
        $age(HOURSECS + 1);
        // One e-mail per learner, about the page, with the first template of the list.
        $this->assertSame(2, $run());
        $subjects = array_unique(array_map(fn($m) => $m->subject, $sink->get_messages()));
        $this->assertSame(['Drugie przypomnienie'], array_values($subjects));
        $this->assertNotEmpty($page);
    }

    public function test_schema_has_no_visibility_or_trigger(): void {
        $tools = $this->list_tools($this->teacher);
        $this->assertContains(self::TOOL, $tools);
        $properties = (new mcp\tool\deepengage_create())->get_input_schema()['properties'];
        $this->assertArrayNotHasKey('visible', $properties);
        $this->assertArrayNotHasKey('start_trigger', $properties);
        $this->assertArrayHasKey('section_name', $properties);
    }

    public function test_ambiguous_subject_lists_the_ids(): void {
        $third = $this->getDataGenerator()->get_plugin_generator('mod_deepengage')
            ->create_template(['subject' => 'Pierwsze przypomnienie', 'lang' => 'en']);
        try {
            $this->call($this->teacher, self::TOOL, $this->args(), 'write');
            $this->fail('An ambiguous subject was accepted.');
        } catch (api_exception $e) {
            $this->assertSame('invalid_params', $e->machinecode);
            $this->assertSame('templates[1]', $e->details['path']);
            $this->assertSame([(int)$this->templates[0]->id, (int)$third->id], $e->details['matching_ids']);
            $this->assertStringContainsString('Name the template by id', $e->get_public_message());
        }
    }

    public function test_templates_are_required_and_must_exist(): void {
        $this->assert_call_fails('invalid_params', $this->teacher, self::TOOL, $this->args(['templates' => []]), 'write');
        $this->assert_call_fails(
            'invalid_params',
            $this->teacher,
            self::TOOL,
            $this->args(['templates' => [['id' => 999999]]]),
            'write'
        );
        $this->assert_call_fails(
            'invalid_params',
            $this->teacher,
            self::TOOL,
            $this->args(['templates' => [['subject' => 'Nie ma takiego']]]),
            'write'
        );
    }

    public function test_section_must_be_named_once_and_exist(): void {
        $this->assert_call_fails('invalid_params', $this->teacher, self::TOOL, $this->args(['section' => 1]), 'write');
        $this->assert_call_fails('invalid_params', $this->teacher, self::TOOL, $this->args(['section_name' => 'Brak']), 'write');
        $args = $this->args(['section' => 1]);
        unset($args['section_name']);
        [$preview] = $this->write($this->teacher, self::TOOL, $args);
        $this->assertSame(1, $preview['section']['number']);
    }

    public function test_timers_are_checked(): void {
        $this->assert_call_fails(
            'invalid_params',
            $this->teacher,
            self::TOOL,
            $this->args(['start_delay' => ['value' => 400, 'unit' => 'days']]),
            'write'
        );
        $this->assert_call_fails(
            'invalid_params',
            $this->teacher,
            self::TOOL,
            $this->args(['start_delay' => ['value' => 2, 'unit' => 'weeks']]),
            'write'
        );
    }

    public function test_missing_and_inaccessible_course_fail_the_same_way(): void {
        $other = $this->getDataGenerator()->create_course(['shortname' => 'SBX-OTHER']);
        $this->getDataGenerator()->enrol_user($this->teacher, $other->id, 'student');
        $errors = [];
        foreach (['SBX-NONE', 'SBX-OTHER'] as $shortname) {
            try {
                $this->call($this->teacher, self::TOOL, $this->args(['shortname' => $shortname]), 'write');
                $this->fail("Accepted $shortname");
            } catch (api_exception $e) {
                $errors[] = [$e->machinecode, $e->httpstatus, $e->get_public_message()];
            }
        }
        $this->assertSame('permission_denied', $errors[0][0]);
        $this->assertSame($errors[0], $errors[1]);
    }

    public function test_participant_does_not_see_the_tools(): void {
        $tools = $this->list_tools((int)$this->student->id);
        $this->assertNotContains(self::TOOL, $tools);
        $this->assertNotContains('mcp4ccs_deepengage_templates', $tools);
    }

    public function test_older_module_hides_both_tools_and_health_stays_ok(): void {
        set_config('version', 2025022604, 'mod_deepengage');
        $this->assertFalse(deepengage::available());
        $tools = $this->list_tools($this->teacher);
        $this->assertNotContains(self::TOOL, $tools);
        $this->assertNotContains('mcp4ccs_deepengage_templates', $tools);
        $health = $this->call($this->teacher, 'mcp4ccs_whoami', [])['tools_health'];
        $this->assertSame('ok', $health['status']);
        $this->assertNotContains(self::TOOL, $health['expected']);
        $this->assertSame($health['expected_count'], $health['registered_count']);
    }

    public function test_outline_marks_deepengage_without_content(): void {
        [, $result] = $this->write($this->teacher, self::TOOL, $this->args());
        $outline = $this->call($this->teacher, 'mcp4ccs_course_outline', ['shortname' => 'SBX-DE']);
        $found = null;
        foreach ($outline['sections'] as $section) {
            foreach ($section['activities'] as $activity) {
                if ($activity['cmid'] === $result['cmid']) {
                    $found = $activity;
                }
            }
        }
        $this->assertNotNull($found);
        $this->assertArrayNotHasKey('read_with', $found);
        $this->assertSame('E-mail reminders, no content to read.', $found['content_note']);
    }
}
