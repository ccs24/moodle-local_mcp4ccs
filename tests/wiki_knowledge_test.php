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
 * A wiki as a knowledge base: table of contents with summaries, search, reading several pages in Markdown and saving
 * pages written in Markdown.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers    \local_mcp4ccs\mcp\tool\wiki_list
 * @covers    \local_mcp4ccs\mcp\tool\wiki_search
 * @covers    \local_mcp4ccs\mcp\tool\wiki_read
 * @covers    \local_mcp4ccs\mcp\tool\wiki_save_page
 * @covers    \local_mcp4ccs\local\wiki_pages
 * @covers    \local_mcp4ccs\local\wiki_write
 */
final class wiki_knowledge_test extends mcp_testcase {
    /** @var \stdClass */
    private $course;

    /** @var int Editing teacher. */
    private $teacher;

    /** @var \stdClass Wiki activity. */
    private $wiki;

    /** @var array<string, \stdClass> Pages by title. */
    private $pages = [];

    protected function setUp(): void {
        parent::setUp();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->teacher = (int)$gen->create_and_enrol($this->course, 'editingteacher')->id;
        $this->setAdminUser();
        $this->wiki = $gen->create_module('wiki', ['course' => $this->course->id, 'name' => 'Metodyka CCS',
            'wikimode' => 'collaborative', 'firstpagetitle' => 'Proces CCS']);
        $wikigen = $gen->get_plugin_generator('mod_wiki');
        $this->pages['Proces CCS'] = $wikigen->create_first_page($this->wiki, ['content' =>
            '<h3>Proces CCS</h3><p>Proces CCS prowadzi rozmowę od <strong>problemu</strong> do decyzji. Zaczyna się od '
            . '[[Sponsor|sponsora]] i [[Lista celów]].</p><p>Sponsor, sponsor i jeszcze raz sponsor.</p>'
            . '<p>Zobacz też [[Strona w przygotowaniu]].</p>']);
        $this->pages['Sponsor'] = $wikigen->create_page($this->wiki, ['title' => 'Sponsor', 'content' =>
            '<p>' . str_repeat('Sponsor ma budżet i władzę decyzji. ', 12) . '</p><ul><li>Rola<ul><li>Budżet</li></ul>'
            . '</li></ul><table><tr><th>Kto</th><th>Co</th></tr><tr><td>Sponsor</td><td>Decyduje</td></tr></table>'
            . '<p>Wraca do [[Proces CCS]].</p>']);
        $this->pages['Lista celów'] = $wikigen->create_page($this->wiki, ['title' => 'Lista celów', 'content' =>
            '<p>Cele biznesowe klienta, łącznik między problemem a rozwiązaniem.</p>']);
        $this->pages['Wizja rozwiązania'] = $wikigen->create_page($this->wiki, ['title' => 'Wizja rozwiązania',
            'content' => '<p>Wizja powstaje z klientem. Procesu nie skracamy.</p>']);
    }

    /**
     * Pages of the list by title.
     *
     * @param array $list Result of mcp4ccs_wiki_list.
     * @return array<string, array>
     */
    private static function by_title(array $list): array {
        return array_column(array_merge(...array_column($list['subwikis'], 'pages')), null, 'title');
    }

