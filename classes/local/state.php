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
 * The master switch, its time limit and the emergency stop.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class state {
    /** @var string Name of the emergency stop file, in the Moodle folder or the data folder. */
    public const STOP_FILE = 'sitemanager.stop';

    /** @var int[] Time limits offered on the dashboard, in seconds (0 = until turned off). */
    public const DURATIONS = [3600, 14400, 86400, 604800, 0];

    /**
     * Read a value.
     *
     * @param string $name
     * @return int
     */
    private static function get(string $name): int {
        return (int) get_config('local_sitemanager', $name);
    }

    /**
     * Whether the master switch is on (and its time has not run out).
     *
     * @return bool
     */
    public static function is_on(): bool {
        if (!self::get('masteron')) {
            return false;
        }
        $until = self::get('masteruntil');
        return $until === 0 || $until > time();
    }

    /**
     * When the master switch turns itself off (0 = never).
     *
     * @return int
     */
    public static function until(): int {
        return self::get('masteruntil');
    }

    /**
     * Whether the time limit has run out while the switch is on.
     *
     * @return bool
     */
    public static function is_expired(): bool {
        $until = self::get('masteruntil');
        return self::get('masteron') && $until > 0 && $until <= time();
    }

    /**
     * Turn the master switch on.
     *
     * @param int $seconds Time limit (0 = until turned off)
     */
    public static function turn_on(int $seconds): void {
        if (self::is_stopped()) {
            set_config('stopped', 0, 'local_sitemanager');
        }
        set_config('masteron', 1, 'local_sitemanager');
        set_config('masteruntil', $seconds > 0 ? time() + $seconds : 0, 'local_sitemanager');
    }

    /**
     * Turn the master switch off.
     */
    public static function turn_off(): void {
        set_config('masteron', 0, 'local_sitemanager');
        set_config('masteruntil', 0, 'local_sitemanager');
    }

    /**
     * Emergency stop: off, and stays off until an administrator turns it on again.
     */
    public static function emergency_stop(): void {
        self::turn_off();
        set_config('stopped', time(), 'local_sitemanager');
    }

    /**
     * Whether an emergency stop is in force.
     *
     * @return bool
     */
    public static function is_stopped(): bool {
        return self::get('stopped') > 0 || self::stop_file_exists();
    }

    /**
     * When the stop was recorded (0 = none).
     *
     * @return int
     */
    public static function stopped_at(): int {
        return self::get('stopped');
    }

    /**
     * Where the stop file is looked for.
     *
     * @return string[]
     */
    public static function stop_file_paths(): array {
        global $CFG;
        // From Moodle 5.1 config.php is beside the public folder ($CFG->root), not in it.
        $paths = [$CFG->dirroot . '/' . self::STOP_FILE, $CFG->dataroot . '/' . self::STOP_FILE];
        if (!empty($CFG->root) && $CFG->root !== $CFG->dirroot) {
            $paths[] = $CFG->root . '/' . self::STOP_FILE;
        }
        return $paths;
    }

    /**
     * Whether a stop file exists.
     *
     * @return bool
     */
    public static function stop_file_exists(): bool {
        foreach (self::stop_file_paths() as $path) {
            if (file_exists($path)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Count one more refused request in a row.
     *
     * @return int The streak
     */
    public static function increment_refusals(): int {
        $n = self::get('refusals') + 1;
        set_config('refusals', $n, 'local_sitemanager');
        return $n;
    }

    /**
     * A request went through: the streak of refusals ends.
     */
    public static function reset_refusals(): void {
        if (self::get('refusals') !== 0) {
            set_config('refusals', 0, 'local_sitemanager');
        }
    }
}
