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

use local_sitemanager\local\activity_log;
use local_sitemanager\local\confirmations;
use local_sitemanager\local\features;
use local_sitemanager\local\settings;
use local_sitemanager\local\state;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/generator_trait.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\local_sitemanager\local\gateway::class)]
/**
 * Tests of the gateway: the checks every request goes through.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_sitemanager\local\gateway
 */
final class gateway_test extends \advanced_testcase {
    use generator_trait;

    public function test_master_switch_off_refuses(): void {
        $this->resetAfterTest();
        [$user] = $this->make_assistant(['siteinfo' => features::READ]);
        state::turn_off();
        $body = $this->run_action($this->caller_for($user), 'describe_site');
        $this->assertSame(403, $body['_status']);
        $this->assertSame('api_off', $body['error']['code']);
    }

    public function test_time_limit_turns_off(): void {
        $this->resetAfterTest();
        [$user] = $this->make_assistant(['siteinfo' => features::READ]);
        set_config('masteruntil', time() - 1, 'local_sitemanager');
        $body = $this->run_action($this->caller_for($user), 'describe_site');
        $this->assertSame('api_off', $body['error']['code']);
        $this->assertFalse(state::is_on());
        $this->assertSame(0, (int) get_config('local_sitemanager', 'masteron'));
    }

    public function test_emergency_stop_and_stop_file(): void {
        global $CFG;
        $this->resetAfterTest();
        [$user] = $this->make_assistant(['siteinfo' => features::READ]);
        state::emergency_stop();
        $this->assertSame('emergency_stop', $this->run_action($this->caller_for($user), 'describe_site')['error']['code']);
        state::turn_on(0);
        $this->assertTrue($this->run_action($this->caller_for($user), 'describe_site')['ok']);
        $file = $CFG->dataroot . '/' . state::STOP_FILE;
        file_put_contents($file, 'stop');
        try {
            $this->assertSame('emergency_stop', $this->run_action($this->caller_for($user), 'describe_site')['error']['code']);
            $this->assertGreaterThan(0, state::stopped_at());
        } finally {
            unlink($file);
        }
    }

    public function test_https_ip_capability_and_role_checks(): void {
        $this->resetAfterTest();
        [$user] = $this->make_assistant(['siteinfo' => features::READ]);
        $c = $this->caller_for($user);
        $c->https = false;
        $this->assertSame('https_required', $this->run_action($c, 'describe_site')['error']['code']);

        set_config('ipallowlist', '10.0.0.0/8', 'local_sitemanager');
        $this->assertSame('ip_not_allowed', $this->run_action($this->caller_for($user), 'describe_site')['error']['code']);
        set_config('ipallowlist', "10.0.0.0/8\n203.0.113.5", 'local_sitemanager');
        $this->assertTrue($this->run_action($this->caller_for($user), 'describe_site')['ok']);

        $other = $this->getDataGenerator()->create_user();
        $c = $this->caller_for($other);
        $this->assertSame('api_not_allowed', $this->run_action($c, 'describe_site')['error']['code']);
        $c->apiallowed = true;
        $this->assertSame('role_not_allowed', $this->run_action($c, 'describe_site')['error']['code']);
    }

    public function test_positions(): void {
        $this->resetAfterTest();
        [$user, $roleid] = $this->make_assistant(['courses' => features::READ, 'siteinfo' => features::READ]);
        $course = $this->getDataGenerator()->create_course();
        $c = $this->caller_for($user);
        $this->assertTrue($this->run_action($c, 'courses_get', ['id' => $course->id])['ok']);
        $this->assertSame('feature_read_only', $this->run_action(
            $c,
            'courses_update',
            ['id' => $course->id, 'data' => ['fullname' => 'X']]
        )['error']['code']);
        $this->assertSame('feature_off', $this->run_action($c, 'users_list')['error']['code']);

        $this->set_levels($roleid, ['courses' => features::WRITE]);
        $c = $this->caller_for($user);
        $this->assertTrue($this->run_action($c, 'courses_update', ['id' => $course->id, 'data' => ['fullname' => 'X']])['ok']);
        $this->assertSame('feature_no_delete', $this->run_action($c, 'courses_delete', ['id' => $course->id])['error']['code']);
    }

