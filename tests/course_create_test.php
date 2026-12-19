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

use context_course;
use local_mcp\exception\api_exception;
use local_mcp4ccs\local\hidden_tools;
use local_mcp4ccs\local\preview_labels;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/mcp_testcase.php');

/**
 * Tool mcp4ccs_course_create and the first course of a trainer.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers    \local_mcp4ccs\mcp\tool\course_create
 * @covers    \local_mcp4ccs\mcp\tool\write_tool
 * @covers    \local_mcp4ccs\local\preview_labels
 */
final class course_create_test extends mcp_testcase {
    /** @var \core_course_category */
    private $category;

    /** @var int Course creator in the category, without courses. */
    private $creator;

    protected function setUp(): void {
        parent::setUp();
        $this->category = $this->getDataGenerator()->create_category(['name' => 'Szkolenia & warsztaty']);
        $this->creator = (int)$this->create_coursecreator((int)$this->category->id)->id;
    }

    /**
     * Arguments for a new course.
     *
     * @param array $extra More or different arguments.
     * @return array
     */
    private function args(array $extra = []): array {
        return $extra + ['categoryid' => (int)$this->category->id, 'fullname' => 'Kurs SDP', 'shortname' => 'SDP-1'];
    }

    public function test_course_creator_creates_first_course_and_builds_it(): void {
        global $CFG, $DB;
        $admin = $this->list_tools((int)get_admin()->id);
        $tools = $this->list_tools($this->creator);
        $this->assertSame(array_values(array_diff($admin, hidden_tools::DEFAULTS)), $tools);
        $this->assertContains('mcp4ccs_course_create', $tools);

        [$preview, $result] = $this->write($this->creator, 'mcp4ccs_course_create', $this->args());
        $course = $DB->get_record('course', ['shortname' => 'SDP-1'], '*', MUST_EXIST);
        $context = context_course::instance($course->id);
        $this->assertSame('Szkolenia & warsztaty', $preview['category']['name']);
        $this->assertSame((int)$course->id, $result['courseid']);
        $this->assertSame("$CFG->wwwroot/course/view.php?id=$course->id", $result['url']);
        $this->assertTrue($result['author_enrolled']);
        $this->assertSame((int)$CFG->creatornewroleid, $result['author_roles'][0]['id']);
        $this->assertArrayNotHasKey('warning', $result);
        $this->assertTrue(is_enrolled($context, $this->creator, '', true));
        $this->assertTrue(user_has_role_assignment($this->creator, $CFG->creatornewroleid, $context->id));

        $this->write($this->creator, 'create_section', ['courseid' => (int)$course->id, 'name' => 'Sekcja SBX']);
        $this->assertTrue($DB->record_exists('course_sections', ['course' => $course->id, 'name' => 'Sekcja SBX']));
    }

    public function test_preview_is_readable_and_writes_nothing(): void {
        global $DB;
        $before = $DB->count_records('course');
        $args = $this->args(['summary' => '<p>Opis <b>kursu</b></p><script>alert(1)</script>', 'startdate' => '2027-03-01',
            'format' => 'weeks']);
        foreach ([[], ['dry_run' => true]] as $extra) {
            $preview = $this->call($this->creator, 'mcp4ccs_course_create', $args + $extra, 'write')['preview'];
            $this->assertSame(['id' => (int)$this->category->id, 'name' => 'Szkolenia & warsztaty'], $preview['category']);
            $this->assertSame('Kurs SDP', $preview['fullname']);
            $this->assertSame('SDP-1', $preview['shortname']);
            $this->assertSame('Opis kursu', $preview['summary']);
            $this->assertSame('2027-03-01', $preview['startdate']);
            $this->assertSame(get_string('pluginname', 'format_weeks'), $preview['format']);
            $this->assertSame($this->creator, $preview['author']['id']);
            $this->assertSame('Teacher', $preview['author_role']['name']);
        }
        $this->assertSame($before, $DB->count_records('course'));
    }

    public function test_course_gets_site_defaults_and_given_values(): void {
        global $DB;
        set_config('numsections', 2, 'moodlecourse');
        set_config('newsitems', 3, 'moodlecourse');
        set_config('format', 'weeks', 'moodlecourse');
        $this->setUser($this->creator);
        $this->write($this->creator, 'mcp4ccs_course_create', $this->args(['summary' => "Linia 1\nA < B"]));
        $course = $DB->get_record('course', ['shortname' => 'SDP-1'], '*', MUST_EXIST);
        $this->assertSame('weeks', $course->format);
        $this->assertSame(3, (int)$course->newsitems);
        $this->assertSame(3, $DB->count_records('course_sections', ['course' => $course->id]));
        $this->assertSame((int)usergetmidnight(strtotime('+1 day')), (int)$course->startdate);
        $this->assertStringContainsString('<br', $course->summary);
        $this->assertStringContainsString('A &lt; B', $course->summary);
    }

