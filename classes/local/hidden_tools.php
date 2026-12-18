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
     * Always hidden unless listed in hiddentools_shown: tools that the default teacher, editing teacher and course
     * creator roles can never use, because Moodle requires a permission those roles do not have where the tool
     * checks it. Also create_course and bulk_create_courses, which leave the author without access to the new
     * course: mcp4ccs_course_create replaces them.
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
     * The default list of 0.4.0, which sites saved as the setting hiddentools. Used only to migrate that setting.
     *
     * @var string[]
     */
    public const DEFAULTS_040 = [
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
     * Names of the hidden tools: (defaults ∪ hiddentools_extra) − hiddentools_shown. The defaults always apply,
     * so a new default reaches every site with the plugin update.
     *
     * @return string[]
     */
    public static function names(): array {
        $names = array_unique(array_merge(self::DEFAULTS, self::setting('hiddentools_extra')));
        return array_values(array_diff($names, self::setting('hiddentools_shown')));
    }

    /**
     * Tool names of a setting.
     *
     * @param string $name Setting.
     * @return string[]
     */
    public static function setting(string $name): array {
        return self::parse((string)get_config('local_mcp4ccs', $name));
    }

    /**
     * Split a list of tool names on white space and commas.
     *
     * @param string $value List.
     * @return string[]
     */
    public static function parse(string $value): array {
        return array_values(array_unique(preg_split('/[\s,]+/', $value, -1, PREG_SPLIT_NO_EMPTY)));
    }

    /**
     * Replace the saved setting hiddentools (0.4.0, 0.5.0) by hiddentools_extra and hiddentools_shown.
     *
     * Compared with the 0.4.0 defaults: names the administrator added become extra, default names the administrator
     * removed become shown. Names added to the defaults later (create_course, bulk_create_courses) stay hidden.
     * Does nothing when the old setting is gone, so a second run changes nothing.
     *
     * @return void
     */
    public static function migrate(): void {
        $saved = get_config('local_mcp4ccs', 'hiddentools');
        if ($saved === false) {
            return;
        }
        $saved = self::parse((string)$saved);
        $extra = array_diff($saved, self::DEFAULTS_040, self::DEFAULTS);
        $shown = array_diff(self::DEFAULTS_040, $saved);
        set_config('hiddentools_extra', self::join(array_merge(self::setting('hiddentools_extra'), $extra)), 'local_mcp4ccs');
        set_config('hiddentools_shown', self::join(array_merge(self::setting('hiddentools_shown'), $shown)), 'local_mcp4ccs');
        unset_config('hiddentools', 'local_mcp4ccs');
    }

    /**
     * One name per line, sorted, without duplicates.
     *
     * @param string[] $names Names.
     * @return string
     */
    private static function join(array $names): string {
        $names = array_unique($names);
        sort($names);
        return implode("\n", $names);
    }
}
