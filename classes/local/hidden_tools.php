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
 * Administrative tools hidden from trainers.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\local;

/**
 * Tools removed from trainers without full access, from the setting local_mcp4ccs/hiddentools.
 */
final class hidden_tools {
    /**
     * Default of the setting: tools that the default teacher, editing teacher and course creator roles can never
     * use, because Moodle requires a permission those roles do not have where the tool checks it. Also create_course
     * and bulk_create_courses, which leave the author without access to the new course: mcp4ccs_course_create
     * replaces them.
     *
     * @var string[]
     */
    public const DEFAULTS = [
        'bulk_create_courses',
        'cohort_add_cohort_members',
        'cohort_create_cohort',
        'cohort_delete_cohort',
        'cohort_get_cohort',
        'cohort_get_cohort_courses',
        'cohort_get_cohort_members',
        'cohort_remove_cohort_members',
        'cohort_search_cohorts',
        'cohort_update_cohort',
        'create_category',
        'create_course',
        'create_user',
        'get_password_policy',
        'get_site_config',
        'get_site_status',
        'list_categories',
        'purge_all_caches',
        'purge_css_cache',
        'search_users',
        'set_site_config',
        'suspend_user',
        'update_category',
        'update_user',
    ];

    /**
     * Default value of the setting, one name per line.
     *
     * @return string
     */
    public static function default_setting(): string {
        return implode("\n", self::DEFAULTS);
    }

    /**
     * Names of the hidden tools. The defaults apply until the setting is saved; an empty setting hides nothing.
     *
     * @return string[]
     */
    public static function names(): array {
        $setting = get_config('local_mcp4ccs', 'hiddentools');
        if ($setting === false) {
            return self::DEFAULTS;
        }
        return preg_split('/[\s,]+/', $setting, -1, PREG_SPLIT_NO_EMPTY);
    }
}