    public function test_confirmation_token_works_once(): void {
        global $DB;
        [, , $token] = $this->write($this->creator, 'mcp4ccs_course_create', $this->args());
        $before = $DB->count_records('course');
        try {
            $args = $this->args(['confirmation_token' => $token]);
            $this->call($this->creator, 'mcp4ccs_course_create', $args, 'write');
            $this->fail('The used token was accepted');
        } catch (api_exception $e) {
            $this->assertStringContainsString('confirmation', $e->machinecode);
        }
        $this->assertSame($before, $DB->count_records('course'));
    }

    public function test_denied_without_permission_in_the_category(): void {
        $gen = $this->getDataGenerator();
        $other = (int)$gen->create_category()->id;
        // The same answer for a category without permission and for a missing one.
        $failures = [];
        foreach ([$other, 999999] as $categoryid) {
            try {
                $this->call($this->creator, 'mcp4ccs_course_create', $this->args(['categoryid' => $categoryid]), 'write');
                $this->fail('Course creation should be denied');
            } catch (api_exception $e) {
                $failures[] = [$e->machinecode, $e->get_public_message()];
            }
        }
        $this->assertSame('permission_denied', $failures[0][0]);
        $this->assertSame($failures[0], $failures[1]);

        $teacher = (int)$gen->create_and_enrol($gen->create_course(), 'editingteacher')->id;
        $this->assert_call_fails('permission_denied', $teacher, 'mcp4ccs_course_create', $this->args(), 'write');
    }

    public function test_permission_is_checked_again_after_the_preview(): void {
        global $DB;
        $token = $this->call($this->creator, 'mcp4ccs_course_create', $this->args(), 'write')['confirmation_token'];
        role_unassign_all(['userid' => $this->creator]);
        \local_mcp4ccs\local\trainer_access::reset_cache();
        $args = $this->args(['confirmation_token' => $token]);
        $this->assert_call_fails('permission_denied', $this->creator, 'mcp4ccs_course_create', $args, 'write');
        $this->assertFalse($DB->record_exists('course', ['shortname' => 'SDP-1']));
    }

    /**
     * Invalid arguments and the argument named in the error.
     *
     * @return array
     */
    public static function invalid_arguments_provider(): array {
        return [
            'short name taken' => [['shortname' => 'ZAJETY'], 'shortname'],
            'short name of spaces' => [['shortname' => '   '], 'shortname'],
            'unknown format' => [['format' => 'nieznany'], 'format'],
            'date that does not exist' => [['startdate' => '2027-02-30'], 'startdate'],
        ];
    }

    /**
     * The user learns which argument is wrong already from the preview.
     *
     * @dataProvider invalid_arguments_provider
     * @param array $extra Arguments.
     * @param string $path Expected argument in the error.
     */
    public function test_invalid_arguments(array $extra, string $path): void {
        $this->getDataGenerator()->create_course(['shortname' => 'ZAJETY']);
        try {
            $this->call($this->creator, 'mcp4ccs_course_create', $this->args($extra), 'write');
            $this->fail('Expected invalid_params');
        } catch (api_exception $e) {
            $this->assertSame('invalid_params', $e->machinecode);
            $this->assertSame($path, $e->details['path']);
            $this->assertSame($e->details['reason'], $e->get_public_message());
        }
    }

