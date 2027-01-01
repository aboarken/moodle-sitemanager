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
 * @copyright  2026 Abo Arken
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
        'filter_active', 'task_scheduled', 'task_adhoc', 'search_simpledb_index', 'files_reference', 'repository_instance_config',
        // Code that Moodle loads or runs by name, and serialized data it unserializes.
        'external_functions', 'modules', 'block', 'backup_controllers', 'backup_courses', 'events_queue', 'events_queue_handlers',
        'events_handlers', 'profiling', 'analytics_models', 'analytics_models_log', 'lock_db', 'task_log',
        // What decides who may do what, and where files and contexts point.
        'context', 'context_temp', 'files', 'tool_cohortroles', 'user_devices',
        'logstore_standard_log', 'messageinbound_datakeys', 'message_processors', 'message_providers',
        // Connections to other systems, with their keys.
        'sms_gateways', 'sms_messages', 'ai_providers', 'ai_action_register', 'portfolio_instance', 'portfolio_instance_config',
        'portfolio_instance_user', 'repository', 'repository_instances', 'lti_types', 'lti_tool_proxies', 'lti_tool_settings',
        'badge_backpack', 'badge_backpack_oauth2', 'badge_external_backpack', 'communication', 'communication_user',
        'bigbluebuttonbn', 'bigbluebuttonbn_recordings', 'webdav_locks',
        // Columns that Moodle uses as the path or name of a file to load, or unserializes and then loads a file from.
        'tag_area', 'tag_coll', 'portfolio_tempdata', 'portfolio_log', 'user_info_field', 'user_info_category',
        // The alerts Site Manager sends to the administrators.
        'notifications', 'message_popup_notifications'];

    /**
     * Tables the database tool reads but never changes: who is enrolled, in which cohort and in which group, and the
     * enrolment methods of courses. The Enrolments and Cohorts tools change them, with their checks of protected accounts
     * and roles.
     *
     * @var string[]
     */
    public const TABLES_READ_ONLY = ['enrol', 'user_enrolments', 'cohort_members', 'groups_members'];

    /** @var string Prefixes of protected tables. */
    public const TABLE_PREFIXES = ['local_sitemanager_', 'oauth2_', 'tool_mfa', 'auth_', 'mnet_', 'enrol_lti_', 'enrol_paypal',
        'tool_dataprivacy_', 'tool_policy', 'adminpresets', 'matrix_', 'paygw_', 'payment', 'factor_', 'mnetservice_',
        'tool_oauth2', 'tool_usertours', 'tool_monitor_'];

    /** @var string[] Columns whose values are never shown. */
    public const COLUMN_PATTERN = '/(password|secret|token|privatekey|private_key|salt|sesskey|apikey|api_key|^key$|credential'
        . '|pass$|accesskey|datakey|^configdata$|^customdata$|pushid|enrolmentkey|hacpsession|^sid$)/i';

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
        'mnet_dispatcher_mode', 'mnet_localhost_id', 'registrationpending',
        // Where the site's e-mail goes (password reset links), and where people sign in.
        'divertallemailsto', 'divertallemailsexcept', 'emaildkimselector', 'supportemail', 'supportpage',
        'alternateloginurl', 'forgottenpasswordurl', 'authloginviaemail', 'allowaccountssameemail', 'verifychangedemail',
        'allowemailaddresses', 'denyemailaddresses', 'limitconcurrentlogins', 'recaptchapublickey', 'recaptchaprivatekey',
        'emailchangeconfirmation', 'extendedusernamechars', 'protectusernames', 'passwordreuselimit', 'minpasswordlength',
        'minpassworddigits', 'minpasswordlower', 'minpasswordupper', 'minpasswordnonalphanum', 'maxconsecutiveidentchars',
        'passwordpolicycheckonlogin', 'pwresettime', 'passwordchangelogout', 'passwordchangetokendeletion', 'tokenduration',
        'allowobjectembed', 'forceclean', 'sessioncookie', 'sessioncookiepath', 'sessioncookiedomain', 'sessiontimeout',
        'sessiontimeoutwarning', 'allowbeforeblock', 'allowedip', 'reverseproxyignore', 'proxylogunsafe', 'proxyfixunsafe',
        'airnotifierurl', 'airnotifierport', 'airnotifieraccesskey', 'airnotifierappname', 'mobilecssurl', 'sitepolicy',
        'sitepolicyguest', 'autologinguests', 'guestloginbutton', 'opentowebcrawlers', 'profilesforenrolledusersonly',
        'bigbluebuttonbn_server_url', 'bigbluebuttonbn_shared_secret', 'geoipmaxmindlicensekey', 'geopluginapikey',
        'googlemapkey3', 'enablewsdocumentation', 'allowstealth', 'legacyfilesaddallowed', 'repositoryallowexternallinks',
        // Links in the main menu of every page (a link can carry a script), the portfolio subsystem (it loads files named
        // in its records), and cron (it runs Site Manager's own clean-up and the time limit of the master switch).
        'custommenuitems', 'enableportfolios', 'cron_enabled'];

    /** @var string[] Settings pages of Site administration that no permission may read or change (security and sign-in). */
    public const SETTING_PAGES = ['sitepolicies', 'httpsecurity', 'http', 'manageauths', 'loginsettings', 'userpolicies',
        'outgoingmailconfig', 'messageinbound_mailsettings', 'ipblocker', 'sessionhandling', 'systempaths', 'debugging',
        'webproxy', 'policysettings', 'supportcontact', 'premiumfeatures', 'externalservices', 'webservicesoverview',
        'mobilesettings', 'mobileauthentication', 'mobileappearance', 'mobilefeatures', 'messagesettingairnotifier',
        'notifications', 'enrolsettingsdatabase', 'enrolsettingsldap', 'enrolsettingsflatfile', 'enrolsettingsimsenterprise',
        'enrolsettingslti', 'enrolsettingspaypal', 'enrolsettingsfee', 'enrolsettingsmnet', 'experimentalsettings',
        'filtersettingmathjaxloader', 'registration', 'adminpresets', 'privacysettings', 'dataprivacysettings',
        'analyticssettings', 'manageoauth2', 'paymentaccounts'];

    /** @var string[] Plugins whose settings no permission may read or change. */
    public const SETTING_PLUGINS = ['local_sitemanager', 'tool_mfa', 'auth', 'webservice', 'antivirus', 'tool_mobile',
        'tool_oauth2', 'factor', 'core_admin', 'logstore', 'tool_log', 'mnet', 'tool_dataprivacy',
        // Enrolment from other systems (they decide who gets which role), scripts loaded into every page, payments, messaging.
        'enrol_database', 'enrol_ldap', 'enrol_flatfile', 'enrol_imsenterprise', 'enrol_lti', 'enrol_paypal', 'enrol_fee',
        'enrol_mnet', 'filter_mathjaxloader', 'paygw', 'message_airnotifier', 'smsgateway', 'aiprovider', 'tool_policy',
        'tool_messageinbound', 'communication', 'mod_bigbluebuttonbn', 'tool_moodlenet', 'repository',
        // The TeX filter puts its preamble into every LaTeX document it compiles on the server.
        'filter_tex'];

    /** @var string[] Capabilities that make a role protected: it cannot be given or taken through the API. */
    public const ROLE_CAPABILITIES = ['moodle/site:config', 'moodle/role:manage', 'moodle/role:override', 'moodle/user:create',
        'moodle/user:update', 'moodle/user:delete', 'moodle/user:loginas', 'moodle/site:uploadusers',
        'moodle/webservice:createtoken', 'moodle/webservice:managealltokens', 'moodle/user:editprofile',
        'moodle/site:approvecourse', 'moodle/cohort:manage', 'moodle/category:manage', 'moodle/backup:userinfo',
        'moodle/restore:userinfo',
        'local/sitemanager:use', 'local/sitemanager:manage', 'local/sitemanager:approve'];

    /** @var string[] Plugins that cannot be enabled, disabled or uninstalled. */
    public const PLUGINS = ['local_sitemanager', 'auth_manual', 'auth_nologin', 'auth_webservice', 'enrol_manual',
        'tool_task', 'tool_mfa', 'logstore_standard', 'tool_log', 'webservice_rest',
        // The TeX filter runs programs on the server; the message outputs deliver Site Manager's alerts.
        'filter_tex', 'message_email', 'message_popup'];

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
     * Whether the database tool may read a table but never change it.
     *
     * @param string $table
     * @return bool
     */
    public static function is_read_only_table(string $table): bool {
        return in_array(strtolower($table), self::TABLES_READ_ONLY, true);
    }

    /**
     * Whether a column holds a secret: never shown, searched or written.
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
     * @param string $page The settings page it is on, when known
     * @return bool
     */
    public static function is_protected_setting(string $name, string $plugin, string $page = ''): bool {
        $plugin = ($plugin === '' || $plugin === 'moodle') ? 'core' : $plugin;
        if ($page !== '' && self::is_protected_page($page)) {
            return true;
        }
        $full = $plugin === 'core' ? $name : $plugin . '/' . $name;
        if (in_array($full, settings::extra_protected_settings(), true)) {
            return true;
        }
        if ($plugin === 'core') {
            return in_array($name, self::SETTINGS, true) || str_starts_with($name, 'pathto')
                || str_starts_with($name, 'auth_') || str_starts_with($name, 'mnet')
                || str_starts_with($name, 'messageinbound') || str_starts_with($name, 'smtp')
                || str_starts_with($name, 'proxy') || str_starts_with($name, 'airnotifier')
                || str_starts_with($name, 'recaptcha');
        }
        foreach (self::SETTING_PLUGINS as $p) {
            if ($plugin === $p || str_starts_with($plugin, $p . '_')) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether a settings page of Site administration is protected.
     *
     * @param string $page
     * @return bool
     */
    public static function is_protected_page(string $page): bool {
        if (
            in_array($page, self::SETTING_PAGES, true) || str_starts_with($page, 'authsetting')
                || str_starts_with($page, 'messageinbound') || str_starts_with($page, 'mobile')
                || str_starts_with($page, 'webservice') || str_starts_with($page, 'factor_')
                || str_starts_with($page, 'paymentgateway') || str_starts_with($page, 'local_sitemanager')
                || str_starts_with($page, 'cachestore') || str_starts_with($page, 'mlbackend')
                || str_starts_with($page, 'profiling') || str_starts_with($page, 'antivirus')
                || str_starts_with($page, 'logsetting') || str_starts_with($page, 'smsgateway')
                || str_starts_with($page, 'aiprovider')
        ) {
            return true;
        }
        return false;
    }

    /**
     * Whether a value written to a column or setting that holds role ids names a protected role.
     *
     * @param mixed $value One role id, a list, or a comma-separated list
     * @return bool
     */
    public static function names_protected_role(mixed $value): bool {
        $ids = is_array($value) ? array_merge(array_keys($value), array_values($value)) : explode(',', (string) $value);
        foreach ($ids as $id) {
            if (!is_numeric($id)) {
                continue;
            }
            // A database may round 0.5 to 1: both whole numbers next to a fraction are checked.
            foreach (array_unique([(int) floor((float) $id), (int) ceil((float) $id)]) as $roleid) {
                if ($roleid > 0 && self::role_exists($roleid) && self::is_protected_role($roleid)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Whether a database row names a protected role in a column that holds role ids (roleid, defaultrole…).
     *
     * @param array $row Column => value
     * @return bool
     */
    public static function row_names_protected_role(array $row): bool {
        foreach ($row as $column => $value) {
            if (
                preg_match('/role(id|ids)?$/i', (string) $column) && $value !== null && $value !== ''
                    && self::names_protected_role($value)
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether a role with this id exists.
     *
     * @param int $roleid
     * @return bool
     */
    private static function role_exists(int $roleid): bool {
        global $DB;
        return $DB->record_exists('role', ['id' => $roleid]);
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
        // A role that was given Site Manager permissions is not handed out through Site Manager: the assistant could
        // give an account more than it has itself (other limits, no time limit, other actions). Not cached: the
        // permissions of a role change on the Permissions screen.
        if ($DB->record_exists_select('local_sitemanager_perm', 'roleid = ? AND level > 0', [$roleid])) {
            return true;
        }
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
     * and accounts with a protected role in any context (the system, a category, a course…).
     *
     * @param int $userid
     * @param int $callerid
     * @return bool
     */
    public static function is_protected_user(int $userid, int $callerid): bool {
        global $CFG, $DB;
        if ($userid === $callerid || is_siteadmin($userid) || $userid === (int) $CFG->siteguest || $userid <= 0) {
            return true;
        }
        foreach ($DB->get_fieldset_sql('SELECT DISTINCT roleid FROM {role_assignments} WHERE userid = ?', [$userid]) as $roleid) {
            if (self::is_protected_role((int) $roleid)) {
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
