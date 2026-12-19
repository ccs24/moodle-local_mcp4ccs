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
 * Tools mcp4ccs_wiki_create and mcp4ccs_wiki_save_page, and the course policy of the M13 tools.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers    \local_mcp4ccs\mcp\tool\wiki_create
 * @covers    \local_mcp4ccs\mcp\tool\wiki_save_page
 * @covers    \local_mcp4ccs\local\wiki_write
 */
final class wiki_write_test extends mcp_testcase {
    /** @var \stdClass */
    private $course;

    /** @var int Editing teacher. */
    private $teacher;

    protected function setUp(): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/wiki/locallib.php');
        parent::setUp();
        $this->course = $this->getDataGenerator()->create_course(['shortname' => 'SBX-W', 'numsections' => 2]);
        $this->teacher = (int)$this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher')->id;
    }

    /**
     * Arguments of wiki_create.
     *
     * @param array $extra Extra arguments.
     * @return array
     */
    private function create_args(array $extra = []): array {
        return $extra + ['shortname' => 'SBX-W', 'section' => 1, 'name' => 'Słownik', 'firstpagetitle' => 'Zasady',
            'firstpagecontent' => '<p>Pracujemy z triggerami.</p>'];
    }

    /**
     * Create a wiki through the tool.
     *
     * @param array $extra Extra arguments.
     * @return array Result.
     */
    private function create_wiki(array $extra = []): array {
        [, $result] = $this->write($this->teacher, 'mcp4ccs_wiki_create', $this->create_args($extra));
        return $result;
    }

    /**
     * Versions of a page, oldest first: version => content.
     *
     * @param int $pageid Page.
     * @return array
     */
    private static function versions(int $pageid): array {
        global $DB;
        return $DB->get_records_menu('wiki_versions', ['pageid' => $pageid], 'version', 'version, content');
    }

    public function test_wiki_create_collaborative(): void {
        global $DB;
        $pending = $this->call($this->teacher, 'mcp4ccs_wiki_create', $this->create_args(), 'write');
        $preview = $pending['preview'];
        $this->assertSame('SBX-W', $preview['course']['shortname']);
        $this->assertSame('collaborative', $preview['mode']);
        $this->assertSame(['Zasady', true, 'shared'], [$preview['firstpage']['title'], $preview['firstpage']['created'],
            $preview['firstpage']['subwiki']]);
        $this->assertSame('Pracujemy z triggerami.', $preview['firstpage']['content_start']);
        $this->assertSame(0, $DB->count_records('wiki'));

        $result = $this->create_wiki();
        $wiki = $DB->get_record('wiki', ['id' => get_fast_modinfo($this->course->id)->get_cm($result['cmid'])->instance]);
        $this->assertSame(['collaborative', 'Zasady', 'html'], [$wiki->wikimode, $wiki->firstpagetitle, $wiki->defaultformat]);
        $subwiki = $DB->get_record('wiki_subwikis', ['wikiid' => $wiki->id]);
        $this->assertSame([0, 0], [(int)$subwiki->groupid, (int)$subwiki->userid]);
        $this->assertSame([0 => '', 1 => '<p>Pracujemy z triggerami.</p>'], self::versions($result['pageid']));

        $list = $this->call($this->teacher, 'mcp4ccs_wiki_list', ['cmid' => $result['cmid']]);
        $pages = $list['subwikis'][0]['pages'];
        $this->assertSame([[$result['pageid'], 'Zasady', true, 'Pracujemy z triggerami.']], array_map(
            fn(array $p) => [$p['pageid'], $p['title'], $p['firstpage'], $p['summary']],
            $pages
        ));
        $read = $this->call($this->teacher, 'mcp4ccs_wiki_read', ['cmid' => $result['cmid'], 'pageid' => $result['pageid'],
            'include_html' => true]);
        $this->assertStringContainsString('Pracujemy z triggerami.', $read['text']);
        $this->assertSame(
            [1, 'markdown', 'html', '<p>Pracujemy z triggerami.</p>'],
            [$read['version'], $read['format'], $read['source_format'], $read['html']]
        );
    }

    public function test_wiki_create_individual_and_without_page(): void {
        global $DB;
        $result = $this->create_wiki(['mode' => 'individual', 'name' => 'Dziennik']);
        $page = $DB->get_record('wiki_pages', ['id' => $result['pageid']]);
        $subwiki = $DB->get_record('wiki_subwikis', ['id' => $page->subwikiid]);
        $this->assertSame([0, $this->teacher], [(int)$subwiki->groupid, (int)$subwiki->userid]);
        $list = $this->call($this->teacher, 'mcp4ccs_wiki_list', ['cmid' => $result['cmid']]);
        $this->assertSame('individual', $list['mode']);
        $this->assertSame('self', $list['subwikis'][0]['owner']);

        // Without content Moodle makes the start page when somebody opens the wiki.
        $args = $this->create_args(['name' => 'Pusta']);
        unset($args['firstpagecontent']);
        [$preview, $result] = $this->write($this->teacher, 'mcp4ccs_wiki_create', $args);
        $this->assertFalse($preview['firstpage']['created']);
        $this->assertNotNull($preview['firstpage']['note']);
        $this->assertNull($result['pageid']);
        $wikiid = get_fast_modinfo($this->course->id)->get_cm($result['cmid'])->instance;
        $this->assertSame(0, $DB->count_records('wiki_subwikis', ['wikiid' => $wikiid]));
    }

    public function test_wiki_create_refusals(): void {
        global $DB;
        $teacher = (int)$this->getDataGenerator()->create_and_enrol($this->course, 'teacher')->id;
        $this->assert_call_fails('permission_denied', $teacher, 'mcp4ccs_wiki_create', $this->create_args(), 'write');
        $this->assert_call_fails(
            'invalid_params',
            $this->teacher,
            'mcp4ccs_wiki_create',
            $this->create_args(['firstpagecontent' => '<p> </p>']),
            'write'
        );

        // In a course where new activities use groups, each group has its own start page.
        $DB->set_field('course', 'groupmode', SEPARATEGROUPS, ['id' => $this->course->id]);
        $this->assert_call_fails('invalid_params', $this->teacher, 'mcp4ccs_wiki_create', $this->create_args(), 'write');
        $this->assertSame(0, $DB->count_records('wiki'));
    }

    public function test_wiki_save_page(): void {
        global $DB;
        $wiki = $this->create_wiki();
        $cmid = $wiki['cmid'];

        [$preview, $result] = $this->write(
            $this->teacher,
            'mcp4ccs_wiki_save_page',
            ['cmid' => $cmid, 'title' => 'Przykłady', 'content' => "Lumetra\nNowy CFO"]
        );
        $this->assertSame(['create_page', null, 'shared'], [$preview['action'], $preview['current_version'],
            $preview['subwiki']['subwiki']]);
        $this->assertSame(1, $result['version']);
        $this->assertSame('Lumetra<br />' . "\n" . 'Nowy CFO', self::versions($result['pageid'])[1]);

        $edit = ['cmid' => $cmid, 'title' => 'Zasady', 'content' => '<p>Pracujemy z triggerami.</p><p>Kwalifikujemy konta.</p>'];
        $message = $this->message('invalid_params', $edit);
        $this->assertStringContainsString('expected_version', $message);

        $pending = $this->call($this->teacher, 'mcp4ccs_wiki_save_page', $edit + ['expected_version' => 1], 'write');
        $preview = $pending['preview'];
        $this->assertSame(['new_version', 1, 30, 57], [$preview['action'], $preview['current_version'],
            $preview['characters_before'], $preview['characters_after']]);
        $this->assertCount(2, self::versions($wiki['pageid']));

        [, $result] = $this->write($this->teacher, 'mcp4ccs_wiki_save_page', $edit + ['expected_version' => 1]);
        $this->assertSame([$wiki['pageid'], 2], [$result['pageid'], $result['version']]);
        $versions = self::versions($wiki['pageid']);
        $this->assertSame('<p>Pracujemy z triggerami.</p>', $versions[1]);
        $this->assertSame($edit['content'], $versions[2]);
        $read = $this->call($this->teacher, 'mcp4ccs_wiki_read', ['cmid' => $cmid, 'pageid' => $wiki['pageid']]);
        $this->assertStringContainsString('Kwalifikujemy konta.', $read['text']);

        // The version read before is no longer current.
        $this->assertStringContainsString('version 2', $this->message('page_changed', $edit + ['expected_version' => 1]));
        $this->assertCount(3, self::versions($wiki['pageid']));
        $this->assertStringContainsString('omit', $this->message(
            'invalid_params',
            ['cmid' => $cmid, 'title' => 'Brak', 'content' => 'x', 'expected_version' => 1]
        ));
    }

    public function test_wiki_save_page_locked(): void {
        global $DB;
        $wiki = $this->create_wiki();
        $other = $this->getDataGenerator()->create_and_enrol(
            $this->course,
            'student',
            ['firstname' => 'Anna', 'lastname' => 'Nowak']
        );
        $DB->insert_record('wiki_locks', ['pageid' => $wiki['pageid'], 'sectionname' => null, 'userid' => $other->id,
            'lockedat' => time() + 600]);
        $edit = ['cmid' => $wiki['cmid'], 'title' => 'Zasady', 'content' => '<p>Nowa</p>', 'expected_version' => 1];
        $this->assertStringContainsString('Anna Nowak', $this->message('page_locked', $edit));
        $this->assertSame(1, $DB->count_records('wiki_locks', ['pageid' => $wiki['pageid']]));
        $this->assertCount(2, self::versions($wiki['pageid']));

        // An expired lock does not block, and stays for Moodle to clean up.
        $DB->set_field('wiki_locks', 'lockedat', time() - 1, ['pageid' => $wiki['pageid']]);
        [, $result] = $this->write($this->teacher, 'mcp4ccs_wiki_save_page', $edit);
        $this->assertSame(2, $result['version']);
        $this->assertSame(1, $DB->count_records('wiki_locks', ['pageid' => $wiki['pageid'], 'userid' => $other->id]));
    }

    public function test_wiki_save_page_groups(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $wiki = $generator->create_module('wiki', ['course' => $this->course->id, 'groupmode' => SEPARATEGROUPS,
            'firstpagetitle' => 'Start', 'defaultformat' => 'html']);
        $alfa = $generator->create_group(['courseid' => $this->course->id, 'name' => 'Alfa']);
        $beta = $generator->create_group(['courseid' => $this->course->id, 'name' => 'Beta']);
        $teacher = (int)$generator->create_and_enrol($this->course, 'teacher')->id;
        $generator->create_group_member(['groupid' => $alfa->id, 'userid' => $teacher]);
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'teacher']);
        assign_capability('moodle/site:accessallgroups', CAP_PROHIBIT, $roleid, \context_course::instance($this->course->id)->id);

        $args = ['cmid' => (int)$wiki->cmid, 'title' => 'Start', 'content' => '<p>Grupa Alfa</p>'];
        [$preview, $result] = $this->write($teacher, 'mcp4ccs_wiki_save_page', $args);
        $this->assertSame('Alfa', $preview['subwiki']['group']);
        $subwikiid = $DB->get_field('wiki_pages', 'subwikiid', ['id' => $result['pageid']]);
        $subwiki = $DB->get_record('wiki_subwikis', ['id' => $subwikiid]);
        $this->assertSame([(int)$alfa->id, 0], [(int)$subwiki->groupid, (int)$subwiki->userid]);

        $this->assert_call_fails(
            'permission_denied',
            $teacher,
            'mcp4ccs_wiki_save_page',
            $args + ['groupid' => (int)$beta->id],
            'write'
        );
        $this->assertSame(0, $DB->count_records('wiki_subwikis', ['groupid' => $beta->id]));
    }

    public function test_wiki_save_page_individual_other_person(): void {
        global $DB;
        $wiki = $this->create_wiki(['mode' => 'individual']);
        $student = (int)$this->getDataGenerator()->create_and_enrol($this->course, 'student')->id;
        $args = ['cmid' => $wiki['cmid'], 'title' => 'Moje', 'content' => '<p>Notatka</p>'];
        $this->assert_call_fails(
            'permission_denied',
            $this->teacher,
            'mcp4ccs_wiki_save_page',
            $args + ['userid' => $student],
            'write'
        );
        $this->assertSame(1, $DB->count_records('wiki_subwikis'));

        [$preview] = $this->write($this->teacher, 'mcp4ccs_wiki_save_page', $args + ['userid' => $this->teacher]);
        $this->assertSame('self', $preview['subwiki']['owner']);
    }

    public function test_tools_need_trainer_status_in_the_course(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $other = $generator->create_course(['shortname' => 'SBX-STUDENT']);
        $generator->enrol_user($this->teacher, $other->id, 'student');
        $data = $generator->create_module('data', ['course' => $other->id]);
        $generator->get_plugin_generator('mod_data')->create_field((object)['name' => 'Firma', 'type' => 'text'], $data);
        $wiki = $generator->create_module('wiki', ['course' => $other->id, 'defaultformat' => 'html']);

        $calls = [
            'mcp4ccs_data_create' => ['shortname' => 'SBX-STUDENT', 'section' => 0, 'name' => 'X',
                'fields' => [['name' => 'Firma', 'type' => 'text']]],
            'mcp4ccs_data_add_entry' => ['cmid' => (int)$data->cmid, 'values' => ['Firma' => 'X']],
            'mcp4ccs_wiki_create' => ['shortname' => 'SBX-STUDENT', 'section' => 0, 'name' => 'X', 'firstpagetitle' => 'X'],
            'mcp4ccs_wiki_save_page' => ['cmid' => (int)$wiki->cmid, 'title' => 'X', 'content' => 'X'],
        ];
        foreach ($calls as $tool => $args) {
            $this->assert_call_fails('permission_denied', $this->teacher, $tool, $args, 'write');
        }
        $this->assertSame(0, $DB->count_records('data_records'));
        $this->assertSame(0, $DB->count_records('wiki_pages'));
        $this->assertSame(1, $DB->count_records('data'));
    }

    /**
     * Public message of a failed wiki_save_page call.
     *
     * @param string $code Expected code.
     * @param array $args Arguments.
     * @return string
     */
    private function message(string $code, array $args): string {
        try {
            $this->call($this->teacher, 'mcp4ccs_wiki_save_page', $args, 'write');
        } catch (api_exception $e) {
            $this->assertSame($code, $e->machinecode);
            return $e->get_public_message();
        }
        $this->fail("Expected $code");
    }
}
