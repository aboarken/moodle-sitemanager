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
 * Permissions per role: the position of each permission (Off, Read, Write, Modify), the items it is limited to and
 * which changes need approval.
 *
 * Role id 0 stands for the site administrators (who may have no role at all in Moodle).
 * A user gets, for each permission, the highest position of all their roles in the system context.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class permissions {
    /** @var int The pseudo role of site administrators. */
    public const ADMINS = 0;

    /** @var array<int, array<string, \stdClass>>|null Rows by role and permission. */
    private ?array $rows = null;

    /**
     * Load every row once per request.
     *
     * @return array<int, array<string, \stdClass>>
     */
    private function rows(): array {
        global $DB;
        if ($this->rows === null) {
            $this->rows = [];
            foreach ($DB->get_records('local_sitemanager_perm') as $r) {
                if (!features::exists($r->feature)) {
                    continue;
                }
                $r->level = min((int) $r->level, features::max($r->feature));
                $r->itemlist = ($r->items === null || $r->items === '')
                    ? null : array_map('strval', (array) json_decode($r->items, true));
                $this->rows[(int) $r->roleid][$r->feature] = $r;
            }
        }
        return $this->rows;
    }

    /**
     * Forget the loaded rows (after a change).
     */
    public function reset(): void {
        $this->rows = null;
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
     * One row of a role.
     *
     * @param int $roleid
     * @param string $feature
     * @return \stdClass|null
     */
    public function row(int $roleid, string $feature): ?\stdClass {
        return $this->rows()[$roleid][$feature] ?? null;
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
            $r = $this->row((int) $roleid, $feature);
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
            $r = $this->row((int) $roleid, $feature);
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
            $r = $this->row((int) $roleid, $feature);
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
            $r = $this->row((int) $roleid, $feature);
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
     */
    public function save(int $roleid, string $feature, int $level, ?array $items, string $approval): void {
        global $DB, $USER;
        if (!features::exists($feature)) {
            throw new \coding_exception('Unknown permission ' . $feature);
        }
        $level = max(features::OFF, min($level, features::max($feature)));
        if (!in_array($approval, [features::APPROVAL_RISKY, features::APPROVAL_ALL, features::APPROVAL_NONE], true)) {
            $approval = features::APPROVAL_RISKY;
        }
        $record = (object) [
            'roleid' => $roleid,
            'feature' => $feature,
            'level' => $level,
            'items' => $items === null ? null : json_encode(array_values(array_unique(array_map('strval', $items)))),
            'approval' => $approval,
            'usermodified' => (int) ($USER->id ?? 0),
            'timemodified' => time(),
        ];
        if ($existing = $DB->get_record('local_sitemanager_perm', ['roleid' => $roleid, 'feature' => $feature])) {
            $record->id = $existing->id;
            $DB->update_record('local_sitemanager_perm', $record);
        } else {
            $DB->insert_record('local_sitemanager_perm', $record);
        }
        $this->reset();
    }

    /**
     * Whether a change of a role's permission widens what it allows (raise, turn on, or widen the limit).
     *
     * @param int $roleid
     * @param string $feature
     * @param int $level
     * @param string[]|null $items
     * @return bool
     */
    public function widens(int $roleid, string $feature, int $level, ?array $items): bool {
        $r = $this->row($roleid, $feature);
        $old = $r ? (int) $r->level : features::OFF;
        if ($level > $old) {
            return true;
        }
        if ($level === features::OFF) {
            return false;
        }
        $olditems = $r ? $r->itemlist : [];
        if ($items === null) {
            return $olditems !== null;
        }
        if ($olditems === null) {
            return false;
        }
        return (bool) array_diff(array_map('strval', $items), $olditems);
    }

    /**
     * The settings after installation: the site administrators may read site information and the health check.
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
        $this->reset();
    }
}
