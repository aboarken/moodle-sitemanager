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
 * An error answered to the client with an HTTP status, a stable code and a message.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class api_exception extends \Exception {
    /**
     * Constructor.
     *
     * @param int $status HTTP status
     * @param string $errorcode Stable error code, e.g. feature_off
     * @param string $message Message for people
     * @param array $details Extra data for the client
     */
    public function __construct(
        /** @var int HTTP status */
        public readonly int $status,
        /** @var string Stable error code */
        public readonly string $errorcode,
        string $message = '',
        /** @var array Extra data for the client */
        public readonly array $details = []
    ) {
        parent::__construct($message !== '' ? $message : self::text($errorcode));
    }

    /**
     * The message of an error code from the language file.
     *
     * @param string $code
     * @param mixed $a
     * @return string
     */
    public static function text(string $code, mixed $a = null): string {
        $sm = get_string_manager();
        if ($sm->string_exists('err_' . $code, 'local_sitemanager')) {
            return get_string('err_' . $code, 'local_sitemanager', $a);
        }
        return $code;
    }

    /**
     * Shortcut: an error with the message from the language file.
     *
     * @param int $status
     * @param string $code
     * @param mixed $a Placeholder value(s) of the message
     * @param array $details
     * @return self
     */
    public static function make(int $status, string $code, mixed $a = null, array $details = []): self {
        return new self($status, $code, self::text($code, $a), $details);
    }
}
