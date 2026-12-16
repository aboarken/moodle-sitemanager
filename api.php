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
 * Site Manager REST API endpoint: /local/sitemanager/api.php/{path}.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// A web service script: Moodle sets no session cookie (NO_MOODLE_COOKIES) and shows no debugging output.
define('WS_SERVER', true);
define('NO_DEBUG_DISPLAY', true);

// phpcs:ignore moodle.Files.RequireLogin.Missing -- Authenticated with a token of the Site Manager service.
require(__DIR__ . '/../../config.php');

\local_sitemanager\local\endpoint::rest();
