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
use local_sitemanager\local\caller;
use local_sitemanager\local\features;
use local_sitemanager\local\item_lists;

/**
 * Site information: versions, PHP, database, plugins, storage and cron.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class siteinfo_actions extends base {
    /**
     * The actions.
     *
     * @return array
     */
    public function definitions(): array {
        return [
            self::act(
                'siteinfo_get',
                'siteinfo',
                false,
                'GET',
                'siteinfo',
                'Information about the site. Sections: summary (versions, counts), php (version, extensions, limits), '
                . 'database (type, version, size), plugins (counts per type, add-ons that are not part of Moodle), '
                . 'storage (free disk space, size of the files), cron (last run). Without section: every section you may read.',
                ['section' => self::str('One section.', item_lists::SECTIONS)],
                [],
                fn(array $p, caller $c) => $this->get($p['section'] ?? null, $c)
            ),
        ];
    }

    /**
     * Read one or every allowed section.
     *
     * @param string|null $section
     * @param caller $c
     * @return array
     */
    private function get(?string $section, caller $c): array {
        if ($section !== null) {
            $this->gateway->require_item($c, 'siteinfo', features::READ, $section);
            return [$section => $this->section($section)];
        }
        $out = [];
        foreach (item_lists::SECTIONS as $s) {
            if ($this->gateway->allows_item($c, 'siteinfo', features::READ, $s)) {
                $out[$s] = $this->section($s);
            }
        }
        return $out;
    }

    /**
     * One section.
     *
     * @param string $s
     * @return array
     */
    private function section(string $s): array {
        global $CFG, $DB, $SITE;
        switch ($s) {
            case 'summary':
                return [
                    'name' => format_string($SITE->fullname),
                    'shortname' => format_string($SITE->shortname),
                    'url' => $CFG->wwwroot,
                    'release' => $CFG->release,
                    'version' => $CFG->version,
                    'branch' => $CFG->branch,
                    'language' => $CFG->lang,
                    'timezone' => \core_date::get_server_timezone(),
                    'theme' => $CFG->theme,
                    'maintenance' => !empty($CFG->maintenance_enabled),
                    'users' => $DB->count_records('user', ['deleted' => 0]) - 1,
                    'active_users_30_days' => $DB->count_records_select(
                        'user',
                        'deleted = 0 AND lastaccess > ?',
                        [time() - 30 * 86400]
                    ),
                    'courses' => $DB->count_records('course') - 1,
                    'categories' => $DB->count_records('course_categories'),
                    'activities' => $DB->count_records('course_modules'),
                    'enrolments' => $DB->count_records('user_enrolments'),
                    'cohorts' => $DB->count_records('cohort'),
                ];
            case 'php':
                return [
                    'version' => PHP_VERSION,
                    'sapi' => PHP_SAPI,
                    'os' => PHP_OS_FAMILY,
                    'memory_limit' => ini_get('memory_limit'),
                    'max_execution_time' => ini_get('max_execution_time'),
                    'upload_max_filesize' => ini_get('upload_max_filesize'),
                    'post_max_size' => ini_get('post_max_size'),
                    'max_input_vars' => ini_get('max_input_vars'),
                    'opcache' => function_exists('opcache_get_status') && (bool) ini_get('opcache.enable'),
                    'extensions' => get_loaded_extensions(),
                ];
            case 'database':
                $info = $DB->get_server_info();
                return [
                    'family' => $DB->get_dbfamily(),
                    'driver' => $CFG->dbtype,
                    'version' => $info['version'] ?? '',
                    'tables' => count($DB->get_tables(false)),
                    'prefix' => $CFG->prefix,
                ];
            case 'plugins':
                $pm = \core_plugin_manager::instance();
                $counts = [];
                $addons = [];
                foreach ($pm->get_plugins() as $type => $plugins) {
                    $counts[$type] = count($plugins);
                    foreach ($plugins as $p) {
                        if (!$p->is_standard()) {
                            $addons[] = ['component' => $p->component, 'release' => $p->release, 'version' => $p->versiondisk];
                        }
                    }
                }
                return ['counts' => $counts, 'addons' => $addons];
            case 'storage':
                $free = @disk_free_space($CFG->dataroot);
                $total = @disk_total_space($CFG->dataroot);
                return [
                    'free_bytes' => $free === false ? null : (int) $free,
                    'total_bytes' => $total === false ? null : (int) $total,
                    'files' => $DB->count_records_select('files', "filename <> '.'"),
                    'files_bytes' => (int) $DB->get_field_sql(
                        "SELECT COALESCE(SUM(filesize), 0) FROM {files} WHERE filename <> '.'"
                    ),
                ];
            case 'cron':
                $last = (int) get_config('tool_task', 'lastcronstart');
                $lastend = (int) get_config('tool_task', 'lastcroninterval');
                return [
                    'last_start' => self::date($last),
                    'last_interval_seconds' => $lastend ?: null,
                    'minutes_since' => $last ? (int) floor((time() - $last) / 60) : null,
                    'cron_cli_only' => !empty($CFG->cronclionly),
                ];
        }
        throw api_exception::make(400, 'invalid_parameter', (object) ['name' => 'section', 'type' => 'section']);
    }
}
