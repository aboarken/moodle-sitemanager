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
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class backups {
    /** @var string Table */
    public const TABLE = 'local_sitemanager_backup';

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
            'logid' => 0,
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
                    'config' => $b->data === null ? 'remove the setting' : 'put the old value back',
                    default => 'put the old record back',
                },
                'restored' => (int) $b->restored > 0,
            ];
        }
        return $out;
    }

    /**
     * Undo a log line: put every backup back, newest first. The undo is backed up too, so it can be undone.
     *
     * @param int $logid
     * @param caller $caller
     * @return array What was restored
     */
    public static function restore_log(int $logid, caller $caller): array {
        global $DB;
        $rows = $DB->get_records(self::TABLE, ['logid' => $logid], 'id DESC');
        if (!$rows) {
            throw api_exception::make(404, 'no_backup');
        }
        $done = [];
        $courses = [];
        $dirtyusers = [];
        $transaction = $caller->dryrun ? null : $DB->start_delegated_transaction();
        foreach ($rows as $b) {
            if ($b->kind === 'config') {
                $done[] = ['config' => ($b->plugin ?: 'core') . '/' . $b->name];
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
            } else {
                $table = $b->tablename;
                $done[] = ['record' => $table . '#' . $b->recordid, 'undo' => $b->kind === 'created' ? 'delete' : 'restore'];
                if (in_array($table, self::COURSE_TABLES, true)) {
                    $courses[] = $table === 'course' ? (int) $b->recordid : (int) ($DB->get_field(
                        $table,
                        $table === 'course_format_options' ? 'courseid' : 'course',
                        ['id' => $b->recordid]
                    ) ?: 0);
                }
                if ($caller->dryrun) {
                    continue;
                }
                if ($b->kind === 'created') {
                    self::remove_created($caller, $table, (int) $b->recordid);
                    $DB->set_field(self::TABLE, 'restored', time(), ['id' => $b->id]);
                    continue;
                }
                $row = (object) json_decode($b->data, true);
                if ($table === 'role_assignments' && isset($row->userid)) {
                    $dirtyusers[] = (int) $row->userid;
                }
                if ($DB->record_exists($table, ['id' => $b->recordid])) {
                    self::record($caller, $table, (int) $b->recordid);
                    $DB->update_record($table, $row);
                } else {
                    $DB->import_record($table, $row);
                    self::created($caller, $table, (int) $b->recordid);
                    if (in_array($table, self::COURSE_TABLES, true) && $table !== 'course' && isset($row->course)) {
                        $courses[] = (int) $row->course;
                    }
                }
            }
            $DB->set_field(self::TABLE, 'restored', time(), ['id' => $b->id]);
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
