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
 * Shared access checks for course content tools.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\local;

use cm_info;
use context_course;
use context_system;
use local_mcp\exception\api_exception;
use stdClass;

/**
 * Per-activity checks applied on top of the capability local_mcp verifies in the resolved context.
 */
final class content_access {
    /** @var string Capability that lets an activity be read by MCP tools. */
    public const READ_CAPABILITY = 'local/mcp4ccs:readcontent';

    /** @var string Capability that lets a trainer read the course through MCP, checked in the course context. */
    public const COURSE_CAPABILITY = 'local/mcp4ccs:read';

    /**
     * Whether the user is a trainer in this course: local/mcp4ccs:read there, or fullmcp in the system context.
     *
     * Being a trainer in another course is not enough.
     *
     * @param int $courseid Course id.
     * @param int $userid User id.
     * @return bool
     */
    public static function is_course_trainer(int $courseid, int $userid): bool {
        return has_capability(self::COURSE_CAPABILITY, context_course::instance($courseid), $userid)
            || has_capability('local/mcp4ccs:fullmcp', context_system::instance(), $userid);
    }

    /**
     * Whether the user may read the activity content through MCP.
     *
     * Requires: trainer access to the course, activity available to the user, readcontent and the module view
     * capability in the activity context.
     *
     * @param cm_info $cm Activity, from get_fast_modinfo() for this user.
     * @param int $userid User id.
     * @return bool
     */
    public static function can_read(cm_info $cm, int $userid): bool {
        if (!$cm->uservisible || $cm->deletioninprogress) {
            return false;
        }
        if (
            !self::is_course_trainer((int)$cm->course, $userid)
                || !has_capability(self::READ_CAPABILITY, $cm->context, $userid)
        ) {
            return false;
        }
        $viewcap = 'mod/' . $cm->modname . ':view';
        return !get_capability_info($viewcap) || has_capability($viewcap, $cm->context, $userid);
    }

    /**
     * Load an activity for the user and require read access.
     *
     * @param int $cmid Course module id.
     * @param int $userid User id.
     * @return cm_info
     * @throws api_exception
     */
    public static function require_cm(int $cmid, int $userid): cm_info {
        [$course] = get_course_and_cm_from_cmid($cmid);
        self::require_course($course, $userid);
        $cm = get_fast_modinfo($course, $userid)->get_cm($cmid);
        if (!self::can_read($cm, $userid)) {
            throw new api_exception('permission_denied', 403);
        }
        return $cm;
    }

    /**
     * Require that the user is a trainer in the course and can enter it (enrolled, or viewing with a capability).
     *
     * @param stdClass $course Course record.
     * @param int $userid User id.
     * @return void
     * @throws api_exception
     */
    public static function require_course(stdClass $course, int $userid): void {
        if (!self::is_course_trainer((int)$course->id, $userid) || !can_access_course($course, $userid, '', true)) {
            throw new api_exception('permission_denied', 403);
        }
    }

    /**
     * Public URL of an activity, or of its course when the module has no view page (e.g. label).
     *
     * @param cm_info $cm Activity.
     * @return string
     */
    public static function url(cm_info $cm): string {
        $url = $cm->url ?? new \moodle_url('/course/view.php', ['id' => $cm->course], 'module-' . $cm->id);
        return $url->out(false);
    }

    /**
     * Activity name formatted for display.
     *
     * @param cm_info $cm Activity.
     * @return string
     */
    public static function name(cm_info $cm): string {
        return format_string($cm->name, true, ['context' => $cm->context]);
    }

    /**
     * Slice text by characters for paginated responses.
     *
     * @param string $text Full text.
     * @param int $offset Start offset in characters.
     * @param int $limit Maximum characters.
     * @return array{text: string, offset: int, total: int, next_offset: int|null}
     */
    public static function paginate_text(string $text, int $offset, int $limit): array {
        $total = \core_text::strlen($text);
        $offset = max(0, min($offset, $total));
        $chunk = \core_text::substr($text, $offset, $limit);
        $next = $offset + \core_text::strlen($chunk);
        return ['text' => $chunk, 'offset' => $offset, 'total' => $total, 'next_offset' => $next < $total ? $next : null];
    }
}
