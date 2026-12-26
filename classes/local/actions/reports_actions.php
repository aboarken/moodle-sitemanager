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

use local_sitemanager\local\caller;

/**
 * Reports: Moodle's standard log, configuration changes and activity statistics.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class reports_actions extends base {
    /**
     * The actions.
     *
     * @return array
     */
    public function definitions(): array {
        return [
            self::act(
                'reports_logs',
                'reports',
                false,
                'GET',
                'reports/logs',
                'Moodle\'s standard log (the events of the site), newest first.',
                ['userid' => self::int('Only this user.'), 'courseid' => self::int('Only this course.'),
                    'component' => self::str('Only this component, e.g. mod_forum.'),
                    'eventname' => self::str('Only this event class, e.g. \\core\\event\\user_loggedin.'),
                    'crud' => self::str('Only creates, reads, updates or deletes.', ['c', 'r', 'u', 'd']),
                    'since' => self::int('From this Unix time.'), 'until' => self::int('Up to this Unix time.')]
                    + self::paging(),
                [],
                fn(array $p, caller $c) => $this->logs($p)
            ),
            self::act(
                'reports_config_changes',
                'reports',
                false,
                'GET',
                'reports/configchanges',
                'Changes of site settings (Site administration > Reports > Config changes), newest first. '
                . 'Secret values are masked.',
                ['search' => self::str('Only settings whose name contains this.')] + self::paging(),
                [],
                fn(array $p, caller $c) => $this->config_changes($p)
            ),
            self::act(
                'reports_activity',
                'reports',
                false,
                'GET',
                'reports/activity',
                'Activity of the site in the last days: logins, active users, new users, new enrolments, course views.',
                ['days' => self::int('Number of days (default 30, at most 365).')],
                [],
                fn(array $p, caller $c) => $this->activity((int) ($p['days'] ?? 30))
            ),
        ];
    }

    /**
     * The standard log.
     *
     * @param array $p
     * @return array
     */
    private function logs(array $p): array {
        global $DB;
        [$limit, $offset] = self::page($p);
        $where = ['1 = 1'];
        $params = [];
        foreach (['userid', 'courseid', 'component', 'eventname', 'crud'] as $k) {
            if (isset($p[$k]) && $p[$k] !== '') {
                $where[] = "$k = :$k";
                $params[$k] = $p[$k];
            }
        }
        if (!empty($p['since'])) {
            $where[] = 'timecreated >= :since';
            $params['since'] = (int) $p['since'];
        }
        if (!empty($p['until'])) {
            $where[] = 'timecreated <= :until';
            $params['until'] = (int) $p['until'];
        }
        $sql = implode(' AND ', $where);
        $total = $DB->count_records_select('logstore_standard_log', $sql, $params);
        $items = [];
        foreach ($DB->get_records_select('logstore_standard_log', $sql, $params, 'id DESC', '*', $offset, $limit) as $r) {
            $items[] = [
                'id' => (int) $r->id,
                'time' => self::date($r->timecreated),
                'eventname' => $r->eventname,
                'component' => $r->component,
                'action' => $r->action,
                'target' => $r->target,
                'crud' => $r->crud,
                'userid' => (int) $r->userid,
                'relateduserid' => $r->relateduserid ? (int) $r->relateduserid : null,
                'courseid' => (int) $r->courseid,
                'contextid' => (int) $r->contextid,
                'objectid' => $r->objectid ? (int) $r->objectid : null,
                'origin' => $r->origin,
                'ip' => $r->ip,
                'other' => self::other($r->other),
            ];
        }
        return ['total' => $total, 'items' => $items];
    }

    /**
     * Whether the values of a setting are hidden in reports: secrets, and settings the Site settings tool never shows.
     *
     * @param string $name
     * @param string $plugin
     * @return bool
     */
    private static function hidden_setting(string $name, string $plugin): bool {
        return \local_sitemanager\local\secret_mask::is_secret_name($name)
            || \local_sitemanager\local\protected_list::is_protected_setting($name, $plugin);
    }

    /**
     * The extra data of a log entry; the values of a hidden setting in a "setting changed" entry are masked.
     *
     * @param string|null $other
     * @return mixed
     */
    private static function other(?string $other): mixed {
        $data = $other ? json_decode($other, true) : null;
        if (is_array($data) && isset($data['name']) && (array_key_exists('value', $data) || array_key_exists('oldvalue', $data))) {
            if (self::hidden_setting((string) $data['name'], (string) ($data['plugin'] ?? ''))) {
                foreach (['value', 'oldvalue'] as $k) {
                    if (isset($data[$k]) && $data[$k] !== '') {
                        $data[$k] = \local_sitemanager\local\secret_mask::MASK;
                    }
                }
            }
        }
        return $data;
    }

    /**
     * Configuration changes.
     *
     * @param array $p
     * @return array
     */
    private function config_changes(array $p): array {
        global $DB;
        [$limit, $offset] = self::page($p);
        $where = '1 = 1';
        $params = [];
        if (!empty($p['search'])) {
            $where = $DB->sql_like('name', ':s', false);
            $params['s'] = '%' . $DB->sql_like_escape($p['search']) . '%';
        }
        $total = $DB->count_records_select('config_log', $where, $params);
        $items = [];
        foreach ($DB->get_records_select('config_log', $where, $params, 'id DESC', '*', $offset, $limit) as $r) {
            $secret = self::hidden_setting((string) $r->name, (string) $r->plugin);
            $items[] = [
                'time' => self::date($r->timemodified),
                'userid' => (int) $r->userid,
                'plugin' => $r->plugin ?: 'core',
                'name' => $r->name,
                'value' => $secret ? \local_sitemanager\local\secret_mask::MASK : $r->value,
                'oldvalue' => $secret ? \local_sitemanager\local\secret_mask::MASK : $r->oldvalue,
            ];
        }
        return ['total' => $total, 'items' => $items];
    }

    /**
     * Activity counts.
     *
     * @param int $days
     * @return array
     */
    private function activity(int $days): array {
        global $DB;
        $days = max(1, min(365, $days));
        $since = time() - $days * 86400;
        $count = fn(string $event) => $DB->count_records_select(
            'logstore_standard_log',
            'eventname = :e AND timecreated >= :t',
            ['e' => $event, 't' => $since]
        );
        return [
            'days' => $days,
            'logins' => $count('\\core\\event\\user_loggedin'),
            'active_users' => $DB->count_records_select('user', 'deleted = 0 AND lastaccess >= ?', [$since]),
            'new_users' => $DB->count_records_select('user', 'deleted = 0 AND timecreated >= ?', [$since]),
            'new_enrolments' => $DB->count_records_select('user_enrolments', 'timecreated >= ?', [$since]),
            'course_views' => $count('\\core\\event\\course_viewed'),
            'new_courses' => $DB->count_records_select('course', 'timecreated >= ? AND id <> ?', [$since, SITEID]),
        ];
    }
}