    public function test_list_has_summaries_links_and_pages(): void {
        $list = $this->call($this->teacher, 'mcp4ccs_wiki_list', ['cmid' => (int)$this->wiki->cmid]);
        $this->assertSame(4, $list['total_pages']);
        $this->assertNull($list['next_offset']);
        $pages = self::by_title($list);
        $proces = $pages['Proces CCS'];
        $this->assertSame('Proces CCS prowadzi rozmowę od problemu do decyzji. Zaczyna się od [[Sponsor|sponsora]] i '
            . '[[Lista celów]].', $proces['summary']);
        $this->assertFalse($proces['summary_truncated']);
        $this->assertSame(['Sponsor', 'Lista celów'], $proces['links']);
        $this->assertSame(['Strona w przygotowaniu'], $proces['missing_links']);
        $this->assertTrue($proces['firstpage']);
        $read = $this->call($this->teacher, 'mcp4ccs_wiki_read', ['cmid' => (int)$this->wiki->cmid,
            'pageid' => (int)$this->pages['Proces CCS']->id]);
        $this->assertSame(\core_text::strlen($read['text']), $proces['length']);
        $this->assertSame((int)$this->pages['Proces CCS']->timemodified, $proces['timemodified']);

        $sponsor = $pages['Sponsor'];
        $this->assertTrue($sponsor['summary_truncated']);
        $this->assertLessThanOrEqual(300, \core_text::strlen($sponsor['summary']));
        $this->assertStringEndsWith('…', $sponsor['summary']);
        $this->assertSame(['Proces CCS'], $sponsor['links']);
        $this->assertSame([], $pages['Wizja rozwiązania']['links']);

        $first = $this->call($this->teacher, 'mcp4ccs_wiki_list', ['cmid' => (int)$this->wiki->cmid, 'limit' => 3]);
        $this->assertSame(['Lista celów', 'Proces CCS', 'Sponsor'], array_keys(self::by_title($first)));
        $this->assertSame(3, $first['next_offset']);
        $this->assertSame(4, $first['subwikis'][0]['page_count']);
        $rest = $this->call($this->teacher, 'mcp4ccs_wiki_list', ['cmid' => (int)$this->wiki->cmid, 'offset' => 3]);
        $this->assertSame(['Wizja rozwiązania'], array_keys(self::by_title($rest)));
        $this->assertNull($rest['next_offset']);
    }

    public function test_search(): void {
        $cmid = (int)$this->wiki->cmid;
        $found = $this->call($this->teacher, 'mcp4ccs_wiki_search', ['cmid' => $cmid, 'query' => 'SPONSOR']);
        $this->assertSame('Sponsor', $found['results'][0]['title']);
        $this->assertTrue($found['results'][0]['title_hit']);
        $this->assertSame('Proces CCS', $found['results'][1]['title']);
        $this->assertFalse($found['results'][1]['title_hit']);
        $this->assertGreaterThan(3, $found['results'][1]['hits']);
        $this->assertSame(4, $found['pages_searched']);

        // Without Polish letters, and a word that starts a longer one.
        $lacznik = $this->call($this->teacher, 'mcp4ccs_wiki_search', ['cmid' => $cmid, 'query' => 'lacznik']);
        $this->assertSame(['Lista celów'], array_column($lacznik['results'], 'title'));
        $this->assertStringContainsString('łącznik między problemem', $lacznik['results'][0]['fragment']);
        $proces = $this->call($this->teacher, 'mcp4ccs_wiki_search', ['cmid' => $cmid, 'query' => 'proces']);
        $this->assertContains('Wizja rozwiązania', array_column($proces['results'], 'title'));
        $this->assertSame('Proces CCS', $proces['results'][0]['title']);

        // All words first; any word when no page has all.
        $both = $this->call($this->teacher, 'mcp4ccs_wiki_search', ['cmid' => $cmid, 'query' => 'cele, rozwiązaniem']);
        $this->assertSame(['all', ['Lista celów']], [$both['match'], array_column($both['results'], 'title')]);
        $any = $this->call($this->teacher, 'mcp4ccs_wiki_search', ['cmid' => $cmid, 'query' => 'łącznik wizja']);
        $this->assertSame('any', $any['match']);
        $this->assertCount(2, $any['results']);

        // Fragment around the hit, limit.
        $long = $this->call($this->teacher, 'mcp4ccs_wiki_search', ['cmid' => $cmid, 'query' => 'decyduje', 'limit' => 1]);
        $this->assertCount(1, $long['results']);
        $this->assertStringStartsWith('…', $long['results'][0]['fragment']);
        $this->assertStringContainsString('Decyduje', $long['results'][0]['fragment']);
        $this->assertLessThanOrEqual(202, \core_text::strlen($long['results'][0]['fragment']));
        $few = $this->call($this->teacher, 'mcp4ccs_wiki_search', ['cmid' => $cmid, 'query' => 'sponsor', 'limit' => 1]);
        $this->assertSame([1, 2], [count($few['results']), $few['total_matches']]);
        $this->assert_call_fails('invalid_params', $this->teacher, 'mcp4ccs_wiki_search', ['cmid' => $cmid, 'query' => '!?']);
    }

