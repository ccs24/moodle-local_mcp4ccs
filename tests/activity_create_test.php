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

use local_mcp4ccs\mcp\tool\supervideo_create;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/mcp_testcase.php');

/**
 * Tools mcp4ccs_folder_create and mcp4ccs_supervideo_create.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers    \local_mcp4ccs\mcp\tool\activity_create_tool
 * @covers    \local_mcp4ccs\mcp\tool\folder_create
 * @covers    \local_mcp4ccs\mcp\tool\supervideo_create
 */
final class activity_create_test extends mcp_testcase {
    /** @var \stdClass */
    private $course;

    /** @var int Editing teacher. */
    private $teacher;

    protected function setUp(): void {
        parent::setUp();
        $this->course = $this->getDataGenerator()->create_course(['shortname' => 'SBX-A', 'numsections' => 2]);
        $this->teacher = (int)$this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher')->id;
    }

    /**
     * Folder arguments.
     *
     * @param array $extra Extra arguments.
     * @return array
     */
    private function folder_args(array $extra = []): array {
        return $extra + ['shortname' => 'SBX-A', 'section' => 1, 'name' => 'Materiały', 'intro' => 'Pliki do zajęć',
            'files' => [
                ['filename' => 'notatka.txt', 'file_base64' => base64_encode('Notatka')],
                ['filename' => 'lista.txt', 'file_base64' => 'data:text/plain;base64,' . base64_encode('Lista 1-2-3')],
            ]];
    }

    public function test_folder_create(): void {
        global $DB;
        $pending = $this->call($this->teacher, 'mcp4ccs_folder_create', $this->folder_args(), 'write');
        $preview = $pending['preview'];
        $this->assertSame('SBX-A', $preview['course']['shortname']);
        $this->assertSame(1, $preview['section']['number']);
        $this->assertSame(['notatka.txt', 'lista.txt'], array_column($preview['files'], 'filename'));
        $this->assertSame([7, 11], array_column($preview['files'], 'bytes'));
        $this->assertSame('page', $preview['display']);
        $this->assertSame(0, $DB->count_records('folder'));

        [, $result] = $this->write($this->teacher, 'mcp4ccs_folder_create', $this->folder_args());
        $cm = get_fast_modinfo($this->course->id)->get_cm($result['cmid']);
        $this->assertSame(['folder', 'Materiały', 1, true], [$cm->modname, $cm->name, (int)$cm->sectionnum, $cm->visible == 1]);
        $files = get_file_storage()->get_area_files($cm->context->id, 'mod_folder', 'content', 0, 'filename', false);
        $this->assertSame(
            ['lista.txt' => 'Lista 1-2-3', 'notatka.txt' => 'Notatka'],
            array_combine(
                array_map(fn($f) => $f->get_filename(), array_values($files)),
                array_map(fn($f) => $f->get_content(), array_values($files))
            )
        );
        $this->assertStringContainsString('/mod/folder/view.php?id=', $result['url']);
    }

    public function test_folder_refusals(): void {
        global $DB;
        $args = $this->folder_args();
        $args['files'][1]['filename'] = 'Notatka.txt';
        $this->assert_call_fails('invalid_params', $this->teacher, 'mcp4ccs_folder_create', $args, 'write');
        $this->assert_call_fails(
            'invalid_params',
            $this->teacher,
            'mcp4ccs_folder_create',
            $this->folder_args(['section' => 9]),
            'write'
        );

        $DB->set_field('course', 'maxbytes', 10, ['id' => $this->course->id]);
        $this->assert_call_fails('invalid_params', $this->teacher, 'mcp4ccs_folder_create', $this->folder_args(), 'write');

        $teacher = (int)$this->getDataGenerator()->create_and_enrol($this->course, 'teacher')->id;
        $this->assert_call_fails('permission_denied', $teacher, 'mcp4ccs_folder_create', $this->folder_args(), 'write');
        $other = $this->getDataGenerator()->create_course(['shortname' => 'SBX-B']);
        $this->getDataGenerator()->enrol_user($this->teacher, $other->id, 'student');
        $this->assert_call_fails(
            'permission_denied',
            $this->teacher,
            'mcp4ccs_folder_create',
            $this->folder_args(['shortname' => 'SBX-B']),
            'write'
        );
        $this->assertSame(0, $DB->count_records('folder'));
    }

    public function test_folder_description_limits_file_size(): void {
        $description = (new \local_mcp4ccs\mcp\tool\folder_create())->get_description();
        $this->assertStringContainsString('up to a few MB', $description);
        $this->assertStringContainsString('in Moodle in the browser', $description);
    }

