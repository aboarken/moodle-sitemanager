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
 * Calls whose API changed between Moodle 4.5 and the latest version: the newest API is used when it exists, the
 * older one otherwise, so the plugin runs without deprecation notices on every supported version.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class compat {
    /**
     * Create a user (\core\user::create_user from Moodle 5.3, user_create_user() before).
     *
     * @param \stdClass $user
     * @param bool $updatepassword
     * @param bool $triggerevent
     * @return int The new user id
     */
    public static function create_user(\stdClass $user, bool $updatepassword = true, bool $triggerevent = true): int {
        global $CFG;
        if (method_exists(\core\user::class, 'create_user')) {
            return (int) \core\user::create_user($user, $updatepassword, $triggerevent);
        }
        require_once($CFG->dirroot . '/user/lib.php');
        return (int) user_create_user($user, $updatepassword, $triggerevent);
    }

    /**
     * Update a user (\core\user::update_user from Moodle 5.3, user_update_user() before).
     *
     * @param \stdClass $user
     * @param bool $updatepassword
     */
    public static function update_user(\stdClass $user, bool $updatepassword = true): void {
        global $CFG;
        if (method_exists(\core\user::class, 'update_user')) {
            \core\user::update_user($user, $updatepassword);
            return;
        }
        require_once($CFG->dirroot . '/user/lib.php');
        user_update_user($user, $updatepassword);
    }

    /**
     * Whether the course module actions of the course format API exist (Moodle 5.2 and later).
     *
     * @param string $method
     * @return bool
     */
    private static function has_cmaction(string $method): bool {
        return class_exists(\core_courseformat\formatactions::class)
            && method_exists(\core_courseformat\local\cmactions::class, $method);
    }

    /**
     * Delete a course module (cmactions::delete from Moodle 5.2, course_delete_module() before).
     *
     * @param int $courseid
     * @param int $cmid
     */
    public static function delete_cm(int $courseid, int $cmid): void {
        global $CFG;
        if (self::has_cmaction('delete')) {
            \core_courseformat\formatactions::cm($courseid)->delete($cmid);
            return;
        }
        require_once($CFG->dirroot . '/course/lib.php');
        course_delete_module($cmid);
    }

    /**
     * Move a course module to a section, before another module or at its end (cmactions from Moodle 5.2,
     * moveto_module() before).
     *
     * @param \stdClass $course
     * @param int $cmid
     * @param \stdClass $section Record of course_sections
     * @param int|null $beforecmid
     */
    public static function move_cm(\stdClass $course, int $cmid, \stdClass $section, ?int $beforecmid): void {
        global $CFG;
        if (self::has_cmaction('move_before') && self::has_cmaction('move_end_section')) {
            $actions = \core_courseformat\formatactions::cm($course);
            if ($beforecmid) {
                $actions->move_before($cmid, $beforecmid);
            } else {
                $actions->move_end_section($cmid, (int) $section->id);
            }
            return;
        }
        require_once($CFG->dirroot . '/course/lib.php');
        $before = $beforecmid ? get_coursemodule_from_id('', $beforecmid, 0, false, MUST_EXIST) : null;
        // The record with the module name, as Moodle 5.0 and later need it.
        moveto_module(get_coursemodule_from_id('', $cmid, 0, false, MUST_EXIST), $section, $before);
    }

    /**
     * End every session of a user.
     *
     * @param int $userid
     */
    public static function end_user_sessions(int $userid): void {
        if (method_exists(\core\session\manager::class, 'destroy_user_sessions')) {
            \core\session\manager::destroy_user_sessions($userid);
        } else {
            \core\session\manager::kill_user_sessions($userid);
        }
    }
}
