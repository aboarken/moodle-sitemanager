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
 * The items each permission can be limited to ("Limited to" on the Permissions screen).
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class item_lists {
    /** @var string[] Sections of site information. */
    public const SECTIONS = ['summary', 'php', 'database', 'plugins', 'storage', 'cron'];

    /** @var string[] Caches that can be purged. */
    public const CACHES = ['all', 'theme', 'lang', 'js', 'template', 'courses', 'muc', 'filters'];

    /**
     * Options of a permission: value => label.
     *
     * @param string $feature
     * @return string[]
     */
    public static function options(string $feature): array {
        global $DB;
        switch (features::kind($feature)) {
            case 'sections':
                return array_combine(self::SECTIONS, self::SECTIONS);
            case 'caches':
                return array_combine(self::CACHES, self::CACHES);
            case 'actions':
                $out = [];
                foreach ((new gateway())->catalog->of_feature($feature) as $def) {
                    $out[$def->name] = $def->name;
                }
                return $out;
            case 'categories':
                $out = [];
                foreach (\core_course_category::make_categories_list() as $id => $name) {
                    $out[(string) $id] = $name;
                }
                return $out;
            case 'cohorts':
                $out = [];
                foreach ($DB->get_records('cohort', null, 'name', 'id, name, idnumber') as $c) {
                    $idnumber = (string) $c->idnumber !== '' ? ' (' . s($c->idnumber) . ')' : '';
                    $out[(string) $c->id] = format_string($c->name) . $idnumber;
                }
                return $out;
            case 'components':
                $components = ['course', 'coursecat', 'user', 'block_html', 'mod_resource', 'mod_folder', 'mod_page',
                    'mod_label', 'mod_book', 'mod_url', 'question', 'core_admin', 'backup'];
                foreach ($DB->get_fieldset_sql('SELECT DISTINCT component FROM {files}') as $c) {
                    $components[] = $c;
                }
                $components = array_values(array_unique($components));
                sort($components);
                return array_combine($components, array_map('s', $components));
            case 'tasks':
                $out = [];
                foreach (\core\task\manager::get_all_scheduled_tasks() as $task) {
                    $class = '\\' . ltrim(get_class($task), '\\');
                    $out[$class] = $task->get_name() . ' (' . $class . ')';
                }
                asort($out);
                return $out;
            case 'auths':
                $out = [];
                foreach (array_keys(\core_component::get_plugin_list('auth')) as $auth) {
                    $out[$auth] = $auth;
                }
                return $out;
            case 'roles':
                $out = [];
                foreach (role_fix_names(get_all_roles(), null, ROLENAME_ORIGINALANDSHORT) as $r) {
                    $out[(string) $r->id] = $r->localname;
                }
                return $out;
            case 'settings':
                return array_filter(
                    config_index::pages(),
                    fn($page) => !protected_list::is_protected_page($page),
                    ARRAY_FILTER_USE_KEY
                );
            case 'plugintypes':
                $out = [];
                foreach (array_keys(\core_component::get_plugin_types()) as $t) {
                    $out[$t] = $t;
                }
                return $out;
            case 'tables':
                $out = [];
                foreach (array_keys($DB->get_tables(false)) as $t) {
                    if (!protected_list::is_protected_table($t)) {
                        $out[$t] = $t;
                    }
                }
                ksort($out);
                return $out;
            case 'scripts':
                return array_combine(array_keys(actions\cli_actions::SCRIPTS), array_keys(actions\cli_actions::SCRIPTS));
        }
        return [];
    }

    /**
     * Labels of chosen items.
     *
     * @param string $feature
     * @param string[] $items
     * @return string[]
     */
    public static function labels(string $feature, array $items): array {
        try {
            $options = self::options($feature);
        } catch (\Throwable $e) {
            $options = [];
        }
        $out = [];
        foreach ($items as $i) {
            $out[] = isset($options[$i]) && $options[$i] !== $i ? $i . ': ' . $options[$i] : $i;
        }
        return $out;
    }
}