    public function test_author_who_already_has_access_is_not_enrolled(): void {
        global $DB;
        $manager = (int)$this->getDataGenerator()->create_user()->id;
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'manager'], MUST_EXIST);
        role_assign($roleid, $manager, \context_coursecat::instance($this->category->id)->id);
        [$preview, $result] = $this->write($manager, 'mcp4ccs_course_create', $this->args());
        $this->assertNull($preview['author_role']);
        $this->assertFalse($result['author_enrolled']);
        $this->assertArrayNotHasKey('warning', $result);
    }

    public function test_warning_when_the_author_cannot_be_enrolled(): void {
        set_config('enrol_plugins_enabled', 'guest');
        [, $result] = $this->write($this->creator, 'mcp4ccs_course_create', $this->args());
        $this->assertFalse($result['author_enrolled']);
        $this->assertNotEmpty($result['warning']);
    }

    public function test_course_creator_has_no_access_to_other_courses_in_the_category(): void {
        $course = $this->getDataGenerator()->create_course(['category' => $this->category->id]);
        foreach (['mcp4ccs_course_outline', 'get_course_contents', 'mcp4ccs_file_list'] as $tool) {
            $this->assert_call_fails('permission_denied', $this->creator, $tool, ['courseid' => (int)$course->id]);
        }
    }

    public function test_all_write_tools_require_confirmation_and_support_dry_run(): void {
        foreach ((new mcp\provider())->get_write_tools() as $tool) {
            $this->assertInstanceOf(mcp\tool\write_tool::class, $tool);
            $this->assertTrue($tool->requires_confirmation());
            $this->assertTrue($tool->supports_dry_run());
        }
    }

    public function test_labels(): void {
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $child = $gen->create_category(['name' => 'Grupa 1', 'parent' => $this->category->id]);
        $course = $gen->create_course(['fullname' => 'A & B', 'shortname' => 'AB']);
        $page = $gen->create_module('page', ['course' => $course->id, 'name' => 'Strona & opis']);
        $user = $gen->create_user(['firstname' => 'Anna', 'lastname' => 'Testowa']);
        $this->assertSame('Szkolenia & warsztaty / Grupa 1', preview_labels::category((int)$child->id)['name']);
        $this->assertSame(
            ['id' => (int)$course->id, 'fullname' => 'A & B', 'shortname' => 'AB'],
            preview_labels::course($course)
        );
        $this->assertSame(['id' => (int)$user->id, 'fullname' => 'Anna Testowa'], preview_labels::user((int)$user->id));
        $cm = get_fast_modinfo($course)->get_cm($page->cmid);
        $this->assertSame(
            ['cmid' => (int)$page->cmid, 'name' => 'Strona & opis', 'type' => 'page'],
            preview_labels::activity($cm)
        );
    }

    /**
     * Install a minimal Polish language pack for the test, removed in tearDown().
     *
     * @return void
     */
    private function install_pl(): void {
        global $CFG;
        make_writable_directory("$CFG->langotherroot/pl");
        file_put_contents(
            "$CFG->langotherroot/pl/langconfig.php",
            "<?php\n\$string['thislanguage'] = 'Polski';\n\$string['thislanguageint'] = 'Polish';\n"
        );
        get_string_manager()->reset_caches(true);
    }

    protected function tearDown(): void {
        global $CFG;
        if (file_exists("$CFG->langotherroot/pl/langconfig.php")) {
            unlink("$CFG->langotherroot/pl/langconfig.php");
            rmdir("$CFG->langotherroot/pl");
            get_string_manager()->reset_caches(true);
        }
        parent::tearDown();
    }

    public function test_language_is_forced_to_polish_by_default(): void {
        global $DB;
        $this->install_pl();
        $pending = $this->call($this->creator, 'mcp4ccs_course_create', $this->args(), 'write');
        $this->assertSame('Polski (pl)', $pending['preview']['lang']);
        $this->assertArrayNotHasKey('lang_note', $pending['preview']);
        [, $result] = $this->write($this->creator, 'mcp4ccs_course_create', $this->args());
        $this->assertSame('pl', $DB->get_field('course', 'lang', ['id' => $result['courseid']]));
        $this->assertSame('Polski (pl)', $result['lang']);

        [$preview, $result] = $this->write(
            $this->creator,
            'mcp4ccs_course_create',
            $this->args(['shortname' => 'SDP-EN', 'lang' => 'en'])
        );
        $this->assertSame('English (en)', $preview['lang']);
        $this->assertSame('en', $DB->get_field('course', 'lang', ['id' => $result['courseid']]));
        [$preview, $result] = $this->write(
            $this->creator,
            'mcp4ccs_course_create',
            $this->args(['shortname' => 'SDP-0', 'lang' => ''])
        );
        $this->assertSame('not forced', $preview['lang']);
        $this->assertSame('', $DB->get_field('course', 'lang', ['id' => $result['courseid']]));
    }

    public function test_language_refusals_and_missing_pack(): void {
        global $DB;
        try {
            $this->call($this->creator, 'mcp4ccs_course_create', $this->args(['lang' => 'xx']), 'write');
            $this->fail('Expected invalid_params');
        } catch (api_exception $e) {
            $this->assertSame('invalid_params', $e->machinecode);
            $this->assertSame('lang', $e->details['path']);
            $this->assertStringContainsString('Available: en', $e->get_public_message());
        }

        // Without the pl pack the course is created without a forced language, with a note.
        $pending = $this->call($this->creator, 'mcp4ccs_course_create', $this->args(), 'write');
        $this->assertSame('not forced', $pending['preview']['lang']);
        $this->assertStringContainsString('not installed', $pending['preview']['lang_note']);
        [, $result] = $this->write($this->creator, 'mcp4ccs_course_create', $this->args());
        $this->assertSame('', $DB->get_field('course', 'lang', ['id' => $result['courseid']]));
        $this->assertStringContainsString('not installed', $result['lang_note']);

        // A creator who will not be allowed to force the language gets no forced language, and an error when asking.
        $this->install_pl();
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        assign_capability('moodle/course:setforcedlanguage', CAP_PROHIBIT, $roleid, \context_system::instance()->id, true);
        $pending = $this->call($this->creator, 'mcp4ccs_course_create', $this->args(['shortname' => 'SDP-2']), 'write');
        $this->assertSame('not forced', $pending['preview']['lang']);
        $this->assertStringContainsString('cannot force', $pending['preview']['lang_note']);
        $this->assert_call_fails(
            'permission_denied',
            $this->creator,
            'mcp4ccs_course_create',
            $this->args(['shortname' => 'SDP-2', 'lang' => 'pl']),
            'write'
        );
    }
}
