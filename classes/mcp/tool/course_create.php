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
 * Tool mcp4ccs_course_create.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\mcp\tool;

use context;
use context_course;
use context_coursecat;
use core_text;
use DateTimeImmutable;
use local_mcp\exception\api_exception;
use local_mcp\security\authenticated_identity;
use local_mcp4ccs\local\preview_labels;
use local_mcp4ccs\local\text;
use local_mcp4ccs\local\trainer_access;
use moodle_url;
use stdClass;

/**
 * Creates a course the way course/edit.php does: site course defaults, then the author is enrolled.
 */
final class course_create extends write_tool {
    /** @var string Permission to create courses in the category. */
    private const CAPABILITY = 'moodle/course:create';

    /** @var string Forced course language when the caller gives none and the language pack is installed. */
    public const DEFAULT_LANG = 'pl';

    /** @var string|null Why the default language was not forced, for the preview and the result. */
    private ?string $langnote = null;

    /** @var int Characters of the summary shown in the preview. */
    private const SUMMARY_EXCERPT = 300;

    /** @var string[] Site course defaults (moodlecourse) that the course form applies to a new course. */
    private const SITE_DEFAULTS = ['visible', 'lang', 'newsitems', 'showgrades', 'showreports', 'showactivitydates',
        'maxbytes', 'groupmode', 'groupmodeforce', 'numsections'];

    /**
     * Tool name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'mcp4ccs_course_create';
    }

    /**
     * Tool title.
     *
     * @return string
     */
    public function get_title(): string {
        return 'Course: create';
    }

    /**
     * Tool description for the model.
     *
     * @return string
     */
    public function get_description(): string {
        return 'Use this tool, not create_course, to create a course: it enrols the author as a teacher, so that the '
            . 'author can go on building it. create_course leaves the author without access to the new course. '
            . 'mcp4ccs_whoami lists the categories where the user can create courses. Other settings are taken from '
            . 'the site defaults. The course language is forced to ' . self::DEFAULT_LANG . ' unless lang says otherwise. '
            . 'Returns courseid and the course URL.';
    }

