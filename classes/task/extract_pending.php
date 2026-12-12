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
 * Scheduled task extracting text from new course files.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\task;

use local_mcp4ccs\extract\manager;
use local_mcp4ccs\local\file_source;

/**
 * Fills the extraction cache for files in the areas exposed by mcp4ccs_file_list, newest first.
 */
class extract_pending extends \core\task\scheduled_task {
    /** @var int Files processed per run. */
    public const BATCH = 100;
    /** @var int Seconds after which a run stops taking new files. */
    public const TIME_BUDGET = 300;

    /**
     * Task name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('taskextractpending', 'local_mcp4ccs');
    }

    /**
     * Extract a batch of files that have no cache row yet.
     *
     * @return void
     */
    public function execute(): void {
        global $DB;
        $areas = [];
        $params = ['max' => manager::max_bytes()];
        $i = 0;
        foreach (file_source::AREAS as $modname => $fileareas) {
            foreach ($fileareas as $area) {
                $areas[] = "(f.component = :c$i AND f.filearea = :a$i)";
                $params["c$i"] = 'mod_' . $modname;
                $params["a$i"] = $area;
                $i++;
            }
        }
        $sql = "SELECT MAX(f.id) AS id, f.contenthash
                  FROM {files} f
             LEFT JOIN {" . manager::TABLE . "} e ON e.contenthash = f.contenthash
                 WHERE e.id IS NULL AND f.filename <> '.' AND f.filesize > 0 AND f.filesize <= :max
                   AND (" . implode(' OR ', $areas) . ")
              GROUP BY f.contenthash
              ORDER BY MAX(f.id) DESC";
        $pending = $DB->get_records_sql($sql, $params, 0, self::BATCH);

        $fs = get_file_storage();
        $manager = new manager();
        $started = time();
        $done = 0;
        foreach ($pending as $row) {
            if (time() - $started > self::TIME_BUDGET) {
                break;
            }
            $file = $fs->get_file_by_id((int)$row->id);
            if ($file) {
                $manager->get($file);
                $done++;
            }
        }
        mtrace("local_mcp4ccs: extracted $done of " . count($pending) . ' pending files.');
    }
}
