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
 * Admin settings for local_mcp4ccs.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig) {
    $settings = new admin_settingpage('local_mcp4ccs', new lang_string('pluginname', 'local_mcp4ccs'));
    $ADMIN->add('localplugins', $settings);

    $settings->add(new admin_setting_configexecutable(
        'local_mcp4ccs/pdftotextpath',
        new lang_string('pdftotextpath', 'local_mcp4ccs'),
        new lang_string('pdftotextpath_desc', 'local_mcp4ccs'),
        '/usr/bin/pdftotext'
    ));

    $settings->add(new admin_setting_configtext(
        'local_mcp4ccs/maxfilesize',
        new lang_string('maxfilesize', 'local_mcp4ccs'),
        new lang_string('maxfilesize_desc', 'local_mcp4ccs'),
        50,
        PARAM_INT
    ));

    $settings->add(new admin_setting_configtext(
        'local_mcp4ccs/extracttimeout',
        new lang_string('extracttimeout', 'local_mcp4ccs'),
        new lang_string('extracttimeout_desc', 'local_mcp4ccs'),
        30,
        PARAM_INT
    ));

    $settings->add(new admin_setting_configtextarea(
        'local_mcp4ccs/hiddentools_extra',
        new lang_string('hiddentools_extra', 'local_mcp4ccs'),
        new lang_string(
            'hiddentools_extra_desc',
            'local_mcp4ccs',
            implode(', ', \local_mcp4ccs\local\hidden_tools::DEFAULTS)
        ),
        '',
        PARAM_RAW_TRIMMED,
        60,
        8
    ));

    $settings->add(new admin_setting_configtextarea(
        'local_mcp4ccs/hiddentools_shown',
        new lang_string('hiddentools_shown', 'local_mcp4ccs'),
        new lang_string('hiddentools_shown_desc', 'local_mcp4ccs'),
        '',
        PARAM_RAW_TRIMMED,
        60,
        8
    ));
}
