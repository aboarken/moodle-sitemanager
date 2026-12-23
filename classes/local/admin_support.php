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
 * Helpers of the admin screens: the password check, the AI assistant account and who has access.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class admin_support {
    /** @var int Wrong passwords before the check locks. */
    public const MAX_TRIES = 5;

    /** @var int Seconds the check stays locked. */
    public const LOCK_SECONDS = 900;

    /** @var string Short name of the role the setup makes. */
    public const ROLE = 'sitemanagerai';

    /** @var string Username of the account the setup makes. */
    public const USERNAME = 'ai';

    /**
     * Check the password of the current site administrator. Locks for 15 minutes after 5 wrong tries.
     *
     * @param string $password
     * @return bool
     */
    public static function check_password(string $password): bool {
        global $USER;
        if (!is_siteadmin()) {
            return false;
        }
        $state = json_decode((string) get_user_preferences('local_sitemanager_pwfail', '{}'), true) ?: [];
        $tries = (int) ($state['n'] ?? 0);
        $since = (int) ($state['t'] ?? 0);
        if ($tries >= self::MAX_TRIES && time() - $since < self::LOCK_SECONDS) {
            throw new \moodle_exception('err_password_locked', 'local_sitemanager');
        }
        if ($tries >= self::MAX_TRIES) {
            $tries = 0;
        }
        $auth = get_auth_plugin($USER->auth);
        $ok = $password !== '' && $auth->user_login($USER->username, $password);
        if ($ok) {
            unset_user_preference('local_sitemanager_pwfail');
            return true;
        }
        set_user_preference('local_sitemanager_pwfail', json_encode(['n' => $tries + 1, 't' => time()]));
        return false;
    }

    /**
     * What the setup of the assistant account would do, or has done.
     *
     * @return array{role: \stdClass|null, user: \stdClass|null, missing: string[], blockers: string[]}
     */
    public static function assistant_state(): array {
        global $DB;
        $roleid = (int) get_config('local_sitemanager', 'assistantroleid');
        $role = $roleid ? $DB->get_record('role', ['id' => $roleid]) : $DB->get_record('role', ['shortname' => self::ROLE]);
        $userid = (int) get_config('local_sitemanager', 'assistantuserid');
        $user = $userid ? $DB->get_record('user', ['id' => $userid, 'deleted' => 0])
            : $DB->get_record('user', ['username' => self::USERNAME, 'deleted' => 0,
                'mnethostid' => $GLOBALS['CFG']->mnet_localhost_id]);
        $missing = [];
        $blockers = [];
        $service = token_auth::service();
        if (!$role) {
            $missing[] = 'role';
        } else if (!$roleid && !self::is_leftover_role($role)) {
            $blockers[] = get_string('setup_blocker_role', 'local_sitemanager', self::ROLE);
        }
        if (!$user) {
            $missing[] = 'user';
        } else {
            if (!$userid && !self::is_leftover_user($user, $role ?: null)) {
                $blockers[] = get_string('setup_blocker_user', 'local_sitemanager', self::USERNAME);
            }
            if (is_siteadmin($user)) {
                $blockers[] = get_string('setup_blocker_admin', 'local_sitemanager', self::USERNAME);
            }
        }
        if ($role && $user && !user_has_role_assignment($user->id, $role->id, \context_system::instance()->id)) {
            $missing[] = 'assignment';
        }
        if (
            $user && $service && !$DB->record_exists('external_services_users', ['externalserviceid' => $service->id,
                'userid' => $user->id])
        ) {
            $missing[] = 'serviceuser';
        }
        if (
            $user && $service && !$DB->record_exists('external_tokens', ['externalserviceid' => $service->id, 'userid' => $user->id,
                'tokentype' => EXTERNAL_TOKEN_PERMANENT])
        ) {
            $missing[] = 'token';
        }
        return ['role' => $role ?: null, 'user' => $user ?: null, 'missing' => $missing, 'blockers' => $blockers];
    }

    /**
     * Whether a role named like ours, that this installation has no record of, is the one an earlier installation of
     * Site Manager made (the role and the user stay when the plugin is uninstalled): it allows nothing, or only the
     * use of Site Manager, and can be assigned in the system context only.
     *
     * @param \stdClass $role
     * @return bool
     */
    private static function is_leftover_role(\stdClass $role): bool {
        global $DB;
        if ($role->archetype !== '') {
            return false;
        }
        if (
            $DB->record_exists_select(
                'role_capabilities',
                'roleid = ? AND permission = ? AND capability <> ?',
                [$role->id, CAP_ALLOW, 'local/sitemanager:use']
            )
        ) {
            return false;
        }
        return array_values(array_map('intval', get_role_contextlevels($role->id))) === [CONTEXT_SYSTEM];
    }

    /**
     * Whether a user named like ours, that this installation has no record of, is the one an earlier installation
     * made: it signs in with web service tokens only and has no role but the assistant's.
     *
     * @param \stdClass $user
     * @param \stdClass|null $role
     * @return bool
     */
    private static function is_leftover_user(\stdClass $user, ?\stdClass $role): bool {
        global $DB;
        if ($user->auth !== 'webservice' || is_siteadmin($user)) {
            return false;
        }
        $others = $role ? 'roleid <> ?' : '1 = 1';
        return !$DB->record_exists_select(
            'role_assignments',
            "userid = ? AND $others",
            $role ? [$user->id, $role->id] : [$user->id]
        );
    }

    /**
     * Set up the AI assistant account: a role "AI Assistant" that may use Site Manager and nothing else, a user
     * "ai" that signs in with web service tokens only, and a new token. Creates only what is missing.
     *
     * @return string The new token (shown once)
     */
    public static function setup_assistant(): string {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/user/lib.php');
        $state = self::assistant_state();
        if ($state['blockers']) {
            throw new \moodle_exception('err_setup_blocked', 'local_sitemanager', '', implode(' ', $state['blockers']));
        }
        $system = \context_system::instance();
        $role = $state['role'];
        if (!$role) {
            $roleid = create_role(
                get_string('assistant_role_name', 'local_sitemanager'),
                self::ROLE,
                get_string('assistant_role_desc', 'local_sitemanager'),
                ''
            );
            set_role_contextlevels($roleid, [CONTEXT_SYSTEM]);
            $role = $DB->get_record('role', ['id' => $roleid]);
        }
        set_config('assistantroleid', $role->id, 'local_sitemanager');
        assign_capability('local/sitemanager:use', CAP_ALLOW, $role->id, $system->id, true);
        $user = $state['user'];
        if (!$user) {
            $userid = compat::create_user((object) [
                'username' => self::USERNAME,
                'auth' => 'webservice',
                'firstname' => get_string('assistant_firstname', 'local_sitemanager'),
                'lastname' => get_string('assistant_lastname', 'local_sitemanager'),
                'email' => 'ai-assistant@' . (parse_url($CFG->wwwroot, PHP_URL_HOST) ?: 'localhost'),
                'emailstop' => 1,
                'confirmed' => 1,
                'mnethostid' => $CFG->mnet_localhost_id,
                'password' => '',
            ], false, false);
            $user = $DB->get_record('user', ['id' => $userid]);
        }
        set_config('assistantuserid', $user->id, 'local_sitemanager');
        if (!user_has_role_assignment($user->id, $role->id, $system->id)) {
            role_assign($role->id, $user->id, $system->id);
        }
        $service = token_auth::service();
        if (!$service) {
            throw new \moodle_exception('err_service_missing', 'local_sitemanager');
        }
        if (!$DB->record_exists('external_services_users', ['externalserviceid' => $service->id, 'userid' => $user->id])) {
            $DB->insert_record('external_services_users', (object) ['externalserviceid' => $service->id, 'userid' => $user->id,
                'iprestriction' => null, 'validuntil' => null, 'timecreated' => time()]);
        }
        // A new token replaces the old ones of this account.
        $DB->delete_records('external_tokens', ['externalserviceid' => $service->id, 'userid' => $user->id]);
        accesslib_clear_all_caches(false);
        return \core_external\util::generate_token(
            EXTERNAL_TOKEN_PERMANENT,
            $service,
            (int) $user->id,
            $system,
            0,
            '',
            get_string('pluginname', 'local_sitemanager')
        );
    }

    /**
     * Who has access: every user whose roles give at least one permission, with their counts and token state.
     *
     * @return array
     */
    public static function access_overview(): array {
        global $DB;
        $perms = new permissions();
        $roles = $perms->roles_with_access();
        $default = (int) get_config('core', 'defaultuserroleid');
        $users = [];
        $everyone = in_array($default, $roles, true);
        foreach ($roles as $roleid) {
            if ($roleid === permissions::ADMINS) {
                foreach (get_admins() as $admin) {
                    $users[$admin->id] = $admin;
                }
                continue;
            }
            if ($roleid === $default) {
                continue;
            }
            foreach (get_role_users($roleid, \context_system::instance(), false, 'u.*', null, false) as $u) {
                $users[$u->id] = $u;
            }
        }
        $service = token_auth::service();
        $out = [];
        foreach ($users as $u) {
            if ($u->deleted || $u->suspended) {
                continue;
            }
            $userroles = permissions::user_roles((int) $u->id);
            $counts = [0, 0, 0, 0];
            foreach (features::keys() as $f) {
                $counts[$perms->mode($userroles, $f)]++;
            }
            $hastoken = $service && $DB->record_exists_select(
                'external_tokens',
                'externalserviceid = ? AND userid = ? AND tokentype = ?
                 AND (validuntil = 0 OR validuntil IS NULL OR validuntil > ?)',
                [$service->id, $u->id, EXTERNAL_TOKEN_PERMANENT, time()]
            );
            $canuse = has_capability('local/sitemanager:use', \context_system::instance(), $u);
            $last = $DB->get_field_sql('SELECT MAX(timecreated) FROM {local_sitemanager_log} WHERE userid = ?', [$u->id]);
            $out[] = ['user' => $u, 'counts' => $counts, 'token' => $hastoken, 'canuse' => $canuse, 'lastused' => (int) $last];
        }
        return ['users' => $out, 'everyone' => $everyone];
    }

    /**
     * Option labels of the roles: site administrators first.
     *
     * @return string[]
     */
    public static function role_options(): array {
        $out = [permissions::ADMINS => get_string('role_admins', 'local_sitemanager')];
        foreach (role_fix_names(get_all_roles(), null, ROLENAME_ORIGINALANDSHORT) as $r) {
            $out[(int) $r->id] = $r->localname;
        }
        return $out;
    }
}
