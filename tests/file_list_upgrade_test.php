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

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/mcp_testcase.php');

/**
 * File listing on a fresh install and on a site upgraded from the first version, which had no tables.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers    \local_mcp4ccs\mcp\tool\file_list
 */
final class file_list_upgrade_test extends mcp_testcase {
    /**
     * Course with a File (PDF), a Folder (PDF and DOCX) and an Assignment with an additional file.
     *
     * @return array{0: int, 1: int, 2: array<string, int>} Student id, course id, course module ids.
     */
    private function course_with_files(): array {
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $student = (int)$gen->create_and_enrol($course, 'student')->id;
        $this->setAdminUser();
        $cmids = [];
        $areas = ['resource' => ['content', ['sample.pdf']], 'folder' => ['content', ['sample.pdf', 'sample.docx']],
            'assign' => ['introattachment', ['sample.pdf']]];
        foreach ($areas as $modname => [$area, $names]) {
            $options = $modname === 'assign' ? ['alwaysshowdescription' => 1] : [];
            $cmids[$modname] = (int)$gen->create_module($modname, ['course' => $course->id] + $options)->cmid;
            $contextid = context_module::instance($cmids[$modname])->id;
            get_file_storage()->delete_area_files($contextid, 'mod_' . $modname, $area);
            foreach ($names as $name) {
                get_file_storage()->create_file_from_pathname([
                    'contextid' => $contextid, 'component' => 'mod_' . $modname, 'filearea' => $area,
                    'itemid' => 0, 'filepath' => '/', 'filename' => $name,
                ], __DIR__ . '/fixtures/' . $name);
            }
        }
        return [$student, (int)$course->id, $cmids];
    }

    /**
     * List files of the course and of each activity.
     *
     * @return void
     */
    private function assert_files_listed(): void {
        [$student, $courseid, $cmids] = $this->course_with_files();
        $count = fn(array $args) => $this->call($student, 'mcp4ccs_file_list', $args)['total'];
        $this->assertSame(1, $count(['cmid' => $cmids['resource']]));
        $this->assertSame(2, $count(['cmid' => $cmids['folder']]));
        $this->assertSame(1, $count(['cmid' => $cmids['assign']]));
        $this->assertSame(4, $count(['courseid' => $courseid]));
    }

    /**
     * Control: on a fresh install the table comes from install.xml.
     *
     * @return void
     */
    public function test_fresh_install(): void {
        $this->assert_files_listed();
    }

    /**
     * Versions that may lack the table.
     *
     * @return array<string, array{0: int}>
     */
    public static function old_versions(): array {
        return [
            'first version, before install.xml' => [2026121200],
            'last version without the upgrade step' => [2026121202],
        ];
    }

    /**
     * An upgraded site gets the table from db/upgrade.php, identical to install.xml; repeating the step is safe.
     *
     * @dataProvider old_versions
     * @param int $oldversion Installed version.
     * @return void
     */
    public function test_upgrade_creates_table(int $oldversion): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/upgradelib.php');
        $plugindir = \core_component::get_component_directory('local_mcp4ccs');
        require_once($plugindir . '/db/upgrade.php');
        // Table changes commit implicitly, so the rollback reset cannot be used.
        $this->preventResetByRollback();
        $dbman = $DB->get_manager();
        $dbman->drop_table(new \xmldb_table('local_mcp4ccs_extract'));
        try {
            // The second run finds the table already there, as on a site installed from install.xml.
            for ($run = 1; $run <= 2; $run++) {
                set_config('version', $oldversion, 'local_mcp4ccs');
                $this->assertTrue(xmldb_local_mcp4ccs_upgrade($oldversion));
                // The savepoint locks the site as being upgraded; the real upgrade script unlocks it at the end.
                unset_config('upgraderunning');
                $this->assertTrue($dbman->table_exists('local_mcp4ccs_extract'));
                $this->assertGreaterThan($oldversion, (int)get_config('local_mcp4ccs', 'version'));
            }

            $xmlfile = new \xmldb_file($plugindir . '/db/install.xml');
            $this->assertTrue($xmlfile->loadXMLStructure());
            $this->assertSame([], $dbman->check_database_schema($xmlfile->getStructure(), ['extratables' => false]));
            $indexes = array_values($DB->get_indexes('local_mcp4ccs_extract'));
            $this->assertCount(1, $indexes);
            $this->assertTrue((bool)$indexes[0]['unique']);
            $this->assertSame(['contenthash'], $indexes[0]['columns']);

            $this->assert_files_listed();
        } finally {
            if (!$dbman->table_exists('local_mcp4ccs_extract')) {
                $dbman->install_one_table_from_xmldb_file($plugindir . '/db/install.xml', 'local_mcp4ccs_extract');
            }
        }
    }
}
