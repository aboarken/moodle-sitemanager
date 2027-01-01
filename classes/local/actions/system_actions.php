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

use local_sitemanager\local\activity_log;
use local_sitemanager\local\api_exception;
use local_sitemanager\local\backups;
use local_sitemanager\local\caller;
use local_sitemanager\local\config_index;
use local_sitemanager\local\features;
use local_sitemanager\local\item_lists;
use local_sitemanager\local\mcp\server;
use local_sitemanager\local\settings;
use local_sitemanager\local\state;

/**
 * Actions every user of the API has: describe_site, the user's own activity log and Undo.
 *
 * @package    local_sitemanager
 * @copyright  2026 Abo Arken
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class system_actions extends base {
    /**
     * The actions.
     *
     * @return array
     */
    public function definitions(): array {
        return [
            self::act(
                'describe_site',
                'system',
                false,
                'GET',
                'site',
                'Describe this Moodle site and what you may do on it: your permissions (off, read, write, modify), what each '
                . 'is limited to, which changes need approval, and how long the API stays on. Call this first.',
                [],
                [],
                fn(array $p, caller $c) => $this->describe($c)
            ),
            self::act(
                'log_list',
                'system',
                false,
                'GET',
                'log',
                'Your own lines of the Site Manager activity log, newest first.',
                ['action' => self::str('Only this action.'), 'result' => self::str(
                    'Only this result.',
                    ['ok', 'dry_run', 'refused', 'error', 'confirm']
                )] + self::paging(),
                [],
                function (array $p, caller $c) {
                    [$limit, $offset] = self::page($p);
                    return activity_log::query(['userid' => $c->userid, 'action' => $p['action'] ?? null,
                        'result' => $p['result'] ?? null], $limit, $offset);
                }
            ),
            self::act(
                'log_get',
                'system',
                false,
                'GET',
                'log/:id',
                'One line of your activity log, with what undoing it would do.',
                ['id' => self::int('Log id.')],
                ['id'],
                function (array $p, caller $c) {
                    $r = $this->own_line((int) $p['id'], $c);
                    return activity_log::export($r) + ['undo' => backups::describe((int) $r->id)];
                }
            ),
            self::act(
                'log_restore',
                'system',
                true,
                'POST',
                'log/:id/restore',
                'Undo one of your own changes: put back everything that was backed up before it (records and settings). '
                . 'Changes that cannot be backed up, such as deleting a course, have no backups and cannot be undone.',
                ['id' => self::int('Log id of the change to undo.')],
                ['id'],
                fn(array $p, caller $c) => $this->restore((int) $p['id'], $c),
                ['confirm' => fn(array $p, caller $c) => $this->undo_needs_approval((int) $p['id'], $c), 'target' => 'id',
                    'confirmlocked' => true]
            ),
        ];
    }

    /**
     * A log line of the calling user.
     *
     * @param int $id
     * @param caller $c
     * @return \stdClass
     */
    private function own_line(int $id, caller $c): \stdClass {
        global $DB;
        $r = $DB->get_record(activity_log::TABLE, ['id' => $id]);
        if (!$r || (int) $r->userid !== $c->userid) {
            throw api_exception::make(404, 'not_found', 'log ' . $id);
        }
        return $r;
    }

    /**
     * Undo follows the approval choice of the permission it undoes.
     *
     * @param int $id
     * @param caller $c
     * @return bool
     */
    private function undo_needs_approval(int $id, caller $c): bool {
        global $DB;
        $feature = (string) $DB->get_field(activity_log::TABLE, 'feature', ['id' => $id]);
        if (!features::exists($feature)) {
            return false;
        }
        if (
            features::always_approval($feature)
                || $this->gateway->permissions->approval($c->roles, $feature) === features::APPROVAL_ALL
        ) {
            return true;
        }
        // Undoing a creation deletes what was created, with everything added to it since: confirmed like a delete.
        [$in, $params] = $DB->get_in_or_equal(backups::DELETING_TABLES, SQL_PARAMS_NAMED);
        return $DB->record_exists_select(
            backups::TABLE,
            "logid = :logid AND kind = 'created' AND restored = 0 AND tablename $in",
            $params + ['logid' => $id]
        );
    }

    /**
     * What the caller's permission is limited to is checked again for everything an undo touches, as it is now and as
     * it was: a course moved out of reach since, or a limit made narrower since, is not undone.
     *
     * @param int $logid
     * @param string $feature Permission of the change that is undone
     * @param caller $c
     */
    private function check_limits(int $logid, string $feature, caller $c): void {
        global $DB;
        foreach ($DB->get_records(backups::TABLE, ['logid' => $logid]) as $b) {
            $level = $b->kind === 'created' ? features::MODIFY : features::WRITE;
            if ($b->kind === 'config') {
                if ($feature === 'config') {
                    $entry = config_index::find($b->name, $b->plugin === '' ? 'core' : $b->plugin);
                    $this->gateway->require_item($c, 'config', $level, (string) ($entry['page'] ?? ''));
                }
                continue;
            }
            $table = (string) $b->tablename;
            $old = $b->data === null ? [] : (array) json_decode($b->data, true);
            $now = (array) ($DB->get_record($table, ['id' => $b->recordid]) ?: []);
            if ($feature === 'database') {
                $this->gateway->require_item($c, 'database', $level, $table);
                continue;
            }
            if ($feature === 'tasks' && $table === 'task_scheduled') {
                foreach (array_filter([$old['classname'] ?? null, $now['classname'] ?? null]) as $classname) {
                    $this->gateway->require_item($c, 'tasks', $level, (string) $classname);
                }
                continue;
            }
            if ($feature === 'cohorts') {
                $cohortid = $table === 'cohort' ? (int) $b->recordid : (int) ($old['cohortid'] ?? $now['cohortid'] ?? 0);
                if ($cohortid) {
                    $this->gateway->require_item($c, 'cohorts', $level, (string) $cohortid);
                }
                continue;
            }
            if ($feature === 'users' && $table === 'user') {
                foreach (array_filter([$old['auth'] ?? null, $now['auth'] ?? null]) as $auth) {
                    $this->gateway->require_item($c, 'users', $level, (string) $auth, 'auth ' . $auth);
                }
                continue;
            }
            if (features::kind($feature) !== 'categories') {
                continue;
            }
            // Categories, courses, content, enrolments and groups: the category the record is in, now and before.
            foreach ([$old, $now] as $row) {
                $categoryid = self::category_of($table, (int) $b->recordid, $row);
                if ($categoryid > 0) {
                    $this->gateway->require_category($c, $feature, $level, $categoryid);
                }
            }
            if ($table === 'course_categories' && $b->kind === 'created' && $now) {
                // A category that holds courses or categories by now is not deleted by an undo.
                if (
                    $DB->record_exists('course', ['category' => $b->recordid])
                        || $DB->record_exists('course_categories', ['parent' => $b->recordid])
                ) {
                    throw api_exception::make(409, 'undo_not_empty', 'category ' . $b->recordid);
                }
            }
        }
    }

    /**
     * The course category a backed-up record belongs to (0 when it has none).
     *
     * @param string $table
     * @param int $id
     * @param array $row
     * @return int
     */
    private static function category_of(string $table, int $id, array $row): int {
        global $DB;
        if (!$row) {
            return 0;
        }
        if ($table === 'course_categories') {
            return $id;
        }
        if ($table === 'course') {
            return (int) ($row['category'] ?? 0);
        }
        $courseid = (int) ($row['course'] ?? $row['courseid'] ?? 0);
        if (!$courseid && $table === 'user_enrolments' && !empty($row['enrolid'])) {
            $courseid = (int) $DB->get_field('enrol', 'courseid', ['id' => $row['enrolid']]);
        }
        if (!$courseid && $table === 'groups_members' && !empty($row['groupid'])) {
            $courseid = (int) $DB->get_field('groups', 'courseid', ['id' => $row['groupid']]);
        }
        if (!$courseid && $table === 'role_assignments' && !empty($row['contextid'])) {
            $context = \context::instance_by_id((int) $row['contextid'], IGNORE_MISSING);
            $coursecontext = $context ? $context->get_course_context(false) : false;
            $courseid = $coursecontext ? (int) $coursecontext->instanceid : 0;
        }
        return $courseid ? (int) $DB->get_field('course', 'category', ['id' => $courseid]) : 0;
    }

    /**
     * Undo a change.
     *
     * @param int $id
     * @param caller $c
     * @return array
     */
    private function restore(int $id, caller $c): array {
        global $DB;
        $r = $this->own_line($id, $c);
        if (!features::exists($r->feature)) {
            // A line that belongs to no permission cannot be checked, so it is never undone through the API.
            throw api_exception::make(403, 'undo_not_allowed');
        }
        // Undoing a creation deletes, so it needs Modify.
        $deletes = $DB->record_exists(backups::TABLE, ['logid' => $id, 'kind' => 'created']);
        $this->gateway->require_feature($c, $r->feature, $deletes ? features::MODIFY : features::WRITE);
        // The undo is logged under the permission of the change it undoes, so undoing it again is checked the same way.
        $c->logfeature = (string) $r->feature;
        $this->check_limits($id, (string) $r->feature, $c);
        $done = backups::restore_log($id, $c, (string) $r->feature);
        return ['log_id' => $id, 'restored' => $done, 'dry_run' => $c->dryrun];
    }

    /**
     * Everything the AI needs to know before it starts.
     *
     * @param caller $c
     * @return array
     */
    private function describe(caller $c): array {
        global $CFG, $SITE;
        $perms = [];
        foreach (features::keys() as $f) {
            $level = $this->gateway->permissions->mode($c->roles, $f);
            if ($level === features::OFF) {
                continue;
            }
            $items = $this->gateway->items($c, $f, features::READ);
            $perms[$f] = [
                'position' => features::level_name($level),
                'risk' => features::risk($f),
                'limited_to' => $items === null ? 'all' : item_lists::labels($f, $items),
                'approval' => $level >= features::WRITE ? (features::always_approval($f) ? 'always'
                    : $this->gateway->permissions->approval($c->roles, $f)) : null,
                'description' => get_string('feature_' . $f . '_desc', 'local_sitemanager'),
            ];
            // When the permission (or the role that gives it) turns itself off.
            $ends = $this->gateway->permissions->on_until($c->roles, $f);
            if ($ends > 0) {
                $perms[$f]['on_until'] = gmdate('c', $ends);
            }
        }
        $tools = [];
        foreach ($this->gateway->catalog->all() as $def) {
            if ($this->gateway->is_listed($def, $c)) {
                $tools[] = $def->name;
            }
        }
        $until = state::until();
        return [
            'site' => [
                'name' => format_string($SITE->fullname),
                'url' => $CFG->wwwroot,
                'moodle_release' => $CFG->release,
                'moodle_version' => $CFG->version,
                'language' => $CFG->lang,
                'timezone' => \core_date::get_server_timezone(),
                'theme' => $CFG->theme,
            ],
            'you' => ['userid' => $c->userid, 'username' => $c->username],
            'site_manager' => [
                'version' => server::release(),
                'api_on_until' => $until > 0 ? gmdate('c', $until) : 'until turned off',
                'confirmation' => settings::confirmation_mode() === settings::MODE_CODE
                    ? 'Repeat the request with the confirm code (valid 5 minutes).'
                    : 'An administrator approves the request in Site Manager > Approvals; then repeat it with the confirm code.',
                'rate_limit_per_minute' => settings::rate_limit(),
            ],
            'permissions' => $perms ?: new \stdClass(),
            'tools' => $tools,
            'notes' => [
                'Every write accepts dry_run: true to see exactly what would change.',
                'Every change is logged; changes that are backed up can be undone with log_restore.',
                'Site administrators, your own account and protected roles cannot be changed.',
            ],
        ];
    }
}
