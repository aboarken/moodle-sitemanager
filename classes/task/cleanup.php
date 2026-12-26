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

namespace local_sitemanager\task;

use local_sitemanager\local\activity_log;
use local_sitemanager\local\alerts;
use local_sitemanager\local\backups;
use local_sitemanager\local\confirmations;
use local_sitemanager\local\settings;
use local_sitemanager\local\state;

/**
 * Turns the master switch off when its time runs out, records a stop file, and removes old log lines, backups and
 * confirmations.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class cleanup extends \core\task\scheduled_task {
    /**
     * Name of the task.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task_cleanup', 'local_sitemanager');
    }

    /**
     * Run the task.
     */
    public function execute() {
        if (state::is_expired()) {
            state::turn_off();
            mtrace('Site Manager: the time limit ran out, the API is off.');
        }
        if (state::stop_file_exists() && !state::stopped_at()) {
            state::emergency_stop();
            alerts::send('alert_stop_subject', 'alert_stop_file_body');
            mtrace('Site Manager: stop file found, emergency stop recorded.');
        }
        activity_log::prune(settings::log_days());
        \local_sitemanager\local\rate_limiter::prune();
        backups::prune(settings::backup_days());
        confirmations::prune(max(settings::log_days(), 1));
    }
}
