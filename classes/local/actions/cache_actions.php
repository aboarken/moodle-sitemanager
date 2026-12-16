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

use local_sitemanager\local\caller;
use local_sitemanager\local\features;
use local_sitemanager\local\item_lists;

/**
 * Cache: list and purge Moodle's caches.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class cache_actions extends base {
    /** @var string[] What each cache is. */
    private const DESCRIPTIONS = [
        'all' => 'Every cache of the site (Purge all caches)',
        'theme' => 'Theme CSS and images',
        'lang' => 'Language strings',
        'js' => 'JavaScript',
        'template' => 'Mustache templates',
        'courses' => 'Course content cache (activities and sections of every course)',
        'muc' => 'Every cache store of the Moodle Universal Cache',
        'filters' => 'Text filter cache',
    ];

    /**
     * The actions.
     *
     * @return array
     */
    public function definitions(): array {
        return [
            self::act(
                'cache_list',
                'cache',
                false,
                'GET',
                'cache',
                'The caches you may purge.',
                [],
                [],
                function (array $p, caller $c) {
                    $out = [];
                    foreach (item_lists::CACHES as $k) {
                        if ($this->gateway->allows_item($c, 'cache', features::READ, $k)) {
                            $out[] = ['cache' => $k, 'description' => self::DESCRIPTIONS[$k]];
                        }
                    }
                    return $out;
                }
            ),
            self::act(
                'cache_purge',
                'cache',
                true,
                'POST',
                'cache/purge',
                'Purge a cache. "all" purges every cache of the site, like Site administration > Development > Purge caches.',
                ['cache' => self::str('Which cache.', item_lists::CACHES)],
                ['cache'],
                function (array $p, caller $c) {
                    $cache = $p['cache'];
                    $this->gateway->require_item($c, 'cache', features::WRITE, $cache);
                    if ($c->dryrun) {
                        return self::preview($c, ['cache' => $cache, 'would_purge' => self::DESCRIPTIONS[$cache]]);
                    }
                    self::purge($cache);
                    return ['cache' => $cache, 'purged' => true];
                },
                ['target' => 'cache']
            ),
        ];
    }

    /**
     * Purge one cache.
     *
     * @param string $cache
     */
    public static function purge(string $cache): void {
        switch ($cache) {
            case 'all':
                purge_all_caches();
                break;
            case 'theme':
                theme_reset_all_caches();
                break;
            case 'lang':
                get_string_manager()->reset_caches();
                break;
            case 'js':
                js_reset_all_caches();
                break;
            case 'template':
                template_reset_all_caches();
                break;
            case 'courses':
                \cache::make('core', 'coursemodinfo')->purge();
                increment_revision_number('course', 'cacherev', '');
                break;
            case 'muc':
                \cache_helper::purge_all();
                break;
            case 'filters':
                reset_text_filters_cache();
                break;
        }
    }
}
