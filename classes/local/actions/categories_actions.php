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
 * Course categories. Limited to chosen categories, their subcategories included.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class categories_actions extends base {
    /** @var string[] Fields that can be set. */
    private const FIELDS = ['name', 'idnumber', 'description', 'descriptionformat', 'parent', 'visible', 'theme'];

    /**
     * The actions.
     *
     * @return array
     */
    public function definitions(): array {
        $data = self::obj('Fields: name, idnumber, description, descriptionformat (0 Moodle, 1 HTML, 2 plain text), '
            . 'parent (category id, 0 = top level), visible (0/1).');
        return [
            self::act(
                'categories_list',
                'categories',
                false,
                'GET',
                'categories',
                'Course categories you may reach, with their path, number of courses and subcategories.',
                ['parent' => self::int('Only direct children of this category (0 = top level).'),
                    'search' => self::str('Name or idnumber contains.')] + self::paging(),
                [],
                fn(array $p, caller $c) => $this->list($p, $c)
            ),
            self::act(
                'categories_get',
                'categories',
                false,
                'GET',
                'categories/:id',
                'One course category.',
                ['id' => self::int('Category id.')],
                ['id'],
                function (array $p, caller $c) {
                    $cat = $this->category((int) $p['id'], $c, features::READ);
                    return self::export($cat, true);
                }
            ),
            self::act(
                'categories_create',
                'categories',
                true,
                'POST',
                'categories',
                'Create a course category. A top-level category needs the permission without a limit.',
                ['data' => $data],
                ['data'],
                fn(array $p, caller $c) => $this->create($p['data'], $c),
                ['undoable' => true]
            ),
            self::act(
                'categories_update',
                'categories',
                true,
                'PATCH',
                'categories/:id',
                'Change a course category (only the fields you send). Moving it needs the new parent too.',
                ['id' => self::int('Category id.'), 'data' => $data],
                ['id', 'data'],
                fn(array $p, caller $c) => $this->update((int) $p['id'], $p['data'], $c),
                ['undoable' => true]
            ),
            self::act(
                'categories_delete',
                'categories',
                true,
                'DELETE',
                'categories/:id',
                'Delete a course category. A category with courses or subcategories needs move_to (where its content goes) '
                . 'or delete_content: true, which deletes every course in it and cannot be undone.',
                ['id' => self::int('Category id.'), 'move_to' => self::int('Category that receives the content.'),
                    'delete_content' => self::bool('Delete the courses and subcategories too.')],
                ['id'],
                fn(array $p, caller $c) => $this->delete($p, $c),
                ['confirm' => true, 'destructive' => true]
            ),
        ];
    }

    /**
     * A category the caller may reach.
     *
     * @param int $id
     * @param caller $c
     * @param int $level
     * @return \core_course_category
     */
    private function category(int $id, caller $c, int $level): \core_course_category {
        $cat = \core_course_category::get($id, IGNORE_MISSING, true);
        if (!$cat || !$cat->id) {
            throw api_exception::make(404, 'not_found', 'category ' . $id);
        }
        $this->gateway->require_category($c, 'categories', $level, (int) $cat->id);
        return $cat;
    }

    /**
     * A category as the API shows it.
     *
     * @param \core_course_category $cat
     * @param bool $full
     * @return array
     */
    public static function export(\core_course_category $cat, bool $full = false): array {
        $out = [
            'id' => (int) $cat->id,
            'name' => $cat->name,
            'idnumber' => $cat->idnumber,
            'parent' => (int) $cat->parent,
            'path' => $cat->get_nested_name(false),
            'visible' => (int) $cat->visible,
            'courses' => (int) $cat->coursecount,
            'depth' => (int) $cat->depth,
            'sortorder' => (int) $cat->sortorder,
        ];
        if ($full) {
            $out['description'] = $cat->description;
            $out['descriptionformat'] = (int) $cat->descriptionformat;
            $out['children'] = array_map('intval', array_keys($cat->get_children(['returnhidden' => true])));
            $out['contextid'] = \context_coursecat::instance($cat->id)->id;
            $out['theme'] = $cat->theme;
        }
        return $out;
    }

    /**
     * List categories.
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
        $ids = $this->gateway->category_ids($c, 'categories');
        if ($ids !== null) {
            if (!$ids) {
                return ['total' => 0, 'items' => []];
            }
            [$in, $inparams] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED);
            $where[] = "id $in";
            $params += $inparams;
        }
        if (isset($p['parent'])) {
            $where[] = 'parent = :parent';
            $params['parent'] = (int) $p['parent'];
        }
        if (!empty($p['search'])) {
            $where[] = '(' . $DB->sql_like('name', ':s1', false) . ' OR ' . $DB->sql_like('idnumber', ':s2', false) . ')';
            $params['s1'] = $params['s2'] = '%' . $DB->sql_like_escape($p['search']) . '%';
        }
        $sql = implode(' AND ', $where);
        $total = $DB->count_records_select('course_categories', $sql, $params);
        $items = [];
        foreach ($DB->get_records_select('course_categories', $sql, $params, 'sortorder', 'id', $offset, $limit) as $r) {
            $items[] = self::export(\core_course_category::get($r->id, MUST_EXIST, true));
        }
        return ['total' => $total, 'items' => $items];
    }

    /**
     * Check and clean the data of a category.
     *
     * @param array $data
     * @return array
     */
    private static function clean(array $data): array {
        $data = \local_sitemanager\local\html::clean_fields(self::only($data, self::FIELDS), ['description']);
        if (isset($data['name'])) {
            $data['name'] = clean_param((string) $data['name'], PARAM_TEXT);
            if (trim($data['name']) === '') {
                throw api_exception::make(400, 'missing_parameter', 'name');
            }
        }
        if (isset($data['idnumber'])) {
            $data['idnumber'] = clean_param((string) $data['idnumber'], PARAM_RAW_TRIMMED);
        }
        if (isset($data['visible'])) {
            $data['visible'] = (int) (bool) $data['visible'];
        }
        $themes = array_keys(\core_component::get_plugin_list('theme'));
        if (isset($data['theme']) && $data['theme'] !== '' && !in_array($data['theme'], $themes, true)) {
            throw api_exception::make(400, 'invalid_parameter', (object) ['name' => 'theme', 'type' => 'installed theme']);
        }
        return $data;
    }

    /**
     * Create a category.
     *
     * @param array $data
     * @param caller $c
     * @return array
     */
    private function create(array $data, caller $c): array {
        global $DB;
        $data = self::clean($data);
        if (empty($data['name'])) {
            throw api_exception::make(400, 'missing_parameter', 'data.name');
        }
        $parent = (int) ($data['parent'] ?? 0);
        if ($parent === 0) {
            $this->require_unlimited($c, 'categories', features::WRITE, 'top level');
        } else {
            $this->category($parent, $c, features::WRITE);
        }
        if (!empty($data['idnumber']) && $DB->record_exists('course_categories', ['idnumber' => $data['idnumber']])) {
            throw api_exception::make(409, 'duplicate', 'idnumber ' . $data['idnumber']);
        }
        if ($c->dryrun) {
            return self::preview($c, ['action' => 'create', 'data' => $data]);
        }
        $cat = \core_course_category::create((object) $data);
        backups::created($c, 'course_categories', (int) $cat->id);
        return self::export($cat, true);
    }

    /**
     * Change a category.
     *
     * @param int $id
     * @param array $data
     * @param caller $c
     * @return array
     */
    private function update(int $id, array $data, caller $c): array {
        global $DB;
        $cat = $this->category($id, $c, features::WRITE);
        $data = self::clean($data);
        if (isset($data['parent']) && (int) $data['parent'] !== (int) $cat->parent) {
            $new = (int) $data['parent'];
            if ($new === 0) {
                $this->require_unlimited($c, 'categories', features::WRITE, 'top level');
            } else {
                $target = $this->category($new, $c, features::WRITE);
                if (in_array((string) $cat->id, \local_sitemanager\local\gateway::category_path((int) $target->id), true)) {
                    throw api_exception::make(400, 'invalid_move');
                }
            }
        }
        if (
            !empty($data['idnumber']) && $DB->record_exists_select(
                'course_categories',
                'idnumber = ? AND id <> ?',
                [$data['idnumber'], $id]
            )
        ) {
            throw api_exception::make(409, 'duplicate', 'idnumber ' . $data['idnumber']);
        }
        $before = self::export($cat, true);
        if ($c->dryrun) {
            return self::preview($c, ['action' => 'update', 'before' => array_intersect_key($before, $data), 'after' => $data]);
        }
        backups::record($c, 'course_categories', $id);
        $cat->update((object) $data);
        return self::export(\core_course_category::get($id, MUST_EXIST, true), true);
    }

    /**
     * Delete a category.
     *
     * @param array $p
     * @param caller $c
     * @return array
     */
    private function delete(array $p, caller $c): array {
        $cat = $this->category((int) $p['id'], $c, features::MODIFY);
        $empty = !$cat->has_children() && !$cat->has_courses();
        $moveto = isset($p['move_to']) ? (int) $p['move_to'] : null;
        if (!$empty && $moveto === null && empty($p['delete_content'])) {
            throw api_exception::make(409, 'category_not_empty');
        }
        if ($moveto !== null) {
            $target = $this->category($moveto, $c, features::WRITE);
            if (in_array((string) $cat->id, \local_sitemanager\local\gateway::category_path((int) $target->id), true)) {
                throw api_exception::make(400, 'invalid_move');
            }
        }
        // Courses in the category (and below) are deleted or moved with it: that needs the Courses permission too.
        global $DB;
        $ids = array_merge([(int) $cat->id], array_map('intval', $cat->get_all_children_ids()));
        [$in, $params] = $DB->get_in_or_equal($ids);
        if ($DB->record_exists_select('course', "category $in", $params)) {
            foreach ($ids as $catid) {
                $this->gateway->require_category($c, 'courses', features::MODIFY, $catid);
            }
            if ($moveto !== null) {
                $this->gateway->require_category($c, 'courses', features::MODIFY, $moveto);
            }
        }
        $info = self::export($cat) + ['subcategories' => count($cat->get_all_children_ids())];
        if ($c->dryrun) {
            return self::preview($c, ['action' => 'delete', 'category' => $info,
                'content' => $empty ? 'none' : ($moveto !== null ? 'moved to category ' . $moveto : 'deleted')]);
        }
        if ($empty || $moveto === null) {
            $cat->delete_full(false);
        } else {
            $cat->delete_move($moveto, false);
        }
        return ['deleted' => $info];
    }
}
