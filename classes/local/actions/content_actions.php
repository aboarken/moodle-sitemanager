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
use local_sitemanager\local\html;
use local_sitemanager\local\settings;
use local_sitemanager\local\secret_mask;

/**
 * Course content: sections and activities. Limited to chosen categories, their subcategories included.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class content_actions extends base {
    /** @var string[] Columns of an activity's own table that are never changed through fields. */
    private const FIXED_COLUMNS = ['id', 'course', 'timecreated', 'timemodified'];

    /** @var string Columns of activity tables that are never written: scripts and styles a page runs, keys, parameters. */
    private const BLOCKED_COLUMNS = '/^(jstemplate|csstemplate|site_after_submit|typeid|toolproxyid)$|parameters$'
        . '|password|secret|salt|key$|token|^servicesalt$|^reference$/i';

    /**
     * The actions.
     *
     * @return array
     */
    public function definitions(): array {
        $course = ['courseid' => self::int('Course id.')];
        $sectiondata = self::obj('Fields: name, summary, summaryformat (0 Moodle, 1 HTML, 2 plain text), visible (0/1).');
        return [
            self::act(
                'content_sections',
                'content',
                false,
                'GET',
                'courses/:courseid/sections',
                'The sections of a course with their activities.',
                $course,
                ['courseid'],
                fn(array $p, caller $c) => $this->sections((int) $p['courseid'], $c)
            ),
            self::act(
                'content_section_update',
                'content',
                true,
                'PATCH',
                'courses/:courseid/sections/:section',
                'Change a section of a course (only the fields you send).',
                $course + ['section' => self::int('Section number (0 is the general section).'), 'data' => $sectiondata],
                ['courseid', 'section', 'data'],
                fn(array $p, caller $c) => $this->section_update((int) $p['courseid'], (int) $p['section'], $p['data'], $c),
                ['undoable' => true]
            ),
            self::act(
                'content_section_add',
                'content',
                true,
                'POST',
                'courses/:courseid/sections',
                'Add a section to a course, at the end or at a position.',
                $course + ['position' => self::int('Section number where it goes (default: at the end).'),
                    'data' => $sectiondata],
                ['courseid'],
                fn(array $p, caller $c) => $this->section_add($p, $c),
                ['undoable' => true]
            ),
            self::act(
                'content_section_delete',
                'content',
                true,
                'DELETE',
                'courses/:courseid/sections/:section',
                'Delete a section and every activity in it. Cannot be undone.',
                $course + ['section' => self::int('Section number (not 0).')],
                ['courseid', 'section'],
                fn(array $p, caller $c) => $this->section_delete((int) $p['courseid'], (int) $p['section'], $c),
                ['confirm' => true, 'destructive' => true]
            ),
            self::act(
                'content_activities',
                'content',
                false,
                'GET',
                'courses/:courseid/activities',
                'The activities and resources of a course.',
                $course + ['modname' => self::str('Only this type, e.g. forum, page, quiz.')],
                ['courseid'],
                fn(array $p, caller $c) => $this->activities((int) $p['courseid'], $p['modname'] ?? null, $c)
            ),
            self::act(
                'content_activity_get',
                'content',
                false,
                'GET',
                'activities/:id',
                'One activity with the fields of its own table (e.g. the text of a page).',
                ['id' => self::int('Course module id (cmid).')],
                ['id'],
                fn(array $p, caller $c) => $this->activity_get((int) $p['id'], $c)
            ),
            self::act(
                'content_activity_create',
                'content',
                true,
                'POST',
                'courses/:courseid/activities',
                'Add an activity or resource to a course. fields holds the columns of the module\'s own table, for example '
                . 'for a page {"content": "<p>Text</p>", "contentformat": 1}, for a URL {"externalurl": "https://…"}, for a '
                . 'label only intro. Read an existing activity of the same type with content_activity_get to see its fields.',
                $course + ['section' => self::int('Section number.'),
                    'modname' => self::str('Module, e.g. page, url, label, forum.'),
                    'name' => self::str('Name.'), 'intro' => self::str('Description (HTML).'),
                    'visible' => self::bool('Visible to students (default true).'), 'fields' => self::obj('Module fields.')],
                ['courseid', 'section', 'modname'],
                fn(array $p, caller $c) => $this->activity_create($p, $c),
                ['undoable' => true]
            ),
            self::act(
                'content_activity_update',
                'content',
                true,
                'PATCH',
                'activities/:id',
                'Change an activity: name, intro, visible, and fields of the module\'s own table.',
                ['id' => self::int('Course module id.'), 'data' => self::obj('name, intro, introformat, visible (0/1), '
                    . 'fields (object of module columns).')],
                ['id', 'data'],
                fn(array $p, caller $c) => $this->activity_update((int) $p['id'], $p['data'], $c),
                ['undoable' => true]
            ),
            self::act(
                'content_activity_move',
                'content',
                true,
                'POST',
                'activities/:id/move',
                'Move an activity to another section of its course, optionally before another activity.',
                ['id' => self::int('Course module id.'), 'section' => self::int('Section number.'),
                    'before' => self::int('Course module id it goes before.')],
                ['id', 'section'],
                fn(array $p, caller $c) => $this->activity_move($p, $c),
                ['undoable' => true]
            ),
            self::act(
                'content_activity_delete',
                'content',
                true,
                'DELETE',
                'activities/:id',
                'Delete an activity with its data (submissions, posts, grades). Cannot be undone.',
                ['id' => self::int('Course module id.')],
                ['id'],
                fn(array $p, caller $c) => $this->activity_delete((int) $p['id'], $c),
                ['confirm' => true, 'destructive' => true]
            ),
        ];
    }

    /**
     * A course the caller may reach with this permission.
     *
     * @param int $id
     * @param caller $c
     * @param int $level
     * @return \stdClass
     */
    private function course(int $id, caller $c, int $level): \stdClass {
        global $CFG;
        require_once($CFG->dirroot . '/course/lib.php');
        return (new courses_actions($this->gateway))->course($id, $c, $level, 'content');
    }

    /**
     * A course module the caller may reach.
     *
     * @param int $cmid
     * @param caller $c
     * @param int $level
     * @return array [course, cm_info]
     */
    private function cm(int $cmid, caller $c, int $level): array {
        global $DB;
        $courseid = $DB->get_field('course_modules', 'course', ['id' => $cmid]);
        if (!$courseid) {
            throw api_exception::make(404, 'not_found', 'activity ' . $cmid);
        }
        $course = $this->course((int) $courseid, $c, $level);
        return [$course, get_fast_modinfo($course, -1)->get_cm($cmid)];
    }

    /**
     * Sections of a course.
     *
     * @param int $courseid
     * @param caller $c
     * @return array
     */
    private function sections(int $courseid, caller $c): array {
        $course = $this->course($courseid, $c, features::READ);
        $modinfo = get_fast_modinfo($course, -1);
        $out = [];
        foreach ($modinfo->get_section_info_all() as $s) {
            $out[] = [
                'id' => (int) $s->id,
                'section' => (int) $s->section,
                'name' => get_section_name($course, $s),
                'customname' => $s->name,
                'summary' => $s->summary,
                'visible' => (int) $s->visible,
                'activities' => array_map(
                    fn($cmid) => self::export_cm($modinfo->get_cm($cmid)),
                    $modinfo->sections[$s->section] ?? []
                ),
            ];
        }
        return $out;
    }

    /**
     * A course module as the API shows it.
     *
     * @param \cm_info $cm
     * @return array
     */
    private static function export_cm(\cm_info $cm): array {
        return [
            'id' => (int) $cm->id,
            'modname' => $cm->modname,
            'instance' => (int) $cm->instance,
            'name' => $cm->name,
            'section' => (int) $cm->sectionnum,
            'visible' => (int) $cm->visible,
            'url' => $cm->url ? $cm->url->out(false) : null,
        ];
    }

    /**
     * Change a section.
     *
     * @param int $courseid
     * @param int $num
     * @param array $data
     * @param caller $c
     * @return array
     */
    private function section_update(int $courseid, int $num, array $data, caller $c): array {
        global $DB;
        $course = $this->course($courseid, $c, features::WRITE);
        $data = html::clean_fields(self::only($data, ['name', 'summary', 'summaryformat', 'visible']), ['name', 'summary']);
        $section = $DB->get_record('course_sections', ['course' => $courseid, 'section' => $num]);
        if (!$section) {
            throw api_exception::make(404, 'not_found', 'section ' . $num);
        }
        if (isset($data['visible'])) {
            $data['visible'] = (int) (bool) $data['visible'];
        }
        if ($c->dryrun) {
            return self::preview($c, ['before' => array_intersect_key((array) $section, $data), 'after' => $data]);
        }
        backups::record($c, 'course_sections', (int) $section->id);
        foreach ($DB->get_records('course_modules', ['section' => $section->id], '', 'id') as $cm) {
            backups::record($c, 'course_modules', (int) $cm->id);
        }
        course_update_section($course, $section, $data);
        return ['section' => $num, 'updated' => array_keys($data)];
    }

    /**
     * Add a section.
     *
     * @param array $p
     * @param caller $c
     * @return array
     */
    private function section_add(array $p, caller $c): array {
        $course = $this->course((int) $p['courseid'], $c, features::WRITE);
        $data = html::clean_fields(
            self::only((array) ($p['data'] ?? []), ['name', 'summary', 'summaryformat', 'visible']),
            ['name', 'summary']
        );
        if ($c->dryrun) {
            return self::preview($c, ['action' => 'add section', 'position' => $p['position'] ?? 'end', 'data' => $data]);
        }
        $section = course_create_section($course, (int) ($p['position'] ?? 0));
        backups::created($c, 'course_sections', (int) $section->id);
        if ($data) {
            course_update_section($course, $section, $data);
        }
        return ['id' => (int) $section->id, 'section' => (int) $section->section];
    }

    /**
     * Delete a section.
     *
     * @param int $courseid
     * @param int $num
     * @param caller $c
     * @return array
     */
    private function section_delete(int $courseid, int $num, caller $c): array {
        global $DB;
        $course = $this->course($courseid, $c, features::MODIFY);
        if ($num === 0) {
            throw api_exception::make(400, 'section_zero');
        }
        $section = $DB->get_record('course_sections', ['course' => $courseid, 'section' => $num]);
        if (!$section) {
            throw api_exception::make(404, 'not_found', 'section ' . $num);
        }
        $count = $DB->count_records('course_modules', ['section' => $section->id]);
        if ($c->dryrun) {
            return self::preview($c, ['action' => 'delete section', 'section' => $num, 'activities_deleted' => $count]);
        }
        course_delete_section($course, $section, true);
        return ['deleted' => ['section' => $num, 'activities' => $count]];
    }

    /**
     * Activities of a course.
     *
     * @param int $courseid
     * @param string|null $modname
     * @param caller $c
     * @return array
     */
    private function activities(int $courseid, ?string $modname, caller $c): array {
        $course = $this->course($courseid, $c, features::READ);
        $out = [];
        foreach (get_fast_modinfo($course, -1)->get_cms() as $cm) {
            if ($modname === null || $cm->modname === $modname) {
                $out[] = self::export_cm($cm);
            }
        }
        return $out;
    }

    /**
     * One activity with its own table.
     *
     * @param int $cmid
     * @param caller $c
     * @return array
     */
    private function activity_get(int $cmid, caller $c): array {
        global $DB;
        [$course, $cm] = $this->cm($cmid, $c, features::READ);
        $instance = (array) $DB->get_record($cm->modname, ['id' => $cm->instance]);
        return self::export_cm($cm) + [
            'courseid' => (int) $course->id,
            'contextid' => (int) $cm->context->id,
            'fields' => secret_mask::mask($instance),
        ];
    }

    /**
     * Check the fields of a module's table.
     *
     * @param string $modname
     * @param array $fields
     * @return array
     */
    private static function module_fields(string $modname, array $fields): array {
        global $DB;
        $columns = $DB->get_columns($modname);
        foreach ($fields as $k => $v) {
            if (!isset($columns[$k]) || in_array($k, self::FIXED_COLUMNS, true)) {
                throw api_exception::make(400, 'field_not_allowed', (object) ['fields' => $k,
                    'allowed' => implode(', ', array_diff(array_keys($columns), self::FIXED_COLUMNS))]);
            }
            if (is_array($v) || is_object($v)) {
                throw api_exception::make(400, 'invalid_parameter', (object) ['name' => 'fields.' . $k, 'type' => 'scalar']);
            }
        }
        foreach ($fields as $k => $v) {
            // Columns that hold scripts, styles, keys or launch parameters are never written: a page runs or sends them.
            if (preg_match(self::BLOCKED_COLUMNS, (string) $k)) {
                throw api_exception::make(403, 'field_protected', 'fields.' . $k);
            }
            // A link must be a web address: no javascript: or data: URLs.
            if (
                preg_match('/url$/i', (string) $k) && $v !== null && $v !== ''
                    && !preg_match('~^https?://[^\s<>"\']+$~i', (string) $v)
            ) {
                throw api_exception::make(400, 'invalid_parameter', (object) ['name' => 'fields.' . $k, 'type' => 'http(s) URL']);
            }
        }
        $fields = html::clean_all($fields);
        if (!settings::unfiltered_html()) {
            // A text that was cleaned as HTML is stored as HTML: the format it had before may be Markdown.
            foreach (['intro', 'content'] as $text) {
                if (isset($fields[$text]) && isset($columns[$text . 'format']) && !isset($fields[$text . 'format'])) {
                    $fields[$text . 'format'] = FORMAT_HTML;
                }
            }
        }
        return $fields;
    }

    /**
     * The values an activity's form would fill in: the site's defaults for the module (its settings) and the
     * defaults of its table, for everything the caller did not send.
     *
     * @param string $modname
     * @param \stdClass $info
     */
    private static function add_defaults(string $modname, \stdClass $info): void {
        global $DB;
        foreach ([(array) get_config($modname), (array) get_config('mod_' . $modname)] as $config) {
            foreach ($config as $key => $value) {
                if ($key !== 'version' && !property_exists($info, $key) && is_scalar($value)) {
                    $info->$key = $value;
                }
            }
        }
        foreach ($DB->get_columns($modname) as $name => $column) {
            if (!property_exists($info, $name) && !in_array($name, self::FIXED_COLUMNS, true) && $column->has_default) {
                $info->$name = $column->default_value;
            }
        }
    }

    /**
     * Create an activity.
     *
     * @param array $p
     * @param caller $c
     * @return array
     */
    private function activity_create(array $p, caller $c): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/modlib.php');
        $course = $this->course((int) $p['courseid'], $c, features::WRITE);
        $modname = clean_param($p['modname'], PARAM_PLUGIN);
        $module = $DB->get_record('modules', ['name' => $modname, 'visible' => 1]);
        if (!$module) {
            throw api_exception::make(404, 'not_found', 'module ' . $p['modname']);
        }
        $fields = self::module_fields($modname, (array) ($p['fields'] ?? []));
        $sectionnum = (int) $p['section'];
        $last = (int) $DB->get_field('course_sections', 'MAX(section)', ['course' => $course->id]);
        if ($sectionnum < 0 || $sectionnum > $last + 1) {
            // At most the section after the last one: a far number would make Moodle create every section before it.
            throw api_exception::make(400, 'invalid_parameter', (object) ['name' => 'section', 'type' => '0 to ' . ($last + 1)]);
        }
        $info = (object) array_merge($fields, [
            'modulename' => $modname,
            'module' => (int) $module->id,
            'course' => (int) $course->id,
            'section' => $sectionnum,
            'visible' => (int) ($p['visible'] ?? 1),
            'visibleoncoursepage' => 1,
            'name' => (string) html::clean($p['name'] ?? ($fields['name'] ?? get_string('modulename', $modname))),
            'intro' => (string) html::clean($p['intro'] ?? ($fields['intro'] ?? '')),
            'introformat' => (int) ($fields['introformat'] ?? FORMAT_HTML),
            'groupmode' => 0,
            'groupingid' => 0,
            'cmidnumber' => '',
        ]);
        // Fields the module forms usually fill.
        if ($modname === 'page' && isset($fields['content'])) {
            $info->page = ['text' => $fields['content'], 'format' => (int) ($fields['contentformat'] ?? FORMAT_HTML),
                'itemid' => 0];
        }
        self::add_defaults($modname, $info);
        if ($c->dryrun) {
            return self::preview($c, ['action' => 'create activity', 'course' => (int) $course->id, 'modname' => $modname,
                'section' => $sectionnum, 'name' => $info->name, 'fields' => $fields]);
        }
        course_create_sections_if_missing($course, $sectionnum);
        $result = add_moduleinfo($info, $course);
        backups::created($c, 'course_modules', (int) $result->coursemodule);
        rebuild_course_cache($course->id, true);
        return self::export_cm(get_fast_modinfo($course->id, -1)->get_cm($result->coursemodule));
    }

    /**
     * Change an activity.
     *
     * @param int $cmid
     * @param array $data
     * @param caller $c
     * @return array
     */
    private function activity_update(int $cmid, array $data, caller $c): array {
        global $DB;
        [$course, $cm] = $this->cm($cmid, $c, features::WRITE);
        $data = self::only($data, ['name', 'intro', 'introformat', 'visible', 'fields']);
        $fields = self::module_fields($cm->modname, (array) ($data['fields'] ?? []));
        html::check_formats($data);
        foreach (['name', 'intro', 'introformat'] as $k) {
            if (array_key_exists($k, $data)) {
                $fields[$k] = html::clean($data[$k]);
            }
        }
        if (isset($fields['intro']) && !isset($fields['introformat']) && !settings::unfiltered_html()) {
            $fields['introformat'] = FORMAT_HTML;
        }
        $instance = $DB->get_record($cm->modname, ['id' => $cm->instance], '*', MUST_EXIST);
        if ($c->dryrun) {
            return self::preview($c, ['before' => array_intersect_key((array) $instance, $fields)
                + (isset($data['visible']) ? ['visible' => (int) $cm->visible] : []),
                'after' => $fields + (isset($data['visible']) ? ['visible' => (int) (bool) $data['visible']] : [])]);
        }
        if ($fields) {
            backups::record($c, $cm->modname, (int) $cm->instance);
            $fields['id'] = (int) $cm->instance;
            if (isset($DB->get_columns($cm->modname)['timemodified'])) {
                $fields['timemodified'] = time();
            }
            $DB->update_record($cm->modname, (object) $fields);
        }
        if (isset($data['visible'])) {
            backups::record($c, 'course_modules', $cmid);
            set_coursemodule_visible($cmid, (int) (bool) $data['visible']);
        }
        \core\event\course_module_updated::create_from_cm(get_coursemodule_from_id('', $cmid, 0, false, MUST_EXIST))->trigger();
        rebuild_course_cache($course->id, true);
        return self::export_cm(get_fast_modinfo($course->id, -1)->get_cm($cmid));
    }

    /**
     * Move an activity.
     *
     * @param array $p
     * @param caller $c
     * @return array
     */
    private function activity_move(array $p, caller $c): array {
        global $DB;
        [$course, $cm] = $this->cm((int) $p['id'], $c, features::WRITE);
        $section = $DB->get_record('course_sections', ['course' => $course->id, 'section' => (int) $p['section']]);
        if (!$section) {
            throw api_exception::make(404, 'not_found', 'section ' . $p['section']);
        }
        $before = null;
        if (!empty($p['before'])) {
            $before = $DB->get_record('course_modules', ['id' => (int) $p['before'], 'course' => $course->id]);
            if (!$before) {
                throw api_exception::make(404, 'not_found', 'activity ' . $p['before']);
            }
        }
        if ($c->dryrun) {
            return self::preview($c, ['activity' => (int) $cm->id, 'from_section' => (int) $cm->sectionnum,
                'to_section' => (int) $section->section, 'before' => $before ? (int) $before->id : null]);
        }
        backups::record($c, 'course_modules', (int) $cm->id);
        backups::record($c, 'course_sections', (int) $cm->section);
        if ((int) $cm->section !== (int) $section->id) {
            backups::record($c, 'course_sections', (int) $section->id);
        }
        \local_sitemanager\local\compat::move_cm($course, (int) $cm->id, $section, $before ? (int) $before->id : null);
        return self::export_cm(get_fast_modinfo($course->id, -1)->get_cm($cm->id));
    }

    /**
     * Delete an activity.
     *
     * @param int $cmid
     * @param caller $c
     * @return array
     */
    private function activity_delete(int $cmid, caller $c): array {
        [, $cm] = $this->cm($cmid, $c, features::MODIFY);
        $info = self::export_cm($cm);
        if ($c->dryrun) {
            return self::preview($c, ['action' => 'delete activity', 'activity' => $info, 'undo' => 'not possible']);
        }
        \local_sitemanager\local\compat::delete_cm((int) $cm->course, $cmid);
        return ['deleted' => $info];
    }
}
