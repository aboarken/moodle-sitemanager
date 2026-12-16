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
use local_sitemanager\local\features;
use local_sitemanager\local\protected_list;

/**
 * Plugins: list them, enable or disable them, uninstall add-ons. Limited to chosen plugin types.
 * Sign-in methods, MFA factors, web service protocols and Site Manager itself can never be changed.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class plugins_actions extends base {
    /**
     * The actions.
     *
     * @return array
     */
    public function definitions(): array {
        $component = ['component' => self::str('Plugin, e.g. mod_forum, block_html, filter_mathjaxloader.')];
        return [
            self::act(
                'plugins_list',
                'plugins',
                false,
                'GET',
                'plugins',
                'Installed plugins with their version, whether they are enabled, part of Moodle or an add-on.',
                ['type' => self::str('Only this plugin type, e.g. mod, block, theme.'),
                    'addons_only' => self::bool('Only plugins that are not part of Moodle.')],
                [],
                fn(array $p, caller $c) => $this->list($p, $c)
            ),
            self::act(
                'plugins_get',
                'plugins',
                false,
                'GET',
                'plugins/:component',
                'One plugin.',
                $component,
                ['component'],
                fn(array $p, caller $c) => self::export($this->plugin($p['component'], $c, features::READ), true)
            ),
            self::act(
                'plugins_enable',
                'plugins',
                true,
                'POST',
                'plugins/:component/enable',
                'Enable a plugin (for plugin types that can be enabled and disabled).',
                $component,
                ['component'],
                fn(array $p, caller $c) => $this->toggle($p['component'], true, $c),
                ['undoable' => true]
            ),
            self::act(
                'plugins_disable',
                'plugins',
                true,
                'POST',
                'plugins/:component/disable',
                'Disable a plugin.',
                $component,
                ['component'],
                fn(array $p, caller $c) => $this->toggle($p['component'], false, $c),
                ['undoable' => true, 'confirm' => true]
            ),
            self::act(
                'plugins_uninstall',
                'plugins',
                true,
                'DELETE',
                'plugins/:component',
                'Uninstall an add-on: its data and tables are deleted. The code folder stays on the server. Cannot be undone.',
                $component,
                ['component'],
                fn(array $p, caller $c) => $this->uninstall($p['component'], $c),
                ['confirm' => true, 'confirmlocked' => true, 'destructive' => true]
            ),
        ];
    }

    /**
     * A plugin the caller may reach.
     *
     * @param string $component
     * @param caller $c
     * @param int $level
     * @return \core\plugininfo\base
     */
    private function plugin(string $component, caller $c, int $level): \core\plugininfo\base {
        $component = clean_param($component, PARAM_COMPONENT);
        $info = \core_plugin_manager::instance()->get_plugin_info($component);
        if (!$info) {
            throw api_exception::make(404, 'not_found', 'plugin ' . $component);
        }
        $this->gateway->require_item($c, 'plugins', $level, $info->type);
        if ($level >= features::WRITE && protected_list::is_protected_plugin($info->component)) {
            throw api_exception::make(403, 'protected_plugin', $info->component);
        }
        return $info;
    }

    /**
     * A plugin as the API shows it.
     *
     * @param \core\plugininfo\base $p
     * @param bool $full
     * @return array
     */
    private static function export(\core\plugininfo\base $p, bool $full = false): array {
        $out = [
            'component' => $p->component,
            'type' => $p->type,
            'name' => (string) $p->displayname,
            'release' => $p->release,
            'version' => $p->versiondisk,
            'version_installed' => $p->versiondb,
            'enabled' => $p->is_enabled(),
            'standard' => $p->is_standard(),
        ];
        if ($full) {
            $out['can_disable'] = $p::plugintype_supports_disabling();
            $out['can_uninstall'] = !$p->is_standard() && \core_plugin_manager::instance()->can_uninstall_plugin($p->component);
            $out['dependencies'] = $p->get_other_required_plugins();
            $out['required_by'] = \core_plugin_manager::instance()->other_plugins_that_require($p->component);
            $out['protected'] = protected_list::is_protected_plugin($p->component);
        }
        return $out;
    }

    /**
     * List plugins.
     *
     * @param array $p
     * @param caller $c
     * @return array
     */
    private function list(array $p, caller $c): array {
        $out = [];
        foreach (\core_plugin_manager::instance()->get_plugins() as $type => $plugins) {
            if (!empty($p['type']) && $type !== $p['type']) {
                continue;
            }
            if (!$this->gateway->allows_item($c, 'plugins', features::READ, $type)) {
                continue;
            }
            foreach ($plugins as $plugin) {
                if (!empty($p['addons_only']) && $plugin->is_standard()) {
                    continue;
                }
                $out[] = self::export($plugin);
            }
        }
        return $out;
    }

    /**
     * Enable or disable.
     *
     * @param string $component
     * @param bool $enable
     * @param caller $c
     * @return array
     */
    private function toggle(string $component, bool $enable, caller $c): array {
        $info = $this->plugin($component, $c, features::WRITE);
        $class = get_class($info);
        if (!$class::plugintype_supports_disabling()) {
            throw api_exception::make(409, 'cannot_disable', $info->component);
        }
        $was = (bool) $info->is_enabled();
        if ($c->dryrun) {
            return self::preview($c, ['component' => $info->component, 'enabled_before' => $was, 'enabled_after' => $enable]);
        }
        // Moodle keeps the enabled state in settings: they are backed up so the change can be undone.
        foreach (self::state_settings($info) as [$plugin, $name]) {
            backups::config($c, $name, $plugin);
        }
        $class::enable_plugin($info->name, $enable ? 1 : 0);
        \core_plugin_manager::reset_caches();
        $info = \core_plugin_manager::instance()->get_plugin_info($info->component);
        return ['component' => $info->component, 'enabled' => (bool) $info->is_enabled(), 'changed' => $was !== $enable];
    }

    /**
     * The settings that hold whether a plugin is enabled.
     *
     * @param \core\plugininfo\base $info
     * @return array[] [plugin, name] pairs
     */
    private static function state_settings(\core\plugininfo\base $info): array {
        $out = [[$info->component, 'disabled'], [$info->component, 'enabled']];
        $global = ['mod' => null, 'block' => null, 'filter' => null, 'enrol' => ['', 'enrol_plugins_enabled'],
            'editor' => ['', 'texteditors'], 'qtype' => null, 'repository' => null, 'format' => null,
            'media' => ['', 'media_plugins_sortorder'], 'tool' => null, 'qbehaviour' => ['question', 'disabledbehaviours'],
            'dataformat' => ['', 'dataformat_plugins_sortorder'], 'availability' => null,
            'fileconverter' => ['', 'converter_plugins_sortorder'],
            'customfield' => null, 'contenttype' => null, 'h5plib' => ['', 'h5plibraryhandler'], 'search' => ['', 'searchengine'],
            'cachelock' => null, 'tiny' => null, 'aiprovider' => null, 'aiplacement' => null];
        if (!empty($global[$info->type])) {
            $out[] = $global[$info->type];
        }
        return $out;
    }

    /**
     * Uninstall an add-on.
     *
     * @param string $component
     * @param caller $c
     * @return array
     */
    private function uninstall(string $component, caller $c): array {
        $info = $this->plugin($component, $c, features::MODIFY);
        $pm = \core_plugin_manager::instance();
        if ($info->is_standard()) {
            throw api_exception::make(403, 'standard_plugin', $info->component);
        }
        if (!$pm->can_uninstall_plugin($info->component)) {
            throw api_exception::make(409, 'cannot_uninstall', $info->component);
        }
        if ($c->dryrun) {
            return self::preview($c, ['action' => 'uninstall', 'plugin' => self::export($info, true), 'undo' => 'not possible']);
        }
        $progress = new \progress_trace_buffer(new \text_progress_trace(), false);
        $ok = $pm->uninstall_plugin($info->component, $progress);
        $progress->finished();
        return ['component' => $info->component, 'uninstalled' => (bool) $ok,
            'output' => \core_text::substr($progress->get_buffer(), 0, 4000)];
    }
}
