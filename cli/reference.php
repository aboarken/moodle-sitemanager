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

/**
 * Write docs/REFERENCE.md: every REST endpoint and MCP tool, generated from the catalog.
 *
 * Usage: php local/sitemanager/cli/reference.php > local/sitemanager/docs/REFERENCE.md
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:disable moodle.Strings.ForbiddenStrings.Found -- Markdown code spans use backticks.

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');

use local_sitemanager\local\features;
use local_sitemanager\local\gateway;

$catalog = (new gateway())->catalog;
$out = [];
$out[] = '# Site Manager for Moodle: REST API and MCP tools';
$out[] = '';
$out[] = 'Generated from the code by `cli/reference.php`. Every REST endpoint is also an MCP tool with the same name and '
    . 'parameters.';
$out[] = '';
$out[] = '* REST base address: `https://example.com/local/sitemanager/api.php/` (or `api.php?route=…` where the server does '
    . 'not pass path info)';
$out[] = '* MCP endpoint: `https://example.com/local/sitemanager/mcp.php` (Streamable HTTP, JSON-RPC 2.0)';
$out[] = '* Header: `Authorization: Bearer YOUR_TOKEN` (or `X-SiteManager-Token: YOUR_TOKEN`)';
$out[] = '* Writes accept `dry_run` (see exactly what would change) and `confirm` (the code of a two-step confirmation).';
$out[] = '* Position: *Read* lists and reads; *Write* adds and changes; *Modify* also deletes.';
$out[] = '';
$groups = ['system' => []];
foreach (features::keys() as $f) {
    $groups[$f] = [];
}
foreach ($catalog->all() as $def) {
    $groups[$def->feature][] = $def;
}
$out[] = '## Contents';
$out[] = '';
foreach ($groups as $f => $defs) {
    $title = $f === 'system' ? 'Always available' : get_string('feature_' . $f, 'local_sitemanager');
    $out[] = '* [' . $title . '](#' . str_replace(' ', '-', strtolower(preg_replace('/[^A-Za-z0-9 -]/', '', $title))) . ')';
}
$out[] = '';
foreach ($groups as $f => $defs) {
    if ($f === 'system') {
        $out[] = '## Always available';
        $out[] = '';
        $out[] = 'Every user who can connect has these tools.';
    } else {
        $out[] = '## ' . get_string('feature_' . $f, 'local_sitemanager');
        $out[] = '';
        $out[] = get_string('feature_' . $f . '_desc', 'local_sitemanager') . ' Risk: **' . features::risk($f) . '**. Highest '
            . 'position: **' . features::level_name(features::max($f)) . '**. Limited to: ' . features::kind($f)
            . (features::always_approval($f) ? '. Every change needs approval.' : '.');
    }
    $out[] = '';
    foreach ($defs as $def) {
        $level = features::level_name($def->base_level());
        $out[] = '### `' . $def->name . '`';
        $out[] = '';
        $out[] = '`' . $def->method . ' ' . $def->path . '` · needs **' . $level . '**'
            . ($def->undoable ? ' · can be undone' : '') . ($def->confirm === true ? ' · risky (approval by default)' : '');
        $out[] = '';
        $out[] = $def->description;
        $out[] = '';
        $schema = $def->input_schema();
        $props = (array) $schema['properties'];
        if ($props) {
            $out[] = '| Parameter | Type | Required | Description |';
            $out[] = '|---|---|---|---|';
            foreach ($props as $name => $p) {
                $type = is_array($p['type'] ?? null) ? implode('|', $p['type']) : (string) ($p['type'] ?? '');
                $desc = str_replace('|', '\\|', (string) ($p['description'] ?? ''));
                if (!empty($p['enum'])) {
                    $desc .= ' One of: ' . implode(', ', array_map(fn($v) => '`' . $v . '`', $p['enum'])) . '.';
                }
                $out[] = '| `' . $name . '` | ' . $type . ' | ' . (in_array($name, $schema['required'] ?? [], true) ? 'yes' : '')
                    . ' | ' . $desc . ' |';
            }
            $out[] = '';
        }
        $path = preg_replace_callback('/:([a-z_]+)/', fn($m) => '{' . $m[1] . '}', $def->path);
        $curl = 'curl' . ($def->method !== 'GET' ? ' -X ' . $def->method : '') . ' "$SM/' . $path
            . '" -H "Authorization: Bearer $TOKEN"';
        if (in_array($def->method, ['POST', 'PUT', 'PATCH'], true) && isset($props['data'])) {
            $curl .= " \\\n  -H \"Content-Type: application/json\" -d '{\"data\": {…}}'";
        }
        $out[] = '```bash';
        $out[] = $curl;
        $out[] = '```';
        $out[] = '';
    }
}
echo implode("\n", $out) . "\n";
