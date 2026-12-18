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

use local_mcp4ccs\local\hidden_tools;

/**
 * Migration of the setting hiddentools to hiddentools_extra and hiddentools_shown.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers    \local_mcp4ccs\local\hidden_tools
 */
final class hidden_tools_test extends \advanced_testcase {
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    /**
     * Settings after migration.
     *
     * @return array
     */
    private function settings(): array {
        return [
            get_config('local_mcp4ccs', 'hiddentools'),
            get_config('local_mcp4ccs', 'hiddentools_extra'),
            get_config('local_mcp4ccs', 'hiddentools_shown'),
        ];
    }

    public function test_saved_040_defaults_migrate_to_empty_settings(): void {
        set_config('hiddentools', implode("\n", hidden_tools::DEFAULTS_040), 'local_mcp4ccs');
        hidden_tools::migrate();
        $this->assertSame([false, '', ''], $this->settings());
        $this->assertContains('create_course', hidden_tools::names());
        $this->assertContains('bulk_create_courses', hidden_tools::names());
        $this->assertSame(hidden_tools::DEFAULTS, hidden_tools::names());
    }

    public function test_added_and_removed_names_are_kept(): void {
        $saved = array_diff(hidden_tools::DEFAULTS_040, ['search_users']);
        $saved[] = 'create_section';
        set_config('hiddentools', implode(", ", $saved), 'local_mcp4ccs');
        hidden_tools::migrate();
        $this->assertSame([false, 'create_section', 'search_users'], $this->settings());
        $names = hidden_tools::names();
        $this->assertContains('create_section', $names);
        $this->assertNotContains('search_users', $names);
        $this->assertContains('create_course', $names);

        // A second run changes nothing.
        hidden_tools::migrate();
        $this->assertSame([false, 'create_section', 'search_users'], $this->settings());
    }

    public function test_empty_saved_value_shows_the_040_defaults_only(): void {
        set_config('hiddentools', '', 'local_mcp4ccs');
        hidden_tools::migrate();
        [$old, $extra, $shown] = $this->settings();
        $this->assertSame([false, ''], [$old, $extra]);
        $this->assertSame(hidden_tools::DEFAULTS_040, explode("\n", $shown));
        $this->assertSame(['bulk_create_courses', 'create_course'], hidden_tools::names());
    }

    public function test_nothing_saved_changes_nothing(): void {
        // A new installation has the new settings, empty, and no old one.
        $this->assertSame([false, '', ''], $this->settings());
        hidden_tools::migrate();
        $this->assertSame([false, '', ''], $this->settings());
        $this->assertSame(hidden_tools::DEFAULTS, hidden_tools::names());
    }

    public function test_workflow_sequence_is_not_hidden_by_default(): void {
        $this->resetAfterTest();
        $this->assertNotContains('workflow_sequence', local\hidden_tools::DEFAULTS);
        $this->assertNotContains('workflow_sequence', local\hidden_tools::names());
    }
}
