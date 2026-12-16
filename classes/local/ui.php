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
 * Small helpers shared by the admin screens.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class ui {
    /** @var string[] Screens in the tab bar: page => script. */
    public const PAGES = ['dashboard' => 'index.php', 'permissions' => 'permissions.php', 'approvals' => 'approvals.php',
        'logs' => 'logs.php', 'connect' => 'connect.php'];

    /**
     * The tab bar.
     *
     * @param string $current
     * @return string
     */
    public static function tabs(string $current): string {
        global $DB, $OUTPUT;
        $tabs = [];
        foreach (self::PAGES as $page => $script) {
            $label = get_string('page_' . $page, 'local_sitemanager');
            if ($page === 'approvals') {
                $n = $DB->count_records_select('local_sitemanager_confirm', "status = 'pending' AND timeexpires > ?", [time()]);
                if ($n) {
                    $label .= ' (' . $n . ')';
                }
            }
            $tabs[] = new \tabobject($page, new \moodle_url('/local/sitemanager/' . $script), $label);
        }
        $tabs[] = new \tabobject(
            'settings',
            new \moodle_url('/admin/settings.php', ['section' => 'local_sitemanager_settings']),
            get_string('settings')
        );
        return $OUTPUT->tabtree($tabs, $current);
    }

    /**
     * A badge.
     *
     * @param string $text
     * @param string $kind success, danger, warning, info, secondary
     * @return string
     */
    public static function badge(string $text, string $kind): string {
        return \html_writer::span(s($text), 'badge bg-' . $kind . ' text-' . (in_array($kind, ['warning', 'info', 'light'], true)
            ? 'dark' : 'white'));
    }

    /**
     * The badge of a position.
     *
     * @param int $level
     * @return string
     */
    public static function level_badge(int $level): string {
        $kinds = ['secondary', 'info', 'warning', 'danger'];
        return self::badge(get_string('level_' . features::level_name($level), 'local_sitemanager'), $kinds[$level]);
    }

    /**
     * The badge of a risk.
     *
     * @param string $risk
     * @return string
     */
    public static function risk_badge(string $risk): string {
        $kinds = ['low' => 'success', 'medium' => 'info', 'high' => 'warning', 'critical' => 'danger'];
        return self::badge(get_string('risk_' . $risk, 'local_sitemanager'), $kinds[$risk] ?? 'secondary');
    }

    /**
     * A date for people, or a dash.
     *
     * @param int $time
     * @return string
     */
    public static function date(int $time): string {
        return $time > 0 ? userdate($time, get_string('strftimedatetimeshort', 'core_langconfig')) : '-';
    }
}
