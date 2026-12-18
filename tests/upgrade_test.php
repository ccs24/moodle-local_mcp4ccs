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

/**
 * Upgrade steps that do not change tables.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class upgrade_test extends \advanced_testcase {
    /**
     * The allow-list setting is removed, the hidden tools are migrated, other settings stay; repeating is safe.
     *
     * @return void
     */
    public function test_allow_list_setting_is_removed(): void {
        global $CFG;
        require_once($CFG->libdir . '/upgradelib.php');
        require_once(\core_component::get_component_directory('local_mcp4ccs') . '/db/upgrade.php');
        $this->resetAfterTest();
        set_config('allowedtools', 'page_get_content', 'local_mcp4ccs');
        set_config('maxfilesize', 7, 'local_mcp4ccs');
        $this->assertSame('page_get_content', get_config('local_mcp4ccs', 'allowedtools'));
        $saved = array_merge(\local_mcp4ccs\local\hidden_tools::DEFAULTS_040, ['create_section']);
        set_config('hiddentools', implode("\n", $saved), 'local_mcp4ccs');

        for ($run = 1; $run <= 2; $run++) {
            set_config('version', 2026121700, 'local_mcp4ccs');
            $this->assertTrue(xmldb_local_mcp4ccs_upgrade(2026121700));
            // The savepoint locks the site as being upgraded; the real upgrade script unlocks it at the end.
            unset_config('upgraderunning');
            $this->assertFalse(get_config('local_mcp4ccs', 'allowedtools'));
            $this->assertSame('7', get_config('local_mcp4ccs', 'maxfilesize'));
            $this->assertFalse(get_config('local_mcp4ccs', 'hiddentools'));
            $this->assertSame('create_section', get_config('local_mcp4ccs', 'hiddentools_extra'));
            $this->assertSame('', get_config('local_mcp4ccs', 'hiddentools_shown'));
            $this->assertEquals(2026121800, get_config('local_mcp4ccs', 'version'));
        }
    }
}