    /**
     * Input schema.
     *
     * @return array
     */
    public function get_input_schema(): array {
        return $this->object_schema([
            'categoryid' => ['type' => 'integer', 'minimum' => 1],
            'fullname' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 1333],
            'shortname' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255,
                'description' => 'Must be unique on the site.'],
            'summary' => ['type' => 'string', 'description' => 'Course description, HTML or plain text.'],
            'format' => ['type' => 'string', 'description' => 'Course format, e.g. topics or weeks. Default: site setting.'],
            'startdate' => ['type' => 'string', 'pattern' => '^[0-9]{4}-[0-9]{2}-[0-9]{2}$',
                'description' => 'YYYY-MM-DD in the time zone of the user. Default: tomorrow, as in Moodle.'],
            'lang' => ['type' => 'string', 'maxLength' => 30,
                'description' => 'Forced language of the course, an installed language pack such as pl or en. Default: '
                    . self::DEFAULT_LANG . ' when installed. Empty string: no forced language.'],
        ], ['categoryid', 'fullname', 'shortname']);
    }

    /**
     * Capability checked by local_mcp in the category context.
     *
     * @return string
     */
    public function get_required_capability(): string {
        return self::CAPABILITY;
    }

    /**
     * Nothing existing is changed.
     *
     * @return bool
     */
    public function is_destructive(): bool {
        return false;
    }

    /**
     * Category context. A missing category and one without permission give the same error.
     *
     * @param array $arguments Arguments.
     * @return context
     * @throws api_exception
     */
    public function resolve_context(array $arguments): context {
        $context = context_coursecat::instance((int)$arguments['categoryid'], IGNORE_MISSING);
        if (!$context || !has_capability(self::CAPABILITY, $context)) {
            throw new api_exception('permission_denied', 403, '', [], 'The category does not exist or you cannot create '
                . 'courses in it. mcp4ccs_whoami lists the categories where you can.');
        }
        return $context;
    }

    /**
     * What will be created and who will be enrolled.
     *
     * @param array $arguments Arguments.
     * @param authenticated_identity $identity Caller.
     * @return array
     */
    protected function describe(array $arguments, authenticated_identity $identity): array {
        global $CFG;
        $data = $this->course_data($arguments);
        $userid = (int)$identity->userid;
        $enrol = $this->should_enrol($userid, context_coursecat::instance($data->category));
        return [
            'action' => 'create_course',
            'category' => preview_labels::category((int)$data->category),
            'fullname' => $data->fullname,
            'shortname' => $data->shortname,
            'summary' => core_text::substr(text::from_html($data->summary), 0, self::SUMMARY_EXCERPT),
            'format' => get_string('pluginname', 'format_' . $data->format),
            'startdate' => userdate($data->startdate, '%Y-%m-%d', 99, false),
            'visible' => (bool)$data->visible,
            'lang' => self::lang_label((string)($data->lang ?? '')),
            'author' => preview_labels::user($userid),
            'author_role' => $enrol ? preview_labels::role((int)$CFG->creatornewroleid) : null,
        ] + ($this->langnote === null ? [] : ['lang_note' => $this->langnote]);
    }

    /**
     * Create the course and enrol the author.
     *
     * @param array $arguments Arguments.
     * @param authenticated_identity $identity Caller.
     * @return array
     */
    public function execute(array $arguments, authenticated_identity $identity): array {
        global $CFG;
        require_once($CFG->dirroot . '/course/lib.php');
        $userid = (int)$identity->userid;
        $course = create_course($this->course_data($arguments));
        $context = context_course::instance($course->id);
        if ($this->should_enrol($userid, $context) && !is_enrolled($context, $userid, 'moodle/role:assign')) {
            enrol_try_internal_enrol($course->id, $userid, $CFG->creatornewroleid);
        }
        trainer_access::reset_cache();

        $roles = [];
        foreach (get_user_roles($context, $userid, false) as $assignment) {
            $roles[$assignment->roleid] = preview_labels::role((int)$assignment->roleid, $context);
        }
        $result = [
            'courseid' => (int)$course->id,
            'url' => (new moodle_url('/course/view.php', ['id' => $course->id]))->out(false),
            'course' => preview_labels::course($course),
            'author_enrolled' => is_enrolled($context, $userid, '', true),
            'author_roles' => array_values($roles),
            'lang' => self::lang_label((string)$course->lang),
        ];
        if ($this->langnote !== null) {
            $result['lang_note'] = $this->langnote;
        }
        if (!(new trainer_access())->in_course((int)$course->id, $userid)) {
            $result['warning'] = 'The course was created, but the author has no access to it through MCP. '
                . 'An administrator must enrol the author as a teacher. Do not create the course again.';
        }
        return $result;
    }

    /**
     * Whether the author gets the creator role, by the rules of course/edit.php.
     *
     * Admins follow the setting enroladminnewcourse. Others are enrolled unless they can already view the course
     * and assign roles in it without an enrolment.
     *
     * @param int $userid Author.
     * @param context $context New course, or its category before the course exists.
     * @return bool
     */
    private function should_enrol(int $userid, context $context): bool {
        global $CFG;
        if (empty($CFG->creatornewroleid)) {
            return false;
        }
        if (is_siteadmin($userid)) {
            return !empty($CFG->enroladminnewcourse);
        }
        return !has_capability('moodle/course:view', $context, $userid)
            || !has_capability('moodle/role:assign', $context, $userid);
    }

    /**
     * Validated data for create_course(), used by the preview and by the write.
     *
     * @param array $arguments Arguments.
     * @return stdClass
     * @throws api_exception
     */
    private function course_data(array $arguments): stdClass {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');
        $config = get_config('moodlecourse');
        $data = (object)array_intersect_key((array)$config, array_flip(self::SITE_DEFAULTS));
        $data->category = (int)$arguments['categoryid'];
        $data->fullname = trim(clean_param($arguments['fullname'], PARAM_TEXT));
        $data->shortname = trim(clean_param($arguments['shortname'], PARAM_TEXT));
        $data->summary = self::summary($arguments['summary'] ?? '');
        $data->summaryformat = FORMAT_HTML;
        $data->format = $arguments['format'] ?? $config->format;
        $data->startdate = self::startdate($arguments['startdate'] ?? null);
        if (!empty($config->courseenddateenabled)) {
            $data->enddate = $data->startdate + (int)$config->courseduration;
        }

        foreach (['fullname', 'shortname'] as $field) {
            if ($data->$field === '') {
                throw self::invalid($field, "The $field is empty after removing unsupported characters.");
            }
        }
        if ($DB->record_exists('course', ['shortname' => $data->shortname])) {
            throw self::invalid('shortname', 'This short name is already used by another course. Choose a different one.');
        }
        $data->lang = $this->lang($arguments, (string)($data->lang ?? ''), context_coursecat::instance($data->category));
        $formats = get_sorted_course_formats(true);
        if (!in_array($data->format, $formats, true)) {
            throw self::invalid('format', 'Unknown course format. Available: ' . implode(', ', $formats) . '.');
        }
        return $data;
    }

    /**
     * Forced language: the given one, or DEFAULT_LANG when installed and allowed; else the site default with a note.
     *
     * @param array $arguments Arguments.
     * @param string $sitedefault Site default (moodlecourse lang).
     * @param context $category Category of the new course.
     * @return string Language code, '' for none.
     * @throws api_exception
     */
    private function lang(array $arguments, string $sitedefault, context $category): string {
        $this->langnote = null;
        $installed = get_string_manager()->get_list_of_translations();
        // As the course form: the creator may force a language if they will hold the permission in the new course.
        $allowed = guess_if_creator_will_have_course_capability('moodle/course:setforcedlanguage', $category);
        if (array_key_exists('lang', $arguments)) {
            $lang = trim((string)$arguments['lang']);
            if ($lang === '') {
                return '';
            }
            if (!isset($installed[$lang])) {
                throw self::invalid('lang', 'This language pack is not installed. Available: '
                    . implode(', ', array_keys($installed)) . '.');
            }
            if (!$allowed) {
                throw new api_exception('permission_denied', 403, '', [], 'You cannot force the language of the '
                    . 'course. Omit lang or give an empty string.');
            }
            return $lang;
        }
        if (!isset($installed[self::DEFAULT_LANG])) {
            $this->langnote = 'The ' . self::DEFAULT_LANG . ' language pack is not installed: the course language is '
                . 'not forced to it.';
            return $sitedefault;
        }
        if (!$allowed) {
            $this->langnote = 'You cannot force the course language: it is not forced to ' . self::DEFAULT_LANG . '.';
            return $sitedefault;
        }
        return self::DEFAULT_LANG;
    }

    /**
     * Language for previews and results.
     *
     * @param string $lang Code, '' for none.
     * @return string
     */
    private static function lang_label(string $lang): string {
        if ($lang === '') {
            return 'not forced';
        }
        $manager = get_string_manager();
        if (!$manager->translation_exists($lang)) {
            return $lang;
        }
        return $manager->get_string('thislanguage', 'langconfig', null, $lang) . " ($lang)";
    }

    /**
     * Summary as clean HTML. Text without tags keeps its line breaks.
     *
     * @param string $summary Summary from the arguments.
     * @return string
     */
    private static function summary(string $summary): string {
        if (!preg_match('~</?[a-z][^>]*>~i', $summary)) {
            return nl2br(s(trim($summary)));
        }
        return clean_text($summary, FORMAT_HTML);
    }

    /**
     * Start date as a timestamp: midnight in the time zone of the user.
     *
     * @param string|null $date Date as YYYY-MM-DD, null for tomorrow.
     * @return int
     * @throws api_exception
     */
    private static function startdate(?string $date): int {
        $timezone = \core_date::get_user_timezone_object();
        if ($date === null) {
            return (new DateTimeImmutable('tomorrow', $timezone))->getTimestamp();
        }
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $timezone);
        if (!$parsed || $parsed->format('Y-m-d') !== $date) {
            throw self::invalid('startdate', 'The start date does not exist in the calendar.');
        }
        return $parsed->getTimestamp();
    }

    /**
     * Error for an invalid argument with a message for the user.
     *
     * @param string $path Argument.
     * @param string $message Message.
     * @return api_exception
     */
    private static function invalid(string $path, string $message): api_exception {
        return new api_exception('invalid_params', 400, $message, ['path' => $path, 'reason' => $message], $message);
    }
}
