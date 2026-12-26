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

/**
 * Cohorts (site-wide groups of users) and their members. Limited to chosen cohorts.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class cohorts_actions extends base {
    /**
     * The actions.
     *
     * @return array
     */
    public function definitions(): array {
        $data = self::obj('Fields: name, idnumber, description, visible (0/1), categoryid (0 = system cohort).');
        $id = ['id' => self::int('Cohort id.')];
        return [
            self::act(
                'cohorts_list',
                'cohorts',
                false,
                'GET',
                'cohorts',
                'Cohorts you may reach, with their number of members.',
                ['search' => self::str('Name or idnumber contains.')] + self::paging(),
                [],
                fn(array $p, caller $c) => $this->list($p, $c)
            ),
            self::act(
                'cohorts_get',
                'cohorts',
                false,
                'GET',
                'cohorts/:id',
                'One cohort with its members.',
                $id + self::paging(),
                ['id'],
                fn(array $p, caller $c) => $this->get($p, $c)
            ),
            self::act(
                'cohorts_create',
                'cohorts',
                true,
                'POST',
                'cohorts',
                'Create a cohort. Needs the permission without a limit.',
                ['data' => $data],
                ['data'],
                fn(array $p, caller $c) => $this->create($p['data'], $c),
                ['undoable' => true]
            ),
            self::act(
                'cohorts_update',
                'cohorts',
                true,
                'PATCH',
                'cohorts/:id',
                'Change a cohort (only the fields you send).',
                $id + ['data' => $data],
                ['id', 'data'],
                fn(array $p, caller $c) => $this->update((int) $p['id'], $p['data'], $c),
                ['undoable' => true]
            ),
            self::act(
                'cohorts_delete',
                'cohorts',
                true,
                'DELETE',
                'cohorts/:id',
                'Delete a cohort. Users enrolled in courses through it lose those enrolments.',
                $id,
                ['id'],
                fn(array $p, caller $c) => $this->delete((int) $p['id'], $c),
                ['confirm' => true, 'destructive' => true]
            ),
            self::act(
                'cohorts_add_member',
                'cohorts',
                true,
                'POST',
                'cohorts/:id/members',
                'Add a user to a cohort.',
                $id + ['userid' => self::int('User id.')],
                ['id', 'userid'],
                fn(array $p, caller $c) => $this->member((int) $p['id'], (int) $p['userid'], true, $c),
                ['undoable' => true]
            ),
            self::act(
                'cohorts_remove_member',
                'cohorts',
                true,
                'DELETE',
                'cohorts/:id/members/:userid',
                'Remove a user from a cohort.',
                $id + ['userid' => self::int('User id.')],
                ['id', 'userid'],
                fn(array $p, caller $c) => $this->member((int) $p['id'], (int) $p['userid'], false, $c)
            ),
        ];
    }

    /**
     * A cohort the caller may reach.
     *
     * @param int $id
     * @param caller $c
     * @param int $level
     * @return \stdClass
     */
    private function cohort(int $id, caller $c, int $level): \stdClass {
        global $CFG;
        require_once($CFG->dirroot . '/cohort/lib.php');
        $cohort = self::must('cohort', $id, 'cohort');
        $this->gateway->require_item($c, 'cohorts', $level, (string) $id, $cohort->name);
        return $cohort;
    }

    /**
     * A cohort as the API shows it.
     *
     * @param \stdClass $r
     * @return array
     */
    private static function export(\stdClass $r): array {
        global $DB;
        $ctx = \context::instance_by_id($r->contextid, IGNORE_MISSING);
        return [
            'id' => (int) $r->id,
            'name' => $r->name,
            'idnumber' => $r->idnumber,
            'description' => $r->description,
            'visible' => (int) $r->visible,
            'component' => $r->component,
            'categoryid' => ($ctx && $ctx->contextlevel == CONTEXT_COURSECAT) ? (int) $ctx->instanceid : 0,
            'members' => $DB->count_records('cohort_members', ['cohortid' => $r->id]),
        ];
    }

    /**
     * List cohorts.
     *
     * @param array $p
     * @param caller $c
     * @return array
     */
    private function list(array $p, caller $c): array {
        global $DB;
        [$limit, $offset] = self::page($p);
        $where = ['1 = 1'];
        $params = [];
        $items = $this->gateway->items($c, 'cohorts');
        if ($items !== null) {
            if (!$items) {
                return ['total' => 0, 'items' => []];
            }
            [$in, $inparams] = $DB->get_in_or_equal(array_map('intval', $items), SQL_PARAMS_NAMED);
            $where[] = "id $in";
            $params += $inparams;
        }
        if (!empty($p['search'])) {
            $where[] = '(' . $DB->sql_like('name', ':s1', false) . ' OR ' . $DB->sql_like('idnumber', ':s2', false) . ')';
            $params['s1'] = $params['s2'] = '%' . $DB->sql_like_escape($p['search']) . '%';
        }
        $sql = implode(' AND ', $where);
        return ['total' => $DB->count_records_select('cohort', $sql, $params),
            'items' => array_values(array_map(
                [self::class, 'export'],
                $DB->get_records_select('cohort', $sql, $params, 'name', '*', $offset, $limit)
            ))];
    }

    /**
     * One cohort with members.
     *
     * @param array $p
     * @param caller $c
     * @return array
     */
    private function get(array $p, caller $c): array {
        global $DB;
        $cohort = $this->cohort((int) $p['id'], $c, features::READ);
        [$limit, $offset] = self::page($p, 100, 1000);
        $members = $DB->get_records_sql('SELECT u.id, u.username, u.firstname, u.lastname, u.email
                                           FROM {cohort_members} cm JOIN {user} u ON u.id = cm.userid
                                          WHERE cm.cohortid = ? ORDER BY u.lastname, u.firstname', [$cohort->id], $offset, $limit);
        return self::export($cohort) + ['member_list' => array_values(array_map(fn($u) => ['userid' => (int) $u->id,
            'username' => $u->username, 'fullname' => trim($u->firstname . ' ' . $u->lastname), 'email' => $u->email], $members))];
    }

    /**
     * Clean the data of a cohort.
     *
     * @param array $data
     * @return array
     */
    private static function clean(array $data): array {
        global $DB;
        $data = \local_sitemanager\local\html::clean_fields(
            self::only($data, ['name', 'idnumber', 'description', 'visible', 'categoryid']),
            ['description']
        );
        foreach (['name', 'idnumber'] as $text) {
            if (isset($data[$text])) {
                if (!is_scalar($data[$text])) {
                    throw api_exception::make(400, 'invalid_parameter', (object) ['name' => $text, 'type' => 'text']);
                }
                // The ID number is shown in lists as it is stored, so it holds no markup.
                $data[$text] = trim(clean_param((string) $data[$text], PARAM_TEXT));
            }
        }
        if (isset($data['visible'])) {
            $data['visible'] = (int) (bool) $data['visible'];
        }
        if (array_key_exists('categoryid', $data)) {
            $cat = (int) $data['categoryid'];
            if ($cat > 0 && !$DB->record_exists('course_categories', ['id' => $cat])) {
                throw api_exception::make(404, 'not_found', 'category ' . $cat);
            }
            $data['contextid'] = $cat > 0 ? \context_coursecat::instance($cat)->id : \context_system::instance()->id;
            unset($data['categoryid']);
        }
        return $data;
    }

    /**
     * Create a cohort.
     *
     * @param array $data
     * @param caller $c
     * @return array
     */
    private function create(array $data, caller $c): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/cohort/lib.php');
        $this->require_unlimited($c, 'cohorts', features::WRITE, 'new cohort');
        $data = self::clean($data);
        if (empty($data['name'])) {
            throw api_exception::make(400, 'missing_parameter', 'data.name');
        }
        if (!empty($data['idnumber']) && $DB->record_exists('cohort', ['idnumber' => $data['idnumber']])) {
            throw api_exception::make(409, 'duplicate', 'idnumber ' . $data['idnumber']);
        }
        $data += ['contextid' => \context_system::instance()->id, 'idnumber' => '', 'description' => ''];
        if ($c->dryrun) {
            return self::preview($c, ['action' => 'create cohort', 'data' => $data]);
        }
        $id = cohort_add_cohort((object) $data);
        backups::created($c, 'cohort', (int) $id);
        return self::export($DB->get_record('cohort', ['id' => $id]));
    }

    /**
     * Change a cohort.
     *
     * @param int $id
     * @param array $data
     * @param caller $c
     * @return array
     */
    private function update(int $id, array $data, caller $c): array {
        global $DB;
        $cohort = $this->cohort($id, $c, features::WRITE);
        $data = self::clean($data);
        if (
            !empty($data['idnumber'])
            && $DB->record_exists_select('cohort', 'idnumber = ? AND id <> ?', [$data['idnumber'], $id])
        ) {
            throw api_exception::make(409, 'duplicate', 'idnumber ' . $data['idnumber']);
        }
        if ($c->dryrun) {
            return self::preview($c, ['before' => array_intersect_key((array) $cohort, $data), 'after' => $data]);
        }
        backups::record($c, 'cohort', $id);
        cohort_update_cohort((object) array_merge((array) $cohort, $data));
        return self::export($DB->get_record('cohort', ['id' => $id]));
    }

    /**
     * Delete a cohort.
     *
     * @param int $id
     * @param caller $c
     * @return array
     */
    private function delete(int $id, caller $c): array {
        $cohort = $this->cohort($id, $c, features::MODIFY);
        $info = self::export($cohort);
        if ($c->dryrun) {
            return self::preview($c, ['action' => 'delete cohort', 'cohort' => $info]);
        }
        cohort_delete_cohort($cohort);
        return ['deleted' => $info];
    }

    /**
     * Add or remove a member.
     *
     * @param int $id
     * @param int $userid
     * @param bool $add
     * @param caller $c
     * @return array
     */
    private function member(int $id, int $userid, bool $add, caller $c): array {
        global $DB;
        $cohort = $this->cohort($id, $c, $add ? features::WRITE : features::MODIFY);
        if (!$DB->record_exists('user', ['id' => $userid, 'deleted' => 0])) {
            throw api_exception::make(404, 'not_found', 'user ' . $userid);
        }
        if (\local_sitemanager\local\protected_list::is_protected_user($userid, $c->userid)) {
            throw api_exception::make(403, 'protected_user');
        }
        $member = $DB->record_exists('cohort_members', ['cohortid' => $id, 'userid' => $userid]);
        if ($c->dryrun) {
            return self::preview($c, ['cohort' => $id, 'userid' => $userid, 'is_member' => $member,
                'action' => $add ? 'add' : 'remove']);
        }
        if ($add && !$member) {
            cohort_add_member($cohort->id, $userid);
            $m = $DB->get_record('cohort_members', ['cohortid' => $id, 'userid' => $userid]);
            backups::created($c, 'cohort_members', (int) $m->id);
        } else if (!$add && $member) {
            cohort_remove_member($cohort->id, $userid);
        }
        return ['cohort' => $id, 'userid' => $userid, 'member' => $add];
    }
}
