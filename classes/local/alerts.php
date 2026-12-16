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
 * Alerts to the site administrators (off by default), sent with Moodle's messaging.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class alerts {
    /**
     * Send an alert to every site administrator, when alerts are on.
     *
     * @param string $subject Language string of the subject
     * @param string $body Language string of the text
     * @param mixed $a Placeholder values
     * @return int How many were sent
     */
    public static function send(string $subject, string $body, mixed $a = null): int {
        if (!settings::alerts() || (defined('PHPUNIT_TEST') && PHPUNIT_TEST && !defined('LOCAL_SITEMANAGER_TEST_ALERTS'))) {
            return 0;
        }
        $sent = 0;
        try {
            $a = is_array($a) ? (object) $a : $a;
            $text = get_string($body, 'local_sitemanager', $a);
            foreach (get_admins() as $admin) {
                $message = new \core\message\message();
                $message->component = 'local_sitemanager';
                $message->name = 'alert';
                $message->userfrom = \core_user::get_noreply_user();
                $message->userto = $admin;
                $message->subject = get_string($subject, 'local_sitemanager', $a);
                $message->fullmessage = $text;
                $message->fullmessageformat = FORMAT_PLAIN;
                $message->fullmessagehtml = '';
                $message->smallmessage = $message->subject;
                $message->notification = 1;
                $message->contexturl = (new \moodle_url('/local/sitemanager/index.php'))->out(false);
                $message->contexturlname = get_string('pluginname', 'local_sitemanager');
                if (message_send($message)) {
                    $sent++;
                }
            }
        } catch (\Throwable $e) {
            debugging('Site Manager alert failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
        return $sent;
    }
}
