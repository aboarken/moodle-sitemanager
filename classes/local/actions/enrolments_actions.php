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
 * Enrolments and groups of courses. Limited to chosen categories, their subcategories included.
 * Enrolling uses the course's manual enrolment method. Protected roles can never be given.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class enrolments_actions extends base {
    /**
     * The actions.
     *
     * @return array
     */
    public function definitions(): array {
        $course = ['courseid' => self::int('Course id.')];
        return [
            self::act(
                'enrolments_list',
                'enrolments',
                false,
                'GET',
                'courses/:courseid/enrolments',
                'Participants of a course with their enrolment method, status, dates, roles and groups.',
                $course + ['role' => self::str('Only users with this role (short name, e.g. student).')] + self::paging(),
                ['courseid'],
                fn(array $p, caller $c) => $this->list($p, $c)
            ),
            self::act(
                'enrolments_enrol',
                'enrolments',
                true,
                'POST',
                'courses/:courseid/enrolments',
                'Enrol a user in a course with the manual enrolment method, with a role (default student). Protected roles '
                . '(manager and roles with site-wide powers) cannot be given.',
                $course + ['userid' => self::int('User id.'), 'role' => self::str('Role short name (default student).'),
                    'timestart' => self::int('Start (Unix time).'), 'timeend' => self::int('End (Unix time, 0 = none).')],
                ['courseid', 'userid'],
                fn(array $p, caller $c) => $this->enrol($p, $c),
                ['undoable' => true]
            ),
            self::act(
                'enrolments_update',
                'enrolments',
                true,
                'PATCH',
                'courses/:courseid/enrolments/:userid',
                'Change a manual enrolment: suspend or reactivate it, or change its dates.',
                $course + ['userid' => self::int('User id.'),
                    'data' => self::obj('status (active or suspended), timestart, timeend.')],
                ['courseid', 'userid', 'data'],
                fn(array $p, caller $c) => $this->update($p, $c),
                ['undoable' => true]
            ),
            self::act(
                'enrolments_unenrol',
                'enrolments',
                true,
                'DELETE',
                'courses/:courseid/enrolments/:userid',
                'Unenrol a user from a course (every enrolment method of the course). Their grades and activity data in the '
                . 'course are kept by Moodle\'s rules but the enrolment cannot be undone through Site Manager.',
                $course + ['userid' => self::int('User id.')],
                ['courseid', 'userid'],
                fn(array $p, caller $c) => $this->unenrol($p, $c),
                ['destructive' => true]
            ),
            self::act(
                'groups_list',
                'enrolments',
                false,
                'GET',
                'courses/:courseid/groups',
                'Groups of a course with their members.',
                $course,
                ['courseid'],
                fn(array $p, caller $c) => $this->groups((int) $p['courseid'], $c)
            ),
            self::act(
                'groups_create',
                'enrolments',
                true,
                'POST',
                'courses/:courseid/groups',
                'Create a group in a course.',
                $course + ['name' => self::str('Name.'), 'idnumber' => self::str('ID number.'),
                    'description' => self::str('Description (HTML).')],
                ['courseid', 'name'],
                fn(array $p, caller $c) => $this->group_create($p, $c),
                ['undoable' => true]
            ),
            self::act(
                'groups_add_member',
                'enrolments',
                true,
                'POST',
                'groups/:id/members',
                'Add an enrolled user to a group.',
                ['id' => self::int('Group id.'), 'userid' => self::int('User id.')],
                ['id', 'userid'],
                fn(array $p, caller $c) => $this->member((int) $p['id'], (int) $p['userid'], true, $c),
                ['undoable' => true]
            ),
            self::act(
                'groups_remove_member',
                'enrolments',
                true,
                'DELETE',
                'groups/:id/members/:userid',
                'Remove a user from a group.',
                ['id' => self::int('Group id.'), 'userid' => self::int('User id.')],
                ['id', 'userid'],
                fn(array $p, caller $c) => $this->member((int) $p['id'], (int) $p['userid'], false, $c)
            ),
            self::act(
                'groups_delete',
                'enrolments',
                true,
                'DELETE',
                'groups/:id',
                'Delete a group.',
                ['id' => self::int('Group id.')],
                ['id'],
                fn(array $p, caller $c) => $this->group_delete((int) $p['id'], $c),
                ['destructive' => true]
            ),
        ];
    }

    /**
     * A course the caller may reach with this permission.
     *
     * @param int $id
     * @param caller $c
     * @param int $level
     * @return \stdClass
     */
    private function course(int $id, caller $c, int $level): \stdClass {
        global $CFG;
        require_once($CFG->dirroot . '/group/lib.php');
        return (new courses_actions($this->gateway))->course($id, $c, $level, 'enrolments');
    }

    /**
     * A user that exists and is not deleted.
     *
     * @param int $userid
     * @return \stdClass
     */
    private static function user(int $userid): \stdClass {
        global $DB;
        $user = $DB->get_record('user', ['id' => $userid, 'deleted' => 0]);
        if (!$user || isguestuser($user)) {
            throw api_exception::make(404, 'not_found', 'user ' . $userid);
        }
        return $user;
    }

    /**
     * The manual enrolment instance of a course.
     *
     * @param \stdClass $course
     * @return array [plugin, instance]
     */
    private static function manual(\stdClass $course): array {
        $plugin = enrol_get_plugin('manual');
        if (!$plugin) {
            throw api_exception::make(409, 'no_manual_enrol');
        }
        foreach (enrol_get_instances($course->id, false) as $instance) {
            if ($instance->enrol === 'manual') {
                return [$plugin, $instance];
            }
        }
        throw api_exception::make(409, 'no_manual_enrol');
    }

    /**
     * List participants.
     *
     * @param array $p
     * @param caller $c
     * @return array
     */
    private function list(array $p, caller $c): array {
        global $DB;
        $course = $this->course((int) $p['courseid'], $c, features::READ);
        [$limit, $offset] = self::page($p);
        $context = \context_course::instance($course->id);
        $sql = 'SELECT ue.id, ue.userid, ue.status, ue.timestart, ue.timeend, e.enrol, e.id AS enrolid,
                       u.username, u.firstname, u.lastname, u.email
                  FROM {user_enrolments} ue
                  JOIN {enrol} e ON e.id = ue.enrolid
                  JOIN {user} u ON u.id = ue.userid AND u.deleted = 0
                 WHERE e.courseid = :courseid';
        $params = ['courseid' => $course->id];
        if (!empty($p['role'])) {
            $sql .= ' AND EXISTS (SELECT 1 FROM {role_assignments} ra JOIN {role} r ON r.id = ra.roleid
                                   WHERE ra.userid = ue.userid AND ra.contextid = :ctx AND r.shortname = :role)';
            $params['ctx'] = $context->id;
            $params['role'] = $p['role'];
        }
        $total = $DB->count_records_sql('SELECT COUNT(1) FROM (' . $sql . ') x', $params);
        $items = [];
        foreach ($DB->get_records_sql($sql . ' ORDER BY u.lastname, u.firstname, ue.id', $params, $offset, $limit) as $r) {
            $roles = array_values(array_map(fn($ra) => $ra->shortname, get_user_roles($context, $r->userid, false)));
            $groups = array_map('intval', array_keys(groups_get_all_groups($course->id, $r->userid)));
            $items[] = [
                'userid' => (int) $r->userid,
                'username' => $r->username,
                'fullname' => trim($r->firstname . ' ' . $r->lastname),
                'email' => $r->email,
                'method' => $r->enrol,
                'status' => (int) $r->status === ENROL_USER_ACTIVE ? 'active' : 'suspended',
                'timestart' => self::date($r->timestart),
                'timeend' => self::date($r->timeend),
                'roles' => $roles,
                'groups' => $groups,
            ];
        }
        return ['total' => $total, 'items' => $items];
    }

    /**
     * Enrol a user.
     *
     * @param array $p
     * @param caller $c
     * @return array
     */
    private function enrol(array $p, caller $c): array {
        global $DB;
        $course = $this->course((int) $p['courseid'], $c, features::WRITE);
        $user = self::user((int) $p['userid']);
        $shortname = (string) ($p['role'] ?? 'student');
        $role = $DB->get_record('role', ['shortname' => $shortname]);
        if (!$role) {
            throw api_exception::make(404, 'not_found', 'role ' . $shortname);
        }
        if (protected_list::is_protected_role((int) $role->id)) {
            throw api_exception::make(403, 'protected_role', $shortname);
        }
        if (!in_array(CONTEXT_COURSE, array_map('intval', get_role_contextlevels($role->id)), true)) {
            throw api_exception::make(400, 'role_context', \context_helper::get_level_name(CONTEXT_COURSE));
        }
        if (protected_list::is_protected_user((int) $user->id, $c->userid)) {
            throw api_exception::make(403, 'protected_user');
        }
        [$plugin, $instance] = self::manual($course);
        $existing = $DB->get_record('user_enrolments', ['enrolid' => $instance->id, 'userid' => $user->id]);
        $start = (int) ($p['timestart'] ?? 0);
        $end = (int) ($p['timeend'] ?? 0);
        if ($c->dryrun) {
            return self::preview($c, ['course' => (int) $course->id, 'user' => $user->username, 'role' => $shortname,
                'already_enrolled' => (bool) $existing, 'timestart' => self::date($start), 'timeend' => self::date($end)]);
        }
        if ($existing) {
            backups::record($c, 'user_enrolments', (int) $existing->id);
        }
        $context = \context_course::instance($course->id);
        $had = $DB->get_record('role_assignments', ['roleid' => $role->id, 'userid' => $user->id, 'contextid' => $context->id,
            'component' => '', 'itemid' => 0]);
        $plugin->enrol_user($instance, $user->id, $role->id, $start, $end, ENROL_USER_ACTIVE);
        if (!$existing) {
            $ue = $DB->get_record('user_enrolments', ['enrolid' => $instance->id, 'userid' => $user->id]);
            backups::created($c, 'user_enrolments', (int) $ue->id);
        }
        if (
            !$had && ($ra = $DB->get_record('role_assignments', ['roleid' => $role->id, 'userid' => $user->id,
                'contextid' => $context->id, 'component' => '', 'itemid' => 0]))
        ) {
            backups::created($c, 'role_assignments', (int) $ra->id);
        }
        return ['course' => (int) $course->id, 'userid' => (int) $user->id, 'role' => $shortname, 'enrolled' => true];
    }

    /**
     * Change an enrolment.
     *
     * @param array $p
     * @param caller $c
     * @return array
     */
    private function update(array $p, caller $c): array {
        global $DB;
        $course = $this->course((int) $p['courseid'], $c, features::WRITE);
        $user = self::user((int) $p['userid']);
        $data = self::only($p['data'], ['status', 'timestart', 'timeend']);
        if (protected_list::is_protected_user((int) $user->id, $c->userid)) {
            throw api_exception::make(403, 'protected_user');
        }
        [$plugin, $instance] = self::manual($course);
        $ue = $DB->get_record('user_enrolments', ['enrolid' => $instance->id, 'userid' => $user->id]);
        if (!$ue) {
            throw api_exception::make(404, 'not_found', 'enrolment of user ' . $user->id);
        }
        $status = null;
        if (isset($data['status'])) {
            if (!in_array($data['status'], ['active', 'suspended'], true)) {
                throw api_exception::make(400, 'invalid_enum', (object) ['name' => 'status', 'values' => 'active, suspended']);
            }
            $status = $data['status'] === 'active' ? ENROL_USER_ACTIVE : ENROL_USER_SUSPENDED;
        }
        if ($c->dryrun) {
            return self::preview($c, ['before' => ['status' => (int) $ue->status === ENROL_USER_ACTIVE ? 'active' : 'suspended',
                'timestart' => self::date($ue->timestart), 'timeend' => self::date($ue->timeend)], 'after' => $data]);
        }
        backups::record($c, 'user_enrolments', (int) $ue->id);
        $plugin->update_user_enrol(
            $instance,
            $user->id,
            $status,
            isset($data['timestart']) ? (int) $data['timestart'] : null,
            isset($data['timeend']) ? (int) $data['timeend'] : null
        );
        return ['course' => (int) $course->id, 'userid' => (int) $user->id, 'updated' => array_keys($data)];
    }

    /**
     * Unenrol a user.
     *
     * @param array $p
     * @param caller $c
     * @return array
     */
    private function unenrol(array $p, caller $c): array {
        global $DB;
        $course = $this->course((int) $p['courseid'], $c, features::MODIFY);
        $user = self::user((int) $p['userid']);
        if (protected_list::is_protected_user((int) $user->id, $c->userid)) {
            throw api_exception::make(403, 'protected_user');
        }
        $done = [];
        foreach (enrol_get_instances($course->id, false) as $instance) {
            if (!$DB->record_exists('user_enrolments', ['enrolid' => $instance->id, 'userid' => $user->id])) {
                continue;
            }
            $plugin = enrol_get_plugin($instance->enrol);
            if (!$plugin || !$plugin->allow_unenrol($instance)) {
                continue;
            }
            $done[] = $instance->enrol;
            if (!$c->dryrun) {
                $plugin->unenrol_user($instance, $user->id);
            }
        }
        if (!$done) {
            throw api_exception::make(404, 'not_found', 'enrolment of user ' . $user->id);
        }
        return ['course' => (int) $course->id, 'userid' => (int) $user->id, 'unenrolled_from' => $done, 'dry_run' => $c->dryrun];
    }

    /**
     * Groups of a course.
     *
     * @param int $courseid
     * @param caller $c
     * @return array
     */
    private function groups(int $courseid, caller $c): array {
        $course = $this->course($courseid, $c, features::READ);
        $out = [];
        foreach (groups_get_all_groups($course->id) as $g) {
            $out[] = ['id' => (int) $g->id, 'name' => $g->name, 'idnumber' => $g->idnumber,
                'members' => array_map('intval', array_keys(groups_get_members($g->id, 'u.id')))];
        }
        return $out;
    }

    /**
     * Create a group.
     *
     * @param array $p
     * @param caller $c
     * @return array
     */
    private function group_create(array $p, caller $c): array {
        $course = $this->course((int) $p['courseid'], $c, features::WRITE);
        $data = (object) ['courseid' => $course->id, 'name' => clean_param($p['name'], PARAM_TEXT),
            'idnumber' => (string) ($p['idnumber'] ?? ''),
            'description' => (string) \local_sitemanager\local\html::clean($p['description'] ?? ''),
            'descriptionformat' => FORMAT_HTML];
        if ($data->idnumber !== '' && groups_get_group_by_idnumber($course->id, $data->idnumber)) {
            throw api_exception::make(409, 'duplicate', 'idnumber ' . $data->idnumber);
        }
        if ($c->dryrun) {
            return self::preview($c, ['action' => 'create group', 'group' => (array) $data]);
        }
        $id = groups_create_group($data);
        backups::created($c, 'groups', (int) $id);
        return ['id' => (int) $id, 'name' => $data->name];
    }

    /**
     * A group the caller may reach.
     *
     * @param int $id
     * @param caller $c
     * @param int $level
     * @return \stdClass
     */
    private function group(int $id, caller $c, int $level): \stdClass {
        global $CFG;
        require_once($CFG->dirroot . '/group/lib.php');
        $group = groups_get_group($id);
        if (!$group) {
            throw api_exception::make(404, 'not_found', 'group ' . $id);
        }
        $this->course((int) $group->courseid, $c, $level);
        return $group;
    }

    /**
     * Add or remove a member.
     *
     * @param int $groupid
     * @param int $userid
     * @param bool $add
     * @param caller $c
     * @return array
     */
    private function member(int $groupid, int $userid, bool $add, caller $c): array {
        global $DB;
        $group = $this->group($groupid, $c, $add ? features::WRITE : features::MODIFY);
        $user = self::user($userid);
        if ($add && !is_enrolled(\context_course::instance($group->courseid), $user)) {
            throw api_exception::make(409, 'not_enrolled');
        }
        $member = groups_is_member($groupid, $userid);
        if ($c->dryrun) {
            return self::preview($c, ['group' => (int) $groupid, 'userid' => $userid, 'is_member' => $member,
                'action' => $add ? 'add' : 'remove']);
        }
        if ($add && !$member) {
            groups_add_member($group, $user);
            $m = $DB->get_record('groups_members', ['groupid' => $groupid, 'userid' => $userid]);
            backups::created($c, 'groups_members', (int) $m->id);
        } else if (!$add && $member) {
            groups_remove_member($group, $user);
        }
        return ['group' => (int) $groupid, 'userid' => $userid, 'member' => $add];
    }

    /**
     * Delete a group.
     *
     * @param int $id
     * @param caller $c
     * @return array
     */
    private function group_delete(int $id, caller $c): array {
        $group = $this->group($id, $c, features::MODIFY);
        if ($c->dryrun) {
            return self::preview($c, ['action' => 'delete group', 'group' => ['id' => (int) $group->id, 'name' => $group->name]]);
        }
        groups_delete_group($group);
        return ['deleted' => ['id' => (int) $group->id, 'name' => $group->name]];
    }
}
