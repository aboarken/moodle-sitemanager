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
 * The permissions of Site Manager: their risk, the highest position they offer and what they can be limited to.
 *
 * Every permission is set per role to Off, Read, Write or Modify. Write adds and changes; Modify also deletes.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class features {
    /** @var int Nothing is allowed. */
    public const OFF = 0;
    /** @var int List and read only. */
    public const READ = 1;
    /** @var int Read, add and change. */
    public const WRITE = 2;
    /** @var int Write, plus delete. */
    public const MODIFY = 3;

    /** @var string Site Manager's built-in rules decide which changes need approval. */
    public const APPROVAL_RISKY = 'risky';
    /** @var string Every change needs approval. */
    public const APPROVAL_ALL = 'all';
    /** @var string No change needs approval (except the ones that always do). */
    public const APPROVAL_NONE = 'none';

    /**
     * Definitions: key => [risk, highest position, kind of items it can be limited to, always needs approval].
     *
     * The order is the order of the Permissions screen and of describe_site.
     */
    public const DEFINITIONS = [
        'siteinfo'    => ['risk' => 'low', 'max' => self::READ, 'kind' => 'sections', 'always' => false],
        'health'      => ['risk' => 'low', 'max' => self::READ, 'kind' => 'actions', 'always' => false],
        'cache'       => ['risk' => 'low', 'max' => self::WRITE, 'kind' => 'caches', 'always' => false],
        'reports'     => ['risk' => 'medium', 'max' => self::READ, 'kind' => 'actions', 'always' => false],
        'categories'  => ['risk' => 'medium', 'max' => self::MODIFY, 'kind' => 'categories', 'always' => false],
        'courses'     => ['risk' => 'medium', 'max' => self::MODIFY, 'kind' => 'categories', 'always' => false],
        'content'     => ['risk' => 'medium', 'max' => self::MODIFY, 'kind' => 'categories', 'always' => false],
        'enrolments'  => ['risk' => 'medium', 'max' => self::MODIFY, 'kind' => 'categories', 'always' => false],
        'cohorts'     => ['risk' => 'medium', 'max' => self::MODIFY, 'kind' => 'cohorts', 'always' => false],
        'files'       => ['risk' => 'medium', 'max' => self::MODIFY, 'kind' => 'components', 'always' => false],
        'tasks'       => ['risk' => 'medium', 'max' => self::WRITE, 'kind' => 'tasks', 'always' => false],
        'users'       => ['risk' => 'high', 'max' => self::MODIFY, 'kind' => 'auths', 'always' => false],
        'roles'       => ['risk' => 'high', 'max' => self::MODIFY, 'kind' => 'roles', 'always' => false],
        'config'      => ['risk' => 'high', 'max' => self::WRITE, 'kind' => 'settings', 'always' => false],
        'plugins'     => ['risk' => 'high', 'max' => self::MODIFY, 'kind' => 'plugintypes', 'always' => false],
        'maintenance' => ['risk' => 'high', 'max' => self::WRITE, 'kind' => 'actions', 'always' => false],
        'database'    => ['risk' => 'critical', 'max' => self::MODIFY, 'kind' => 'tables', 'always' => true],
        'cli'         => ['risk' => 'critical', 'max' => self::WRITE, 'kind' => 'scripts', 'always' => true],
    ];

    /** @var string[] Permissions whose turning on, raising or widening needs the administrator's password. */
    public const PASSWORD_PROTECTED = ['users', 'roles', 'config', 'plugins', 'database', 'cli'];

    /** @var int[] What the site administrators get after installation. */
    public const ADMIN_DEFAULTS = ['siteinfo' => self::READ, 'health' => self::READ];

    /**
     * Whether a permission exists.
     *
     * @param string $feature
     * @return bool
     */
    public static function exists(string $feature): bool {
        return isset(self::DEFINITIONS[$feature]);
    }

    /**
     * All permission keys in screen order.
     *
     * @return string[]
     */
    public static function keys(): array {
        return array_keys(self::DEFINITIONS);
    }

    /**
     * Risk of a permission: low, medium, high or critical.
     *
     * @param string $feature
     * @return string
     */
    public static function risk(string $feature): string {
        return self::DEFINITIONS[$feature]['risk'] ?? 'low';
    }

    /**
     * Highest position a permission offers.
     *
     * @param string $feature
     * @return int
     */
    public static function max(string $feature): int {
        return self::DEFINITIONS[$feature]['max'] ?? self::READ;
    }

    /**
     * Kind of items a permission can be limited to.
     *
     * @param string $feature
     * @return string
     */
    public static function kind(string $feature): string {
        return self::DEFINITIONS[$feature]['kind'] ?? 'actions';
    }

    /**
     * Whether every change of this permission needs approval, whatever is chosen.
     *
     * @param string $feature
     * @return bool
     */
    public static function always_approval(string $feature): bool {
        return (bool) (self::DEFINITIONS[$feature]['always'] ?? false);
    }

    /**
     * Name of a position.
     *
     * @param int $level
     * @return string off, read, write or modify
     */
    public static function level_name(int $level): string {
        return ['off', 'read', 'write', 'modify'][max(0, min(3, $level))];
    }

    /**
     * Position from its name or number.
     *
     * @param mixed $value
     * @return int
     */
    public static function level_from(mixed $value): int {
        if (is_numeric($value)) {
            return max(0, min(3, (int) $value));
        }
        $i = array_search(strtolower((string) $value), ['off', 'read', 'write', 'modify'], true);
        return $i === false ? self::OFF : (int) $i;
    }
}
