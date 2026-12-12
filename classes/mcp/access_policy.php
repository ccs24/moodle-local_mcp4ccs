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
 * MCP access policy for course participants.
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
use Throwable;

/**
 * Restricts participants to read-only tools: this plugin's tools and an allow-list of local_mcp tools.
 *
 * A user is restricted unless they are a site admin, hold local/mcp4ccs:fullmcp in the system
 * context, or can update at least one course. The policy only ever removes access.
 *
 * Failure handling: an error while checking admin or fullmcp counts as "no"; an error while
 * checking course:update makes the user restricted. Admins and fullmcp holders are therefore
 * never blocked by a failure in the course check, and everybody else fails closed.
 */
class access_policy implements access_policy_interface {
    /** @var string[] Default local_mcp tools available to restricted users. */
    public const DEFAULT_ALLOWED_TOOLS = [
        'page_get_content',
        'book_list_chapters',
        'book_get_chapter',
        'forum_list_discussions',
        'forum_get_posts',
        'get_user_courses',
        'get_assignments',
        'get_assignment',
    ];


    /**
     * Whether a tool appears in tools/list for the user.
     *
     * @param int $userid User id.
     * @param string $tool Tool name.
     * @param bool $write Whether the tool is a WRITE tool.
     * @return bool
     */
    public function tool_visible(int $userid, string $tool, bool $write): bool {
        if (!$this->is_restricted($userid)) {
            return true;
        }
        if ($write) {
            return false;
        }
        return in_array($tool, self::own_tools(), true) || in_array($tool, self::allowed_tools(), true);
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
     * Whether the participant policy applies to the user. Cached for the request.
     *
     * @param int $userid User id.
     * @return bool
     */
    public function is_restricted(int $userid): bool {
        $cache = self::cache();
        $cached = $cache->get($userid);
        if ($cached !== false) {
            return (bool)$cached['restricted'];
        }
        $restricted = $this->compute_restricted($userid);
        $cache->set($userid, ['restricted' => $restricted]);
        return $restricted;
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
     * Names of the read tools of this plugin. Matched by provider, not by prefix, so that another
     * plugin cannot make a tool visible to participants by naming it mcp4ccs_*.
     *
     * @return string[]
     */
    public static function own_tools(): array {
        return array_map(fn($tool) => $tool->get_name(), (new provider())->get_read_tools());
    }

    /**
     * Allow-listed local_mcp tool names from the settings, or the defaults.
     *
     * @return string[]
     */
    public static function allowed_tools(): array {
        $config = get_config('local_mcp4ccs', 'allowedtools');
        if ($config === false || $config === null) {
            return self::DEFAULT_ALLOWED_TOOLS;
        }
        $names = preg_split('/[\s,]+/', (string)$config, -1, PREG_SPLIT_NO_EMPTY);
        return array_values(array_unique($names));
    }

    /**
     * Whether the user can update at least one course. Throws on failure.
     *
     * @param int $userid User id.
     * @return bool
     */
    protected function can_update_any_course(int $userid): bool {
        return (bool)get_user_capability_course('moodle/course:update', $userid, false, '', '', 1);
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
     * Determine restriction with the failure rules described on the class.
     *
     * @param int $userid User id.
     * @return bool
     */
    private function compute_restricted(int $userid): bool {
        if ($this->safe_check('is_admin', $userid) || $this->safe_check('has_fullmcp', $userid)) {
            return false;
        }
        try {
            return !$this->can_update_any_course($userid);
        } catch (Throwable $failure) {
            $this->report('can_update_any_course', $userid, $failure);
            return true;
        }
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
            'restricteduser',
            [],
            ['simplekeys' => true, 'simpledata' => false]
        );
    }
}
