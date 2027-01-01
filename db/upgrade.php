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

/**
 * Upgrade steps of Site Manager.
 *
 * @package    local_sitemanager
 * @copyright  2026 Abo Arken
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Upgrade the plugin.
 *
 * @param int $oldversion
 * @return bool
 */
function xmldb_local_sitemanager_upgrade($oldversion) {
    global $DB;
    $dbman = $DB->get_manager();

    if ($oldversion < 2026122600) {
        // The rate limit is counted in a table: a cache can be purged by the one who is counted.
        $table = new xmldb_table('local_sitemanager_rate');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('bucket', XMLDB_TYPE_CHAR, '64', null, XMLDB_NOTNULL, null, null);
        $table->add_field('slot', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('hits', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('bucket', XMLDB_INDEX_UNIQUE, ['bucket']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        // Names of settings can be as long as Moodle allows.
        $table = new xmldb_table('local_sitemanager_backup');
        $field = new xmldb_field('name', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL, null, null, 'plugin');
        $dbman->change_field_precision($table, $field);

        upgrade_plugin_savepoint(true, 2026122600, 'local', 'sitemanager');
    }

    if ($oldversion < 2027010100) {
        // Least privilege: allowed actions and a time limit for each permission.
        $table = new xmldb_table('local_sitemanager_perm');
        $field = new xmldb_field('actions', XMLDB_TYPE_TEXT, null, null, null, null, null, 'items');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $field = new xmldb_field('timeuntil', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'actions');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // A switch for each role, under the master switch.
        $table = new xmldb_table('local_sitemanager_role');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('roleid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('enabled', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timeuntil', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timeon', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('usermodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('usermodified', XMLDB_KEY_FOREIGN, ['usermodified'], 'user', ['id']);
        $table->add_index('roleid', XMLDB_INDEX_UNIQUE, ['roleid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        // Once, on this update: the roles that have a permission stay on, so a connected assistant keeps working.
        // From now on a role gives nothing until an administrator turns it on.
        $now = time();
        $roles = $DB->get_fieldset_sql('SELECT DISTINCT roleid FROM {local_sitemanager_perm} WHERE level > 0');
        foreach ($roles as $roleid) {
            if (!$DB->record_exists('local_sitemanager_role', ['roleid' => $roleid])) {
                $DB->insert_record('local_sitemanager_role', (object) ['roleid' => $roleid, 'enabled' => 1, 'timeuntil' => 0,
                    'timeon' => $now, 'usermodified' => 0, 'timemodified' => $now]);
            }
        }

        // Health check, Reports and Maintenance mode were limited to their tools with "Limited to": that list is now
        // the list of allowed actions, which every permission has.
        foreach (['health', 'reports', 'maintenance'] as $feature) {
            foreach ($DB->get_records('local_sitemanager_perm', ['feature' => $feature]) as $row) {
                if ($row->items !== null && $row->items !== '') {
                    $DB->update_record('local_sitemanager_perm', (object) ['id' => $row->id, 'actions' => $row->items,
                        'items' => null]);
                }
            }
        }

        upgrade_plugin_savepoint(true, 2027010100, 'local', 'sitemanager');
    }

    return true;
}
