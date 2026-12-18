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

/**
 * Tool mcp4ccs_supervideo_create.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\mcp\tool;

use completion_info;
use context;
use local_mcp4ccs\local\course_ref;
use local_mcp\security\authenticated_identity;
use stdClass;

/**
 * Adds a Super Video activity with a Vimeo or YouTube address. The address is not fetched by this tool.
 */
final class supervideo_create extends activity_create_tool {
    /**
     * Whether mod_supervideo is installed.
     *
     * @return bool
     */
    public static function available(): bool {
        return \core_component::get_component_directory('mod_supervideo') !== null
            && class_exists(\mod_supervideo\util\source_url_parser::class);
    }

    /**
     * Tool name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'mcp4ccs_supervideo_create';
    }

    /**
     * Tool title.
     *
     * @return string
     */
    public function get_title(): string {
        return 'Course: add video (Super Video)';
    }

    /**
     * Tool description for the model.
     *
     * @return string
     */
    public function get_description(): string {
        return 'Use to add a recording from Vimeo (also private links with a hash) or YouTube to a course section as a '
            . 'Super Video activity. completion_percent (1-100) makes the activity complete when the participant has '
            . 'watched that share of the video; course completion tracking must be on. ' . course_ref::HINT;
    }

    /**
     * Video properties.
     *
     * @return array
     */
    protected function module_properties(): array {
        return [
            'videourl' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 1000,
                'description' => 'Vimeo or YouTube address.'],
            'completion_percent' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
        ];
    }

    /**
     * Required video properties.
     *
     * @return string[]
     */
    protected function module_required(): array {
        return ['videourl'];
    }

    /**
     * Module name.
     *
     * @return string
     */
    protected function module(): string {
        return 'supervideo';
    }

    /**
     * Recognise the source and check completion.
     *
     * @param array $arguments Arguments.
     * @param stdClass $course Course.
     * @param context $context Course context.
     * @return array
     */
    protected function check(array $arguments, stdClass $course, context $context): array {
        global $CFG;
        require_once($CFG->libdir . '/completionlib.php');
        [$source, $id, $private] = self::source($arguments['videourl']);
        $percent = $arguments['completion_percent'] ?? null;
        if ($percent !== null && !(new completion_info($course))->is_enabled()) {
            throw self::invalid('completion_percent', 'Completion tracking is off in this course. Turn it on with '
                . 'set_course_completion_config, or omit completion_percent.');
        }
        return [
            'source' => $source,
            'video_id' => $id,
            'private_link' => $private,
            'completion' => $percent === null ? 'course default' : "watched $percent%",
        ];
    }

    /**
     * Super Video fields with the defaults of its form.
     *
     * @param stdClass $info Module data.
     * @param array $arguments Arguments.
     * @param authenticated_identity $identity Caller.
     * @return void
     */
    protected function configure(stdClass $info, array $arguments, authenticated_identity $identity): void {
        global $CFG;
        require_once($CFG->libdir . '/completionlib.php');
        [$source] = self::source($arguments['videourl']);
        $config = get_config('supervideo');
        $info->origem = $source;
        $info->videourl = trim($arguments['videourl']);
        $info->playersize = '16x9';
        $info->showcontrols = isset($config->showcontrols) && $config->showcontrols <= 1 ? (int)$config->showcontrols : null;
        $info->autoplay = isset($config->autoplay) && $config->autoplay <= 1 ? (int)$config->autoplay : null;
        $info->ottflix_ia = '';
        $info->markers = '';
        $info->grade_approval = 0;
        $info->completionpercent = 0;
        if (isset($arguments['completion_percent'])) {
            $info->completion = COMPLETION_TRACKING_AUTOMATIC;
            $info->completionview = 0;
            $info->completionpercent = (int)$arguments['completion_percent'];
        }
    }

    /**
     * Source, video id and whether the Vimeo link carries a private hash. Only the text of the address is read.
     *
     * @param string $url Address.
     * @return array{0: string, 1: string, 2: bool}
     * @throws \local_mcp\exception\api_exception
     */
    public static function source(string $url): array {
        $url = trim($url);
        $parser = \mod_supervideo\util\source_url_parser::class;
        if (preg_match('~^https?://~i', $url)) {
            $vimeo = $parser::vimeo($url);
            if ($vimeo !== null) {
                return ['vimeo', (string)$vimeo['id'], $vimeo['hash'] !== ''];
            }
            $youtube = $parser::youtube_id($url);
            if ($youtube !== '') {
                return ['youtube', $youtube, false];
            }
        }
        throw self::invalid('videourl', 'The address is not a Vimeo or YouTube video, e.g. https://vimeo.com/123456789 '
            . 'or https://www.youtube.com/watch?v=xxxxxxxxxxx.');
    }
}
