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

namespace local_mcp4ccs\local;

use core_text;
use local_mcp\exception\api_exception;
use stdClass;

/**
 * mod_deepengage for the mcp4ccs tools: availability, e-mail templates and timers.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class deepengage {
    /** @var int First mod_deepengage version that holds reminders back while the activity is hidden (0.1.2). */
    public const MIN_VERSION = 2026121800;

    /** @var string[] Statistics modes of the settings form. */
    public const STATS_MODES = ['none', 'anonymous', 'group', 'full'];

    /** @var array<string, int> Seconds per timer unit. */
    public const UNITS = ['hours' => HOURSECS, 'days' => DAYSECS];

    /** @var array<string, int> Timers and their defaults in the settings form, in seconds. */
    public const TIMERS = [
        'start_delay' => 3 * DAYSECS,
        'next_activity_delay' => 7 * DAYSECS,
        'reminder_interval' => DAYSECS,
    ];

    /** @var int Longest timer accepted. */
    public const MAX_TIMER = 365 * DAYSECS;

    /** @var int Characters of the body shown per template. */
    private const BODY_CHARS = 300;

    /**
     * Whether mod_deepengage is installed in version 0.1.2 or later, upgraded and enabled.
     *
     * Older versions send reminders from hidden activities, so the tools stay away from them.
     *
     * @return bool
     */
    public static function available(): bool {
        global $DB;
        return \core_component::get_component_directory('mod_deepengage') !== null
            && (int)get_config('mod_deepengage', 'version') >= self::MIN_VERSION
            && (bool)$DB->get_field('modules', 'visible', ['name' => 'deepengage']);
    }

    /**
     * Language of the course, or the site language when the course does not force one.
     *
     * @param stdClass $course Course.
     * @return string
     */
    public static function course_language(stdClass $course): string {
        global $CFG;
        return (string)($course->lang ?: $CFG->lang);
    }

    /**
     * Whether a template fits the language: no language, the same language or the same base language (pl, pl_wp).
     *
     * @param stdClass $template Template record.
     * @param string $lang Course language.
     * @return bool
     */
    public static function fits(stdClass $template, string $lang): bool {
        $own = trim((string)$template->lang);
        return $own === '' || $own === $lang || strtok($own, '_') === strtok($lang, '_');
    }

    /**
     * Template as returned to the model.
     *
     * @param stdClass $template Template record.
     * @return array
     */
    public static function summary(stdClass $template): array {
        $html = in_array((int)$template->bodyformat, [(int)FORMAT_HTML, (int)FORMAT_MOODLE], true);
        $body = $html ? text::from_html((string)$template->body) : trim((string)$template->body);
        return [
            'id' => (int)$template->id,
            'name' => trim((string)$template->name),
            'subject' => trim((string)$template->subject),
            'lang' => trim((string)$template->lang) ?: null,
            'body_start' => core_text::substr($body, 0, self::BODY_CHARS),
            'body_truncated' => core_text::strlen($body) > self::BODY_CHARS,
        ];
    }

    /**
     * Templates named by id or by exact subject, in the given order.
     *
     * @param array $refs Items with id or subject.
     * @return stdClass[]
     * @throws api_exception Unknown, ambiguous or missing templates.
     */
    public static function templates(array $refs): array {
        global $DB;
        if (!$refs) {
            throw self::invalid('templates', 'Choose at least one e-mail template: without templates DeepEngage sends '
                . 'nothing. List them with mcp4ccs_deepengage_templates.');
        }
        $all = $DB->get_records('deepengage_templates', null, 'sortorder ASC, id ASC');
        $chosen = [];
        foreach (array_values($refs) as $i => $ref) {
            $path = "templates[$i]";
            $hasid = isset($ref['id']);
            $hassubject = isset($ref['subject']) && trim((string)$ref['subject']) !== '';
            if ($hasid === $hassubject) {
                throw self::invalid($path, 'Name each template by id or by subject (exactly one).');
            }
            if ($hasid) {
                $template = $all[(int)$ref['id']] ?? null;
                if (!$template) {
                    throw self::invalid($path, 'There is no e-mail template with id ' . (int)$ref['id'] . '.');
                }
            } else {
                $subject = trim((string)$ref['subject']);
                $matches = array_values(array_filter($all, fn($t) => trim((string)$t->subject) === $subject));
                if (!$matches) {
                    throw self::invalid($path, "There is no e-mail template with the subject \"$subject\".");
                }
                if (count($matches) > 1) {
                    $ids = array_map(fn($t) => (int)$t->id, $matches);
                    $message = "Several e-mail templates have the subject \"$subject\" (ids " . implode(', ', $ids)
                        . '). Name the template by id.';
                    throw new api_exception('invalid_params', 400, $message, ['path' => $path,
                        'reason' => 'ambiguous_subject', 'matching_ids' => $ids], $message);
                }
                $template = $matches[0];
            }
            if (isset($chosen[$template->id])) {
                throw self::invalid($path, "The template {$template->id} is chosen twice.");
            }
            $chosen[$template->id] = $template;
        }
        return array_values($chosen);
    }

    /**
     * Timer in seconds from {value, unit}, or the form default.
     *
     * @param array $arguments Arguments.
     * @param string $timer Timer name, a key of TIMERS.
     * @return int
     * @throws api_exception
     */
    public static function seconds(array $arguments, string $timer): int {
        if (!isset($arguments[$timer])) {
            return self::TIMERS[$timer];
        }
        $value = $arguments[$timer]['value'] ?? null;
        $unit = $arguments[$timer]['unit'] ?? null;
        if (!is_int($value) || $value < 1 || !isset(self::UNITS[$unit])) {
            throw self::invalid($timer, 'Give the time as {value, unit}: a whole number of hours or days, at least 1.');
        }
        $seconds = $value * self::UNITS[$unit];
        if ($seconds > self::MAX_TIMER) {
            throw self::invalid($timer, 'The time can be at most 365 days.');
        }
        return $seconds;
    }

    /**
     * Error for an invalid argument.
     *
     * @param string $path Argument.
     * @param string $message Message for the user.
     * @return api_exception
     */
    private static function invalid(string $path, string $message): api_exception {
        return new api_exception('invalid_params', 400, $message, ['path' => $path, 'reason' => $message], $message);
    }
}
