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
use local_sitemanager\local\secret_mask;

/**
 * Database: read and change records of Moodle's tables through Moodle's database layer (no SQL text is accepted).
 * Limited to chosen tables. Tables with logins, keys, sessions, roles and settings are never reached, and columns
 * that hold passwords or keys are masked. Every change needs approval and is backed up.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class database_actions extends base {
    /** @var string[] Operators allowed in conditions. */
    private const OPERATORS = ['=', '<>', '<', '<=', '>', '>=', 'like', 'in', 'null', 'notnull'];

    /**
     * The actions.
     *
     * @return array
     */
    public function definitions(): array {
        $table = ['table' => self::str('Table name without prefix, e.g. course, forum_posts.')];
        $where = ['where' => self::obj('Conditions, all must match: {"column": value} for equality, or '
            . '{"column": {"op": ">=", "value": 5}}; op is one of =, <>, <, <=, >, >=, like, in (value is a list), '
            . 'null, notnull.')];
        return [
            self::act(
                'db_tables',
                'database',
                false,
                'GET',
                'db/tables',
                'Tables you may reach, with their number of rows.',
                ['search' => self::str('Name contains.')],
                [],
                fn(array $p, caller $c) => $this->tables($p, $c)
            ),
            self::act(
                'db_describe',
                'database',
                false,
                'GET',
                'db/tables/:table',
                'Columns of a table.',
                $table,
                ['table'],
                fn(array $p, caller $c) => $this->describe($p['table'], $c)
            ),
            self::act(
                'db_select',
                'database',
                false,
                'GET',
                'db/tables/:table/rows',
                'Read records of a table.',
                $table + $where + ['fields' => self::arr('Columns to return (default all).'),
                    'sort' => self::str('Sort, e.g. "id DESC".')] + self::paging(),
                ['table'],
                fn(array $p, caller $c) => $this->select($p, $c)
            ),
            self::act(
                'db_count',
                'database',
                false,
                'GET',
                'db/tables/:table/count',
                'Count records of a table.',
                $table + $where,
                ['table'],
                fn(array $p, caller $c) => $this->count($p, $c)
            ),
            self::act(
                'db_insert',
                'database',
                true,
                'POST',
                'db/tables/:table/rows',
                'Insert a record.',
                $table + ['data' => self::obj('Column values (no id).')],
                ['table', 'data'],
                fn(array $p, caller $c) => $this->insert($p, $c),
                ['undoable' => true]
            ),
            self::act(
                'db_update',
                'database',
                true,
                'PATCH',
                'db/tables/:table/rows/:id',
                'Change one record by id.',
                $table + ['id' => self::int('Record id.'), 'data' => self::obj('Column values to change.')],
                ['table', 'id', 'data'],
                fn(array $p, caller $c) => $this->update($p, $c),
                ['undoable' => true]
            ),
            self::act(
                'db_delete',
                'database',
                true,
                'DELETE',
                'db/tables/:table/rows/:id',
                'Delete one record by id.',
                $table + ['id' => self::int('Record id.')],
                ['table', 'id'],
                fn(array $p, caller $c) => $this->delete($p, $c),
                ['undoable' => true, 'destructive' => true]
            ),
        ];
    }

    /**
     * A table the caller may reach.
     *
     * @param string $table Normalised in place (lower case, trimmed), so every later use has the checked name
     * @param caller $c
     * @param int $level
     * @return array Columns
     */
    private function table(string &$table, caller $c, int $level): array {
        global $DB;
        $table = strtolower(trim($table));
        if (!preg_match('/^[a-z][a-z0-9_]{0,60}$/', $table) || !$DB->get_manager()->table_exists($table)) {
            throw api_exception::make(404, 'not_found', 'table ' . $table);
        }
        if (protected_list::is_protected_table($table)) {
            throw api_exception::make(403, 'protected_table', $table);
        }
        if ($level >= features::WRITE && protected_list::is_read_only_table($table)) {
            throw api_exception::make(403, 'read_only_table', $table);
        }
        $this->gateway->require_item($c, 'database', $level, $table);
        return $DB->get_columns($table);
    }

    /**
     * Mask secret columns.
     *
     * @param \stdClass|array $row
     * @return array
     */
    private static function mask_row(\stdClass|array $row): array {
        $row = (array) $row;
        foreach ($row as $k => $v) {
            if (protected_list::is_secret_column((string) $k) && $v !== null && $v !== '') {
                $row[$k] = secret_mask::MASK;
            }
        }
        return $row;
    }

    /**
     * Build the condition.
     *
     * @param array $where
     * @param array $columns
     * @return array [sql, params]
     */
    private static function where(array $where, array $columns): array {
        global $DB;
        $sql = ['1 = 1'];
        $params = [];
        $i = 0;
        foreach ($where as $col => $cond) {
            $col = (string) $col;
            if (!isset($columns[$col])) {
                throw api_exception::make(400, 'unknown_column', $col);
            }
            if (protected_list::is_secret_column($col)) {
                throw api_exception::make(403, 'secret_column', $col);
            }
            $op = '=';
            $value = $cond;
            if (is_array($cond) && !array_is_list($cond)) {
                $op = strtolower((string) ($cond['op'] ?? '='));
                $value = $cond['value'] ?? null;
            }
            $numeric = in_array($columns[$col]->meta_type, ['I', 'R', 'N', 'F'], true);
            if ($op === 'like' && $numeric) {
                throw api_exception::make(400, 'invalid_parameter', (object) ['name' => $col, 'type' => 'text column for like']);
            }
            if ($numeric) {
                foreach ((array) $value as $v) {
                    if ($v !== null && !is_numeric($v)) {
                        throw api_exception::make(400, 'invalid_parameter', (object) ['name' => $col, 'type' => 'number']);
                    }
                }
            }
            if (!in_array($op, self::OPERATORS, true)) {
                throw api_exception::make(
                    400,
                    'invalid_enum',
                    (object) ['name' => 'op', 'values' => implode(', ', self::OPERATORS)]
                );
            }
            $i++;
            switch ($op) {
                case 'null':
                    $sql[] = "$col IS NULL";
                    break;
                case 'notnull':
                    $sql[] = "$col IS NOT NULL";
                    break;
                case 'like':
                    $sql[] = $DB->sql_like($col, ":p$i", false);
                    $params["p$i"] = (string) $value;
                    break;
                case 'in':
                    if (!is_array($value) || !$value) {
                        throw api_exception::make(400, 'invalid_parameter', (object) ['name' => $col, 'type' => 'list']);
                    }
                    [$in, $inparams] = $DB->get_in_or_equal(array_values($value), SQL_PARAMS_NAMED, "p{$i}_");
                    $sql[] = "$col $in";
                    $params += $inparams;
                    break;
                default:
                    if (!is_scalar($value) && $value !== null) {
                        throw api_exception::make(400, 'invalid_parameter', (object) ['name' => $col, 'type' => 'scalar']);
                    }
                    if ($value === null) {
                        $sql[] = $op === '<>' ? "$col IS NOT NULL" : "$col IS NULL";
                        break;
                    }
                    $column = $columns[$col];
                    $sql[] = (in_array($column->meta_type, ['X', 'C'], true) && $op === '=')
                        ? $DB->sql_compare_text($col) . ' = ' . $DB->sql_compare_text(":p$i") : "$col $op :p$i";
                    $params["p$i"] = $value;
            }
        }
        return [implode(' AND ', $sql), $params];
    }

    /**
     * List tables.
     *
     * @param array $p
     * @param caller $c
     * @return array
     */
    private function tables(array $p, caller $c): array {
        global $DB;
        $out = [];
        foreach (array_keys($DB->get_tables(false)) as $t) {
            if (protected_list::is_protected_table($t) || !$this->gateway->allows_item($c, 'database', features::READ, $t)) {
                continue;
            }
            if (!empty($p['search']) && !str_contains($t, strtolower($p['search']))) {
                continue;
            }
            $out[] = ['table' => $t, 'rows' => $DB->count_records($t)];
        }
        usort($out, fn($a, $b) => strcmp($a['table'], $b['table']));
        return $out;
    }

    /**
     * Columns of a table.
     *
     * @param string $table
     * @param caller $c
     * @return array
     */
    private function describe(string $table, caller $c): array {
        $out = [];
        foreach ($this->table($table, $c, features::READ) as $name => $col) {
            $out[] = ['name' => $name, 'type' => $col->type, 'meta_type' => $col->meta_type, 'max_length' => $col->max_length,
                'not_null' => (bool) $col->not_null, 'default' => $col->has_default ? $col->default_value : null,
                'masked' => protected_list::is_secret_column($name)];
        }
        return ['table' => strtolower($table), 'columns' => $out];
    }

    /**
     * Read records.
     *
     * @param array $p
     * @param caller $c
     * @return array
     */
    private function select(array $p, caller $c): array {
        global $DB;
        $columns = $this->table($p['table'], $c, features::READ);
        [$limit, $offset] = self::page($p, 50, 1000);
        [$sql, $params] = self::where((array) ($p['where'] ?? []), $columns);
        $fields = '*';
        if (!empty($p['fields'])) {
            foreach ($p['fields'] as $f) {
                if (!isset($columns[$f])) {
                    throw api_exception::make(400, 'unknown_column', $f);
                }
            }
            $fields = implode(', ', array_unique(array_merge(isset($columns['id']) ? ['id'] : [], $p['fields'])));
        }
        $sort = '';
        if (!empty($p['sort'])) {
            $parts = [];
            foreach (explode(',', $p['sort']) as $part) {
                if (!preg_match('/^\s*([a-z0-9_]+)(\s+(asc|desc))?\s*$/i', $part, $m) || !isset($columns[strtolower($m[1])])) {
                    throw api_exception::make(400, 'invalid_parameter', (object) ['name' => 'sort', 'type' => 'column [ASC|DESC]']);
                }
                $parts[] = strtolower($m[1]) . (isset($m[3]) ? ' ' . strtoupper($m[3]) : '');
            }
            $sort = implode(', ', $parts);
        } else if (isset($columns['id'])) {
            $sort = 'id';
        }
        $total = $DB->count_records_select($p['table'], $sql, $params);
        $rows = $DB->get_recordset_select($p['table'], $sql, $params, $sort, $fields, $offset, $limit);
        $items = [];
        foreach ($rows as $r) {
            $items[] = self::mask_row($r);
        }
        $rows->close();
        return ['total' => $total, 'items' => $items];
    }

    /**
     * Count records.
     *
     * @param array $p
     * @param caller $c
     * @return array
     */
    private function count(array $p, caller $c): array {
        global $DB;
        $columns = $this->table($p['table'], $c, features::READ);
        [$sql, $params] = self::where((array) ($p['where'] ?? []), $columns);
        return ['table' => $p['table'], 'count' => $DB->count_records_select($p['table'], $sql, $params)];
    }

    /**
     * Check the values of a record.
     *
     * @param array $data
     * @param array $columns
     * @return array
     */
    private static function values(array $data, array $columns): array {
        foreach ($data as $k => $v) {
            if ($k === 'id' || !isset($columns[$k])) {
                throw api_exception::make(400, 'unknown_column', (string) $k);
            }
            if (protected_list::is_secret_column((string) $k)) {
                throw api_exception::make(403, 'secret_column', (string) $k);
            }
            if (!is_scalar($v) && $v !== null) {
                throw api_exception::make(400, 'invalid_parameter', (object) ['name' => $k, 'type' => 'scalar']);
            }
            if ($v === null || $v === '') {
                continue;
            }
            if (in_array($columns[$k]->meta_type, ['I', 'R'], true)) {
                // A whole number only: a database may round 0.5 to 1 after the checks have seen 0.
                if (is_bool($v) || !preg_match('/^-?\d+$/', (string) $v)) {
                    throw api_exception::make(400, 'invalid_parameter', (object) ['name' => $k, 'type' => 'whole number']);
                }
                $data[$k] = (int) $v;
            } else if (in_array($columns[$k]->meta_type, ['N', 'F'], true) && (!is_numeric($v) || !is_finite((float) $v))) {
                throw api_exception::make(400, 'invalid_parameter', (object) ['name' => $k, 'type' => 'number']);
            }
        }
        // A record can never name a protected role (for example an enrolment method that gives the manager role).
        if (protected_list::row_names_protected_role($data)) {
            throw api_exception::make(403, 'protected_role', implode(', ', array_keys($data)));
        }
        return $data;
    }

    /**
     * A record that names a protected role as it is now is not changed or deleted either.
     *
     * @param \stdClass $row
     */
    private static function not_protected_row(\stdClass $row): void {
        if (protected_list::row_names_protected_role((array) $row)) {
            throw api_exception::make(403, 'protected_role', 'record ' . ($row->id ?? ''));
        }
    }

    /**
     * Insert a record.
     *
     * @param array $p
     * @param caller $c
     * @return array
     */
    private function insert(array $p, caller $c): array {
        global $DB;
        $columns = $this->table($p['table'], $c, features::WRITE);
        $data = self::values($p['data'], $columns);
        if ($c->dryrun) {
            return self::preview($c, ['action' => 'insert', 'table' => $p['table'], 'data' => self::mask_row($data)]);
        }
        $id = $DB->insert_record($p['table'], (object) $data);
        backups::created($c, $p['table'], (int) $id);
        return ['table' => $p['table'], 'id' => (int) $id];
    }

    /**
     * Change a record.
     *
     * @param array $p
     * @param caller $c
     * @return array
     */
    private function update(array $p, caller $c): array {
        global $DB;
        $columns = $this->table($p['table'], $c, features::WRITE);
        $data = self::values($p['data'], $columns);
        $row = $DB->get_record($p['table'], ['id' => (int) $p['id']]);
        if (!$row) {
            throw api_exception::make(404, 'not_found', $p['table'] . ' ' . $p['id']);
        }
        self::not_protected_row($row);
        if ($c->dryrun) {
            return self::preview($c, ['table' => $p['table'], 'id' => (int) $p['id'],
                'before' => self::mask_row(array_intersect_key((array) $row, $data)), 'after' => self::mask_row($data)]);
        }
        backups::record($c, $p['table'], (int) $p['id']);
        $DB->update_record($p['table'], (object) (['id' => (int) $p['id']] + $data));
        return ['table' => $p['table'], 'id' => (int) $p['id'], 'updated' => array_keys($data)];
    }

    /**
     * Delete a record.
     *
     * @param array $p
     * @param caller $c
     * @return array
     */
    private function delete(array $p, caller $c): array {
        global $DB;
        $this->table($p['table'], $c, features::MODIFY);
        $row = $DB->get_record($p['table'], ['id' => (int) $p['id']]);
        if (!$row) {
            throw api_exception::make(404, 'not_found', $p['table'] . ' ' . $p['id']);
        }
        self::not_protected_row($row);
        if ($c->dryrun) {
            return self::preview($c, ['action' => 'delete', 'table' => $p['table'], 'record' => self::mask_row($row)]);
        }
        backups::deleted($c, $p['table'], (int) $p['id']);
        $DB->delete_records($p['table'], ['id' => (int) $p['id']]);
        return ['table' => $p['table'], 'deleted' => (int) $p['id']];
    }
}