    public function test_limited_to_categories(): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $a = $gen->create_category(['name' => 'A']);
        $asub = $gen->create_category(['name' => 'A sub', 'parent' => $a->id]);
        $b = $gen->create_category(['name' => 'B']);
        $ca = $gen->create_course(['category' => $asub->id]);
        $cb = $gen->create_course(['category' => $b->id]);
        [$user] = $this->make_assistant(['courses' => [features::MODIFY, [(string) $a->id]]]);
        $c = $this->caller_for($user);
        $list = $this->run_action($c, 'courses_list');
        $this->assertSame([(int) $ca->id], array_column($list['data']['items'], 'id'));
        $this->assertSame('outside_permission', $this->run_action($c, 'courses_get', ['id' => $cb->id])['error']['code']);
        // Moving a course needs the new category too.
        $this->assertSame('outside_permission', $this->run_action(
            $c,
            'courses_update',
            ['id' => $ca->id, 'data' => ['category' => $b->id]]
        )['error']['code']);
        $this->assertEquals($asub->id, $DB->get_field('course', 'category', ['id' => $ca->id]));
    }

    public function test_parameters_are_checked(): void {
        $this->resetAfterTest();
        [$user] = $this->make_assistant(['courses' => features::READ]);
        $c = $this->caller_for($user);
        $this->assertSame('unknown_parameter', $this->run_action($c, 'courses_list', ['bogus' => 1])['error']['code']);
        $this->assertSame('missing_parameter', $this->run_action($c, 'courses_get', [])['error']['code']);
        $this->assertSame('invalid_parameter', $this->run_action($c, 'courses_get', ['id' => 'abc'])['error']['code']);
        $this->assertSame('unknown_action', $this->run_action($c, 'no_such_tool')['error']['code']);
    }

    public function test_dry_run_changes_nothing(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['fullname' => 'Before']);
        [$user] = $this->make_assistant(['courses' => features::WRITE]);
        $body = $this->run_action(
            $this->caller_for($user),
            'courses_update',
            ['id' => $course->id, 'data' => ['fullname' => 'After'], 'dry_run' => true]
        );
        $this->assertTrue($body['ok']);
        $this->assertTrue($body['dry_run']);
        $this->assertSame('After', $body['data']['after']['fullname']);
        $this->assertSame('Before', $DB->get_field('course', 'fullname', ['id' => $course->id]));
    }

    public function test_confirmation_code(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('confirmationmode', settings::MODE_CODE, 'local_sitemanager');
        $course = $this->getDataGenerator()->create_course();
        [$user] = $this->make_assistant(['courses' => features::MODIFY]);
        $c = $this->caller_for($user);
        $first = $this->run_action($c, 'courses_delete', ['id' => $course->id]);
        $this->assertSame(409, $first['_status']);
        $this->assertTrue($first['confirmation_required']);
        $code = $first['confirm_code'];
        $this->assertTrue($DB->record_exists('course', ['id' => $course->id]));

        // A code is bound to the parameters.
        $other = $this->getDataGenerator()->create_course();
        $this->assertSame('confirm_invalid', $this->run_action($c, 'courses_delete', ['id' => $other->id,
            'confirm' => $code])['error']['code']);

        $this->assertTrue($this->run_action($c, 'courses_delete', ['id' => $course->id, 'confirm' => $code])['ok']);
        $this->assertFalse($DB->record_exists('course', ['id' => $course->id]));
        $this->assertSame('confirm_invalid', $this->run_action($c, 'courses_delete', ['id' => $other->id,
            'confirm' => $code])['error']['code']);
    }

    public function test_admin_approval(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        [$user] = $this->make_assistant(['courses' => features::MODIFY]);
        $c = $this->caller_for($user);
        $first = $this->run_action($c, 'courses_delete', ['id' => $course->id]);
        $this->assertSame(202, $first['_status']);
        $this->assertTrue($first['approval_required']);
        $code = $first['confirm_code'];
        $this->assertSame('approval_pending', $this->run_action($c, 'courses_delete', ['id' => $course->id,
            'confirm' => $code])['error']['code']);
        $this->assertTrue(confirmations::decide((int) $first['request_id'], true, 2));
        $c = $this->caller_for($user);
        $this->assertTrue($this->run_action($c, 'courses_delete', ['id' => $course->id, 'confirm' => $code])['ok']);
        $this->assertFalse($DB->record_exists('course', ['id' => $course->id]));
        $this->assertSame('used', $DB->get_field(confirmations::TABLE, 'status', ['id' => $first['request_id']]));
    }

    public function test_approval_choices(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        [$user, $roleid] = $this->make_assistant(['courses' => [features::WRITE, null, features::APPROVAL_ALL]]);
        $c = $this->caller_for($user);
        $this->assertSame(202, $this->run_action($c, 'courses_update', ['id' => $course->id,
            'data' => ['fullname' => 'X']])['_status']);
        // Database always needs approval, even with "No approval".
        $this->set_levels($roleid, ['database' => [features::WRITE, null, features::APPROVAL_NONE]]);
        $c = $this->caller_for($user);
        $this->assertSame(202, $this->run_action($c, 'db_update', ['table' => 'course', 'id' => $course->id,
            'data' => ['summary' => 'x']])['_status']);
    }

    public function test_undo(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['fullname' => 'Original']);
        [$user] = $this->make_assistant(['courses' => features::WRITE]);
        $c = $this->caller_for($user);
        $body = $this->run_action($c, 'courses_update', ['id' => $course->id, 'data' => ['fullname' => 'Changed']]);
        $this->assertSame('Changed', $DB->get_field('course', 'fullname', ['id' => $course->id]));
        $this->assertNotEmpty($body['backup_ids']);
        $undo = $this->run_action($this->caller_for($user), 'log_restore', ['id' => $body['log_id']]);
        $this->assertTrue($undo['ok']);
        $this->assertSame('Original', $DB->get_field('course', 'fullname', ['id' => $course->id]));

        // Another user cannot undo it.
        [$other] = $this->make_assistant(['courses' => features::WRITE]);
        $this->assertSame('not_found', $this->run_action(
            $this->caller_for($other),
            'log_restore',
            ['id' => $body['log_id']]
        )['error']['code']);
    }

    public function test_undo_of_creation_deletes(): void {
        global $DB;
        $this->resetAfterTest();
        $cat = $this->getDataGenerator()->create_category();
        [$user, $roleid] = $this->make_assistant(['courses' => features::WRITE]);
        $body = $this->run_action(
            $this->caller_for($user),
            'courses_create',
            ['data' => ['fullname' => 'New', 'shortname' => 'new1', 'category' => $cat->id]]
        );
        $id = $body['data']['id'];
        $this->assertTrue($DB->record_exists('course', ['id' => $id]));
        // Undoing a creation deletes, which needs Modify.
        $this->assertSame('feature_no_delete', $this->run_action(
            $this->caller_for($user),
            'log_restore',
            ['id' => $body['log_id']]
        )['error']['code']);
        $this->set_levels($roleid, ['courses' => features::MODIFY]);
        // It deletes a course, so it is confirmed like a delete, whatever the approval choice.
        set_config('confirmationmode', 'code', 'local_sitemanager');
        $first = $this->run_action($this->caller_for($user), 'log_restore', ['id' => $body['log_id']]);
        $this->assertTrue($first['confirmation_required']);
        $this->assertTrue($DB->record_exists('course', ['id' => $id]));
        $this->assertTrue($this->run_confirmed($this->caller_for($user), 'log_restore', ['id' => $body['log_id']])['ok']);
        $this->assertFalse($DB->record_exists('course', ['id' => $id]));
        $this->assertFalse($DB->record_exists('context', ['contextlevel' => CONTEXT_COURSE, 'instanceid' => $id]));
    }

    public function test_every_request_is_logged(): void {
        global $DB;
        $this->resetAfterTest();
        [$user] = $this->make_assistant(['siteinfo' => features::READ]);
        $c = $this->caller_for($user);
        $this->run_action($c, 'describe_site');
        $this->run_action($c, 'users_list');
        $rows = array_values($DB->get_records(activity_log::TABLE, ['userid' => $user->id], 'id'));
        $this->assertCount(2, $rows);
        $this->assertSame('ok', $rows[0]->result);
        $this->assertSame('refused', $rows[1]->result);
        $this->assertSame('users_list', $rows[1]->action);
    }

    public function test_rate_limit(): void {
        $this->resetAfterTest();
        set_config('ratelimit', 3, 'local_sitemanager');
        [$user] = $this->make_assistant(['siteinfo' => features::READ]);
        $codes = [];
        for ($i = 0; $i < 4; $i++) {
            $body = $this->run_action($this->caller_for($user), 'describe_site');
            $codes[] = $body['_status'];
        }
        $this->assertSame([200, 200, 200, 429], $codes);
    }
}
