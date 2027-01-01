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

namespace local_sitemanager;

use local_sitemanager\local\api_exception;
use local_sitemanager\local\catalog;
use local_sitemanager\local\features;
use local_sitemanager\local\gateway;
use local_sitemanager\local\permissions;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_sitemanager\local\catalog::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_sitemanager\local\permissions::class)]
/**
 * Tests of the catalog of actions, the REST routes and the permissions per role.
 *
 * @package    local_sitemanager
 * @copyright  2026 Abo Arken
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_sitemanager\local\catalog
 * @covers     \local_sitemanager\local\permissions
 */
final class catalog_test extends \advanced_testcase {
    public function test_every_action_is_well_formed(): void {
        $this->resetAfterTest();
        $gateway = new gateway();
        $routes = [];
        $features = [];
        foreach ($gateway->catalog->all() as $name => $def) {
            $this->assertMatchesRegularExpression('/^[a-z][a-z_]+$/', $name);
            $this->assertTrue($def->feature === 'system' || features::exists($def->feature), $name);
            $this->assertNotSame('', $def->description, $name);
            $schema = $def->input_schema();
            foreach ($def->required as $req) {
                $this->assertArrayHasKey($req, (array) $schema['properties'], $name);
            }
            preg_match_all('/:([a-z_]+)/', $def->path, $m);
            foreach ($m[1] as $var) {
                $this->assertArrayHasKey($var, (array) $schema['properties'], $name . ' path variable ' . $var);
            }
            $key = $def->method . ' ' . preg_replace('/:[a-z_]+/', ':x', $def->path);
            $this->assertArrayNotHasKey($key, $routes, 'Two actions share ' . $key);
            $routes[$key] = $name;
            $features[$def->feature] = true;
            $this->assertNotFalse(json_encode(\local_sitemanager\local\mcp\server::describe_tool($def)));
        }
        foreach (features::keys() as $f) {
            $this->assertArrayHasKey($f, $features, 'No action for ' . $f);
            $this->assertTrue(get_string_manager()->string_exists('feature_' . $f, 'local_sitemanager'));
            $this->assertTrue(get_string_manager()->string_exists('feature_' . $f . '_desc', 'local_sitemanager'));
        }
    }

    public function test_routes(): void {
        $this->resetAfterTest();
        $catalog = (new gateway())->catalog;
        [$def, $vars] = $catalog->route('GET', 'courses/12');
        $this->assertSame('courses_get', $def->name);
        $this->assertSame(['id' => '12'], $vars);
        [$def, $vars] = $catalog->route('PATCH', 'courses/5/sections/2');
        $this->assertSame('content_section_update', $def->name);
        $this->assertSame(['courseid' => '5', 'section' => '2'], $vars);
        $this->assertNull($catalog->route('GET', 'nothing/here'));
        $this->expectException(api_exception::class);
        $catalog->route('PUT', 'courses/12');
    }

    public function test_permissions_per_role(): void {
        $this->resetAfterTest();
        $p = new permissions();
        $p->save(10, 'courses', features::READ, null, features::APPROVAL_NONE);
        $p->save(11, 'courses', features::MODIFY, ['5', '6'], features::APPROVAL_ALL);
        $p->save(12, 'courses', features::WRITE, ['7'], features::APPROVAL_RISKY);
        $p->save(10, 'siteinfo', features::MODIFY, null, features::APPROVAL_RISKY);

        // A role gives nothing until it is turned on.
        $this->assertSame(features::OFF, $p->mode([10, 11], 'courses'));
        $this->assertFalse($p->has_any([10, 11, 12]));
        foreach ([10, 11, 12] as $roleid) {
            $p->turn_role_on($roleid);
        }

        $this->assertSame(features::MODIFY, $p->mode([10, 11], 'courses'));
        $this->assertSame(features::READ, $p->mode_for([10, 11], 'courses', '9'));
        $this->assertSame(features::MODIFY, $p->mode_for([10, 11], 'courses', ['1', '6']));
        // Positions above what a permission offers are capped.
        $this->assertSame(features::READ, $p->mode([10], 'siteinfo'));
        $this->assertNull($p->items([10, 11], 'courses', features::READ));
        $this->assertSame(['5', '6', '7'], $p->items([10, 11, 12], 'courses', features::WRITE));
        $this->assertSame(features::APPROVAL_ALL, $p->approval([11, 12], 'courses'));
        $this->assertSame(features::APPROVAL_RISKY, $p->approval([12], 'courses'));
        $this->assertTrue($p->has_any([12]));
        $this->assertFalse($p->has_any([99]));
        $this->assertTrue($p->widens(12, 'courses', features::WRITE, ['7', '8']));
        $this->assertFalse($p->widens(12, 'courses', features::WRITE, []));
        $this->assertTrue($p->widens(12, 'courses', features::WRITE, null));
        $this->assertTrue($p->widens(12, 'courses', features::MODIFY, ['7']));
    }

    public function test_install_defaults(): void {
        $this->resetAfterTest();
        $p = new permissions();
        // Nothing is on after installation: the administrators' two Read permissions count once their role is turned on.
        $this->assertSame(features::OFF, $p->mode([permissions::ADMINS], 'siteinfo'));
        $this->assertFalse($p->role_is_on(permissions::ADMINS));
        $p->turn_role_on(permissions::ADMINS);
        $this->assertSame(features::READ, $p->mode([permissions::ADMINS], 'siteinfo'));
        $this->assertSame(features::OFF, $p->mode([permissions::ADMINS], 'database'));
        $this->assertSame(0, (int) get_config('local_sitemanager', 'masteron'));
    }
}
