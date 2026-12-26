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
 * Courses. Limited to chosen categories, their subcategories included.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class courses_actions extends base {
    /** @var string[] Fields that can be set. */
    private const FIELDS = ['fullname', 'shortname', 'idnumber', 'category', 'summary', 'summaryformat', 'format', 'visible',
        'startdate', 'enddate', 'numsections', 'lang', 'showgrades', 'newsitems', 'showreports', 'maxbytes',
        'groupmode', 'groupmodeforce', 'enablecompletion', 'theme', 'relativedatesmode', 'showactivitydates',
        'showcompletionconditions'];

    /**
     * The actions.
     *
     * @return array
     */
    public function definitions(): array {
        $data = self::obj('Fields: ' . implode(', ', self::FIELDS) . '. Dates are Unix times; category is a category id.');
        return [
            self::act(
                'courses_list',
                'courses',
                false,
                'GET',
                'courses',
                'Courses in the categories you may reach.',
                ['category' => self::int('Only this category (not its subcategories).'),
                    'search' => self::str('Full name, short name or idnumber contains.'),
                    'visible' => self::bool('Only visible (true) or hidden (false) courses.')] + self::paging(),
                [],
                fn(array $p, caller $c) => $this->list($p, $c)
            ),
            self::act(
                'courses_get',
                'courses',
                false,
                'GET',
                'courses/:id',
                'One course with its settings, format options, number of sections, activities and participants.',
                ['id' => self::int('Course id.')],
                ['id'],
                fn(array $p, caller $c) => self::export($this->course((int) $p['id'], $c, features::READ), true)
            ),
            self::act(
                'courses_create',
                'courses',
                true,
                'POST',
                'courses',
                'Create a course. fullname, shortname and category are required.',
                ['data' => $data],
                ['data'],
                fn(array $p, caller $c) => $this->create($p['data'], $c),
                ['undoable' => true]
            ),
            self::act(
                'courses_update',
                'courses',
                true,
                'PATCH',
                'courses/:id',
                'Change a course (only the fields you send). Hide or show it with visible. Moving it needs the new category too.',
                ['id' => self::int('Course id.'), 'data' => $data],
                ['id', 'data'],
                fn(array $p, caller $c) => $this->update((int) $p['id'], $p['data'], $c),
                ['undoable' => true]
            ),
            self::act(
                'courses_delete',
                'courses',
                true,
                'DELETE',
                'courses/:id',
                'Delete a course with all its content, enrolments and grades. This cannot be undone.',
                ['id' => self::int('Course id.')],
                ['id'],
                fn(array $p, caller $c) => $this->delete((int) $p['id'], $c),
                ['confirm' => true, 'destructive' => true]
            ),
        ];
    }

    /**
     * A course the caller may reach.
     *
     * @param int $id
     * @param caller $c
     * @param int $level
     * @param string $feature
     * @return \stdClass
     */
    public function course(int $id, caller $c, int $level, string $feature = 'courses'): \stdClass {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');
        if ($id === (int) SITEID) {
            throw api_exception::make(403, 'site_course');
        }
        $course = $DB->get_record('course', ['id' => $id]);
        if (!$course) {
            throw api_exception::make(404, 'not_found', 'course ' . $id);
        }
        $this->gateway->require_category($c, $feature, $level, (int) $course->category);
        return $course;
    }

    /**
     * A course as the API shows it.
     *
     * @param \stdClass $course
     * @param bool $full
     * @return array
     */
    public static function export(\stdClass $course, bool $full = false): array {
        global $DB;
        $out = [
            'id' => (int) $course->id,
            'fullname' => $course->fullname,
            'shortname' => $course->shortname,
            'idnumber' => $course->idnumber,
            'category' => (int) $course->category,
            'visible' => (int) $course->visible,
            'format' => $course->format,
            'startdate' => self::date($course->startdate),
            'enddate' => self::date($course->enddate),
            'url' => (new \moodle_url('/course/view.php', ['id' => $course->id]))->out(false),
        ];
        if ($full) {
            foreach (self::FIELDS as $f) {
                if (property_exists($course, $f) && !array_key_exists($f, $out)) {
                    $out[$f] = $course->$f;
                }
            }
            $out['startdate_unix'] = (int) $course->startdate;
            $out['enddate_unix'] = (int) $course->enddate;
            $out['timecreated'] = self::date($course->timecreated);
            $out['timemodified'] = self::date($course->timemodified);
            $out['contextid'] = \context_course::instance($course->id)->id;
            $out['format_options'] = course_get_format($course)->get_format_options();
            $out['sections'] = $DB->count_records('course_sections', ['course' => $course->id]);
            $out['activities'] = $DB->count_records('course_modules', ['course' => $course->id]);
            $out['participants'] = $DB->count_records_sql('SELECT COUNT(DISTINCT ue.userid) FROM {user_enrolments} ue
                JOIN {enrol} e ON e.id = ue.enrolid WHERE e.courseid = ?', [$course->id]);
            $out['enrolment_methods'] = array_values(array_map(fn($e) => ['id' => (int) $e->id, 'enrol' => $e->enrol,
                'status' => (int) $e->status], enrol_get_instances($course->id, false)));
        }
        return $out;
    }

    /**
     * List courses.
     *
     * @param array $p
     * @param caller $c
     * @return array
     */
    private function list(array $p, caller $c): array {
        global $DB;
        [$limit, $offset] = self::page($p);
        $where = ['id <> :siteid'];
        $params = ['siteid' => SITEID];
        $ids = $this->gateway->category_ids($c, 'courses');
        if ($ids !== null) {
            if (!$ids) {
                return ['total' => 0, 'items' => []];
            }
            [$in, $inparams] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED);
            $where[] = "category $in";
            $params += $inparams;
        }
        if (isset($p['category'])) {
            $where[] = 'category = :cat';
            $params['cat'] = (int) $p['category'];
        }
        if (isset($p['visible'])) {
            $where[] = 'visible = :visible';
            $params['visible'] = (int) $p['visible'];
        }
        if (!empty($p['search'])) {
            $where[] = '(' . $DB->sql_like('fullname', ':s1', false) . ' OR ' . $DB->sql_like('shortname', ':s2', false)
                . ' OR ' . $DB->sql_like('idnumber', ':s3', false) . ')';
            $params['s1'] = $params['s2'] = $params['s3'] = '%' . $DB->sql_like_escape($p['search']) . '%';
        }
        $sql = implode(' AND ', $where);
        $total = $DB->count_records_select('course', $sql, $params);
        $items = array_map(
            [self::class, 'export'],
            array_values($DB->get_records_select('course', $sql, $params, 'sortorder', '*', $offset, $limit))
        );
        return ['total' => $total, 'items' => $items];
    }

    /**
     * Check and clean the data of a course.
     *
     * @param array $data
     * @return array
     */
    private static function clean(array $data): array {
        $data = \local_sitemanager\local\html::clean_fields(self::only($data, self::FIELDS), ['summary']);
        foreach (['fullname', 'shortname'] as $f) {
            if (array_key_exists($f, $data)) {
                $data[$f] = trim(clean_param((string) $data[$f], PARAM_TEXT));
                if ($data[$f] === '') {
                    throw api_exception::make(400, 'missing_parameter', $f);
                }
            }
        }
        if (isset($data['format']) && !in_array($data['format'], array_keys(\core_component::get_plugin_list('format')), true)) {
            throw api_exception::make(400, 'invalid_parameter', (object) ['name' => 'format', 'type' => 'installed course format']);
        }
        $themes = array_keys(\core_component::get_plugin_list('theme'));
        if (isset($data['theme']) && $data['theme'] !== '' && !in_array($data['theme'], $themes, true)) {
            throw api_exception::make(400, 'invalid_parameter', (object) ['name' => 'theme', 'type' => 'installed theme']);
        }
        if (isset($data['lang']) && $data['lang'] !== '' && !get_string_manager()->translation_exists($data['lang'], false)) {
            throw api_exception::make(400, 'invalid_parameter', (object) ['name' => 'lang', 'type' => 'installed language']);
        }
        foreach (['category', 'visible', 'startdate', 'enddate', 'numsections', 'summaryformat'] as $f) {
            if (isset($data[$f])) {
                $data[$f] = (int) $data[$f];
            }
        }
        return $data;
    }

    /**
     * Create a course.
     *
     * @param array $data
     * @param caller $c
     * @return array
     */
    private function create(array $data, caller $c): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');
        $data = self::clean($data);
        foreach (['fullname', 'shortname', 'category'] as $f) {
            if (empty($data[$f])) {
                throw api_exception::make(400, 'missing_parameter', 'data.' . $f);
            }
        }
        if (!$DB->record_exists('course_categories', ['id' => $data['category']])) {
            throw api_exception::make(404, 'not_found', 'category ' . $data['category']);
        }
        $this->gateway->require_category($c, 'courses', features::WRITE, (int) $data['category']);
        if ($DB->record_exists('course', ['shortname' => $data['shortname']])) {
            throw api_exception::make(409, 'duplicate', 'shortname ' . $data['shortname']);
        }
        if (!empty($data['idnumber']) && $DB->record_exists('course', ['idnumber' => $data['idnumber']])) {
            throw api_exception::make(409, 'duplicate', 'idnumber ' . $data['idnumber']);
        }
        if ($c->dryrun) {
            return self::preview($c, ['action' => 'create', 'data' => $data]);
        }
        $course = create_course((object) $data);
        backups::created($c, 'course', (int) $course->id);
        return self::export(get_course($course->id), true);
    }

    /**
     * Change a course.
     *
     * @param int $id
     * @param array $data
     * @param caller $c
     * @return array
     */
    private function update(int $id, array $data, caller $c): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');
        $course = $this->course($id, $c, features::WRITE);
        $data = self::clean($data);
        if (isset($data['category']) && $data['category'] !== (int) $course->category) {
            if (!$DB->record_exists('course_categories', ['id' => $data['category']])) {
                throw api_exception::make(404, 'not_found', 'category ' . $data['category']);
            }
            $this->gateway->require_category($c, 'courses', features::WRITE, $data['category']);
        }
        if (
            isset($data['shortname'])
            && $DB->record_exists_select('course', 'shortname = ? AND id <> ?', [$data['shortname'], $id])
        ) {
            throw api_exception::make(409, 'duplicate', 'shortname ' . $data['shortname']);
        }
        if (
            !empty($data['idnumber'])
            && $DB->record_exists_select('course', 'idnumber = ? AND id <> ?', [$data['idnumber'], $id])
        ) {
            throw api_exception::make(409, 'duplicate', 'idnumber ' . $data['idnumber']);
        }
        $before = array_intersect_key((array) $course, $data);
        if ($c->dryrun) {
            return self::preview($c, ['action' => 'update', 'before' => $before, 'after' => $data]);
        }
        backups::record($c, 'course', $id);
        update_course((object) (['id' => $id] + $data));
        return self::export(get_course($id), true);
    }

    /**
     * Delete a course.
     *
     * @param int $id
     * @param caller $c
     * @return array
     */
    private function delete(int $id, caller $c): array {
        $course = $this->course($id, $c, features::MODIFY);
        $info = self::export($course, true);
        if ($c->dryrun) {
            return self::preview($c, ['action' => 'delete', 'course' => $info, 'undo' => 'not possible']);
        }
        delete_course($course, false);
        fix_course_sortorder();
        return ['deleted' => ['id' => $info['id'], 'fullname' => $info['fullname'], 'shortname' => $info['shortname']]];
    }
}
