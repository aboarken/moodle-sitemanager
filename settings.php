<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Admin pages and settings of Site Manager (Site administration > Plugins > Local plugins > Site Manager).
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig) {
    $ADMIN->add('localplugins', new admin_category('local_sitemanager', new lang_string('pluginname', 'local_sitemanager')));
    foreach (
        ['dashboard' => 'index.php', 'permissions' => 'permissions.php', 'approvals' => 'approvals.php',
            'logs' => 'logs.php', 'connect' => 'connect.php'] as $page => $script
    ) {
        $ADMIN->add('local_sitemanager', new admin_externalpage(
            'local_sitemanager_' . $page,
            new lang_string('page_' . $page, 'local_sitemanager'),
            new moodle_url('/local/sitemanager/' . $script),
            'moodle/site:config'
        ));
    }

    $settings = new admin_settingpage('local_sitemanager_settings', new lang_string('settings_page', 'local_sitemanager'));
    if ($ADMIN->fulltree) {
        $settings->add(new admin_setting_heading(
            'local_sitemanager/h_confirm',
            new lang_string('settings_confirm', 'local_sitemanager'),
            ''
        ));
        $settings->add(new admin_setting_configselect(
            'local_sitemanager/confirmationmode',
            new lang_string('confirmationmode', 'local_sitemanager'),
            new lang_string('confirmationmode_desc', 'local_sitemanager'),
            'admin',
            [
                'admin' => new lang_string('confirmationmode_admin', 'local_sitemanager'),
                'code' => new lang_string('confirmationmode_code', 'local_sitemanager'),
            ]
        ));
        $settings->add(new admin_setting_configduration(
            'local_sitemanager/approvalttl',
            new lang_string('approvalttl', 'local_sitemanager'),
            new lang_string('approvalttl_desc', 'local_sitemanager'),
            86400,
            HOURSECS
        ));

        $settings->add(new admin_setting_heading(
            'local_sitemanager/h_access',
            new lang_string('settings_access', 'local_sitemanager'),
            ''
        ));
        $settings->add(new admin_setting_configtext(
            'local_sitemanager/ratelimit',
            new lang_string('ratelimit', 'local_sitemanager'),
            new lang_string('ratelimit_desc', 'local_sitemanager'),
            120,
            PARAM_INT
        ));
        $settings->add(new admin_setting_configiplist(
            'local_sitemanager/ipallowlist',
            new lang_string('ipallowlist', 'local_sitemanager'),
            new lang_string('ipallowlist_desc', 'local_sitemanager'),
            ''
        ));
        $settings->add(new admin_setting_configcheckbox(
            'local_sitemanager/allowhttplocalhost',
            new lang_string('allowhttplocalhost', 'local_sitemanager'),
            new lang_string('allowhttplocalhost_desc', 'local_sitemanager'),
            0
        ));
        $settings->add(new admin_setting_configtext(
            'local_sitemanager/maxfilesize',
            new lang_string('maxfilesize', 'local_sitemanager'),
            new lang_string('maxfilesize_desc', 'local_sitemanager'),
            10,
            PARAM_INT
        ));

        $settings->add(new admin_setting_configcheckbox(
            'local_sitemanager/unfilteredhtml',
            new lang_string('unfilteredhtml', 'local_sitemanager'),
            new lang_string('unfilteredhtml_desc', 'local_sitemanager'),
            0
        ));

        $settings->add(new admin_setting_heading(
            'local_sitemanager/h_protect',
            new lang_string('settings_protect', 'local_sitemanager'),
            ''
        ));
        $settings->add(new admin_setting_configtextarea(
            'local_sitemanager/protectedsettings',
            new lang_string('protectedsettings', 'local_sitemanager'),
            new lang_string('protectedsettings_desc', 'local_sitemanager'),
            ''
        ));
        $settings->add(new admin_setting_configtextarea(
            'local_sitemanager/protectedtables',
            new lang_string('protectedtables', 'local_sitemanager'),
            new lang_string('protectedtables_desc', 'local_sitemanager'),
            ''
        ));

        $settings->add(new admin_setting_heading(
            'local_sitemanager/h_logs',
            new lang_string('settings_logs', 'local_sitemanager'),
            ''
        ));
        $settings->add(new admin_setting_configtext(
            'local_sitemanager/logdays',
            new lang_string('logdays', 'local_sitemanager'),
            '',
            90,
            PARAM_INT
        ));
        $settings->add(new admin_setting_configtext(
            'local_sitemanager/backupdays',
            new lang_string('backupdays', 'local_sitemanager'),
            '',
            30,
            PARAM_INT
        ));
        $settings->add(new admin_setting_configcheckbox(
            'local_sitemanager/alerts',
            new lang_string('alerts', 'local_sitemanager'),
            new lang_string('alerts_desc', 'local_sitemanager'),
            0
        ));
    }
    $ADMIN->add('local_sitemanager', $settings);
}
