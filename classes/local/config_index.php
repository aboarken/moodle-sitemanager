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
 * The settings of the site, from Moodle's administration tree: only settings that appear on an administration page
 * can be read or changed, and each change goes through the setting's own validation.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class config_index {
    /** @var array|null Settings by key plugin/name */
    private static ?array $settings = null;

    /** @var array|null Pages by name */
    private static ?array $pages = null;

    /** @var string[] Setting classes that point to programs, folders or files on the server: never changed. */
    public const SERVER_CLASSES = ['admin_setting_configexecutable', 'admin_setting_configdirectory', 'admin_setting_configfile'];

    /**
     * Build the index. The tree is built as the main administrator, because Moodle only adds a settings page for
     * users who may change it; Site Manager's own permissions decide what the caller may see.
     */
    private static function build(): void {
        global $CFG, $USER;
        if (self::$settings !== null) {
            return;
        }
        require_once($CFG->libdir . '/adminlib.php');
        $current = $USER;
        $switched = false;
        if (!is_siteadmin($USER)) {
            \core\session\manager::set_user(get_admin());
            $switched = true;
        }
        try {
            $root = admin_get_root(true, true);
            self::$settings = [];
            self::$pages = [];
            self::walk($root);
        } finally {
            if ($switched) {
                \core\session\manager::set_user($current);
            }
            // The next admin_get_root() call must not reuse a tree built for another user.
            admin_get_root(true, false);
        }
    }

    /**
     * Walk the tree.
     *
     * @param \part_of_admin_tree $node
     */
    private static function walk($node): void {
        if ($node instanceof \admin_settingpage) {
            $count = 0;
            foreach ($node->settings as $setting) {
                if (!($setting instanceof \admin_setting) || $setting->name === '' || $setting instanceof \admin_setting_heading) {
                    continue;
                }
                $plugin = $setting->plugin ?: 'core';
                $key = $plugin . '/' . $setting->name;
                if (!isset(self::$settings[$key])) {
                    self::$settings[$key] = ['setting' => $setting, 'page' => $node->name,
                        'pagetitle' => (string) $node->visiblename];
                    $count++;
                }
            }
            if ($count) {
                self::$pages[$node->name] = (string) $node->visiblename . ' (' . $node->name . ')';
            }
            return;
        }
        if ($node instanceof \admin_category) {
            foreach ($node->get_children(false) as $child) {
                self::walk($child);
            }
        }
    }

    /**
     * Forget the index (tests).
     */
    public static function reset(): void {
        self::$settings = null;
        self::$pages = null;
    }

    /**
     * Every setting.
     *
     * @return array
     */
    public static function settings(): array {
        self::build();
        return self::$settings;
    }

    /**
     * Pages that hold settings: name => title.
     *
     * @return string[]
     */
    public static function pages(): array {
        self::build();
        $pages = self::$pages;
        asort($pages);
        return $pages;
    }

    /**
     * One setting.
     *
     * @param string $name
     * @param string $plugin
     * @return array|null
     */
    public static function find(string $name, string $plugin): ?array {
        $plugin = ($plugin === '' || $plugin === 'moodle') ? 'core' : $plugin;
        return self::settings()[$plugin . '/' . $name] ?? null;
    }

    /**
     * Whether a setting holds a secret.
     *
     * @param \admin_setting $s
     * @return bool
     */
    public static function is_secret(\admin_setting $s): bool {
        return $s instanceof \admin_setting_configpasswordunmask || $s instanceof \admin_setting_encryptedpassword
            || secret_mask::is_secret_name($s->name);
    }

    /**
     * Whether a setting holds role ids: a role picker, or a choice between roles (default roles of enrolment
     * methods, the front page role…).
     *
     * @param \admin_setting $s
     * @return bool
     */
    public static function holds_roles(\admin_setting $s): bool {
        return $s instanceof \admin_setting_pickroles || (bool) preg_match('/role/i', $s->name);
    }

    /**
     * Whether a setting can never be changed (protected list, or a path on the server).
     *
     * @param \admin_setting $s
     * @return bool
     */
    public static function is_locked(\admin_setting $s): bool {
        foreach (self::SERVER_CLASSES as $class) {
            if ($s instanceof $class) {
                return true;
            }
        }
        return protected_list::is_protected_setting($s->name, (string) ($s->plugin ?? ''));
    }
}
