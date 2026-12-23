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
 * The settings of Site Manager (Site administration > Plugins > Local plugins > Site Manager > Settings).
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class settings {
    /** @var string Approvals are given in the Moodle administration. */
    public const MODE_ADMIN = 'admin';
    /** @var string The assistant repeats the request with a confirmation code. */
    public const MODE_CODE = 'code';

    /**
     * Read a setting.
     *
     * @param string $name
     * @param mixed $default
     * @return mixed
     */
    private static function get(string $name, mixed $default): mixed {
        $v = get_config('local_sitemanager', $name);
        return ($v === false || $v === null || $v === '') ? $default : $v;
    }

    /**
     * How risky changes are confirmed.
     *
     * @return string
     */
    public static function confirmation_mode(): string {
        return self::get('confirmationmode', self::MODE_ADMIN) === self::MODE_CODE ? self::MODE_CODE : self::MODE_ADMIN;
    }

    /**
     * How long a confirmation code (or a pending approval) is valid, in seconds.
     *
     * @return int
     */
    public static function confirmation_ttl(): int {
        return self::confirmation_mode() === self::MODE_CODE ? 300 : max(300, (int) self::get('approvalttl', 86400));
    }

    /**
     * Requests a minute per user.
     *
     * @return int
     */
    public static function rate_limit(): int {
        return max(1, (int) self::get('ratelimit', 120));
    }

    /**
     * Addresses allowed to connect (empty = all), in Moodle's subnet syntax.
     *
     * @return string
     */
    public static function ip_allowlist(): string {
        return trim((string) self::get('ipallowlist', ''));
    }

    /**
     * Whether plain HTTP from this computer (127.0.0.1) is accepted, for testing.
     *
     * @return bool
     */
    public static function allow_http_localhost(): bool {
        return (bool) self::get('allowhttplocalhost', 0);
    }

    /**
     * Days the activity log is kept.
     *
     * @return int
     */
    public static function log_days(): int {
        return max(1, (int) self::get('logdays', 90));
    }

    /**
     * Days backups are kept.
     *
     * @return int
     */
    public static function backup_days(): int {
        return max(1, (int) self::get('backupdays', 30));
    }

    /**
     * Whether site administrators get e-mail alerts.
     *
     * @return bool
     */
    public static function alerts(): bool {
        return (bool) self::get('alerts', 0);
    }

    /**
     * Largest file read or written through the API, in bytes.
     *
     * @return int
     */
    public static function max_file_size(): int {
        return max(1, (int) self::get('maxfilesize', 10)) * 1048576;
    }

    /**
     * Whether HTML written through the API is stored as it is (off by default: it is cleaned).
     *
     * @return bool
     */
    public static function unfiltered_html(): bool {
        return (bool) self::get('unfilteredhtml', 0);
    }

    /**
     * Configuration names that can never be read or changed, besides the built-in list.
     *
     * @return string[]
     */
    public static function extra_protected_settings(): array {
        return self::lines((string) self::get('protectedsettings', ''));
    }

    /**
     * Tables that can never be reached with the Database permission, besides the built-in list.
     *
     * @return string[]
     */
    public static function extra_protected_tables(): array {
        return self::lines((string) self::get('protectedtables', ''));
    }

    /**
     * Split a text into trimmed, non-empty lines (commas separate too).
     *
     * @param string $text
     * @return string[]
     */
    public static function lines(string $text): array {
        return array_values(array_filter(array_map('trim', preg_split('/[\r\n,]+/', $text) ?: []), 'strlen'));
    }
}
