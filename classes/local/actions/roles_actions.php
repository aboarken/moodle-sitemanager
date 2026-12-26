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
 * Role assignments in the system, category and course contexts. Limited to chosen roles. Role definitions are never
 * changed; protected roles (manager and roles with site-wide powers) can never be given or taken.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class roles_actions extends base {
    /**
     * The actions.
     *
     * @return array
     */
    public function definitions(): array {
        $where = ['contextid' => self::int('Context id (system, a category or a course).'),
            'courseid' => self::int('Course id (instead of contextid).'),
            'categoryid' => self::int('Category id (instead of contextid).')];
        return [
            self::act(
                'roles_list',
                'roles',
                false,
                'GET',
                'roles',
                'Roles of the site with where they can be assigned and whether they are protected.',
                [],
                [],
                fn(array $p, caller $c) => $this->list($c)
            ),
            self::act(
                'roles_assignments',
                'roles',
                false,
                'GET',
                'roles/assignments',
                'Role assignments of a context, or of a user in every context.',
                $where + ['userid' => self::int('Only this user.'), 'roleid' => self::int('Only this role.')] + self::paging(),
                [],
                fn(array $p, caller $c) => $this->assignments($p, $c)
            ),
            self::act(
                'roles_assign',
                'roles',
                true,
                'POST',
                'roles/assignments',
                'Give a user a role in the system, a category or a course.',
                $where + ['userid' => self::int('User id.'), 'roleid' => self::int('Role id.')],
                ['userid', 'roleid'],
                fn(array $p, caller $c) => $this->assign($p, $c, true),
                ['undoable' => true]
            ),
            self::act(
                'roles_unassign',
                'roles',
                true,
                'DELETE',
                'roles/assignments',
                'Take a role from a user in the system, a category or a course.',
                $where + ['userid' => self::int('User id.'), 'roleid' => self::int('Role id.')],
                ['userid', 'roleid'],
                fn(array $p, caller $c) => $this->assign($p, $c, false),
                ['undoable' => true]
            ),
        ];
    }

    /**
     * The context of the parameters.
     *
     * @param array $p
     * @return \context
     */
    private static function context(array $p): \context {
        if (!empty($p['courseid'])) {
            if ((int) $p['courseid'] === (int) SITEID) {
                throw api_exception::make(403, 'site_course');
            }
            $ctx = \context_course::instance((int) $p['courseid'], IGNORE_MISSING);
        } else if (!empty($p['categoryid'])) {
            $ctx = \context_coursecat::instance((int) $p['categoryid'], IGNORE_MISSING);
        } else if (!empty($p['contextid'])) {
            $ctx = \context::instance_by_id((int) $p['contextid'], IGNORE_MISSING);
        } else {
            $ctx = \context_system::instance();
        }
        if (!$ctx) {
            throw api_exception::make(404, 'not_found', 'context');
        }
        if (!in_array((int) $ctx->contextlevel, [CONTEXT_SYSTEM, CONTEXT_COURSECAT, CONTEXT_COURSE], true)) {
            throw api_exception::make(400, 'invalid_context');
        }
        if ((int) $ctx->contextlevel === CONTEXT_COURSE && (int) $ctx->instanceid === (int) SITEID) {
            // The front page is reached by its context id too.
            throw api_exception::make(403, 'site_course');
        }
        return $ctx;
    }

    /**
     * List roles.
     *
     * @param caller $c
     * @return array
     */
    private function list(caller $c): array {
        $out = [];
        foreach (role_fix_names(get_all_roles(), null, ROLENAME_ORIGINAL) as $r) {
            if (!$this->gateway->allows_item($c, 'roles', features::READ, (string) $r->id)) {
                continue;
            }
            $out[] = [
                'id' => (int) $r->id,
                'shortname' => $r->shortname,
                'name' => $r->localname,
                'archetype' => $r->archetype,
                'contextlevels' => array_values(array_map(
                    fn($l) => \context_helper::get_level_name($l),
                    get_role_contextlevels($r->id)
                )),
                'protected' => protected_list::is_protected_role((int) $r->id),
            ];
        }
        return $out;
    }

    /**
     * List assignments.
     *
     * @param array $p
     * @param caller $c
     * @return array
     */
    private function assignments(array $p, caller $c): array {
        global $DB;
        [$limit, $offset] = self::page($p);
        $where = ['1 = 1'];
        $params = [];
        if (!empty($p['userid']) && empty($p['contextid']) && empty($p['courseid']) && empty($p['categoryid'])) {
            $where[] = 'ra.userid = :userid';
            $params['userid'] = (int) $p['userid'];
        } else {
            $ctx = self::context($p);
            $where[] = 'ra.contextid = :ctx';
            $params['ctx'] = $ctx->id;
            if (!empty($p['userid'])) {
                $where[] = 'ra.userid = :userid';
                $params['userid'] = (int) $p['userid'];
            }
        }
        if (!empty($p['roleid'])) {
            $where[] = 'ra.roleid = :roleid';
            $params['roleid'] = (int) $p['roleid'];
        }
        $roles = $this->gateway->items($c, 'roles');
        if ($roles !== null) {
            if (!$roles) {
                return ['total' => 0, 'items' => []];
            }
            [$in, $inparams] = $DB->get_in_or_equal(array_map('intval', $roles), SQL_PARAMS_NAMED);
            $where[] = "ra.roleid $in";
            $params += $inparams;
        }
        $sql = 'FROM {role_assignments} ra JOIN {role} r ON r.id = ra.roleid JOIN {user} u ON u.id = ra.userid
                WHERE ' . implode(' AND ', $where);
        $total = $DB->count_records_sql('SELECT COUNT(1) ' . $sql, $params);
        $rows = $DB->get_records_sql('SELECT ra.id, ra.roleid, ra.userid, ra.contextid, ra.component, ra.timemodified,
                                             r.shortname, u.username ' . $sql . ' ORDER BY ra.id', $params, $offset, $limit);
        $items = [];
        foreach ($rows as $r) {
            $ctx = \context::instance_by_id($r->contextid, IGNORE_MISSING);
            $items[] = ['id' => (int) $r->id, 'roleid' => (int) $r->roleid, 'role' => $r->shortname, 'userid' => (int) $r->userid,
                'username' => $r->username, 'contextid' => (int) $r->contextid,
                'context' => $ctx ? $ctx->get_context_name(true, true) : null,
                'component' => $r->component ?: null, 'time' => self::date($r->timemodified)];
        }
        return ['total' => $total, 'items' => $items];
    }

    /**
     * Assign or unassign.
     *
     * @param array $p
     * @param caller $c
     * @param bool $assign
     * @return array
     */
    private function assign(array $p, caller $c, bool $assign): array {
        global $DB;
        $roleid = (int) $p['roleid'];
        $role = self::must('role', $roleid, 'role');
        $this->gateway->require_item($c, 'roles', $assign ? features::WRITE : features::MODIFY, (string) $roleid, $role->shortname);
        if (protected_list::is_protected_role($roleid)) {
            throw api_exception::make(403, 'protected_role', $role->shortname);
        }
        $user = $DB->get_record('user', ['id' => (int) $p['userid'], 'deleted' => 0]);
        if (!$user || isguestuser($user)) {
            throw api_exception::make(404, 'not_found', 'user ' . (int) $p['userid']);
        }
        if (protected_list::is_protected_user((int) $user->id, $c->userid)) {
            throw api_exception::make(403, 'protected_user');
        }
        $ctx = self::context($p);
        if (!in_array((int) $ctx->contextlevel, array_map('intval', get_role_contextlevels($roleid)), true)) {
            throw api_exception::make(400, 'role_context', \context_helper::get_level_name($ctx->contextlevel));
        }
        $existing = $DB->get_record('role_assignments', ['roleid' => $roleid, 'userid' => $user->id, 'contextid' => $ctx->id,
            'component' => '', 'itemid' => 0]);
        if ($c->dryrun) {
            return self::preview($c, ['action' => $assign ? 'assign' : 'unassign', 'role' => $role->shortname,
                'user' => $user->username, 'context' => $ctx->get_context_name(true, true), 'already' => (bool) $existing]);
        }
        if ($assign && !$existing) {
            $id = role_assign($roleid, $user->id, $ctx->id);
            backups::created($c, 'role_assignments', (int) $id);
        } else if (!$assign && $existing) {
            backups::deleted($c, 'role_assignments', (int) $existing->id);
            role_unassign($roleid, $user->id, $ctx->id);
        }
        return ['role' => $role->shortname, 'userid' => (int) $user->id, 'contextid' => (int) $ctx->id, 'assigned' => $assign,
            'changed' => $assign ? !$existing : (bool) $existing];
    }
}
