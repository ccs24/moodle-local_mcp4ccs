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
 * Course named by id or by short name.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\local;

use context_course;
use local_mcp\exception\api_exception;
use stdClass;

/**
 * Tools take a course as courseid or as shortname, exactly one. Short names are unique in Moodle, so an exact match
 * cannot pick a course with a similar name. A missing course gives the same error as a course without access.
 */
final class course_ref {
    /** @var string Hint for tool descriptions. */
    public const HINT = 'Name the course with courseid or shortname (exactly one). Give shortname exactly as the user '
        . 'wrote it; similar short names are different courses.';

    /**
     * Schema properties.
     *
     * @return array
     */
    public static function properties(): array {
        return [
            'courseid' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Course id. Or give shortname.'],
            'shortname' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255,
                'description' => 'Course short name, exactly as the user wrote it (case does not matter). Or give courseid.'],
        ];
    }

    /**
     * Whether the arguments name a course.
     *
     * @param array $arguments Arguments.
     * @return bool
     */
    public static function given(array $arguments): bool {
        return isset($arguments['courseid']) || isset($arguments['shortname']);
    }

    /**
     * Course id from courseid or shortname.
     *
     * @param array $arguments Arguments.
     * @return int
     * @throws api_exception
     */
    public static function id(array $arguments): int {
        global $DB;
        if (isset($arguments['courseid']) === isset($arguments['shortname'])) {
            throw self::invalid('Give exactly one of courseid or shortname.');
        }
        if (isset($arguments['courseid'])) {
            $id = (int)$arguments['courseid'];
            if ($id === (int)SITEID || !$DB->record_exists('course', ['id' => $id])) {
                throw new api_exception('permission_denied', 403);
            }
            return $id;
        }
        $name = trim((string)$arguments['shortname']);
        $records = $DB->get_records_select(
            'course',
            $DB->sql_equal('shortname', ':shortname', false) . ' AND id <> :siteid',
            ['shortname' => $name, 'siteid' => SITEID],
            'id',
            'id, shortname'
        );
        if (count($records) > 1) {
            $records = array_filter($records, fn($r) => $r->shortname === $name);
        }
        if (count($records) !== 1) {
            throw new api_exception('permission_denied', 403);
        }
        return (int)reset($records)->id;
    }

    /**
     * Course context.
     *
     * @param array $arguments Arguments.
     * @return context_course
     */
    public static function context(array $arguments): context_course {
        return context_course::instance(self::id($arguments));
    }

    /**
     * Course record.
     *
     * @param array $arguments Arguments.
     * @return stdClass
     */
    public static function course(array $arguments): stdClass {
        return get_course(self::id($arguments));
    }

    /**
     * Error for the course arguments.
     *
     * @param string $message Message.
     * @return api_exception
     */
    private static function invalid(string $message): api_exception {
        return new api_exception('invalid_params', 400, $message, ['path' => 'arguments', 'reason' => $message], $message);
    }
}
