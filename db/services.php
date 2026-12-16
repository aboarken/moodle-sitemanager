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
 * The external service of Site Manager. Its tokens authenticate the REST API and the MCP server.
 * It holds no web service functions, so a token of this service cannot call Moodle's own web services.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$services = [
    'Site Manager' => [
        'functions' => [],
        'requiredcapability' => 'local/sitemanager:use',
        'restrictedusers' => 1,
        'enabled' => 1,
        'shortname' => 'local_sitemanager',
        'downloadfiles' => 0,
        'uploadfiles' => 0,
    ],
];