    public function test_search_refuses_learner_and_other_course_alike(): void {
        $gen = $this->getDataGenerator();
        $learner = (int)$gen->create_and_enrol($this->course, 'student')->id;
        $other = (int)$gen->create_and_enrol($gen->create_course(), 'editingteacher')->id;
        $failures = [];
        foreach ([$learner, $other] as $userid) {
            try {
                $this->call($userid, 'mcp4ccs_wiki_search', ['cmid' => (int)$this->wiki->cmid, 'query' => 'sponsor']);
                $this->fail('Expected permission_denied');
            } catch (api_exception $e) {
                $failures[] = [$e->machinecode, $e->httpstatus, $e->get_public_message(), $e->details];
            }
        }
        $this->assertSame('permission_denied', $failures[0][0]);
        $this->assertSame($failures[0], $failures[1]);
    }

    public function test_read_several_pages_in_markdown(): void {
        $cmid = (int)$this->wiki->cmid;
        $read = $this->call($this->teacher, 'mcp4ccs_wiki_read', ['cmid' => $cmid,
            'pages' => ['sponsor', (int)$this->pages['Lista celów']->id, 'Nie ma takiej']]);
        $this->assertSame('markdown', $read['format']);
        [$sponsor, $cele, $missing] = $read['pages'];
        $this->assertSame(['sponsor', 'Sponsor'], [$sponsor['ref'], $sponsor['title']]);
        $this->assertStringContainsString("- Rola\n  - Budżet", $sponsor['text']);
        $this->assertStringContainsString("| Kto | Co |\n| --- | --- |\n| Sponsor | Decyduje |", $sponsor['text']);
        $this->assertStringContainsString('Wraca do [[Proces CCS]].', $sponsor['text']);
        $this->assertStringNotContainsString('<', $sponsor['text'] . $cele['text']);
        $this->assertFalse($sponsor['truncated']);
        $this->assertSame(1, $sponsor['version']);
        $this->assertArrayNotHasKey('html', $sponsor);
        $this->assertSame('Lista celów', $cele['title']);
        $this->assertSame(['ref' => 'Nie ma takiej', 'error' => 'not_found'], array_slice($missing, 0, 2));
        $this->assertSame([], $read['not_returned']);

        $this->assert_call_fails('invalid_params', $this->teacher, 'mcp4ccs_wiki_read', ['cmid' => $cmid]);
        $this->assert_call_fails('invalid_params', $this->teacher, 'mcp4ccs_wiki_read', ['cmid' => $cmid,
            'pageid' => (int)$this->pages['Sponsor']->id, 'pages' => ['Sponsor']]);
    }

    public function test_read_limit_and_html_format(): void {
        $this->setAdminUser();
        $big = $this->getDataGenerator()->get_plugin_generator('mod_wiki')->create_page(
            $this->wiki,
            ['title' => 'Długa', 'content' => '<p>' . str_repeat('abcdefghij', 3500) . '</p>']
        );
        $cmid = (int)$this->wiki->cmid;

        $alone = $this->call($this->teacher, 'mcp4ccs_wiki_read', ['cmid' => $cmid, 'pages' => ['Długa']]);
        $this->assertTrue($alone['pages'][0]['truncated']);
        $this->assertSame(30000, \core_text::strlen($alone['pages'][0]['text']));
        $this->assertSame(30000, $alone['pages'][0]['next_offset']);
        $this->assertSame(35000, $alone['pages'][0]['total']);

        $after = $this->call($this->teacher, 'mcp4ccs_wiki_read', ['cmid' => $cmid, 'pages' => ['Sponsor', 'Długa']]);
        $this->assertSame(['Sponsor'], array_column($after['pages'], 'title'));
        $this->assertSame(['Długa'], $after['not_returned']);
        $this->assertNotNull($after['note']);

        $rest = $this->call($this->teacher, 'mcp4ccs_wiki_read', ['cmid' => $cmid, 'pageid' => (int)$big->id,
            'offset' => 30000]);
        $this->assertSame([5000, null], [\core_text::strlen($rest['text']), $rest['next_offset']]);

        $html = $this->call($this->teacher, 'mcp4ccs_wiki_read', ['cmid' => $cmid,
            'pageid' => (int)$this->pages['Sponsor']->id, 'format' => 'html']);
        $this->assertSame(['html', 'html'], [$html['format'], $html['source_format']]);
        $this->assertStringContainsString('<table>', $html['html']);
        $this->assertStringNotContainsString('| --- |', $html['text']);
        $this->assertStringContainsString('Sponsor ma budżet', $html['text']);
    }

