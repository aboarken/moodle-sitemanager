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

namespace local_sitemanager\local;

/**
 * What no permission allows: protected tables, settings, roles, users and plugins.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class protected_list {
    /** @var string[] Tables never reached through the Database permission (logins, keys, sessions, Site Manager). */
    public const TABLES = ['config', 'config_plugins', 'config_log', 'user', 'user_private_key', 'user_password_history',
        'user_password_resets', 'user_preferences', 'external_tokens', 'external_services', 'external_services_users',
        'external_services_functions', 'sessions', 'oauth2_issuer', 'oauth2_endpoint', 'oauth2_system_account',
        'oauth2_access_token', 'oauth2_refresh_token', 'oauth2_user_field_mapping', 'auth_oauth2_linked_login',
        'auth_lti_linked_login', 'role', 'role_capabilities', 'role_assignments', 'role_allow_assign',
        'role_allow_override', 'role_allow_switch', 'role_allow_view', 'role_context_levels', 'capabilities',
        'registration_hubs', 'messageinbound_handlers', 'messageinbound_messagelist', 'lti_access_tokens', 'lti_types_config',
        'enrol_lti_lti2_consumer', 'enrol_lti_app_registration', 'tool_mfa', 'tool_mfa_secrets', 'tool_mfa_auth',
        'h5p_libraries_cachedassets', 'payment_accounts', 'payment_gateways', 'webdav_locks', 'upgrade_log', 'cache_flags',
        'filter_active', 'task_scheduled', 'task_adhoc', 'search_simpledb_index', 'files_reference', 'repository_instance_config'];

    /** @var string Prefixes of protected tables. */
    public const TABLE_PREFIXES = ['local_sitemanager_', 'oauth2_', 'tool_mfa', 'auth_'];

    /** @var string[] Columns whose values are never shown. */
    public const COLUMN_PATTERN = '/(password|secret|token|privatekey|private_key|salt|sesskey|apikey|api_key|^key$|credential)/i';

    /** @var string[] Core settings that no permission may read or change. */
    public const SETTINGS = ['siteadmins', 'passwordsaltmain', 'auth', 'registerauth', 'authpreventaccountcreation',
        'defaultuserroleid', 'guestroleid', 'notloggedinroleid', 'creatornewroleid', 'restorernewroleid',
        'enablewebservices', 'webserviceprotocols', 'enablemobilewebservice', 'smtphosts', 'smtpuser', 'smtppass',
        'smtpsecure', 'smtpauthtype', 'proxyhost', 'proxyport', 'proxytype', 'proxyuser', 'proxypassword', 'proxybypass',
        'cronremotepassword', 'cronclionly', 'sslproxy', 'cookiesecure', 'cookiehttponly', 'allowframembedding',
        'maintenance_enabled', 'maintenance_message', 'updateautocheck', 'updateminmaturity', 'curlsecurityblockedhosts',
        'curlsecurityallowedport', 'allowedemaildomains', 'denyemaildomains', 'noreplyaddress', 'allowedipaddresses',
        'blockedip', 'forcelogin', 'forceloginforprofiles', 'passwordpolicy', 'lockoutthreshold', 'lockoutwindow',
        'lockoutduration', 'loginhttps', 'allowuserthemes', 'allowthemechangeonurl', 'allowcoursethemes',
        'enabletrusttext', 'disableuserimages', 'customusermenuitems', 'additionalhtmlhead', 'additionalhtmltopofbody',
        'additionalhtmlfooter', 'sitepolicyhandler', 'tool_generator_users_password', 'pathtophp', 'pathtodu',
        'aspellpath', 'pathtodot', 'pathtogs', 'pathtopdftoppm', 'pathtopython', 'pathtounoconv', 'geoip2file',
        'filescanner', 'antiviruses', 'svgicons', 'xsendfile', 'xsendfilealiases', 'preventexecpath', 'debug',
        'debugdisplay', 'perfdebug', 'debugsmtp', 'debugpageinfo', 'allowcohortthemes', 'customscripts',
        'mnet_dispatcher_mode', 'mnet_localhost_id', 'registrationpending'];

    /** @var string[] Plugins whose settings no permission may read or change. */
    public const SETTING_PLUGINS = ['local_sitemanager', 'tool_mfa', 'auth', 'webservice', 'antivirus', 'tool_mobile',
        'tool_oauth2', 'factor', 'core_admin', 'logstore', 'tool_log', 'mnet', 'tool_dataprivacy'];

    /** @var string[] Capabilities that make a role protected: it cannot be given or taken through the API. */
    public const ROLE_CAPABILITIES = ['moodle/site:config', 'moodle/role:manage', 'moodle/role:override', 'moodle/user:create',
        'moodle/user:update', 'moodle/user:delete', 'moodle/user:loginas', 'moodle/site:uploadusers',
        'moodle/webservice:createtoken', 'moodle/user:editprofile', 'moodle/site:approvecourse',
        'local/sitemanager:use', 'local/sitemanager:manage', 'local/sitemanager:approve'];

    /** @var string[] Plugins that cannot be enabled, disabled or uninstalled. */
    public const PLUGINS = ['local_sitemanager', 'auth_manual', 'auth_nologin', 'auth_webservice', 'enrol_manual',
        'tool_task', 'tool_mfa', 'logstore_standard', 'tool_log', 'webservice_rest'];

    /** @var string[] Plugin types that cannot be enabled, disabled or uninstalled (sign-in, factors, web services). */
    public const PLUGIN_TYPES = ['auth', 'factor', 'webservice', 'antivirus', 'logstore'];

    /**
     * Whether a table is protected (name without prefix).
     *
     * @param string $table
     * @return bool
     */
    public static function is_protected_table(string $table): bool {
        $table = strtolower($table);
        if (in_array($table, self::TABLES, true) || in_array($table, settings::extra_protected_tables(), true)) {
            return true;
        }
        foreach (self::TABLE_PREFIXES as $prefix) {
            if (str_starts_with($table, $prefix)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether the values of a column are masked.
     *
     * @param string $column
     * @return bool
     */
    public static function is_secret_column(string $column): bool {
        return (bool) preg_match(self::COLUMN_PATTERN, $column);
    }

    /**
     * Whether a setting is protected.
     *
     * @param string $name
     * @param string $plugin '' or 'core' for core settings
     * @return bool
     */
    public static function is_protected_setting(string $name, string $plugin): bool {
        $plugin = ($plugin === '' || $plugin === 'moodle') ? 'core' : $plugin;
        $full = $plugin === 'core' ? $name : $plugin . '/' . $name;
        if (in_array($full, settings::extra_protected_settings(), true)) {
            return true;
        }
        if ($plugin === 'core') {
            return in_array($name, self::SETTINGS, true) || str_starts_with($name, 'pathto')
                || str_starts_with($name, 'auth_') || str_starts_with($name, 'mnet');
        }
        foreach (self::SETTING_PLUGINS as $p) {
            if ($plugin === $p || str_starts_with($plugin, $p . '_')) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether a role is protected: the site administrators' powers, or the right to use Site Manager.
     *
     * @param int $roleid
     * @return bool
     */
    public static function is_protected_role(int $roleid): bool {
        global $DB;
        static $cache = [];
        if (isset($cache[$roleid])) {
            return $cache[$roleid];
        }
        $role = $DB->get_record('role', ['id' => $roleid]);
        if (!$role) {
            return $cache[$roleid] = true;
        }
        if ($role->archetype === 'manager' || $roleid === (int) get_config('local_sitemanager', 'assistantroleid')) {
            return $cache[$roleid] = true;
        }
        [$in, $params] = $DB->get_in_or_equal(self::ROLE_CAPABILITIES, SQL_PARAMS_NAMED);
        $params['roleid'] = $roleid;
        $params['allow'] = CAP_ALLOW;
        return $cache[$roleid] = $DB->record_exists_select(
            'role_capabilities',
            "roleid = :roleid AND permission = :allow AND capability $in",
            $params
        );
    }

    /**
     * Whether a user is protected from every change: site administrators, the guest user, the caller themself,
     * and accounts with a protected role in the system context.
     *
     * @param int $userid
     * @param int $callerid
     * @return bool
     */
    public static function is_protected_user(int $userid, int $callerid): bool {
        global $CFG;
        if ($userid === $callerid || is_siteadmin($userid) || $userid === (int) $CFG->siteguest || $userid <= 0) {
            return true;
        }
        foreach (get_user_roles(\context_system::instance(), $userid, false) as $ra) {
            if (self::is_protected_role((int) $ra->roleid)) {
                return true;
            }
        }
        return has_capability('local/sitemanager:use', \context_system::instance(), $userid);
    }

    /**
     * Whether a plugin cannot be enabled, disabled or uninstalled.
     *
     * @param string $component
     * @return bool
     */
    public static function is_protected_plugin(string $component): bool {
        [$type] = \core_component::normalize_component($component);
        return in_array($component, self::PLUGINS, true) || in_array($type, self::PLUGIN_TYPES, true);
    }
}
