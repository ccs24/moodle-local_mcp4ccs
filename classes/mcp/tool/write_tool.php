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
 * Base class of the WRITE tools.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\mcp\tool;

use local_mcp\security\authenticated_identity;
use local_mcp\write\tool\base_tool;

/**
 * Common rules of mcp4ccs WRITE tools.
 *
 * Every write needs the user's confirmation and can be tried with dry_run. Each tool must build its own preview
 * from names (see preview_labels) and must run the same checks in describe() and execute(). local_mcp checks the
 * capability and the access policy before both.
 */
abstract class write_tool extends base_tool {
    /**
     * All tools support dry_run.
     *
     * @return bool
     */
    final public function supports_dry_run(): bool {
        return true;
    }

    /**
     * All tools require confirmation.
     *
     * @return bool
     */
    final public function requires_confirmation(): bool {
        return true;
    }

    /**
     * Preview shown before the confirmation. Replaces the default of local_mcp, which only repeats the arguments.
     *
     * @param array $arguments Arguments.
     * @param authenticated_identity $identity Caller.
     * @return array
     */
    final public function preview(array $arguments, authenticated_identity $identity): array {
        return $this->describe($arguments, $identity);
    }

    /**
     * Readable description of the change. Must not write anything.
     *
     * @param array $arguments Arguments.
     * @param authenticated_identity $identity Caller.
     * @return array
     */
    abstract protected function describe(array $arguments, authenticated_identity $identity): array;
}