    public function test_save_page_from_markdown(): void {
        global $DB;
        $cmid = (int)$this->wiki->cmid;
        $markdown = "# Champion\n\nChampion wspiera [[Sponsor]] i ma **wpływ**.\n\n- pierwszy\n- drugi";
        [$preview, $result] = $this->write(
            $this->teacher,
            'mcp4ccs_wiki_save_page',
            ['cmid' => $cmid, 'title' => 'Champion', 'content' => $markdown, 'content_format' => 'markdown']
        );
        $this->assertSame('markdown', $preview['content_format']);
        $this->assertSame('create_page', $preview['action']);
        $this->assertStringContainsString('[[Sponsor]] i ma **wpływ**', $preview['new_content_start']);
        $this->assertStringNotContainsString('<', $preview['new_content_start']);

        $version = wiki_get_current_version($result['pageid']);
        $this->assertSame('html', $version->contentformat);
        $this->assertStringContainsString('<strong>wpływ</strong>', $version->content);
        $this->assertStringContainsString('<li>drugi</li>', $version->content);
        $this->assertStringContainsString('[[Sponsor]]', $version->content);

        // The link works as one typed in the editor: a link to the page, recorded in the wiki links.
        $sponsorid = (int)$this->pages['Sponsor']->id;
        $page = wiki_get_page($result['pageid']);
        $this->assertStringContainsString("/mod/wiki/view.php?pageid=$sponsorid", $page->cachedcontent);
        $this->assertTrue($DB->record_exists('wiki_links', ['frompageid' => $result['pageid'], 'topageid' => $sponsorid]));

        // Version check as for HTML.
        $edit = ['cmid' => $cmid, 'title' => 'Champion', 'content' => $markdown . "\n- trzeci",
            'content_format' => 'markdown'];
        $this->assert_call_fails('invalid_params', $this->teacher, 'mcp4ccs_wiki_save_page', $edit, 'write');
        $this->assert_call_fails(
            'page_changed',
            $this->teacher,
            'mcp4ccs_wiki_save_page',
            $edit + ['expected_version' => 0],
            'write'
        );
        [, $saved] = $this->write($this->teacher, 'mcp4ccs_wiki_save_page', $edit + ['expected_version' => 1]);
        $this->assertSame(2, $saved['version']);
        $read = $this->call($this->teacher, 'mcp4ccs_wiki_read', ['cmid' => $cmid, 'pages' => ['Champion']]);
        $this->assertStringContainsString("- drugi\n- trzeci", $read['pages'][0]['text']);
        $this->assertStringContainsString('[[Sponsor]]', $read['pages'][0]['text']);
    }

    public function test_outline_points_to_list_and_search(): void {
        $outline = $this->call($this->teacher, 'mcp4ccs_course_outline', ['courseid' => (int)$this->course->id]);
        $activities = array_merge(...array_column($outline['sections'], 'activities'));
        $wiki = array_column($activities, null, 'name')['Metodyka CCS'];
        $this->assertSame('mcp4ccs_wiki_list', $wiki['read_with']['tool']);
        $this->assertStringContainsString('mcp4ccs_wiki_search', $wiki['read_with']['hint']);
    }
}
