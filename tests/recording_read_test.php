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

use context_module;
use context_user;
use local_mcp4ccs\recording\supervideo_source;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/mcp_testcase.php');

/**
 * Tool mcp4ccs_recording_read with the mod_supervideo adapter.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers    \local_mcp4ccs\mcp\tool\recording_read
 * @covers    \local_mcp4ccs\recording\supervideo_source
 */
final class recording_read_test extends mcp_testcase {
    /** @var \stdClass */
    private $course;
    /** @var int */
    private $student;

    protected function setUp(): void {
        parent::setUp();
        if (!supervideo_source::available()) {
            $this->markTestSkipped('mod_supervideo with the caption API is not installed');
        }
        $this->course = $this->getDataGenerator()->create_course();
        $this->student = (int)$this->getDataGenerator()->create_and_enrol($this->course, 'student')->id;
    }

    /**
     * Draft area with a VTT file for the current user.
     *
     * @param string $content VTT.
     * @return int Draft item id.
     */
    private function draft(string $content): int {
        global $USER;
        $id = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_string([
            'contextid' => context_user::instance($USER->id)->id, 'component' => 'user', 'filearea' => 'draft',
            'itemid' => $id, 'filepath' => '/', 'filename' => 'transcript.vtt',
        ], $content);
        return $id;
    }

    /**
     * Supervideo activity with tracks saved through supervideo's caption manager.
     *
     * @param array $tracks Each: source (file|url), label, language, default, content or url.
     * @param int $enabled transcriptenabled.
     * @param string $markers Marker definition.
     * @return \stdClass Activity with cmid.
     */
    private function activity(array $tracks, int $enabled = 1, string $markers = ''): \stdClass {
        $this->setAdminUser();
        $activity = $this->getDataGenerator()->create_module('supervideo', ['course' => $this->course->id,
            'name' => 'Spotkanie z klientem', 'intro' => '<p>Nagranie sesji</p>', 'markers' => $markers]);
        $activity->coursemodule = $activity->cmid;
        $activity->origem = 'link';
        $activity->captionform = 1;
        $activity->captioncount = count($tracks);
        foreach ($tracks as $i => $t) {
            $activity->captionid[$i] = 0;
            $activity->captionsource[$i] = $t['source'];
            $activity->captionlabel[$i] = $t['label'];
            $activity->captionlanguage[$i] = $t['language'];
            $activity->captionkind[$i] = 'subtitles';
            $activity->captiondraft[$i] = $t['source'] === 'file' ? $this->draft($t['content']) : 0;
            $activity->captionurl[$i] = $t['url'] ?? '';
            $activity->captiondefault[$i] = empty($t['default']) ? 0 : 1;
            $activity->captionorder[$i] = $i + 1;
        }
        $activity->transcriptenabled = $enabled;
        $activity->transcriptdownload = 0;
        \mod_supervideo\caption\manager::save($activity);
        return $activity;
    }

    /**
     * Read as the student.
     *
     * @param int $cmid Activity.
     * @param array $args Extra arguments.
     * @return array
     */
    private function read(int $cmid, array $args = []): array {
        return $this->call($this->student, 'mcp4ccs_recording_read', ['cmid' => $cmid] + $args);
    }

    public function test_file_track_transcript_with_markers(): void {
        $activity = $this->activity([
            ['source' => 'file', 'label' => 'Polski', 'language' => 'pl', 'default' => 1,
                'content' => file_get_contents(__DIR__ . '/fixtures/turboscribe_sample.vtt')],
        ], 1, "0 | Wstęp\n1:35 | Rewangelizacja");

        $r = $this->read((int)$activity->cmid);
        $this->assertSame('ok', $r['status']);
        $this->assertSame('Spotkanie z klientem', $r['name']);
        $this->assertSame('Nagranie sesji', $r['intro']);
        $this->assertSame(['[00:00] Wstęp', '[01:35] Rewangelizacja'], $r['markers']);
        $this->assertCount(1, $r['tracks']);
        $this->assertSame($r['tracks'][0]['id'], $r['track']);
        $this->assertStringStartsWith('[00:00] Witam, panowie', $r['text']);
        $this->assertStringEndsWith('[03:22] Dzięki!', $r['text']);
        $this->assertNull($r['next_offset']);

        $page = $this->read((int)$activity->cmid, ['limit' => 1000]);
        $this->assertSame(1000, $page['next_offset']);
        $this->assertSame($r['total'], $page['total']);
    }

