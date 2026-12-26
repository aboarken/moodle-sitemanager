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
 * Requests a minute per user, counted in a Moodle cache (one window per minute).
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class rate_limiter {
    /**
     * Count one request; throws 429 when the limit is reached.
     *
     * @param int $userid
     * @param int $limit Requests a minute
     * @param int|null $now For tests
     */
    public static function hit(int $userid, int $limit, ?int $now = null): void {
        $now = $now ?? time();
        if (self::count('u' . $userid, $now) > $limit) {
            $retry = 60 - ($now % 60);
            throw api_exception::make(429, 'rate_limited', $limit, ['retry_after' => $retry]);
        }
    }

    /** @var int Requests a minute from one address that fail to sign in before they are refused without being logged. */
    public const FAILED_LIMIT = 20;

    /**
     * Count one request and return how many were counted in this minute.
     *
     * The counters are records, not a cache: whoever is counted cannot empty them, and the count is one statement, so
     * requests that arrive together are all counted.
     *
     * @param string $key
     * @param int|null $now
     * @return int
     */
    public static function count(string $key, ?int $now = null): int {
        global $DB;
        $minute = intdiv($now ?? time(), 60);
        $bucket = strlen($key) > 64 ? hash('sha256', $key) : $key;
        $table = 'local_sitemanager_rate';
        if (!$DB->record_exists($table, ['bucket' => $bucket])) {
            try {
                $DB->insert_record($table, (object) ['bucket' => $bucket, 'slot' => $minute, 'hits' => 1]);
                return 1;
            } catch (\dml_exception $e) {
                // Another request made the counter at the same moment: count on it below.
                unset($e);
            }
        }
        // A new minute starts at one; within the minute, one more.
        $DB->execute(
            "UPDATE {" . $table . "} SET hits = CASE WHEN slot = :m1 THEN hits + 1 ELSE 1 END, slot = :m2 WHERE bucket = :b",
            ['m1' => $minute, 'm2' => $minute, 'b' => $bucket]
        );
        return (int) $DB->get_field($table, 'hits', ['bucket' => $bucket]);
    }

    /**
     * Delete counters of past minutes.
     */
    public static function prune(): void {
        global $DB;
        $DB->delete_records_select('local_sitemanager_rate', 'slot < :m', ['m' => intdiv(time(), 60) - 5]);
    }

    /**
     * Count a request that failed to sign in. Past the limit the address is refused without a log line, so nobody
     * can fill the activity log (or guess tokens quickly) without a token.
     *
     * @param string $ip
     * @return bool Whether the request is still within the limit
     */
    public static function failed_signin(string $ip): bool {
        return self::count('f' . md5($ip)) <= self::FAILED_LIMIT;
    }
}
