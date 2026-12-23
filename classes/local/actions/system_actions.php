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
use local_sitemanager\local\features;
use local_sitemanager\local\item_lists;
use local_sitemanager\local\mcp\server;
use local_sitemanager\local\settings;
use local_sitemanager\local\state;

/**
 * Actions every user of the API has: describe_site, the user's own activity log and Undo.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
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
                ['confirm' => fn(array $p, caller $c) => $this->undo_needs_approval((int) $p['id'], $c), 'target' => 'id']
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
        return features::always_approval($feature)
            || $this->gateway->permissions->approval($c->roles, $feature) === features::APPROVAL_ALL;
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
