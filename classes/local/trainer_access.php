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
 * Who is a trainer, and in which courses.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\local;

use cache;
use cache_store;
use context_course;
use context_coursecat;
use context_system;
use core_course_category;
use Throwable;

/**
 * The single source of trainer status for the access policy, the content tools and mcp4ccs_whoami.
 *
 * Full access: site admins and holders of local/mcp4ccs:fullmcp in the system context.
 * Trainer in a course: full access, or local/mcp4ccs:read in the course while the user can enter it with an
 * active enrolment or moodle/course:view. A suspended or expired enrolment leaves the role assigned but gives
 * no trainer status, also when the course lets guests in.
 * Trainer anywhere: full access, trainer in at least one course, or moodle/course:create in at least one category,
 * so that a trainer without courses can create the first one. It gives no access to any existing course.
 *
 * Failure handling: an error in any check counts as "no". Each check runs separately, so a failure in the
 * course checks never blocks users with full access and everybody else fails closed.
 *
 * Results are cached for the request.
 */
class trainer_access {
    /** @var string Capability that makes a user a trainer, checked in the course context. */
    public const COURSE_CAPABILITY = 'local/mcp4ccs:read';

    /**
     * Whether the user has full access, independent of courses.
     *
     * @param int $userid User id.
     * @return bool
     */
    public function has_full_access(int $userid): bool {
        return $this->cached("full_$userid", fn() => $this->safe_check('is_admin', $userid)
            || $this->safe_check('has_fullmcp', $userid));
    }

    /**
     * Whether the user is a trainer in this course.
     *
     * @param int $courseid Course id.
     * @param int $userid User id.
     * @return bool
     */
    public function in_course(int $courseid, int $userid): bool {
        return $this->has_full_access($userid)
            || $this->cached("course_{$userid}_$courseid", fn() => $this->safe_check('trains_course', $userid, $courseid));
    }

    /**
     * Whether the user is a trainer in at least one course or can create courses.
     *
     * @param int $userid User id.
     * @return bool
     */
    public function anywhere(int $userid): bool {
        return $this->has_full_access($userid)
            || $this->cached("any_$userid", fn() => $this->safe_check('trains_any_course', $userid)
                || $this->safe_check('creates_courses', $userid));
    }

    /**
     * Categories where the user can create courses, in the order of the category tree.
     *
     * Like core_course_category::make_categories_list('moodle/course:create'), but for the given user: that method
     * only supports the current user, and the access policy is asked about a user id.
     *
     * @param int $userid User id.
     * @param int $limit Most categories returned, 0 for all.
     * @return int[] Category ids.
     */
    public function course_creation_categories(int $userid, int $limit = 0): array {
        global $DB;
        $found = [];
        foreach ($DB->get_records('course_categories', [], 'sortorder, id', 'id, visible') as $category) {
            if (
                has_capability('moodle/course:create', context_coursecat::instance($category->id), $userid)
                    && core_course_category::can_view_category($category, $userid)
            ) {
                $found[] = (int)$category->id;
                if (count($found) === $limit) {
                    break;
                }
            }
        }
        return $found;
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
     * Course rule without full access, see the class description. Throws on failure.
     *
     * can_access_course() alone also accepts guest access, so active enrolment is checked separately.
     *
     * @param int $userid User id.
     * @param int $courseid Course id.
     * @return bool
     */
    protected function trains_course(int $userid, int $courseid): bool {
        $context = context_course::instance($courseid);
        return has_capability(self::COURSE_CAPABILITY, $context, $userid)
            && (is_enrolled($context, $userid, '', true) || is_viewing($context, $userid))
            && can_access_course(get_course($courseid), $userid, '', true);
    }

    /**
     * Whether the course rule holds in any course. Throws on failure.
     *
     * @param int $userid User id.
     * @return bool
     */
    protected function trains_any_course(int $userid): bool {
        foreach (get_user_capability_course(self::COURSE_CAPABILITY, $userid, false) ?: [] as $course) {
            if ((int)$course->id !== (int)SITEID && $this->in_course((int)$course->id, $userid)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether the user can create courses in any category. Throws on failure.
     *
     * @param int $userid User id.
     * @return bool
     */
    protected function creates_courses(int $userid): bool {
        return (bool)$this->course_creation_categories($userid, 1);
    }

    /**
     * Run a check, treating failures as "no".
     *
     * @param string $method Check method name.
     * @param int ...$args Arguments, the user id first.
     * @return bool
     */
    private function safe_check(string $method, int ...$args): bool {
        try {
            return (bool)$this->$method(...$args);
        } catch (Throwable $failure) {
            $this->report($method, $args[0], $failure);
            return false;
        }
    }

    /**
     * Cached value of a decision.
     *
     * @param string $key Cache key.
     * @param callable $compute Computes the decision.
     * @return bool
     */
    private function cached(string $key, callable $compute): bool {
        $cache = self::cache();
        $cached = $cache->get($key);
        if ($cached === false) {
            $cached = ['value' => $compute()];
            $cache->set($key, $cached);
        }
        return $cached['value'];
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
            'trainer_access',
            [],
            ['simplekeys' => true, 'simpledata' => false]
        );
    }
}
