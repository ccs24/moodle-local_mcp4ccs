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
 * MCP access policy: trainers only.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\mcp;

use cache;
use cache_store;
use context;
use context_system;
use local_mcp\exception\api_exception;
use local_mcp\extension\access_policy_interface;
use local_mcp4ccs\local\content_access;
use local_mcp4ccs\mcp\tool\whoami;
use Throwable;

/**
 * MCP is for trainers: they see and call every tool, everybody else only mcp4ccs_whoami.
 *
 * A trainer is a site admin, a holder of local/mcp4ccs:fullmcp in the system context, or a user with
 * local/mcp4ccs:read in at least one course (also through a category role). What a trainer can do in a
 * given course is decided by the Moodle capabilities local_mcp checks on every call, and by
 * content_access for the tools of this plugin. The policy only ever removes access.
 *
 * Failure handling: an error while checking admin or fullmcp counts as "no"; an error while looking for
 * a course with local/mcp4ccs:read makes the user a non-trainer. Admins and fullmcp holders are therefore
 * never blocked by a failure in the course check, and everybody else fails closed.
 */
class access_policy implements access_policy_interface {
    /**
     * Whether a tool appears in tools/list for the user.
     *
     * @param int $userid User id.
     * @param string $tool Tool name.
     * @param bool $write Whether the tool is a WRITE tool.
     * @return bool
     */
    public function tool_visible(int $userid, string $tool, bool $write): bool {
        return $this->is_trainer($userid) || (!$write && in_array($tool, self::public_tools(), true));
    }

    /**
     * Deny invocation of tools that are hidden from the user.
     *
     * @param int $userid User id.
     * @param string $tool Tool name.
     * @param bool $write Whether the tool is a WRITE tool.
     * @param context $context Resolved tool context.
     * @param array $args Tool arguments.
     * @return void
     * @throws api_exception
     */
    public function authorize_tool(int $userid, string $tool, bool $write, context $context, array $args): void {
        if (!$this->tool_visible($userid, $tool, $write)) {
            throw new api_exception('permission_denied', 403);
        }
    }

    /**
     * Whether the user is a trainer, see the class description. Cached for the request.
     *
     * @param int $userid User id.
     * @return bool
     */
    public function is_trainer(int $userid): bool {
        $cache = self::cache();
        $cached = $cache->get($userid);
        if ($cached !== false) {
            return (bool)$cached['trainer'];
        }
        $trainer = $this->compute_trainer($userid);
        $cache->set($userid, ['trainer' => $trainer]);
        return $trainer;
    }

    /**
     * Forget cached decisions (tests, role changes within one request).
     *
     * @return void
     */
    public static function reset_cache(): void {
        self::cache()->purge();
    }

    /**
     * Names of the tools available to everybody. Taken from this plugin's provider, not matched by prefix,
     * so that another plugin cannot expose a tool by naming it mcp4ccs_*.
     *
     * @return string[]
     */
    public static function public_tools(): array {
        $public = array_filter((new provider())->get_read_tools(), fn($tool) => $tool instanceof whoami);
        return array_values(array_map(fn($tool) => $tool->get_name(), $public));
    }

    /**
     * Whether the user holds local/mcp4ccs:read in at least one course. Throws on failure.
     *
     * @param int $userid User id.
     * @return bool
     */
    protected function can_read_any_course(int $userid): bool {
        return (bool)get_user_capability_course(content_access::COURSE_CAPABILITY, $userid, false, '', '', 1);
    }

    /**
     * Whether the user is a site admin. Throws on failure.
     *
     * @param int $userid User id.
     * @return bool
     */
    protected function is_admin(int $userid): bool {
        return is_siteadmin($userid);
    }

    /**
     * Whether the user holds local/mcp4ccs:fullmcp in the system context. Throws on failure.
     *
     * @param int $userid User id.
     * @return bool
     */
    protected function has_fullmcp(int $userid): bool {
        return has_capability('local/mcp4ccs:fullmcp', context_system::instance(), $userid);
    }

    /**
     * Determine trainer status with the failure rules described on the class.
     *
     * @param int $userid User id.
     * @return bool
     */
    private function compute_trainer(int $userid): bool {
        return $this->safe_check('is_admin', $userid)
            || $this->safe_check('has_fullmcp', $userid)
            || $this->safe_check('can_read_any_course', $userid);
    }

    /**
     * Run a privilege check, treating failures as "not privileged".
     *
     * @param string $method Check method name.
     * @param int $userid User id.
     * @return bool
     */
    private function safe_check(string $method, int $userid): bool {
        try {
            return (bool)$this->$method($userid);
        } catch (Throwable $failure) {
            $this->report($method, $userid, $failure);
            return false;
        }
    }

    /**
     * Log a failed check without the exception message.
     *
     * @param string $check Failed check.
     * @param int $userid User id.
     * @param Throwable $failure Failure.
     * @return void
     */
    private function report(string $check, int $userid, Throwable $failure): void {
        try {
            \local_mcp\diagnostics::event('mcp4ccs_policy_check_failed', [
                'check' => $check, 'userid' => $userid, 'error_class' => get_class($failure),
                'file' => basename($failure->getFile()), 'line' => $failure->getLine(),
            ], 'ERROR');
        } catch (Throwable $ignored) {
            // Logging must never change the policy decision.
            unset($ignored);
        }
    }

    /**
     * Request cache of decisions; purged automatically between PHPUnit tests.
     *
     * @return \core_cache\cache
     */
    private static function cache() {
        return cache::make_from_params(
            cache_store::MODE_REQUEST,
            'local_mcp4ccs',
            'trainer',
            [],
            ['simplekeys' => true, 'simpledata' => false]
        );
    }
}
