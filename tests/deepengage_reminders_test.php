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

/**
 * How mod_deepengage sends reminders for hidden activities and hidden sections.
 *
 * These tests describe the module as it is (0.1.1). They decide whether mcp4ccs may create
 * a hidden DeepEngage and rely on hiding to hold the e-mails back. When the module starts
 * checking visibility, the assertions marked "module gap" must be inverted.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class deepengage_reminders_test extends \advanced_testcase {
    /** @var \stdClass */
    private $course;

    /** @var \stdClass */
    private $student;

    /** @var \stdClass Tracked page with manual completion. */
    private $page;

    /** @var \stdClass DeepEngage course module (from add_moduleinfo). */
    private $de;

    /** @var \phpunit_message_sink|\phpunit_mailer_sink */
    private $sink;

    /**
     * Course with a student, a tracked page and a DeepEngage in section 1.
     *
     * @param int $visible DeepEngage visibility.
     */
    private function build(int $visible): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/modlib.php');

        if (\core_component::get_component_directory('mod_deepengage') === null) {
            $this->markTestSkipped('mod_deepengage is not installed.');
        }
        $this->resetAfterTest();
        $this->setAdminUser();
        $CFG->enablecompletion = 1;

        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course(['enablecompletion' => 1, 'numsections' => 2]);
        $this->student = $gen->create_and_enrol($this->course, 'student');
        $this->page = $gen->create_module('page', [
            'course' => $this->course->id,
            'section' => 1,
            'completion' => COMPLETION_TRACKING_MANUAL,
        ]);

        // No generator exists for mod_deepengage templates; the record holds no personal data.
        $templateid = $DB->insert_record('deepengage_templates', (object) [
            'name' => 'T1',
            'lang' => '',
            'subject' => 'Przypomnienie {activityname}',
            'body' => '<p>Zajrzyj do {activityname}</p>',
            'bodyformat' => FORMAT_HTML,
            'sortorder' => 0,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        $data = (object) [
            'modulename' => 'deepengage',
            'module' => $DB->get_field('modules', 'id', ['name' => 'deepengage']),
            'course' => $this->course->id,
            'section' => 1,
            'visible' => $visible,
            'name' => 'Przypomnienia',
            'introeditor' => ['text' => '', 'format' => FORMAT_HTML, 'itemid' => 0],
            'start_trigger' => 'section_available',
            'start_deepengage' => 0,
            'start_delay' => 3 * DAYSECS,
            'next_activity_delay' => 7 * DAYSECS,
            'reminder_interval' => DAYSECS,
            'template_ids' => [$templateid],
            'stats_mode' => 'anonymous',
            'completionallactivities' => 1,
            'completion' => COMPLETION_TRACKING_NONE,
        ];
        $this->de = add_moduleinfo($data, $this->course);
        $this->sink = $this->redirectEmails();
    }

    /**
     * Move the state's start back, as if the given time had passed since it was created.
     *
     * @param int $seconds Time that passed.
     */
    private function age_state(int $seconds): void {
        global $DB;
        $DB->set_field('deepengage_state', 'activated_at', time() - $seconds, [
            'deepengageid' => $this->de->instance,
            'userid' => $this->student->id,
        ]);
    }

    /**
     * Run the scheduled processing and return the number of e-mails sent.
     *
     * @return int
     */
    private function run_task(): int {
        ob_start();
        \mod_deepengage\manager::process_all();
        ob_end_clean();
        return $this->sink->count();
    }

    /**
     * Test 1: a hidden DeepEngage past all timers still sends a reminder (module gap).
     */
    public function test_hidden_activity_still_sends(): void {
        $this->build(0);
        $this->assertEquals(0, get_fast_modinfo($this->course)->get_cm($this->de->coursemodule)->visible);
        $this->assertTrue((bool) \mod_deepengage\manager::get_user_state($this->de->instance, $this->student->id));

        $this->age_state(30 * DAYSECS);
        // Module gap: the task checks neither visible nor uservisible of the DeepEngage.
        $this->assertSame(1, $this->run_task());
        $message = $this->sink->get_messages()[0];
        $this->assertSame($this->student->email, $message->to);
        $this->assertStringContainsString($this->page->name, $message->subject);
    }

    /**
     * Test 2: after unhiding, the first reminder counts from the state's creation, not from unhiding.
     *
     * The state is created when the activity is added (or when a user enrols later). The first
     * reminder waits next_activity_delay (7 days), not start_delay (3 days): maybe_send_reminder()
     * sets current_cmid before it picks the timer, so Timer 1 never applies (module gap).
     */
    public function test_timer_counts_from_state_creation(): void {
        $this->build(0);
        set_coursemodule_visible($this->de->coursemodule, 1);

        $this->assertSame(0, $this->run_task());

        // Past start_delay: still nothing.
        $this->age_state(3 * DAYSECS + HOURSECS);
        $this->assertSame(0, $this->run_task());

        // Past next_activity_delay from creation: sent at the first run, even right after unhiding.
        $this->age_state(7 * DAYSECS - HOURSECS);
        $this->assertSame(0, $this->run_task());
        $this->age_state(7 * DAYSECS + 1);
        $this->assertSame(1, $this->run_task());

        // Timer 3: nothing more before reminder_interval (1 day) passes; the total stays at 1.
        $this->assertSame(1, $this->run_task());
    }

    /**
     * Test 3: a visible DeepEngage in a hidden section still sends (module gap).
     */
    public function test_hidden_section_still_sends(): void {
        $this->build(1);
        \core_courseformat\formatactions::section($this->course)
            ->set_visibility(get_fast_modinfo($this->course)->get_section_info(1), false);
        $section = get_fast_modinfo($this->course, $this->student->id)->get_section_info(1);
        $this->assertFalse((bool) $section->uservisible);

        $this->age_state(30 * DAYSECS);
        // Module gap: the task checks section->available (restrictions), not section visibility.
        $this->assertSame((bool) $section->available ? 1 : 0, $this->run_task());
        $this->assertTrue((bool) $section->available);
    }

    /**
     * A section restricted by availability conditions holds reminders back; the only guard there is.
     */
    public function test_restricted_section_holds_back(): void {
        global $DB;
        $this->build(1);
        $restriction = json_encode(['op' => '&', 'c' => [['type' => 'date', 'd' => '>=', 't' => time() + YEARSECS]],
            'showc' => [true]]);
        $DB->set_field('course_sections', 'availability', $restriction, ['course' => $this->course->id, 'section' => 1]);
        rebuild_course_cache($this->course->id, true);

        $this->age_state(30 * DAYSECS);
        $this->assertSame(0, $this->run_task());
    }
}
