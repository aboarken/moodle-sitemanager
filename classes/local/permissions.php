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
 * Permissions per role: the position of each permission (Off, Read, Write, Modify), the items and the actions it is
 * limited to, how long it stays on and which changes need approval.
 *
 * Role id 0 stands for the site administrators (who may have no role at all in Moodle).
 * A user gets, for each permission, the highest position of all their roles in the system context.
 *
 * Least privilege, under the master switch:
 * - every role has its own switch and is off until an administrator turns it on, for a time or until turned off;
 * - a permission can be limited to the actions that are ticked, and then reaches no further than the highest of them;
 * - a permission can turn itself off after a time while the rest of the role stays on.
 *
 * @package    local_sitemanager
 * @copyright  2026 Abo Arken
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class permissions {
    /** @var int The pseudo role of site administrators. */
    public const ADMINS = 0;

    /** @var int[] Time limits offered for a role and for a permission, in seconds (0 = until turned off). */
    public const DURATIONS = [3600, 14400, 86400, 604800, 0];

    /** @var int Days without use after which a permission is pointed out as unused. */
    public const UNUSED_DAYS = 30;

    /** @var array<int, array<string, \stdClass>>|null What counts now, by role and permission. */
    private ?array $rows = null;

    /** @var array<int, array<string, \stdClass>>|null Everything that is stored, by role and permission. */
    private ?array $raw = null;

    /** @var array<int, \stdClass>|null The switch of each role. */
    private ?array $switches = null;

    /** @var catalog|null The actions, to know which position each one needs. */
    private ?catalog $catalog = null;

    /**
     * Give the catalog of actions (the gateway does, so that one catalog is built per request).
     *
     * @param catalog $catalog
     */
    public function set_catalog(catalog $catalog): void {
        $this->catalog = $catalog;
    }

    /**
     * The position each action of a permission needs: name => Read, Write or Modify.
     *
     * @param string $feature
     * @return array<string, int>
     */
    public function action_levels(string $feature): array {
        if ($this->catalog === null) {
            $this->catalog = (new gateway())->catalog;
        }
        $out = [];
        foreach ($this->catalog->of_feature($feature) as $def) {
            $out[$def->name] = $def->base_level();
        }
        return $out;
    }

    /**
     * Load every row once per request.
     *
     * @return array<int, array<string, \stdClass>>
     */
    private function rows(): array {
        global $DB;
        if ($this->rows !== null) {
            return $this->rows;
        }
        $now = time();
        $this->rows = [];
        $this->raw = [];
        foreach ($DB->get_records('local_sitemanager_perm') as $r) {
            if (!features::exists($r->feature)) {
                continue;
            }
            $r->level = min((int) $r->level, features::max($r->feature));
            $r->itemlist = ($r->items === null || $r->items === '')
                ? null : array_map('strval', (array) json_decode($r->items, true));
            $r->actionlist = self::decode_actions($r->actions ?? null);
            $r->timeuntil = (int) ($r->timeuntil ?? 0);
            $r->expired = $r->timeuntil > 0 && $r->timeuntil <= $now;
            $this->raw[(int) $r->roleid][$r->feature] = $r;

            // What counts: the role is on, the permission's time is not over, and a permission limited to some
            // actions reaches no further than the highest of them.
            if ($r->expired || !$this->role_is_on((int) $r->roleid)) {
                continue;
            }
            $e = clone $r;
            if ($e->actionlist !== null) {
                $levels = array_intersect_key($this->action_levels($r->feature), array_flip($e->actionlist));
                $e->level = min($e->level, $levels ? max($levels) : features::OFF);
            }
            if ($e->level > features::OFF) {
                $this->rows[(int) $r->roleid][$r->feature] = $e;
            }
        }
        return $this->rows;
    }

    /**
     * The stored list of allowed actions: null means every action.
     *
     * @param string|null $stored
     * @return string[]|null
     */
    private static function decode_actions(?string $stored): ?array {
        if ($stored === null || $stored === '') {
            return null;
        }
        $list = json_decode($stored, true);
        // A damaged list allows nothing rather than everything.
        return is_array($list) ? array_values(array_map('strval', $list)) : [];
    }

    /**
     * One permission of a role as it counts now (null when it gives nothing: off, its time is over, or its role
     * is off).
     *
     * @param int $roleid
     * @param string $feature
     * @return \stdClass|null
     */
    private function effective(int $roleid, string $feature): ?\stdClass {
        return $this->rows()[$roleid][$feature] ?? null;
    }

    // The switch of each role.

    /**
     * Load the switches once per request.
     *
     * @return array<int, \stdClass>
     */
    private function switches(): array {
        global $DB;
        if ($this->switches === null) {
            $this->switches = [];
            foreach ($DB->get_records('local_sitemanager_role') as $r) {
                $this->switches[(int) $r->roleid] = $r;
            }
        }
        return $this->switches;
    }

    /**
     * The switch of a role: whether it is on now, until when (0 = until turned off) and since when.
     *
     * @param int $roleid
     * @return array{on: bool, enabled: bool, until: int, since: int, expired: bool}
     */
    public function role_state(int $roleid): array {
        $r = $this->switches()[$roleid] ?? null;
        $enabled = $r && (int) $r->enabled === 1;
        $until = $r ? (int) $r->timeuntil : 0;
        $expired = $enabled && $until > 0 && $until <= time();
        return ['on' => $enabled && !$expired, 'enabled' => $enabled, 'until' => $until,
            'since' => $r ? (int) $r->timeon : 0, 'expired' => $expired];
    }

    /**
     * Whether a role is on now.
     *
     * @param int $roleid
     * @return bool
     */
    public function role_is_on(int $roleid): bool {
        return $this->role_state($roleid)['on'];
    }

    /**
     * Turn a role on, or change its time limit while it is on (the limit counts from now).
     *
     * @param int $roleid
     * @param int $seconds 0 = until turned off
     */
    public function turn_role_on(int $roleid, int $seconds = 0): void {
        $was = $this->role_is_on($roleid);
        $this->write_switch($roleid, 1, $seconds > 0 ? time() + $seconds : 0, $was ? null : time());
    }

    /**
     * Turn a role off. Its permissions are kept for the next time.
     *
     * @param int $roleid
     */
    public function turn_role_off(int $roleid): void {
        $this->write_switch($roleid, 0, 0, null);
    }

    /**
     * Store the switch of a role.
     *
     * @param int $roleid
     * @param int $enabled
     * @param int $until
     * @param int|null $timeon When it was turned on; null keeps the stored time
     */
    private function write_switch(int $roleid, int $enabled, int $until, ?int $timeon): void {
        global $DB, $USER;
        $existing = $DB->get_record('local_sitemanager_role', ['roleid' => $roleid]);
        $record = (object) [
            'roleid' => $roleid,
            'enabled' => $enabled,
            'timeuntil' => $until,
            'timeon' => $timeon ?? ($existing ? (int) $existing->timeon : 0),
            'usermodified' => (int) ($USER->id ?? 0),
            'timemodified' => time(),
        ];
        if ($existing) {
            $record->id = $existing->id;
            $DB->update_record('local_sitemanager_role', $record);
        } else {
            $DB->insert_record('local_sitemanager_role', $record);
        }
        $this->reset();
    }

    /**
     * Whether one of the roles allows an action: the role is on, its permission reaches the position the call needs,
     * and the action is ticked (or the permission is not limited to some actions).
     *
     * @param int[] $roles
     * @param string $feature
     * @param string $action
     * @param int $level
     * @return bool
     */
    public function allows_action(array $roles, string $feature, string $action, int $level): bool {
        foreach ($roles as $roleid) {
            $r = $this->effective((int) $roleid, $feature);
            if ($r && (int) $r->level >= $level && ($r->actionlist === null || in_array($action, $r->actionlist, true))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether one of the roles has a permission set at all, whatever its switch and time limits say. Tells a user
     * whose roles are switched off from a user who was given nothing.
     *
     * @param int[] $roles
     * @return bool
     */
    public function has_configured(array $roles): bool {
        $this->rows();
        foreach ($roles as $roleid) {
            foreach ($this->raw[(int) $roleid] ?? [] as $r) {
                if ((int) $r->level > features::OFF && !$r->expired && !$this->role_is_on((int) $roleid)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * When a permission of a set of roles turns itself off: the latest end among the roles that give it, 0 when one
     * of them has no end (the role's own time limit counts too).
     *
     * @param int[] $roles
     * @param string $feature
     * @return int
     */
    public function on_until(array $roles, string $feature): int {
        $latest = -1;
        foreach ($roles as $roleid) {
            $r = $this->effective((int) $roleid, $feature);
            if (!$r) {
                continue;
            }
            $ends = array_filter([(int) $r->timeuntil, $this->role_state((int) $roleid)['until']]);
            if (!$ends) {
                return 0;
            }
            $latest = max($latest, min($ends));
        }
        return max(0, $latest);
    }

    /**
     * Forget the loaded rows (after a change).
     */
    public function reset(): void {
        $this->rows = null;
        $this->raw = null;
        $this->switches = null;
    }

    /**
     * The roles that count for a user: their roles in the system context, and 0 for a site administrator.
     *
     * @param int $userid
     * @return int[]
     */
    public static function user_roles(int $userid): array {
        $roles = [];
        foreach (get_user_roles(\context_system::instance(), $userid, false) as $ra) {
            $roles[] = (int) $ra->roleid;
        }
        if (is_siteadmin($userid)) {
            $roles[] = self::ADMINS;
        }
        // The default role of every logged-in user counts too: it is a role every user has.
        $default = (int) get_config('core', 'defaultuserroleid');
        if ($default > 0) {
            $roles[] = $default;
        }
        return array_values(array_unique($roles));
    }

    /**
     * One permission of a role as it is stored (for the Permissions screen), whatever the switches and time
     * limits say: see the fields expired, timeuntil, itemlist and actionlist.
     *
     * @param int $roleid
     * @param string $feature
     * @return \stdClass|null
     */
    public function row(int $roleid, string $feature): ?\stdClass {
        $this->rows();
        return $this->raw[$roleid][$feature] ?? null;
    }

    /**
     * The position of a permission for a set of roles.
     *
     * @param int[] $roles
     * @param string $feature
     * @return int
     */
    public function mode(array $roles, string $feature): int {
        $best = features::OFF;
        foreach ($roles as $roleid) {
            $r = $this->effective((int) $roleid, $feature);
            if ($r) {
                $best = max($best, (int) $r->level);
            }
        }
        return $best;
    }

    /**
     * The position of a permission for one item (a role that limits the permission counts only for its items).
     *
     * @param int[] $roles
     * @param string $feature
     * @param string|string[] $item One item, or several of which one is enough (a category and its parents)
     * @return int
     */
    public function mode_for(array $roles, string $feature, string|array $item): int {
        $items = array_map('strval', (array) $item);
        $best = features::OFF;
        foreach ($roles as $roleid) {
            $r = $this->effective((int) $roleid, $feature);
            if (!$r) {
                continue;
            }
            if ($r->itemlist === null || array_intersect($items, $r->itemlist)) {
                $best = max($best, (int) $r->level);
            }
        }
        return $best;
    }

    /**
     * The items a set of roles may reach at a position: null means all.
     *
     * @param int[] $roles
     * @param string $feature
     * @param int $level
     * @return string[]|null
     */
    public function items(array $roles, string $feature, int $level = features::READ): ?array {
        $out = [];
        $any = false;
        foreach ($roles as $roleid) {
            $r = $this->effective((int) $roleid, $feature);
            if (!$r || (int) $r->level < $level) {
                continue;
            }
            $any = true;
            if ($r->itemlist === null) {
                return null;
            }
            $out = array_merge($out, $r->itemlist);
        }
        return $any ? array_values(array_unique($out)) : [];
    }

    /**
     * What needs approval: the strictest choice of the roles that give the permission from Write up.
     *
     * @param int[] $roles
     * @param string $feature
     * @return string
     */
    public function approval(array $roles, string $feature): string {
        $rank = [features::APPROVAL_NONE => 0, features::APPROVAL_RISKY => 1, features::APPROVAL_ALL => 2];
        $best = null;
        foreach ($roles as $roleid) {
            $r = $this->effective((int) $roleid, $feature);
            if (!$r || (int) $r->level < features::WRITE) {
                continue;
            }
            $a = isset($rank[$r->approval]) ? $r->approval : features::APPROVAL_RISKY;
            if ($best === null || $rank[$a] > $rank[$best]) {
                $best = $a;
            }
        }
        return $best ?? features::APPROVAL_RISKY;
    }

    /**
     * Whether a set of roles has at least one permission on.
     *
     * @param int[] $roles
     * @return bool
     */
    public function has_any(array $roles): bool {
        foreach ($roles as $roleid) {
            foreach ($this->rows()[(int) $roleid] ?? [] as $r) {
                if ((int) $r->level > features::OFF) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * The roles that have at least one permission on.
     *
     * @return int[]
     */
    public function roles_with_access(): array {
        $out = [];
        foreach ($this->rows() as $roleid => $rows) {
            foreach ($rows as $r) {
                if ((int) $r->level > features::OFF) {
                    $out[] = (int) $roleid;
                    break;
                }
            }
        }
        return $out;
    }

    /**
     * Save one permission of a role.
     *
     * @param int $roleid
     * @param string $feature
     * @param int $level
     * @param string[]|null $items null for all
     * @param string $approval
     * @param string[]|null|false $actions The allowed actions, null for all, false to keep what is stored
     * @param int|null $timeuntil When it turns itself off (0 = never), null to keep what is stored
     */
    public function save(
        int $roleid,
        string $feature,
        int $level,
        ?array $items,
        string $approval,
        array|null|false $actions = false,
        ?int $timeuntil = null
    ): void {
        global $DB, $USER;
        if (!features::exists($feature)) {
            throw new \coding_exception('Unknown permission ' . $feature);
        }
        $level = max(features::OFF, min($level, features::max($feature)));
        if (!in_array($approval, [features::APPROVAL_RISKY, features::APPROVAL_ALL, features::APPROVAL_NONE], true)) {
            $approval = features::APPROVAL_RISKY;
        }
        $existing = $DB->get_record('local_sitemanager_perm', ['roleid' => $roleid, 'feature' => $feature]);
        if ($actions === false) {
            $actions = $existing ? self::decode_actions($existing->actions) : null;
        }
        if ($actions !== null) {
            // A saved list never keeps an action its position does not allow, or one that does not exist.
            $allowed = array_filter($this->action_levels($feature), fn(int $needs) => $needs <= $level);
            $actions = array_values(array_intersect(array_unique(array_map('strval', $actions)), array_keys($allowed)));
        }
        $record = (object) [
            'roleid' => $roleid,
            'feature' => $feature,
            'level' => $level,
            'items' => $items === null ? null : json_encode(array_values(array_unique(array_map('strval', $items)))),
            'actions' => $actions === null ? null : json_encode($actions),
            'timeuntil' => $timeuntil ?? ($existing ? (int) $existing->timeuntil : 0),
            'approval' => $approval,
            'usermodified' => (int) ($USER->id ?? 0),
            'timemodified' => time(),
        ];
        if ($level === features::OFF) {
            $record->timeuntil = 0;
        }
        if ($existing) {
            $record->id = $existing->id;
            // The time a permission was last widened or turned on is kept when nothing that matters changed, so that
            // "not used for 30 days" is counted from then.
            if (
                (int) $existing->level === $level && $existing->items === $record->items
                    && $existing->actions === $record->actions && (int) $existing->timeuntil === $record->timeuntil
            ) {
                $record->timemodified = (int) $existing->timemodified;
            }
            $DB->update_record('local_sitemanager_perm', $record);
        } else {
            $DB->insert_record('local_sitemanager_perm', $record);
        }
        $this->reset();
    }

    /**
     * Whether a change of a role's permission widens what it allows: a higher position, turning it on (also after its
     * time was over), more items, more actions, or a longer or no time limit.
     *
     * @param int $roleid
     * @param string $feature
     * @param int $level
     * @param string[]|null $items
     * @param string[]|null|false $actions false when the actions are not changed
     * @param int|null $timeuntil null when the time limit is not changed
     * @return bool
     */
    public function widens(
        int $roleid,
        string $feature,
        int $level,
        ?array $items,
        array|null|false $actions = false,
        ?int $timeuntil = null
    ): bool {
        $r = $this->row($roleid, $feature);
        $old = ($r && !$r->expired) ? (int) $r->level : features::OFF;
        if ($level > $old) {
            return true;
        }
        if ($level === features::OFF) {
            return false;
        }
        $olditems = $r ? $r->itemlist : [];
        if ($items === null && $olditems !== null) {
            return true;
        }
        if ($items !== null && $olditems !== null && array_diff(array_map('strval', $items), $olditems)) {
            return true;
        }
        if ($actions !== false) {
            $oldactions = $r ? $r->actionlist : [];
            if ($actions === null && $oldactions !== null) {
                return true;
            }
            if ($actions !== null && $oldactions !== null && array_diff(array_map('strval', $actions), $oldactions)) {
                return true;
            }
        }
        if ($timeuntil !== null) {
            $oldtime = $r ? (int) $r->timeuntil : 0;
            // No limit where there was one, or a later end.
            if (($timeuntil === 0 && $oldtime !== 0) || ($timeuntil !== 0 && $oldtime !== 0 && $timeuntil > $oldtime)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether a role holds, on any position, a permission that only a site administrator may give (with their
     * password): turning such a role on is theirs to do too.
     *
     * @param int $roleid
     * @return bool
     */
    public function holds_protected(int $roleid): bool {
        foreach (features::PASSWORD_PROTECTED as $feature) {
            $r = $this->row($roleid, $feature);
            if ($r && (int) $r->level > features::OFF && !$r->expired) {
                return true;
            }
        }
        return false;
    }

    /**
     * Permissions of a role that were not used, from the activity log: not used at all since they were given (turn
     * them off), or only read while they allow more (lower them to Read). Counted from the later of the time the
     * permission was last widened and the time the role was turned on, and only once that is 30 days ago. A dry run
     * counts as use. Never when the log is kept for less than 30 days.
     *
     * @param int $roleid
     * @param int[] $userids The users who hold the role
     * @return array<string, string> permission => 'off' or 'read'
     */
    public function unused(int $roleid, array $userids): array {
        global $DB;
        $out = [];
        $state = $this->role_state($roleid);
        if (!$state['on'] || !$userids || settings::log_days() < self::UNUSED_DAYS) {
            return $out;
        }
        $now = time();
        [$in, $inparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'u');
        foreach (features::keys() as $feature) {
            $r = $this->effective($roleid, $feature);
            if (!$r) {
                continue;
            }
            $since = max((int) $r->timemodified, $state['since']);
            if ($now - $since < self::UNUSED_DAYS * DAYSECS) {
                continue;
            }
            $used = $DB->get_fieldset_sql(
                "SELECT DISTINCT action FROM {local_sitemanager_log}
                  WHERE feature = :feature AND timecreated >= :since AND result IN ('ok', 'dry_run') AND userid $in",
                ['feature' => $feature, 'since' => $since] + $inparams
            );
            if (!$used) {
                $out[$feature] = 'off';
                continue;
            }
            $levels = array_intersect_key($this->action_levels($feature), array_flip($used));
            if ((int) $r->level > features::READ && $levels && max($levels) <= features::READ) {
                $out[$feature] = 'read';
            }
        }
        return $out;
    }

    /**
     * The settings after installation: the site administrators may read site information and the health check, once
     * an administrator turns their role on. Nothing is on after installation.
     */
    public static function install_defaults(): void {
        $p = new self();
        foreach (features::ADMIN_DEFAULTS as $feature => $level) {
            $p->save(self::ADMINS, $feature, $level, null, features::APPROVAL_RISKY);
        }
    }

    /**
     * Remove every row of a role (the role was deleted).
     *
     * @param int $roleid
     */
    public function delete_role(int $roleid): void {
        global $DB;
        $DB->delete_records('local_sitemanager_perm', ['roleid' => $roleid]);
        $DB->delete_records('local_sitemanager_role', ['roleid' => $roleid]);
        $this->reset();
    }
}
