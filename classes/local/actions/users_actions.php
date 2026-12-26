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

namespace local_sitemanager\local\actions;

use local_sitemanager\local\api_exception;
use local_sitemanager\local\backups;
use local_sitemanager\local\caller;
use local_sitemanager\local\features;
use local_sitemanager\local\protected_list;

/**
 * User accounts. Limited to chosen authentication methods. Site administrators, the guest, the caller's own account
 * and accounts with a protected role can be read but never changed.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class users_actions extends base {
    /** @var string[] Fields that can be set. */
    private const FIELDS = ['username', 'firstname', 'lastname', 'email', 'auth', 'password', 'idnumber', 'institution',
        'department', 'phone1', 'phone2', 'address', 'city', 'country', 'lang', 'timezone', 'description', 'suspended',
        'firstnamephonetic', 'lastnamephonetic', 'middlename', 'alternatename', 'maildisplay', 'emailstop', 'calendartype'];

    /** @var string[] Fields shown. */
    private const SHOWN = ['id', 'username', 'firstname', 'lastname', 'email', 'auth', 'idnumber', 'institution', 'department',
        'city', 'country', 'lang', 'timezone', 'suspended', 'confirmed', 'firstaccess', 'lastaccess', 'lastlogin',
        'timecreated', 'timemodified', 'phone1', 'phone2', 'address', 'description', 'middlename', 'alternatename',
        'firstnamephonetic', 'lastnamephonetic', 'maildisplay', 'emailstop', 'calendartype'];

    /**
     * The actions.
     *
     * @return array
     */
    public function definitions(): array {
        $data = self::obj('Fields: ' . implode(', ', self::FIELDS) . '. Without password a new user gets a random one and an '
            . 'e-mail to set their own (create only).');
        return [
            self::act(
                'users_list',
                'users',
                false,
                'GET',
                'users',
                'User accounts you may reach.',
                ['search' => self::str('Username, name, e-mail or idnumber contains.'), 'auth' => self::str('Only this method.'),
                    'suspended' => self::bool('Only suspended (true) or active (false) accounts.')] + self::paging(),
                [],
                fn(array $p, caller $c) => $this->list($p, $c)
            ),
            self::act(
                'users_get',
                'users',
                false,
                'GET',
                'users/:id',
                'One user account with its system roles, cohorts and courses.',
                ['id' => self::int('User id.')],
                ['id'],
                fn(array $p, caller $c) => $this->get((int) $p['id'], $c)
            ),
            self::act(
                'users_create',
                'users',
                true,
                'POST',
                'users',
                'Create a user account.',
                ['data' => $data],
                ['data'],
                fn(array $p, caller $c) => $this->create($p['data'], $c),
                ['undoable' => true]
            ),
            self::act(
                'users_update',
                'users',
                true,
                'PATCH',
                'users/:id',
                'Change a user account (only the fields you send). Suspend it with suspended: 1.',
                ['id' => self::int('User id.'), 'data' => $data],
                ['id', 'data'],
                fn(array $p, caller $c) => $this->update((int) $p['id'], $p['data'], $c),
                ['undoable' => true]
            ),
            self::act(
                'users_delete',
                'users',
                true,
                'DELETE',
                'users/:id',
                'Delete a user account (Moodle keeps a stub; their enrolments, grades and data go). Cannot be undone.',
                ['id' => self::int('User id.')],
                ['id'],
                fn(array $p, caller $c) => $this->delete((int) $p['id'], $c),
                ['confirm' => true, 'destructive' => true]
            ),
        ];
    }

    /**
     * A user as the API shows it.
     *
     * @param \stdClass $u
     * @return array
     */
    private static function export(\stdClass $u): array {
        $out = [];
        foreach (self::SHOWN as $f) {
            if (property_exists($u, $f)) {
                $out[$f] = in_array($f, ['firstaccess', 'lastaccess', 'lastlogin', 'timecreated', 'timemodified'], true)
                    ? self::date($u->$f) : $u->$f;
            }
        }
        $out['id'] = (int) $u->id;
        $out['site_admin'] = is_siteadmin($u);
        return $out;
    }

    /**
     * A user the caller may reach.
     *
     * @param int $id
     * @param caller $c
     * @param int $level
     * @return \stdClass
     */
    private function user(int $id, caller $c, int $level): \stdClass {
        global $DB;
        $u = $DB->get_record('user', ['id' => $id, 'deleted' => 0]);
        if (!$u) {
            throw api_exception::make(404, 'not_found', 'user ' . $id);
        }
        $this->gateway->require_item($c, 'users', $level, $u->auth, 'auth ' . $u->auth);
        if ($level >= features::WRITE && protected_list::is_protected_user((int) $u->id, $c->userid)) {
            throw api_exception::make(403, 'protected_user');
        }
        return $u;
    }

    /**
     * List users.
     *
     * @param array $p
     * @param caller $c
     * @return array
     */
    private function list(array $p, caller $c): array {
        global $CFG, $DB;
        [$limit, $offset] = self::page($p);
        $where = ['deleted = 0', 'id <> :guest'];
        $params = ['guest' => $CFG->siteguest];
        $auths = $this->gateway->items($c, 'users');
        if ($auths !== null) {
            if (!$auths) {
                return ['total' => 0, 'items' => []];
            }
            [$in, $inparams] = $DB->get_in_or_equal($auths, SQL_PARAMS_NAMED);
            $where[] = "auth $in";
            $params += $inparams;
        }
        if (!empty($p['auth'])) {
            $where[] = 'auth = :auth';
            $params['auth'] = $p['auth'];
        }
        if (isset($p['suspended'])) {
            $where[] = 'suspended = :suspended';
            $params['suspended'] = (int) $p['suspended'];
        }
        if (!empty($p['search'])) {
            $like = [];
            foreach (['username', 'firstname', 'lastname', 'email', 'idnumber'] as $i => $f) {
                $like[] = $DB->sql_like($f, ":s$i", false);
                $params["s$i"] = '%' . $DB->sql_like_escape($p['search']) . '%';
            }
            $where[] = '(' . implode(' OR ', $like) . ')';
        }
        $sql = implode(' AND ', $where);
        return ['total' => $DB->count_records_select('user', $sql, $params),
            'items' => array_values(array_map(
                [self::class, 'export'],
                $DB->get_records_select('user', $sql, $params, 'lastname, firstname, id', '*', $offset, $limit)
            ))];
    }

    /**
     * One user.
     *
     * @param int $id
     * @param caller $c
     * @return array
     */
    private function get(int $id, caller $c): array {
        global $DB;
        $u = $this->user($id, $c, features::READ);
        $roles = array_values(array_map(fn($ra) => $ra->shortname, get_user_roles(\context_system::instance(), $u->id, false)));
        $cohorts = $DB->get_records_sql('SELECT c.id, c.name FROM {cohort} c JOIN {cohort_members} m ON m.cohortid = c.id
                                          WHERE m.userid = ?', [$u->id]);
        $courses = enrol_get_all_users_courses($u->id, false, 'id, fullname, shortname');
        return self::export($u) + [
            'system_roles' => $roles,
            'protected' => protected_list::is_protected_user((int) $u->id, $c->userid),
            'cohorts' => array_values(array_map(fn($x) => ['id' => (int) $x->id, 'name' => $x->name], $cohorts)),
            'courses' => array_values(array_map(fn($x) => ['id' => (int) $x->id, 'fullname' => $x->fullname,
                'shortname' => $x->shortname], $courses)),
        ];
    }

    /**
     * Check and clean the data of a user.
     *
     * @param array $data
     * @param caller $c
     * @param \stdClass|null $existing
     * @return array
     */
    private function clean(array $data, caller $c, ?\stdClass $existing): array {
        global $CFG, $DB;
        $data = self::only($data, self::FIELDS);
        foreach ($data as $field => $value) {
            if ($value !== null && !is_scalar($value)) {
                throw api_exception::make(400, 'invalid_parameter', (object) ['name' => $field, 'type' => 'text or number']);
            }
        }
        if (isset($data['username'])) {
            $data['username'] = \core_text::strtolower(trim((string) $data['username']));
            if ($data['username'] === '' || $data['username'] !== clean_param($data['username'], PARAM_USERNAME)) {
                throw api_exception::make(400, 'invalid_parameter', (object) ['name' => 'username', 'type' => 'username']);
            }
            if (
                $DB->record_exists_select(
                    'user',
                    'username = ? AND mnethostid = ? AND id <> ?',
                    [$data['username'], $CFG->mnet_localhost_id, $existing->id ?? 0]
                )
            ) {
                throw api_exception::make(409, 'duplicate', 'username ' . $data['username']);
            }
        }
        if (isset($data['email']) && !validate_email($data['email'])) {
            throw api_exception::make(400, 'invalid_parameter', (object) ['name' => 'email', 'type' => 'e-mail address']);
        }
        if (isset($data['email']) && empty($CFG->allowaccountssameemail)) {
            // As Moodle's own forms: one account per address, unless the site allows more.
            $select = $DB->sql_equal('email', ':email', false) . ' AND mnethostid = :host AND deleted = 0 AND id <> :id';
            $taken = $DB->record_exists_select('user', $select, ['email' => (string) $data['email'],
                'host' => $CFG->mnet_localhost_id, 'id' => $existing->id ?? 0]);
            if ($taken) {
                throw api_exception::make(409, 'duplicate', 'email ' . $data['email']);
            }
        }
        if (isset($data['auth'])) {
            if (!array_key_exists($data['auth'], \core_component::get_plugin_list('auth')) || $data['auth'] === 'webservice') {
                throw api_exception::make(400, 'invalid_parameter', (object) ['name' => 'auth', 'type' => 'installed method']);
            }
            $this->gateway->require_item($c, 'users', features::WRITE, $data['auth'], 'auth ' . $data['auth']);
        }
        if (
            isset($data['country']) && $data['country'] !== '' && !array_key_exists(
                $data['country'],
                get_string_manager()->get_list_of_countries()
            )
        ) {
            throw api_exception::make(400, 'invalid_parameter', (object) ['name' => 'country', 'type' => 'ISO country code']);
        }
        if (isset($data['lang']) && !get_string_manager()->translation_exists($data['lang'], false)) {
            throw api_exception::make(400, 'invalid_parameter', (object) ['name' => 'lang', 'type' => 'installed language']);
        }
        if (isset($data['password'])) {
            $error = '';
            if (!check_password_policy((string) $data['password'], $error, $existing)) {
                throw api_exception::make(400, 'password_policy', html_to_text($error, 0, false));
            }
        }
        foreach (['firstname', 'lastname', 'middlename', 'alternatename', 'institution', 'department', 'city'] as $f) {
            if (isset($data[$f])) {
                $data[$f] = clean_param((string) $data[$f], PARAM_NOTAGS);
            }
        }
        if (isset($data['suspended'])) {
            $data['suspended'] = (int) (bool) $data['suspended'];
        }
        if (isset($data['description'])) {
            $data['description'] = \local_sitemanager\local\html::clean($data['description']);
            $data['descriptionformat'] = FORMAT_HTML;
        }
        return $data;
    }

    /**
     * Create a user.
     *
     * @param array $data
     * @param caller $c
     * @return array
     */
    private function create(array $data, caller $c): array {
        global $CFG;
        require_once($CFG->dirroot . '/user/lib.php');
        $data = $this->clean($data + ['auth' => 'manual'], $c, null);
        foreach (['username', 'firstname', 'lastname', 'email'] as $f) {
            if (empty($data[$f])) {
                throw api_exception::make(400, 'missing_parameter', 'data.' . $f);
            }
        }
        $preview = $data;
        if (isset($preview['password'])) {
            $preview['password'] = \local_sitemanager\local\secret_mask::MASK;
        }
        if ($c->dryrun) {
            return self::preview($c, ['action' => 'create user', 'data' => $preview,
                'password' => isset($data['password']) ? 'given' : 'random, sent by e-mail']);
        }
        $user = (object) ($data + ['confirmed' => 1, 'mnethostid' => $CFG->mnet_localhost_id]);
        $sendmail = !isset($data['password']);
        $id = \local_sitemanager\local\compat::create_user($user, !$sendmail);
        backups::created($c, 'user', (int) $id);
        if ($sendmail) {
            setnew_password_and_mail(\core_user::get_user($id));
            set_user_preference('auth_forcepasswordchange', 1, $id);
        }
        return self::export(\core_user::get_user($id));
    }

    /**
     * Change a user.
     *
     * @param int $id
     * @param array $data
     * @param caller $c
     * @return array
     */
    private function update(int $id, array $data, caller $c): array {
        global $CFG;
        require_once($CFG->dirroot . '/user/lib.php');
        $u = $this->user($id, $c, features::WRITE);
        $data = $this->clean($data, $c, $u);
        $before = array_intersect_key(self::export($u), $data);
        $after = $data;
        if (isset($after['password'])) {
            $after['password'] = \local_sitemanager\local\secret_mask::MASK;
        }
        if ($c->dryrun) {
            return self::preview($c, ['before' => $before, 'after' => $after]);
        }
        backups::record($c, 'user', $id);
        $record = (object) (['id' => $id] + $data);
        \local_sitemanager\local\compat::update_user($record, isset($data['password']));
        if (!empty($data['suspended']) || isset($data['password'])) {
            // A suspended account, and one whose password was changed, is signed out everywhere.
            \local_sitemanager\local\compat::end_user_sessions($id);
        }
        return self::export(\core_user::get_user($id));
    }

    /**
     * Delete a user.
     *
     * @param int $id
     * @param caller $c
     * @return array
     */
    private function delete(int $id, caller $c): array {
        $u = $this->user($id, $c, features::MODIFY);
        $info = ['id' => (int) $u->id, 'username' => $u->username, 'fullname' => fullname($u), 'email' => $u->email];
        if ($c->dryrun) {
            return self::preview($c, ['action' => 'delete user', 'user' => $info, 'undo' => 'not possible']);
        }
        if (!delete_user($u)) {
            throw api_exception::make(500, 'server_error', 'delete_user failed');
        }
        return ['deleted' => $info];
    }
}
