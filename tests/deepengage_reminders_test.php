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

use local_mcp4ccs\local\deepengage;

/**
 * mod_deepengage 0.1.2 holds reminders back while the activity or its section is hidden.
 *
 * mcp4ccs_deepengage_create relies on this: it creates the activity hidden so that nobody gets an e-mail from a setup
 * the trainer has not checked yet.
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

    /** @var \stdClass DeepEngage instance with cmid. */
    private $de;

    /** @var \phpunit_mailer_sink */
    private $sink;

    /**
     * Course with a student, a tracked page and a DeepEngage in section 1.
     *
     * @param int $visible DeepEngage visibility.
     */
    private function build(int $visible): void {
        global $CFG;
        if (!deepengage::available()) {
            $this->markTestSkipped('mod_deepengage 0.1.2 or later is not installed.');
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
        $this->de = $gen->get_plugin_generator('mod_deepengage')->create_instance(
            ['course' => $this->course->id],
            ['section' => 1, 'visible' => $visible]
        );
        $this->sink = $this->redirectEmails();
    }

    /**
     * Move the state's start back, as if the given time had passed.
     *
     * @param int $seconds Time that passed.
     */
    private function travel(int $seconds): void {
        global $DB;
        $params = ['deepengageid' => $this->de->id, 'userid' => $this->student->id];
        $DB->set_field(
            'deepengage_state',
            'activated_at',
            $DB->get_field('deepengage_state', 'activated_at', $params) - $seconds,
            $params
        );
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

    public function test_hidden_activity_sends_nothing(): void {
        $this->build(0);
        $this->travel(30 * DAYSECS);
        $this->assertSame(0, $this->run_task());
    }

    public function test_countdown_starts_when_unhidden(): void {
        $this->build(0);
        $this->travel(30 * DAYSECS);
        $this->assertSame(0, $this->run_task());

        set_coursemodule_visible($this->de->cmid, 1);
        $this->travel(3 * DAYSECS - HOURSECS);
        $this->assertSame(0, $this->run_task());
        $this->travel(HOURSECS + 1);
        $this->assertSame(1, $this->run_task());
        $message = $this->sink->get_messages()[0];
        $this->assertSame($this->student->email, $message->to);
        $this->assertStringContainsString($this->page->name, $message->subject);
    }

    public function test_hidden_section_sends_nothing(): void {
        $this->build(1);
        \core_courseformat\formatactions::section($this->course)
            ->set_visibility(get_fast_modinfo($this->course)->get_section_info(1), false);
        $this->travel(30 * DAYSECS);
        $this->assertSame(0, $this->run_task());
    }

    public function test_restricted_section_sends_nothing(): void {
        global $DB;
        $this->build(1);
        $restriction = json_encode(['op' => '&', 'c' => [['type' => 'date', 'd' => '>=', 't' => time() + YEARSECS]],
            'showc' => [true]]);
        $DB->set_field('course_sections', 'availability', $restriction, ['course' => $this->course->id, 'section' => 1]);
        rebuild_course_cache($this->course->id, true);

        $this->travel(30 * DAYSECS);
        $this->assertSame(0, $this->run_task());
    }
}
