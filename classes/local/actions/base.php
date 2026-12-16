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

namespace local_sitemanager\local\actions;

use local_sitemanager\local\action;
use local_sitemanager\local\api_exception;
use local_sitemanager\local\caller;
use local_sitemanager\local\features;
use local_sitemanager\local\gateway;

/**
 * Base of the action providers: one provider per permission. Each action is a REST endpoint and an MCP tool.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class base {
    /**
     * Constructor.
     *
     * @param gateway $gateway
     */
    public function __construct(
        /** @var gateway The gateway, for the permission checks of the actions */
        protected readonly gateway $gateway
    ) {
    }

    /**
     * The actions of this provider.
     *
     * @return action[]
     */
    abstract public function definitions(): array;

    /**
     * Shortcut to build an action.
     *
     * @param string $name
     * @param string $feature
     * @param bool $write
     * @param string $method
     * @param string $path
     * @param string $description
     * @param array $params
     * @param string[] $required
     * @param \Closure $handler
     * @param array $options Other named arguments of the action
     * @return action
     */
    protected static function act(
        string $name,
        string $feature,
        bool $write,
        string $method,
        string $path,
        string $description,
        array $params,
        array $required,
        \Closure $handler,
        array $options = []
    ): action {
        return new action($name, $feature, $write, $method, $path, $description, $params, $required, $handler, ...$options);
    }

    /**
     * Schema of an integer.
     *
     * @param string $description
     * @return array
     */
    protected static function int(string $description): array {
        return ['type' => 'integer', 'description' => $description];
    }

    /**
     * Schema of a text.
     *
     * @param string $description
     * @param string[]|null $enum
     * @return array
     */
    protected static function str(string $description, ?array $enum = null): array {
        $s = ['type' => 'string', 'description' => $description];
        if ($enum !== null) {
            $s['enum'] = $enum;
        }
        return $s;
    }

    /**
     * Schema of a boolean.
     *
     * @param string $description
     * @return array
     */
    protected static function bool(string $description): array {
        return ['type' => 'boolean', 'description' => $description];
    }

    /**
     * Schema of an object.
     *
     * @param string $description
     * @return array
     */
    protected static function obj(string $description): array {
        return ['type' => 'object', 'description' => $description];
    }

    /**
     * Schema of a list.
     *
     * @param string $description
     * @param string $itemtype
     * @return array
     */
    protected static function arr(string $description, string $itemtype = 'string'): array {
        return ['type' => 'array', 'description' => $description, 'items' => ['type' => $itemtype]];
    }

    /**
     * The usual paging parameters.
     *
     * @return array
     */
    protected static function paging(): array {
        return [
            'limit' => self::int('Most items to return (default 50, at most 500).'),
            'offset' => self::int('Items to skip.'),
        ];
    }

    /**
     * Limit and offset from the parameters.
     *
     * @param array $p
     * @param int $default
     * @param int $max
     * @return int[] [limit, offset]
     */
    protected static function page(array $p, int $default = 50, int $max = 500): array {
        $limit = (int) ($p['limit'] ?? $default);
        $limit = $limit <= 0 ? $default : min($limit, $max);
        return [$limit, max(0, (int) ($p['offset'] ?? 0))];
    }

    /**
     * A record must exist.
     *
     * @param string $table
     * @param int $id
     * @param string $what How the item is named in the message
     * @return \stdClass
     */
    protected static function must(string $table, int $id, string $what): \stdClass {
        global $DB;
        $r = $DB->get_record($table, ['id' => $id]);
        if (!$r) {
            throw api_exception::make(404, 'not_found', $what . ' ' . $id);
        }
        return $r;
    }

    /**
     * Only these keys of the data may be changed.
     *
     * @param array $data
     * @param string[] $allowed
     * @return array
     */
    protected static function only(array $data, array $allowed): array {
        $bad = array_diff(array_keys($data), $allowed);
        if ($bad) {
            throw api_exception::make(400, 'field_not_allowed', (object) ['fields' => implode(', ', $bad),
                'allowed' => implode(', ', $allowed)]);
        }
        return $data;
    }

    /**
     * Throws unless the permission has no limit (actions on the whole list, e.g. a new top-level category).
     *
     * @param caller $caller
     * @param string $feature
     * @param int $level
     * @param string $what
     */
    protected function require_unlimited(caller $caller, string $feature, int $level, string $what): void {
        if ($this->gateway->items($caller, $feature, $level) !== null) {
            throw api_exception::make(403, 'outside_permission', $what, ['permission' => $feature]);
        }
    }

    /**
     * A date as ISO 8601, or null.
     *
     * @param mixed $t
     * @return string|null
     */
    protected static function date(mixed $t): ?string {
        return ((int) $t) > 0 ? gmdate('c', (int) $t) : null;
    }

    /**
     * Shortcut: a write that changes nothing on a dry run.
     *
     * @param caller $caller
     * @param array $preview
     * @return array
     */
    protected static function preview(caller $caller, array $preview): array {
        return ['dry_run' => true] + $preview;
    }

    /**
     * Whether the caller asks for Modify (a delete).
     *
     * @param caller $caller
     * @return bool
     */
    protected static function deleting(caller $caller): bool {
        return $caller->level === features::MODIFY;
    }
}
