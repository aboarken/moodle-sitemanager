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
        $window = intdiv($now, 60);
        $cache = \cache::make('local_sitemanager', 'ratelimit');
        $key = 'u' . $userid;
        $entry = $cache->get($key);
        if (!is_array($entry) || ($entry['w'] ?? -1) !== $window) {
            $entry = ['w' => $window, 'n' => 0];
        }
        $entry['n']++;
        $cache->set($key, $entry);
        if ($entry['n'] > $limit) {
            $retry = 60 - ($now % 60);
            throw api_exception::make(429, 'rate_limited', $limit, ['retry_after' => $retry]);
        }
    }
}
