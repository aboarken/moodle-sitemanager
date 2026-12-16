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
 * Authentication with a Moodle web service token of the "Site Manager" service.
 *
 * A token is tied to one external service in Moodle, so a token made for Site Manager opens Site Manager only: it
 * cannot call Moodle's own web service functions.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class token_auth {
    /** @var string Short name of the external service. */
    public const SERVICE = 'local_sitemanager';

    /**
     * The token sent with the request: Authorization: Bearer, or X-SiteManager-Token.
     *
     * @return string
     */
    public static function token_from_request(): string {
        $headers = [];
        if (function_exists('getallheaders')) {
            foreach ((array) getallheaders() as $k => $v) {
                $headers[strtolower((string) $k)] = (string) $v;
            }
        }
        $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ($headers['authorization'] ?? '');
        if (preg_match('/^\s*Bearer\s+(\S+)\s*$/i', (string) $auth, $m)) {
            return $m[1];
        }
        return trim((string) ($_SERVER['HTTP_X_SITEMANAGER_TOKEN'] ?? ($headers['x-sitemanager-token'] ?? '')));
    }

    /**
     * The service record.
     *
     * @return \stdClass|null
     */
    public static function service(): ?\stdClass {
        global $DB;
        return $DB->get_record('external_services', ['shortname' => self::SERVICE]) ?: null;
    }

    /**
     * Check a token and return its user.
     *
     * @param string $token
     * @return \stdClass The user
     */
    public static function authenticate(string $token): \stdClass {
        global $CFG, $DB;
        if ($token === '' || !preg_match('/^[A-Za-z0-9]{16,128}$/', $token)) {
            throw api_exception::make(401, 'token_missing');
        }
        $service = self::service();
        if (!$service || empty($service->enabled)) {
            throw api_exception::make(401, 'service_disabled');
        }
        $record = $DB->get_record('external_tokens', ['token' => $token, 'tokentype' => EXTERNAL_TOKEN_PERMANENT,
            'externalserviceid' => $service->id]);
        if (!$record) {
            throw api_exception::make(401, 'token_invalid');
        }
        if ($record->validuntil && $record->validuntil < time()) {
            throw api_exception::make(401, 'token_expired');
        }
        if ($record->iprestriction && !address_in_subnet(getremoteaddr(), $record->iprestriction)) {
            throw api_exception::make(401, 'token_ip');
        }
        if (!empty($service->restrictedusers)) {
            $allowed = $DB->get_record('external_services_users', ['externalserviceid' => $service->id,
                'userid' => $record->userid]);
            if (
                !$allowed || ($allowed->validuntil && $allowed->validuntil < time())
                    || ($allowed->iprestriction && !address_in_subnet(getremoteaddr(), $allowed->iprestriction))
            ) {
                throw api_exception::make(401, 'token_user_not_allowed');
            }
        }
        $user = $DB->get_record('user', ['id' => $record->userid]);
        if (!$user || $user->deleted || $user->suspended || empty($user->confirmed) || $user->auth === 'nologin') {
            throw api_exception::make(401, 'token_user_blocked');
        }
        require_once($CFG->dirroot . '/webservice/lib.php');
        \webservice::update_token_lastaccess($record);
        return $user;
    }
}
