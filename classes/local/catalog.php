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
 * Every action of the API, collected from the providers (one provider per permission).
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class catalog {
    /** @var string[] Provider classes. */
    public const PROVIDERS = [
        actions\system_actions::class,
        actions\siteinfo_actions::class,
        actions\health_actions::class,
        actions\cache_actions::class,
        actions\reports_actions::class,
        actions\categories_actions::class,
        actions\courses_actions::class,
        actions\content_actions::class,
        actions\enrolments_actions::class,
        actions\cohorts_actions::class,
        actions\files_actions::class,
        actions\tasks_actions::class,
        actions\users_actions::class,
        actions\roles_actions::class,
        actions\config_actions::class,
        actions\plugins_actions::class,
        actions\maintenance_actions::class,
        actions\database_actions::class,
        actions\cli_actions::class,
    ];

    /** @var action[]|null By name */
    private ?array $actions = null;

    /**
     * Constructor.
     *
     * @param gateway $gateway
     */
    public function __construct(
        /** @var gateway The gateway the actions use for their checks */
        private readonly gateway $gateway
    ) {
    }

    /**
     * All actions by name.
     *
     * @return action[]
     */
    public function all(): array {
        if ($this->actions === null) {
            $this->actions = [];
            foreach (self::PROVIDERS as $class) {
                /** @var actions\base $provider */
                $provider = new $class($this->gateway);
                foreach ($provider->definitions() as $def) {
                    if (isset($this->actions[$def->name])) {
                        throw new \coding_exception('Duplicate action ' . $def->name);
                    }
                    $this->actions[$def->name] = $def;
                }
            }
        }
        return $this->actions;
    }

    /**
     * One action.
     *
     * @param string $name
     * @return action|null
     */
    public function get(string $name): ?action {
        return $this->all()[$name] ?? null;
    }

    /**
     * The actions of one permission.
     *
     * @param string $feature
     * @return action[]
     */
    public function of_feature(string $feature): array {
        return array_filter($this->all(), fn(action $a) => $a->feature === $feature);
    }

    /**
     * Find the action of a REST request.
     *
     * @param string $method
     * @param string $path Path below the base address, without slashes around it
     * @return array{0: action, 1: array}|null The action and the path variables
     */
    public function route(string $method, string $path): ?array {
        $path = trim($path, '/');
        $allowed = [];
        foreach ($this->all() as $def) {
            $vars = self::match($def->path, $path);
            if ($vars === null) {
                continue;
            }
            if ($def->method === $method) {
                return [$def, $vars];
            }
            $allowed[] = $def->method;
        }
        if ($allowed) {
            throw api_exception::make(405, 'method_not_allowed', implode(', ', array_unique($allowed)));
        }
        return null;
    }

    /**
     * Match a path pattern such as "courses/:id" against a path.
     *
     * @param string $pattern
     * @param string $path
     * @return array|null The variables, or null when it does not match
     */
    public static function match(string $pattern, string $path): ?array {
        $p = explode('/', trim($pattern, '/'));
        $s = $path === '' ? [''] : explode('/', $path);
        if (count($p) !== count($s)) {
            return null;
        }
        $vars = [];
        foreach ($p as $i => $part) {
            if (str_starts_with($part, ':')) {
                if ($s[$i] === '') {
                    return null;
                }
                $vars[substr($part, 1)] = rawurldecode($s[$i]);
            } else if ($part !== $s[$i]) {
                return null;
            }
        }
        return $vars;
    }
}
