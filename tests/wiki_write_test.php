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

/**
 * Tool mcp4ccs_wiki_create.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers    \local_mcp4ccs\mcp\tool\wiki_create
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
        $this->assertSame([['pageid' => $result['pageid'], 'title' => 'Zasady', 'firstpage' => true]], $pages);
        $read = $this->call($this->teacher, 'mcp4ccs_wiki_read', ['cmid' => $result['cmid'], 'pageid' => $result['pageid'],
            'include_html' => true]);
        $this->assertStringContainsString('Pracujemy z triggerami.', $read['text']);
        $this->assertSame([1, 'html', '<p>Pracujemy z triggerami.</p>'], [$read['version'], $read['format'], $read['html']]);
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
}
