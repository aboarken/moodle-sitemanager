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
 * One action of the API. It is a REST endpoint and an MCP tool at the same time.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class action {
    /**
     * Constructor.
     *
     * @param string $name Tool name, e.g. courses_list
     * @param string $feature Permission key (or "system")
     * @param bool $write Changes something (needs Write; deleting needs Modify)
     * @param string $method HTTP method of the REST endpoint
     * @param string $path REST path, e.g. "courses/:id"
     * @param string $description English description for the AI client
     * @param array $params JSON schema of each parameter
     * @param string[] $required Required parameters
     * @param \Closure $handler function(array $params, caller $caller): mixed
     * @param bool|\Closure $confirm Two-step confirmation under "Risky changes only": bool or function(params, caller)
     * @param bool $destructive Deletes or overwrites something
     * @param string|null $target Parameter used as the log target
     * @param \Closure|null $available function(caller): bool, whether the tool exists on this site
     * @param bool|\Closure $deletes Deletes something, so it needs Modify (DELETE requests always do)
     * @param bool $confirmlocked The built-in confirmation cannot be removed by "No approval"
     * @param bool $undoable The changes it makes are backed up and can be undone
     */
    public function __construct(
        /** @var string Tool name */
        public readonly string $name,
        /** @var string Permission key */
        public readonly string $feature,
        /** @var bool Changes something */
        public readonly bool $write,
        /** @var string HTTP method */
        public readonly string $method,
        /** @var string REST path */
        public readonly string $path,
        /** @var string Description */
        public readonly string $description,
        /** @var array Parameters */
        public readonly array $params,
        /** @var string[] Required parameters */
        public readonly array $required,
        /** @var \Closure Handler */
        public readonly \Closure $handler,
        /** @var bool|\Closure Confirmation */
        public readonly bool|\Closure $confirm = false,
        /** @var bool Destructive */
        public readonly bool $destructive = false,
        /** @var string|null Log target */
        public readonly ?string $target = null,
        /** @var \Closure|null Availability */
        public readonly ?\Closure $available = null,
        /** @var bool|\Closure Deletes */
        public readonly bool|\Closure $deletes = false,
        /** @var bool Confirmation locked */
        public readonly bool $confirmlocked = false,
        /** @var bool Undoable */
        public readonly bool $undoable = false
    ) {
    }

    /**
     * The lowest position the action can need: Read, Write, or Modify for one that always deletes.
     *
     * @return int
     */
    public function base_level(): int {
        if (!$this->write) {
            return features::READ;
        }
        return ($this->method === 'DELETE' || $this->deletes === true) ? features::MODIFY : features::WRITE;
    }

    /**
     * The position this call needs.
     *
     * @param array $params
     * @return int
     */
    public function level(array $params): int {
        $level = $this->base_level();
        if ($level === features::WRITE && $this->deletes instanceof \Closure && ($this->deletes)($params)) {
            return features::MODIFY;
        }
        return $level;
    }

    /**
     * JSON schema of the input (MCP inputSchema), with dry_run and confirm for writes.
     *
     * @return array
     */
    public function input_schema(): array {
        $props = $this->params;
        if ($this->write) {
            $props['dry_run'] = ['type' => 'boolean',
                'description' => 'Return exactly what would change, without changing anything.'];
            $props['confirm'] = ['type' => 'string',
                'description' => 'Confirmation code returned by the first call, for changes that need two-step confirmation.'];
        }
        $schema = ['type' => 'object', 'properties' => $props ?: new \stdClass()];
        if ($this->required) {
            $schema['required'] = array_values($this->required);
        }
        $schema['additionalProperties'] = false;
        return $schema;
    }

    /**
     * Whether this call needs two-step confirmation.
     *
     * @param array $params
     * @param caller $caller
     * @param string $approval What the user's roles chose for the permission
     * @return bool
     */
    public function needs_confirmation(array $params, caller $caller, string $approval): bool {
        if (!$this->write) {
            return false;
        }
        if (features::exists($this->feature) && features::always_approval($this->feature)) {
            return true;
        }
        $builtin = $this->confirm instanceof \Closure ? (bool) ($this->confirm)($params, $caller) : $this->confirm;
        if ($builtin && $this->confirmlocked) {
            return true;
        }
        return match ($approval) {
            features::APPROVAL_ALL => true,
            features::APPROVAL_NONE => false,
            default => $builtin,
        };
    }

    /**
     * MCP tool annotations.
     *
     * @return array
     */
    public function annotations(): array {
        return [
            'title' => ucfirst(str_replace('_', ' ', $this->name)),
            'readOnlyHint' => !$this->write,
            'destructiveHint' => $this->write && ($this->destructive || $this->base_level() === features::MODIFY),
            'idempotentHint' => !$this->write || $this->method === 'PUT',
            'openWorldHint' => false,
        ];
    }
}