    /**
     * Video addresses.
     *
     * @return array
     */
    public static function video_urls(): array {
        return [
            'vimeo' => ['https://vimeo.com/76979871', 'vimeo', '76979871', false],
            'vimeo hash path' => ['https://vimeo.com/76979871/abc123def4', 'vimeo', '76979871', true],
            'vimeo hash query' => ['https://player.vimeo.com/video/76979871?h=abc123def4', 'vimeo', '76979871', true],
            'youtube' => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'youtube', 'dQw4w9WgXcQ', false],
            'youtube short' => ['https://youtu.be/dQw4w9WgXcQ', 'youtube', 'dQw4w9WgXcQ', false],
        ];
    }

    /**
     * Sources are recognised from the text of the address.
     *
     * @dataProvider video_urls
     * @param string $url Address.
     * @param string $source Source.
     * @param string $id Video id.
     * @param bool $private Private hash.
     */
    public function test_supervideo_sources(string $url, string $source, string $id, bool $private): void {
        if (!supervideo_create::available()) {
            $this->markTestSkipped('mod_supervideo is not installed.');
        }
        $this->assertSame([$source, $id, $private], supervideo_create::source($url));
    }

    public function test_supervideo_create(): void {
        global $DB;
        if (!supervideo_create::available()) {
            $this->markTestSkipped('mod_supervideo is not installed.');
        }
        $args = ['courseid' => (int)$this->course->id, 'section' => 1, 'name' => 'Nagranie',
            'videourl' => 'https://vimeo.com/76979871/abc123def4'];
        $pending = $this->call($this->teacher, 'mcp4ccs_supervideo_create', $args, 'write');
        $this->assertSame(['vimeo', '76979871', true], [$pending['preview']['source'], $pending['preview']['video_id'],
            $pending['preview']['private_link']]);
        [, $result] = $this->write($this->teacher, 'mcp4ccs_supervideo_create', $args);
        $cm = get_fast_modinfo($this->course->id)->get_cm($result['cmid']);
        $this->assertTrue($cm->uservisible);
        $record = $DB->get_record('supervideo', ['id' => $cm->instance]);
        $this->assertSame(['vimeo', 'https://vimeo.com/76979871/abc123def4'], [$record->origem, $record->videourl]);

        // YouTube: Super Video itself asks YouTube for the player size; the test answers instead.
        \curl::mock_response(json_encode(['width' => 640, 'height' => 360]));
        [, $result] = $this->write(
            $this->teacher,
            'mcp4ccs_supervideo_create',
            ['videourl' => 'https://youtu.be/dQw4w9WgXcQ'] + $args
        );
        $record = $DB->get_record('supervideo', ['id' => get_fast_modinfo($this->course->id)->get_cm($result['cmid'])->instance]);
        $this->assertSame(['youtube', '640x360'], [$record->origem, $record->playersize]);
    }

    public function test_supervideo_refusals(): void {
        if (!supervideo_create::available()) {
            $this->markTestSkipped('mod_supervideo is not installed.');
        }
        $args = ['courseid' => (int)$this->course->id, 'section' => 1, 'name' => 'Nagranie'];
        foreach (['https://example.com/video.mp4', 'vimeo.com/76979871', 'https://vimeo.com/channels/staff'] as $url) {
            $this->assert_call_fails(
                'invalid_params',
                $this->teacher,
                'mcp4ccs_supervideo_create',
                $args + ['videourl' => $url],
                'write'
            );
        }
        $this->assert_call_fails(
            'invalid_params',
            $this->teacher,
            'mcp4ccs_supervideo_create',
            $args + ['videourl' => 'https://vimeo.com/76979871', 'completion_percent' => 80],
            'write'
        );
    }

    public function test_supervideo_completion_percent(): void {
        global $DB;
        if (!supervideo_create::available()) {
            $this->markTestSkipped('mod_supervideo is not installed.');
        }
        $DB->set_field('course', 'enablecompletion', 1, ['id' => $this->course->id]);
        [$preview, $result] = $this->write($this->teacher, 'mcp4ccs_supervideo_create', ['courseid' => (int)$this->course->id,
            'section' => 0, 'name' => 'Nagranie', 'videourl' => 'https://vimeo.com/76979871', 'completion_percent' => 80]);
        $this->assertSame('watched 80%', $preview['completion']);
        $cm = get_fast_modinfo($this->course->id)->get_cm($result['cmid']);
        $this->assertSame(COMPLETION_TRACKING_AUTOMATIC, (int)$cm->completion);
        $this->assertSame(80, (int)$DB->get_field('supervideo', 'completionpercent', ['id' => $cm->instance]));
    }
}
