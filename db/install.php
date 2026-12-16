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

/**
 * Installation of Site Manager.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * After installation: the site administrators may read the site information and the health check; the master
 * switch is off.
 *
 * @return bool
 */
function xmldb_local_sitemanager_install() {
    set_config('masteron', 0, 'local_sitemanager');
    set_config('masteruntil', 0, 'local_sitemanager');
    set_config('stopped', 0, 'local_sitemanager');
    \local_sitemanager\local\permissions::install_defaults();
    return true;
}
