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

namespace local_sitemanager\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

/**
 * Privacy provider of Site Manager: the activity log, backups and confirmation requests of a user.
 *
 * @package    local_sitemanager
 * @copyright  2026 Abo Arken
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider {
    /** @var string[] Tables with a userid column. */
    private const TABLES = ['local_sitemanager_log', 'local_sitemanager_backup', 'local_sitemanager_confirm'];

    /**
     * What is stored.
     *
     * @param collection $collection
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table('local_sitemanager_log', [
            'userid' => 'privacy:metadata:log:userid',
            'username' => 'privacy:metadata:log:username',
            'ip' => 'privacy:metadata:log:ip',
            'action' => 'privacy:metadata:log:action',
            'target' => 'privacy:metadata:log:target',
            'timecreated' => 'privacy:metadata:log:timecreated',
        ], 'privacy:metadata:log');
        $collection->add_database_table('local_sitemanager_backup', [
            'userid' => 'privacy:metadata:backup:userid',
            'data' => 'privacy:metadata:backup:data',
            'timecreated' => 'privacy:metadata:backup:timecreated',
        ], 'privacy:metadata:backup');
        $collection->add_database_table('local_sitemanager_confirm', [
            'userid' => 'privacy:metadata:confirm:userid',
            'params' => 'privacy:metadata:confirm:params',
            'summary' => 'privacy:metadata:confirm:summary',
            'timecreated' => 'privacy:metadata:confirm:timecreated',
        ], 'privacy:metadata:confirm');
        $collection->add_external_location_link('aiclient', [
            'data' => 'privacy:metadata:aiclient:data',
        ], 'privacy:metadata:aiclient');
        return $collection;
    }

    /**
     * Contexts with data of a user: the system context.
     *
     * @param int $userid
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        global $DB;
        $list = new contextlist();
        foreach (self::TABLES as $t) {
            if ($DB->record_exists($t, ['userid' => $userid])) {
                $list->add_system_context();
                break;
            }
        }
        return $list;
    }

    /**
     * Users with data in a context.
     *
     * @param userlist $userlist
     */
    public static function get_users_in_context(userlist $userlist) {
        if (!$userlist->get_context() instanceof \context_system) {
            return;
        }
        foreach (self::TABLES as $t) {
            $userlist->add_from_sql('userid', "SELECT userid FROM {{$t}}", []);
        }
    }

    /**
     * Export the data of a user.
     *
     * @param approved_contextlist $contextlist
     */
    public static function export_user_data(approved_contextlist $contextlist) {
        global $DB;
        $userid = (int) $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if (!$context instanceof \context_system) {
                continue;
            }
            $subcontext = [get_string('pluginname', 'local_sitemanager')];
            $log = [];
            foreach ($DB->get_records('local_sitemanager_log', ['userid' => $userid], 'id') as $r) {
                $log[] = ['time' => transform::datetime($r->timecreated), 'ip' => $r->ip, 'transport' => $r->transport,
                    'action' => $r->action, 'target' => $r->target, 'result' => $r->result, 'status' => $r->status,
                    'error' => $r->error];
            }
            $confirm = [];
            foreach ($DB->get_records('local_sitemanager_confirm', ['userid' => $userid], 'id') as $r) {
                $confirm[] = ['time' => transform::datetime($r->timecreated), 'action' => $r->action, 'status' => $r->status,
                    'summary' => $r->summary];
            }
            $backups = $DB->count_records('local_sitemanager_backup', ['userid' => $userid]);
            writer::with_context($context)->export_data($subcontext, (object) ['activity_log' => $log,
                'confirmations' => $confirm, 'backups' => $backups]);
        }
    }

    /**
     * Delete the data of every user in a context.
     *
     * @param \context $context
     */
    public static function delete_data_for_all_users_in_context(\context $context) {
        global $DB;
        if (!$context instanceof \context_system) {
            return;
        }
        foreach (self::TABLES as $t) {
            $DB->delete_records($t);
        }
    }

    /**
     * Take a person out of what Site Manager keeps. The activity log and the record of what was approved, rejected or
     * revoked are an audit trail of changes to the site: they stay, without the user, the user name and the IP
     * address. Requests that were never decided, and the backups made for Undo, are deleted.
     *
     * @param int[] $userids
     */
    private static function forget(array $userids): void {
        global $DB;
        if (!$userids) {
            return;
        }
        [$in, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
        $DB->execute("UPDATE {local_sitemanager_log} SET userid = 0, username = '', ip = '' WHERE userid $in", $params);
        $DB->delete_records_select(
            'local_sitemanager_confirm',
            "userid $in AND status NOT IN ('approved', 'rejected', 'revoked', 'used')",
            $params
        );
        $DB->execute("UPDATE {local_sitemanager_confirm} SET userid = 0 WHERE userid $in", $params);
        $DB->delete_records_select('local_sitemanager_backup', "userid $in", $params);
    }

    /**
     * Delete the data of a user.
     *
     * @param approved_contextlist $contextlist
     */
    public static function delete_data_for_user(approved_contextlist $contextlist) {
        foreach ($contextlist->get_contexts() as $context) {
            if ($context instanceof \context_system) {
                self::forget([(int) $contextlist->get_user()->id]);
            }
        }
    }

    /**
     * Delete the data of several users.
     *
     * @param approved_userlist $userlist
     */
    public static function delete_data_for_users(approved_userlist $userlist) {
        if (!$userlist->get_context() instanceof \context_system) {
            return;
        }
        self::forget(array_map('intval', $userlist->get_userids()));
    }
}
