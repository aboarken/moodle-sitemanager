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

use local_sitemanager\local\backups;
use local_sitemanager\local\caller;

/**
 * Maintenance mode: only administrators can use the site while it is on.
 * Site Manager's API keeps working, so the assistant can turn it off again.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class maintenance_actions extends base {
    /**
     * The actions.
     *
     * @return array
     */
    public function definitions(): array {
        return [
            self::act(
                'maintenance_status',
                'maintenance',
                false,
                'GET',
                'maintenance',
                'Whether maintenance mode is on, and its message.',
                [],
                [],
                fn(array $p, caller $c) => self::status()
            ),
            self::act(
                'maintenance_enable',
                'maintenance',
                true,
                'POST',
                'maintenance/enable',
                'Turn maintenance mode on: only administrators can use the site.',
                ['message' => self::str('Message shown to visitors (HTML).')],
                [],
                fn(array $p, caller $c) => $this->set(true, $p['message'] ?? null, $c),
                ['undoable' => true, 'confirm' => true]
            ),
            self::act(
                'maintenance_disable',
                'maintenance',
                true,
                'POST',
                'maintenance/disable',
                'Turn maintenance mode off.',
                [],
                [],
                fn(array $p, caller $c) => $this->set(false, null, $c),
                ['undoable' => true]
            ),
        ];
    }

    /**
     * The state.
     *
     * @return array
     */
    private static function status(): array {
        global $CFG;
        return ['enabled' => !empty($CFG->maintenance_enabled), 'message' => (string) ($CFG->maintenance_message ?? ''),
            'cli_maintenance' => file_exists($CFG->dataroot . '/climaintenance.html')];
    }

    /**
     * Turn on or off.
     *
     * @param bool $on
     * @param string|null $message
     * @param caller $c
     * @return array
     */
    private function set(bool $on, ?string $message, caller $c): array {
        $before = self::status();
        if ($c->dryrun) {
            $after = ['enabled' => $on] + ($message !== null ? ['message' => $message] : []);
            return self::preview($c, ['before' => $before, 'after' => $after]);
        }
        backups::config($c, 'maintenance_enabled');
        set_config('maintenance_enabled', $on ? 1 : 0);
        if ($message !== null) {
            backups::config($c, 'maintenance_message');
            set_config('maintenance_message', clean_text($message, FORMAT_HTML));
        }
        return self::status() + ['changed' => $before['enabled'] !== $on];
    }
}
