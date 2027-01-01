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

use local_sitemanager\local\caller;
use local_sitemanager\local\features;
use local_sitemanager\local\gateway;
use local_sitemanager\local\permissions;
use local_sitemanager\local\state;

/**
 * Helpers of the Site Manager tests: an assistant user with a role, permissions and a caller.
 *
 * @package    local_sitemanager
 * @copyright  2026 Abo Arken
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait generator_trait {
    /**
     * A user with a new role in the system context that may use Site Manager, and the API turned on.
     *
     * @param array $levels permission => position (int) or [position, items, approval]
     * @return array [user, roleid]
     */
    protected function make_assistant(array $levels): array {
        $user = $this->getDataGenerator()->create_user(['username' => 'aitest' . strtolower(random_string(6))]);
        $roleid = $this->getDataGenerator()->create_role(['shortname' => 'smtest' . strtolower(random_string(6))]);
        set_role_contextlevels($roleid, [CONTEXT_SYSTEM]);
        assign_capability('local/sitemanager:use', CAP_ALLOW, $roleid, \context_system::instance()->id, true);
        role_assign($roleid, $user->id, \context_system::instance()->id);
        accesslib_clear_all_caches_for_unit_testing();
        $this->set_levels($roleid, $levels);
        // A role gives nothing until an administrator turns it on.
        (new permissions())->turn_role_on($roleid);
        state::turn_on(0);
        return [$user, $roleid];
    }

    /**
     * Set permissions of a role.
     *
     * @param int $roleid
     * @param array $levels
     */
    protected function set_levels(int $roleid, array $levels): void {
        $p = new permissions();
        foreach ($levels as $feature => $value) {
            $value = (array) $value;
            $p->save($roleid, $feature, (int) $value[0], $value[1] ?? null, $value[2] ?? features::APPROVAL_RISKY);
        }
    }

    /**
     * A caller for a user, as if the request came over HTTPS.
     *
     * @param \stdClass $user
     * @param string $transport
     * @return caller
     */
    protected function caller_for(\stdClass $user, string $transport = 'rest'): caller {
        $this->setUser($user);
        $c = caller::for_user($user, $transport);
        $c->https = true;
        $c->ip = '203.0.113.5';
        return $c;
    }

    /**
     * Run an action and return the response body.
     *
     * @param caller $c
     * @param string $action
     * @param array $params
     * @return array
     */
    protected function run_action(caller $c, string $action, array $params = []): array {
        $response = (new gateway())->run($action, $params, $c);
        $body = $response->body;
        $this->assertIsArray($body);
        $body['_status'] = $response->status;
        return $body;
    }

    /**
     * Run a change that needs confirmation: the first call gives the code, the second uses it.
     *
     * @param caller $c
     * @param string $action
     * @param array $params
     * @return array
     */
    protected function run_confirmed(caller $c, string $action, array $params): array {
        $first = $this->run_action($c, $action, $params);
        if (empty($first['confirmation_required'])) {
            return $first;
        }
        return $this->run_action($c, $action, $params + ['confirm' => $first['confirm_code']]);
    }
}