    public function test_track_selection_and_external_track(): void {
        $activity = $this->activity([
            ['source' => 'url', 'label' => 'English', 'language' => 'en', 'url' => 'https://cdn.example.com/en.vtt'],
            ['source' => 'file', 'label' => 'Polski', 'language' => 'pl', 'default' => 1,
                'content' => "WEBVTT\n\n00:05.000 --> 00:07.000\nDzień dobry\n"],
        ]);
        $default = $this->read((int)$activity->cmid);
        $this->assertSame('ok', $default['status']);
        $this->assertSame('[00:05] Dzień dobry', $default['text']);
        $this->assertCount(2, $default['tracks']);

        $english = array_values(array_filter($default['tracks'], fn($t) => $t['language'] === 'en'))[0];
        $external = $this->read((int)$activity->cmid, ['track' => $english['id']]);
        $this->assertSame('external_track', $external['status']);
        $this->assertSame('', $external['text']);
        $this->assertSame($english['id'], $external['track']);

        $this->assert_call_fails(
            'invalid_params',
            $this->student,
            'mcp4ccs_recording_read',
            ['cmid' => (int)$activity->cmid, 'track' => 999999]
        );
    }

    public function test_transcript_disabled_by_teacher(): void {
        $activity = $this->activity([
            ['source' => 'file', 'label' => 'Polski', 'language' => 'pl', 'default' => 1,
                'content' => "WEBVTT\n\n00:05.000 --> 00:07.000\nTajne\n"],
        ], 0, '0:10 | Start');
        $r = $this->read((int)$activity->cmid);
        $this->assertSame('transcript_disabled', $r['status']);
        $this->assertSame('', $r['text']);
        $this->assertSame([], $r['tracks']);
        $this->assertSame(['[00:10] Start'], $r['markers']);
        $this->assertSame('Spotkanie z klientem', $r['name']);
    }

    public function test_activity_without_tracks(): void {
        $activity = $this->activity([]);
        $r = $this->read((int)$activity->cmid);
        $this->assertSame('no_transcript', $r['status']);
        $this->assertSame('Nagranie sesji', $r['intro']);
    }

    public function test_vimeo_source_returns_no_transcript(): void {
        global $DB;
        // Tracks saved while the activity used a link; supervideo serves none for Vimeo (until the planned PR).
        $activity = $this->activity([
            ['source' => 'file', 'label' => 'Polski', 'language' => 'pl', 'default' => 1,
                'content' => "WEBVTT\n\n00:05.000 --> 00:07.000\nDzień dobry\n"],
        ]);
        $DB->set_field('supervideo', 'origem', 'vimeo', ['id' => $activity->id]);
        $DB->set_field('supervideo', 'videourl', 'https://vimeo.com/123456', ['id' => $activity->id]);

        $r = $this->read((int)$activity->cmid);
        $this->assertSame('no_transcript', $r['status']);
        $this->assertSame('', $r['text']);
        $this->assertSame([], $r['tracks']);
    }

    public function test_access_is_checked(): void {
        global $DB;
        $activity = $this->activity([]);
        $other = (int)$this->getDataGenerator()->create_user()->id;
        $this->assert_call_fails('permission_denied', $other, 'mcp4ccs_recording_read', ['cmid' => (int)$activity->cmid]);

        $roleid = $DB->get_field('role', 'id', ['shortname' => 'student']);
        assign_capability('local/mcp4ccs:readcontent', CAP_PROHIBIT, $roleid, context_module::instance($activity->cmid)->id);
        $this->assert_call_fails('permission_denied', $this->student, 'mcp4ccs_recording_read', ['cmid' => (int)$activity->cmid]);
        unassign_capability('local/mcp4ccs:readcontent', $roleid, context_module::instance($activity->cmid)->id);

        set_coursemodule_visible($activity->cmid, 0);
        $this->assert_call_fails('permission_denied', $this->student, 'mcp4ccs_recording_read', ['cmid' => (int)$activity->cmid]);
    }

    public function test_activity_of_other_type_has_no_transcript(): void {
        $this->setAdminUser();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id, 'name' => 'Strona']);
        $r = $this->read((int)$page->cmid);
        $this->assertSame('no_transcript', $r['status']);
        $this->assertSame('Strona', $r['name']);
    }
}
