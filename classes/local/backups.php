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
 * Automatic backups before every change, and Undo.
 *
 * A backup is a copy of a database record or a configuration value as it was before the change, or a note that a
 * record was created by the change. Undoing a log line puts every backup of that line back, newest first.
 *
 * @package    local_sitemanager
 * @copyright  2026 Abo Arken
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class backups {
    /** @var string Table */
    public const TABLE = 'local_sitemanager_backup';

    /** @var string[] Tables where undoing a creation deletes something that can hold other people's work by then. */
    public const DELETING_TABLES = ['course', 'course_categories', 'course_modules', 'course_sections', 'user', 'cohort',
        'groups'];

    /** @var string Key, inside a backed-up record, of the list of columns the change touched. */
    private const CHANGED = '_sm_changed';

    /** @var string[] Tables whose change means the course cache must be rebuilt. */
    private const COURSE_TABLES = ['course', 'course_sections', 'course_modules', 'course_format_options'];

    /**
     * Back up a record before it is changed or deleted.
     *
     * @param caller $caller
     * @param string $table
     * @param int $id
     * @return int|null Backup id (null on a dry run or when the record does not exist)
     */
    public static function record(caller $caller, string $table, int $id): ?int {
        global $DB;
        if ($caller->dryrun) {
            return null;
        }
        $row = $DB->get_record($table, ['id' => $id]);
        if (!$row) {
            return null;
        }
        return self::store($caller, 'record', $table, $id, '', '', json_encode($row));
    }

    /**
     * Note that a record was created, so Undo deletes it.
     *
     * @param caller $caller
     * @param string $table
     * @param int $id
     * @return int|null
     */
    public static function created(caller $caller, string $table, int $id): ?int {
        if ($caller->dryrun) {
            return null;
        }
        return self::store($caller, 'created', $table, $id, '', '', null);
    }

    /**
     * Back up a configuration value before it is changed.
     *
     * @param caller $caller
     * @param string $name
     * @param string $plugin '' or 'core' for the core settings
     * @return int|null
     */
    public static function config(caller $caller, string $name, string $plugin = ''): ?int {
        if ($caller->dryrun) {
            return null;
        }
        $plugin = ($plugin === '' || $plugin === 'core' || $plugin === 'moodle') ? '' : $plugin;
        $value = get_config($plugin === '' ? 'core' : $plugin, $name);
        return self::store($caller, 'config', '', 0, $plugin, $name, $value === false ? null : json_encode((string) $value));
    }

    /**
     * Store one backup.
     *
     * @param caller $caller
     * @param string $kind
     * @param string $table
     * @param int $recordid
     * @param string $plugin
     * @param string $name
     * @param string|null $data
     * @return int
     */
    private static function store(
        caller $caller,
        string $kind,
        string $table,
        int $recordid,
        string $plugin,
        string $name,
        ?string $data
    ): int {
        global $DB;
        $id = (int) $DB->insert_record(self::TABLE, (object) [
            'logid' => $caller->logid,
            'userid' => $caller->userid,
            'kind' => $kind,
            'tablename' => $table,
            'recordid' => $recordid,
            'plugin' => $plugin,
            'name' => $name,
            'data' => $data,
            'restored' => 0,
            'timecreated' => time(),
        ]);
        $caller->backupids[] = $id;
        return $id;
    }

    /**
     * Attach the backups of a call to its log line.
     *
     * @param int[] $ids
     * @param int $logid
     */
    public static function link_to_log(array $ids, int $logid): void {
        global $DB;
        if (!$ids) {
            return;
        }
        [$in, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED);
        // Note which columns the change touched, so that an undo puts back those and leaves alone what others changed since.
        // (A backup carries its log line from the start; the note is made once, here, when the change is complete.)
        foreach ($DB->get_records_select(self::TABLE, "id $in AND kind = 'record'", $params) as $b) {
            $old = (array) json_decode((string) $b->data, true);
            $now = $DB->get_record($b->tablename, ['id' => $b->recordid]);
            if (!$old || !$now || array_key_exists(self::CHANGED, $old)) {
                continue;
            }
            $changed = [];
            foreach ((array) $now as $column => $value) {
                if (array_key_exists($column, $old) && (string) $old[$column] !== (string) $value) {
                    $changed[] = $column;
                }
            }
            $old[self::CHANGED] = $changed;
            $DB->set_field(self::TABLE, 'data', json_encode($old), ['id' => $b->id]);
        }
        $DB->set_field_select(self::TABLE, 'logid', $logid, "id $in", $params);
    }

    /**
     * What undoing a log line would do.
     *
     * @param int $logid
     * @return array
     */
    public static function describe(int $logid): array {
        global $DB;
        $out = [];
        foreach ($DB->get_records(self::TABLE, ['logid' => $logid], 'id DESC') as $b) {
            $out[] = [
                'backup_id' => (int) $b->id,
                'kind' => $b->kind,
                'target' => $b->kind === 'config' ? (($b->plugin ?: 'core') . '/' . $b->name)
                    : ($b->tablename . '#' . $b->recordid),
                'undo' => match ($b->kind) {
                    'created' => 'delete the record',
                    'deleted' => 'insert the record again',
                    'config' => $b->data === null ? 'remove the setting' : 'put the old value back',
                    default => 'put the old record back',
                },
                'restored' => (int) $b->restored > 0,
            ];
        }
        return $out;
    }

    /** @var string[] Tables of things with dependents: a deleted one is never re-created from its record alone. */
    private const ENTITY_TABLES = ['course', 'course_categories', 'course_sections', 'course_modules', 'user', 'cohort',
        'groups', 'user_enrolments', 'groups_members', 'cohort_members', 'task_scheduled'];

    /** @var string[] Columns of the user table that Undo never puts back (credentials). */
    private const USER_KEEP = ['password', 'secret', 'auth', 'username', 'mnethostid', 'deleted', 'confirmed'];

    /**
     * Back up a record before this plugin deletes it row by row, so Undo may insert it again.
     *
     * @param caller $caller
     * @param string $table
     * @param int $id
     * @return int|null
     */
    public static function deleted(caller $caller, string $table, int $id): ?int {
        global $DB;
        if ($caller->dryrun) {
            return null;
        }
        $row = $DB->get_record($table, ['id' => $id]);
        if (!$row) {
            return null;
        }
        return self::store($caller, 'deleted', $table, $id, '', '', json_encode($row));
    }

    /**
     * Refuse to undo what is protected now, whatever it was when the backup was made: an account that became an
     * administrator, a role or a setting that is protected, a table the Database permission may not reach.
     * An administrator who undoes on the Activity log screen is not held to this.
     *
     * @param \stdClass[] $rows Backups of the log line
     * @param caller $caller
     * @param string $feature Permission of the change that is undone
     */
    private static function check_protections(array $rows, caller $caller, string $feature): void {
        global $DB;
        if ($caller->internal) {
            return;
        }
        foreach ($rows as $b) {
            if ($b->kind === 'config') {
                if ($feature === 'maintenance' && $b->plugin === '' && str_starts_with($b->name, 'maintenance_')) {
                    // Maintenance mode is protected from the Site settings tool, not from its own undo.
                    continue;
                }
                $entry = config_index::find($b->name, $b->plugin === '' ? 'core' : $b->plugin);
                if (protected_list::is_protected_setting($b->name, $b->plugin, $entry['page'] ?? '')) {
                    throw api_exception::make(403, 'protected_setting', ($b->plugin ?: 'core') . '/' . $b->name);
                }
                continue;
            }
            $table = $b->tablename;
            $old = $b->data === null ? null : (object) json_decode($b->data, true);
            if ($table === 'user' && protected_list::is_protected_user((int) $b->recordid, $caller->userid)) {
                throw api_exception::make(403, 'protected_user');
            }
            if ($table === 'role_assignments') {
                $now = $DB->get_record('role_assignments', ['id' => $b->recordid]);
                foreach (array_filter([$old, $now ?: null]) as $ra) {
                    if (protected_list::is_protected_role((int) $ra->roleid)) {
                        throw api_exception::make(403, 'protected_role', (string) $ra->roleid);
                    }
                    if (protected_list::is_protected_user((int) $ra->userid, $caller->userid)) {
                        throw api_exception::make(403, 'protected_user');
                    }
                }
            }
            if (in_array($table, ['user_enrolments', 'cohort_members', 'groups_members'], true)) {
                $userid = (int) ($old->userid ?? $DB->get_field($table, 'userid', ['id' => $b->recordid]));
                if ($userid && protected_list::is_protected_user($userid, $caller->userid)) {
                    throw api_exception::make(403, 'protected_user');
                }
            }
            if ($feature === 'database' && protected_list::is_protected_table($table)) {
                throw api_exception::make(403, 'protected_table', $table);
            }
            if ($feature === 'database' && $old && protected_list::row_names_protected_role((array) $old)) {
                throw api_exception::make(403, 'protected_role', $table);
            }
        }
    }

    /**
     * Undo a log line: put every backup back, newest first. The undo is backed up too, so it can be undone.
     *
     * What is protected now is never touched, a thing that was deleted in the meantime is not re-created, and a
     * user's password and sign-in method are never put back.
     *
     * @param int $logid
     * @param caller $caller
     * @param string $feature Permission of the change that is undone
     * @return array What was restored
     */
    public static function restore_log(int $logid, caller $caller, string $feature = ''): array {
        global $CFG, $DB;
        $rows = $DB->get_records(self::TABLE, ['logid' => $logid], 'id DESC');
        if (!$rows) {
            throw api_exception::make(404, 'no_backup');
        }
        self::check_protections($rows, $caller, $feature);
        $done = [];
        $courses = [];
        $dirtyusers = [];
        $restored = 0;
        $transaction = $caller->dryrun ? null : $DB->start_delegated_transaction();
        foreach ($rows as $b) {
            if ((int) $b->restored > 0) {
                $done[] = ['record' => $b->kind === 'config' ? (($b->plugin ?: 'core') . '/' . $b->name)
                    : ($b->tablename . '#' . $b->recordid), 'undo' => 'skipped', 'reason' => 'already undone'];
                continue;
            }
            if ($b->kind === 'config') {
                $done[] = ['config' => ($b->plugin ?: 'core') . '/' . $b->name, 'undo' => 'restore'];
                $restored++;
                if ($caller->dryrun) {
                    continue;
                }
                self::config($caller, $b->name, $b->plugin);
                $plugin = $b->plugin === '' ? null : $b->plugin;
                if ($b->data === null) {
                    unset_config($b->name, $plugin ?? '');
                } else {
                    set_config($b->name, json_decode($b->data), $plugin);
                }
                $DB->set_field(self::TABLE, 'restored', time(), ['id' => $b->id]);
                continue;
            }
            $table = $b->tablename;
            $exists = $DB->record_exists($table, ['id' => $b->recordid]);
            $target = $table . '#' . $b->recordid;
            if ($b->kind === 'created') {
                if (!$exists) {
                    $done[] = ['record' => $target, 'undo' => 'skipped', 'reason' => 'no longer exists'];
                    continue;
                }
                $done[] = ['record' => $target, 'undo' => 'delete'];
                $restored++;
                if (!$caller->dryrun) {
                    self::remove_created($caller, $table, (int) $b->recordid);
                    $DB->set_field(self::TABLE, 'restored', time(), ['id' => $b->id]);
                }
                continue;
            }
            $row = (object) json_decode($b->data, true);
            $changed = isset($row->{self::CHANGED}) ? (array) $row->{self::CHANGED} : null;
            unset($row->{self::CHANGED});
            if (!$exists && ($b->kind !== 'deleted' || in_array($table, self::ENTITY_TABLES, true))) {
                // It was deleted since: a bare record without what belongs to it would be broken.
                $done[] = ['record' => $target, 'undo' => 'skipped', 'reason' => 'no longer exists'];
                continue;
            }
            if ($exists && $b->kind === 'deleted') {
                $done[] = ['record' => $target, 'undo' => 'skipped', 'reason' => 'exists again'];
                continue;
            }
            $done[] = ['record' => $target, 'undo' => $exists ? 'restore' : 'insert'];
            $restored++;
            if (in_array($table, self::COURSE_TABLES, true) || isset($row->course)) {
                // Also the table of an activity type (page, forum…): its record names its course.
                $courses[] = $table === 'course' ? (int) $b->recordid
                    : (int) ($row->course ?? $row->courseid ?? 0);
            }
            if ($caller->dryrun) {
                continue;
            }
            if ($table === 'role_assignments') {
                $dirtyusers[] = (int) $row->userid;
                if (!$exists) {
                    // Assign again the way Moodle does, so caches and events follow.
                    $id = role_assign($row->roleid, $row->userid, $row->contextid, $row->component, $row->itemid);
                    self::created($caller, 'role_assignments', (int) $id);
                    $DB->set_field(self::TABLE, 'restored', time(), ['id' => $b->id]);
                    continue;
                }
            }
            if ($exists) {
                self::record($caller, $table, (int) $b->recordid);
                if ($table === 'user') {
                    foreach (self::USER_KEEP as $column) {
                        unset($row->$column);
                    }
                }
                if ($changed !== null) {
                    // Only what the change touched goes back: what others changed since stays.
                    $row = (object) array_intersect_key((array) $row, array_flip(array_merge(['id'], $changed)));
                }
                $row = self::undo_move($table, $row);
                if (count((array) $row) > 1) {
                    $DB->update_record($table, $row);
                }
                if ($table === 'user') {
                    require_once($CFG->dirroot . '/user/lib.php');
                    \core\event\user_updated::create_from_userid((int) $b->recordid)->trigger();
                }
            } else {
                $DB->import_record($table, $row);
                self::created($caller, $table, (int) $b->recordid);
            }
            $DB->set_field(self::TABLE, 'restored', time(), ['id' => $b->id]);
        }
        if ($restored === 0) {
            if ($transaction) {
                $transaction->allow_commit();
            }
            throw api_exception::make(409, 'undo_gone');
        }
        if ($transaction) {
            $transaction->allow_commit();
            foreach (array_unique(array_filter($courses)) as $courseid) {
                if ($DB->record_exists('course', ['id' => $courseid])) {
                    rebuild_course_cache($courseid, true);
                }
            }
            \cache_helper::purge_by_event('changesincourse');
            \cache_helper::purge_by_event('changesincoursecat');
            foreach (array_unique($dirtyusers) as $userid) {
                mark_user_dirty($userid);
            }
        }
        return $done;
    }

    /**
     * A course or category that the change moved goes back the way Moodle moves it, so that its context, its path and
     * the paths of everything below it follow. The columns Moodle wrote are taken out of the record.
     *
     * @param string $table
     * @param \stdClass $row The old record (or the columns of it that go back)
     * @return \stdClass What is left to write
     */
    private static function undo_move(string $table, \stdClass $row): \stdClass {
        global $CFG, $DB;
        if ($table === 'course' && isset($row->category)) {
            $now = (int) $DB->get_field('course', 'category', ['id' => $row->id]);
            if ($now !== (int) $row->category && $DB->record_exists('course_categories', ['id' => $row->category])) {
                require_once($CFG->dirroot . '/course/lib.php');
                move_courses([$row->id], (int) $row->category);
            }
            unset($row->category, $row->sortorder);
        }
        if ($table === 'course_categories' && (isset($row->parent) || isset($row->path))) {
            $now = (int) $DB->get_field('course_categories', 'parent', ['id' => $row->id]);
            if (isset($row->parent) && $now !== (int) $row->parent) {
                $parent = (int) $row->parent;
                if ($parent === 0 || $DB->record_exists('course_categories', ['id' => $parent])) {
                    \core_course_category::get($row->id, MUST_EXIST, true)->change_parent($parent);
                }
            }
            unset($row->parent, $row->path, $row->depth, $row->sortorder);
        }
        return $row;
    }

    /**
     * Undo a creation: delete the record the way Moodle deletes such a thing, so nothing that belongs to it is left.
     *
     * @param caller $caller
     * @param string $table
     * @param int $id
     */
    private static function remove_created(caller $caller, string $table, int $id): void {
        global $CFG, $DB;
        if (!$DB->record_exists($table, ['id' => $id])) {
            return;
        }
        switch ($table) {
            case 'course':
                delete_course($id, false);
                return;
            case 'course_categories':
                \core_course_category::get($id, MUST_EXIST, true)->delete_full(false);
                return;
            case 'course_modules':
                require_once($CFG->dirroot . '/course/lib.php');
                compat::delete_cm((int) $DB->get_field('course_modules', 'course', ['id' => $id]), $id);
                return;
            case 'course_sections':
                require_once($CFG->dirroot . '/course/lib.php');
                $section = $DB->get_record('course_sections', ['id' => $id]);
                course_delete_section($section->course, $section, true);
                return;
            case 'cohort':
                require_once($CFG->dirroot . '/cohort/lib.php');
                cohort_delete_cohort($DB->get_record('cohort', ['id' => $id]));
                return;
            case 'groups':
                require_once($CFG->dirroot . '/group/lib.php');
                groups_delete_group($id);
                return;
            case 'user':
                delete_user($DB->get_record('user', ['id' => $id]));
                return;
            case 'user_enrolments':
                $ue = $DB->get_record('user_enrolments', ['id' => $id]);
                $instance = $DB->get_record('enrol', ['id' => $ue->enrolid]);
                enrol_get_plugin($instance->enrol)->unenrol_user($instance, $ue->userid);
                return;
            case 'role_assignments':
                $ra = $DB->get_record('role_assignments', ['id' => $id]);
                role_unassign($ra->roleid, $ra->userid, $ra->contextid, $ra->component, $ra->itemid);
                return;
            case 'cohort_members':
                require_once($CFG->dirroot . '/cohort/lib.php');
                $m = $DB->get_record('cohort_members', ['id' => $id]);
                cohort_remove_member($m->cohortid, $m->userid);
                return;
            case 'groups_members':
                require_once($CFG->dirroot . '/group/lib.php');
                $m = $DB->get_record('groups_members', ['id' => $id]);
                groups_remove_member($m->groupid, $m->userid);
                return;
            default:
                self::record($caller, $table, $id);
                $DB->delete_records($table, ['id' => $id]);
        }
    }

    /**
     * Remove backups older than the retention.
     *
     * @param int $days
     */
    public static function prune(int $days): void {
        global $DB;
        $DB->delete_records_select(self::TABLE, 'timecreated < :t', ['t' => time() - $days * 86400]);
    }
}
