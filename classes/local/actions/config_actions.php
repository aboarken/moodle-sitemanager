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

use local_sitemanager\local\api_exception;
use local_sitemanager\local\backups;
use local_sitemanager\local\caller;
use local_sitemanager\local\config_index;
use local_sitemanager\local\features;
use local_sitemanager\local\html;
use local_sitemanager\local\protected_list;
use local_sitemanager\local\secret_mask;

/**
 * Site settings (Site administration). Limited to chosen settings pages. Only settings that appear on an
 * administration page are reached; each change is validated by the setting itself, as on the admin screens.
 * Passwords are shown as set / not set. Protected settings (security, sign-in, mail and proxy servers, paths to
 * programs…) are never read or changed.
 *
 * @package    local_sitemanager
 * @copyright  2026 Abo Arken
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class config_actions extends base {
    /**
     * The actions.
     *
     * @return array
     */
    public function definitions(): array {
        $key = ['name' => self::str('Setting name, e.g. forcetimezone.'),
            'plugin' => self::str('Plugin, e.g. mod_forum or theme_boost; "core" or empty for core settings.')];
        return [
            self::act(
                'config_pages',
                'config',
                false,
                'GET',
                'config/pages',
                'Settings pages you may reach (Site administration), with their number of settings.',
                [],
                [],
                fn(array $p, caller $c) => $this->pages($c)
            ),
            self::act(
                'config_list',
                'config',
                false,
                'GET',
                'config',
                'Settings of one page, of one plugin, or matching a search, with their value, default and description.',
                ['page' => self::str('Settings page name, e.g. sitepolicies, frontpagesettings, themesettingboost.'),
                    'plugin' => self::str('Plugin, e.g. mod_forum; "core" for core settings.'),
                    'search' => self::str('Name or title contains.')] + self::paging(),
                [],
                fn(array $p, caller $c) => $this->list($p, $c)
            ),
            self::act(
                'config_get',
                'config',
                false,
                'GET',
                'config/:plugin/:name',
                'One setting.',
                $key,
                ['name'],
                fn(array $p, caller $c) => $this->get((string) $p['name'], (string) ($p['plugin'] ?? 'core'), $c)
            ),
            self::act(
                'config_set',
                'config',
                true,
                'PUT',
                'config/:plugin/:name',
                'Change a setting. The value is checked like on the settings page. For multi-choice settings send an object '
                . 'or a list as Moodle expects it (read the setting first).',
                $key + ['value' => ['type' => ['string', 'number', 'boolean', 'array', 'object', 'null'],
                    'description' => 'New value.']],
                ['name', 'value'],
                fn(array $p, caller $c) => $this->set((string) $p['name'], (string) ($p['plugin'] ?? 'core'), $p['value'], $c),
                ['undoable' => true]
            ),
        ];
    }

    /**
     * Pages.
     *
     * @param caller $c
     * @return array
     */
    private function pages(caller $c): array {
        $counts = [];
        foreach (config_index::settings() as $entry) {
            $counts[$entry['page']] = ($counts[$entry['page']] ?? 0) + 1;
        }
        $out = [];
        foreach (config_index::pages() as $name => $title) {
            if (protected_list::is_protected_page($name)) {
                continue;
            }
            if ($this->gateway->allows_item($c, 'config', features::READ, $name)) {
                $out[] = ['page' => $name, 'title' => $title, 'settings' => $counts[$name] ?? 0];
            }
        }
        return $out;
    }

    /**
     * A setting as the API shows it.
     *
     * @param array $entry
     * @return array
     */
    private static function export(array $entry): array {
        /** @var \admin_setting $s */
        $s = $entry['setting'];
        $secret = config_index::is_secret($s);
        $value = $s->get_setting();
        $out = [
            'name' => $s->name,
            'plugin' => $s->plugin ?: 'core',
            'page' => $entry['page'],
            'title' => html_to_text((string) $s->visiblename, 0, false),
            'description' => \core_text::substr(trim(html_to_text((string) $s->description, 0, false)), 0, 600),
            'type' => preg_replace('/^admin_setting_/', '', get_class($s)),
            'value' => $secret ? ($value === null || $value === '' ? '(not set)' : '(set)') : $value,
            'default' => $secret ? null : $s->get_defaultsetting(),
            'locked' => config_index::is_locked($s) || protected_list::is_protected_page($entry['page']),
        ];
        if (property_exists($s, 'choices') && is_array($s->choices ?? null)) {
            $out['choices'] = array_map(fn($v) => is_string($v) || $v instanceof \lang_string ? (string) $v : $v, $s->choices);
        }
        return $out;
    }

    /**
     * Whether the caller may read a setting.
     *
     * @param array $entry
     * @param caller $c
     * @return bool
     */
    private function visible(array $entry, caller $c): bool {
        $s = $entry['setting'];
        return !protected_list::is_protected_setting($s->name, (string) ($s->plugin ?? ''), $entry['page'])
            && $this->gateway->allows_item($c, 'config', features::READ, $entry['page']);
    }

    /**
     * List settings.
     *
     * @param array $p
     * @param caller $c
     * @return array
     */
    private function list(array $p, caller $c): array {
        [$limit, $offset] = self::page($p, 100, 500);
        if (empty($p['page']) && empty($p['plugin']) && empty($p['search'])) {
            throw api_exception::make(400, 'missing_parameter', 'page, plugin or search');
        }
        $items = [];
        foreach (config_index::settings() as $entry) {
            $s = $entry['setting'];
            if (!empty($p['page']) && $entry['page'] !== $p['page']) {
                continue;
            }
            if (!empty($p['plugin']) && ($s->plugin ?: 'core') !== ($p['plugin'] === 'moodle' ? 'core' : $p['plugin'])) {
                continue;
            }
            if (!empty($p['search']) && stripos($s->name . ' ' . $s->visiblename, $p['search']) === false) {
                continue;
            }
            if ($this->visible($entry, $c)) {
                $items[] = self::export($entry);
            }
        }
        return ['total' => count($items), 'items' => array_slice($items, $offset, $limit)];
    }

    /**
     * A setting the caller may reach.
     *
     * @param string $name
     * @param string $plugin
     * @param caller $c
     * @param int $level
     * @return array
     */
    private function entry(string $name, string $plugin, caller $c, int $level): array {
        if (protected_list::is_protected_setting($name, $plugin)) {
            throw api_exception::make(403, 'protected_setting', $plugin . '/' . $name);
        }
        $entry = config_index::find($name, $plugin);
        if (!$entry) {
            throw api_exception::make(404, 'not_found', 'setting ' . $plugin . '/' . $name);
        }
        if (protected_list::is_protected_page($entry['page'])) {
            throw api_exception::make(403, 'protected_setting', $plugin . '/' . $name);
        }
        $this->gateway->require_item($c, 'config', $level, $entry['page']);
        if ($level >= features::WRITE && config_index::is_locked($entry['setting'])) {
            throw api_exception::make(403, 'protected_setting', $plugin . '/' . $name);
        }
        return $entry;
    }

    /**
     * One setting.
     *
     * @param string $name
     * @param string $plugin
     * @param caller $c
     * @return array
     */
    private function get(string $name, string $plugin, caller $c): array {
        return self::export($this->entry($name, $plugin, $c, features::READ));
    }

    /**
     * Change a setting.
     *
     * @param string $name
     * @param string $plugin
     * @param mixed $value
     * @param caller $c
     * @return array
     */
    private function set(string $name, string $plugin, mixed $value, caller $c): array {
        $entry = $this->entry($name, $plugin, $c, features::WRITE);
        /** @var \admin_setting $s */
        $s = $entry['setting'];
        if (is_bool($value)) {
            $value = $value ? '1' : '0';
        } else if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        } else if ($value === null) {
            $value = '';
        }
        $secret = config_index::is_secret($s);
        // A setting that holds roles (a default role, the roles of a list) can never name a protected role.
        if (config_index::holds_roles($s) && protected_list::names_protected_role($value)) {
            throw api_exception::make(403, 'protected_role', ($s->plugin ?: 'core') . '/' . $s->name);
        }
        // Text that is shown to everyone is cleaned like any other HTML the assistant writes.
        if (is_string($value) && $s instanceof \admin_setting_confightmleditor) {
            $value = html::clean($value);
        }
        $before = $s->get_setting();
        // A single-choice setting ignores a value it does not offer: refuse it instead.
        if (
            $s instanceof \admin_setting_configselect && !($s instanceof \admin_setting_configmultiselect)
                && $s->load_choices() && is_array($s->choices) && !array_key_exists((string) $value, $s->choices)
        ) {
            throw api_exception::make(422, 'invalid_value', implode(', ', array_slice(array_map(
                'strval',
                array_keys($s->choices)
            ), 0, 50)));
        }
        if (method_exists($s, 'validate')) {
            $error = $s->validate($value);
            if ($error !== true && $error !== '' && $error !== null && $error !== false) {
                throw api_exception::make(422, 'invalid_value', html_to_text((string) $error, 0, false));
            }
        }
        if ($c->dryrun) {
            return self::preview($c, ['setting' => ($s->plugin ?: 'core') . '/' . $s->name,
                'before' => $secret ? '(hidden)' : $before, 'after' => $secret ? '(hidden)' : $value]);
        }
        backups::config($c, $s->name, (string) ($s->plugin ?? ''));
        $error = $s->write_setting($value);
        if ($error !== '') {
            throw api_exception::make(422, 'invalid_value', html_to_text((string) $error, 0, false));
        }
        // Run what the settings page runs after a change (e.g. the theme cache is reset).
        $s->post_write_settings($before);
        secret_mask::reset();
        config_index::reset();
        $entry = config_index::find($name, $plugin);
        // Whether a key or password changed is not told: "unchanged" would confirm a guess of the stored value.
        if ($secret) {
            return self::export($entry) + ['secrets_not_listed' => true];
        }
        return self::export($entry) + ['changed' => $before !== $entry['setting']->get_setting()];
    }
}
