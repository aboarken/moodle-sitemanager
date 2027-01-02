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

use core_privacy\local\request\approved_userlist;
use local_sitemanager\local\activity_log;
use local_sitemanager\local\caller;
use local_sitemanager\local\confirmations;
use local_sitemanager\local\features;
use local_sitemanager\local\gateway;
use local_sitemanager\local\mcp\server;
use local_sitemanager\local\permissions;
use local_sitemanager\local\protected_list;
use local_sitemanager\privacy\provider;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/generator_trait.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\local_sitemanager\local\permissions::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_sitemanager\local\gateway::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_sitemanager\local\confirmations::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_sitemanager\local\protected_list::class)]
/**
 * Tests of least privilege (1.3.0): a switch for each role, allowed actions, a time limit for each permission, unused
 * permissions, revoking an approval, and a log line before a change starts.
 *
 * @package    local_sitemanager
 * @copyright  2026 Abo Arken
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_sitemanager\local\permissions
 * @covers     \local_sitemanager\local\gateway
 * @covers     \local_sitemanager\local\confirmations
 * @covers     \local_sitemanager\local\protected_list
 */
final class least_privilege_test extends \advanced_testcase {
    use generator_trait;

    public function test_a_role_is_off_until_it_is_turned_on(): void {
        $this->resetAfterTest();
        [$user, $roleid] = $this->make_assistant(['siteinfo' => features::READ]);
        $p = new permissions();
        $p->turn_role_off($roleid);
        // Off: refused with its own code, whatever the permissions say; the permissions are kept.
        $body = $this->run_action($this->caller_for($user), 'describe_site');
        $this->assertSame(403, $body['_status']);
        $this->assertSame('role_off', $body['error']['code']);
        $this->assertSame(features::READ, (int) (new permissions())->row($roleid, 'siteinfo')->level);

        $p->turn_role_on($roleid, 3600);
        $this->assertTrue($this->run_action($this->caller_for($user), 'describe_site')['ok']);
        $state = (new permissions())->role_state($roleid);
        $this->assertTrue($state['on']);
        $this->assertEqualsWithDelta(time() + 3600, $state['until'], 5);

        // Its time runs out: off again, by itself.
        global $DB;
        $DB->set_field('local_sitemanager_role', 'timeuntil', time() - 1, ['roleid' => $roleid]);
        $this->assertSame('role_off', $this->run_action($this->caller_for($user), 'describe_site')['error']['code']);
        $this->assertTrue((new permissions())->role_state($roleid)['expired']);

        // A user who was given nothing is told apart.
        $other = $this->getDataGenerator()->create_user();
        $c = $this->caller_for($other);
        $c->apiallowed = true;
        $this->assertSame('role_not_allowed', $this->run_action($c, 'describe_site')['error']['code']);
    }

    public function test_changing_the_time_limit_counts_from_now_and_keeps_since(): void {
        global $DB;
        $this->resetAfterTest();
        [, $roleid] = $this->make_assistant(['siteinfo' => features::READ]);
        $DB->set_field('local_sitemanager_role', 'timeon', 1000, ['roleid' => $roleid]);
        $p = new permissions();
        $p->turn_role_on($roleid, 86400);
        $state = (new permissions())->role_state($roleid);
        $this->assertEqualsWithDelta(time() + 86400, $state['until'], 5);
        // It was on already: "on since" does not move, so unused permissions are still counted from then.
        $this->assertSame(1000, $state['since']);
    }

    public function test_a_user_gets_what_the_roles_that_are_on_give(): void {
        $this->resetAfterTest();
        [$user, $roleid] = $this->make_assistant(['courses' => features::READ]);
        $second = $this->getDataGenerator()->create_role(['shortname' => 'smsecond']);
        role_assign($second, $user->id, \context_system::instance()->id);
        $this->set_levels($second, ['courses' => features::MODIFY, 'users' => features::READ]);
        $p = new permissions();
        $roles = permissions::user_roles((int) $user->id);
        $this->assertSame(features::READ, $p->mode($roles, 'courses'));
        $this->assertSame(features::OFF, $p->mode($roles, 'users'));
        $p->turn_role_on($second);
        $this->assertSame(features::MODIFY, $p->mode($roles, 'courses'));
        $this->assertSame(features::READ, $p->mode($roles, 'users'));
        $p->turn_role_off($roleid);
        $this->assertSame(features::MODIFY, $p->mode($roles, 'courses'));
    }

    public function test_allowed_actions(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        [$user, $roleid] = $this->make_assistant(['courses' => features::MODIFY]);
        $p = new permissions();
        $p->save($roleid, 'courses', features::MODIFY, null, features::APPROVAL_RISKY, ['courses_list', 'courses_update']);
        $c = $this->caller_for($user);
        $this->assertTrue($this->run_action($c, 'courses_list')['ok']);
        $this->assertTrue($this->run_action($c, 'courses_update', ['id' => $course->id, 'data' => ['fullname' => 'X']])['ok']);
        // Not ticked: refused with its own code, and not offered in the MCP tool list.
        $get = $this->run_action($c, 'courses_get', ['id' => $course->id]);
        $this->assertSame(403, $get['_status']);
        $this->assertSame('action_not_allowed', $get['error']['code']);
        // The highest action that is ticked changes but does not delete, so the permission counts as Write.
        $this->assertSame('feature_no_delete', $this->run_action($c, 'courses_delete', ['id' => $course->id])['error']['code']);
        $gateway = new gateway();
        $tools = array_column((new server($gateway))->tools_list($this->caller_for($user, 'mcp'))['tools'], 'name');
        $this->assertContains('courses_update', $tools);
        $this->assertNotContains('courses_get', $tools);
        $this->assertNotContains('courses_delete', $tools);
        $described = $this->run_action($this->caller_for($user), 'describe_site')['data']['tools'];
        $this->assertNotContains('courses_delete', $described);
    }

    public function test_a_permission_limited_to_read_actions_counts_as_read_everywhere(): void {
        $this->resetAfterTest();
        [$user, $roleid] = $this->make_assistant(['courses' => features::MODIFY, 'categories' => features::MODIFY]);
        $p = new permissions();
        // Courses stays on Modify on paper, but only its read actions are ticked.
        $p->save($roleid, 'courses', features::MODIFY, null, features::APPROVAL_RISKY, ['courses_list', 'courses_get']);
        $roles = permissions::user_roles((int) $user->id);
        $this->assertSame(features::READ, (new permissions())->mode($roles, 'courses'));
        $described = $this->run_action($this->caller_for($user), 'describe_site')['data']['permissions'];
        $this->assertSame('read', $described['courses']['position']);
        // A tool of another permission that needs Courses cannot use more than that: deleting a category with its
        // courses needs Courses on Modify.
        set_config('confirmationmode', \local_sitemanager\local\settings::MODE_CODE, 'local_sitemanager');
        $cat = $this->getDataGenerator()->create_category();
        $this->getDataGenerator()->create_course(['category' => $cat->id]);
        $body = $this->run_confirmed($this->caller_for($user), 'categories_delete', ['id' => $cat->id, 'delete_content' => true]);
        $this->assertFalse($body['ok']);
        $this->assertSame(403, $body['_status']);
        // An empty list allows nothing.
        $p->save($roleid, 'courses', features::MODIFY, null, features::APPROVAL_RISKY, []);
        $this->assertSame(features::OFF, (new permissions())->mode($roles, 'courses'));
    }

    public function test_a_saved_list_never_keeps_an_action_its_position_refuses(): void {
        $this->resetAfterTest();
        $p = new permissions();
        $sent = ['courses_list', 'courses_update', 'courses_delete', 'no_such_action'];
        $p->save(77, 'courses', features::READ, null, features::APPROVAL_RISKY, $sent);
        $this->assertSame(['courses_list'], $p->row(77, 'courses')->actionlist);
        $p->save(77, 'courses', features::WRITE, null, features::APPROVAL_RISKY, $sent);
        $this->assertSame(['courses_list', 'courses_update'], $p->row(77, 'courses')->actionlist);
        // Saving without saying anything about actions keeps the list.
        $p->save(77, 'courses', features::WRITE, null, features::APPROVAL_ALL);
        $this->assertSame(['courses_list', 'courses_update'], $p->row(77, 'courses')->actionlist);
        // Ticking more actions, or every action, widens the permission (the password is asked for then).
        $this->assertTrue($p->widens(77, 'courses', features::WRITE, null, ['courses_list', 'courses_update', 'courses_get']));
        $this->assertTrue($p->widens(77, 'courses', features::WRITE, null, null));
        $this->assertFalse($p->widens(77, 'courses', features::WRITE, null, ['courses_list']));
    }

    public function test_a_permission_turns_itself_off_and_stays_off(): void {
        global $DB;
        $this->resetAfterTest();
        [$user, $roleid] = $this->make_assistant(['courses' => features::READ, 'siteinfo' => features::READ]);
        $p = new permissions();
        $p->save($roleid, 'courses', features::READ, null, features::APPROVAL_RISKY, false, time() + 3600);
        $described = $this->run_action($this->caller_for($user), 'describe_site')['data']['permissions'];
        $this->assertArrayHasKey('on_until', $described['courses']);
        $this->assertArrayNotHasKey('on_until', $described['siteinfo']);
        $this->assertTrue($this->run_action($this->caller_for($user), 'courses_list')['ok']);

        // Its time is over: off, while the rest of the role stays on.
        $DB->set_field('local_sitemanager_perm', 'timeuntil', time() - 1, ['roleid' => $roleid, 'feature' => 'courses']);
        $this->assertSame('feature_off', $this->run_action($this->caller_for($user), 'courses_list')['error']['code']);
        $this->assertTrue($this->run_action($this->caller_for($user), 'describe_site')['ok']);
        $row = (new permissions())->row($roleid, 'courses');
        $this->assertTrue($row->expired);
        // Turning it on again is a new decision: it counts as widening (the password is asked where one is needed).
        $this->assertTrue((new permissions())->widens($roleid, 'courses', features::READ, null, false, 0));
        // A longer or no time limit widens; a shorter one does not.
        $p->save($roleid, 'siteinfo', features::READ, null, features::APPROVAL_RISKY, false, time() + 3600);
        $p = new permissions();
        $this->assertTrue($p->widens($roleid, 'siteinfo', features::READ, null, false, time() + 86400));
        $this->assertTrue($p->widens($roleid, 'siteinfo', features::READ, null, false, 0));
        $this->assertFalse($p->widens($roleid, 'siteinfo', features::READ, null, false, time() + 60));

        // A user whose only permission has ended is refused like one who has none.
        $p->save($roleid, 'siteinfo', features::OFF, null, features::APPROVAL_RISKY);
        $this->assertSame('role_not_allowed', $this->run_action($this->caller_for($user), 'describe_site')['error']['code']);
    }

    public function test_unused_permissions_are_pointed_out(): void {
        global $DB;
        $this->resetAfterTest();
        [$user, $roleid] = $this->make_assistant(['courses' => features::MODIFY, 'users' => features::MODIFY,
            'siteinfo' => features::READ]);
        $p = new permissions();
        // Nothing is pointed out before 30 days have passed.
        $this->assertSame([], $p->unused($roleid, [(int) $user->id]));

        $long = time() - 40 * DAYSECS;
        $DB->set_field('local_sitemanager_perm', 'timemodified', $long, ['roleid' => $roleid]);
        $DB->set_field('local_sitemanager_role', 'timeon', $long, ['roleid' => $roleid]);
        $lines = [['courses', 'courses_list', 'ok'], ['siteinfo', 'siteinfo_get', 'dry_run'], ['users', 'users_list', 'refused']];
        foreach ($lines as [$feature, $action, $result]) {
            activity_log::write(['userid' => $user->id, 'username' => $user->username, 'feature' => $feature,
                'action' => $action, 'result' => $result]);
        }
        $unused = (new permissions())->unused($roleid, [(int) $user->id]);
        // Courses was only read; Users was never used (a refusal is not use); a dry run counts as use.
        $this->assertSame(['courses' => 'read', 'users' => 'off'], $unused);

        // Counted from the time the role was turned on again.
        (new permissions())->turn_role_off($roleid);
        (new permissions())->turn_role_on($roleid);
        $this->assertSame([], (new permissions())->unused($roleid, [(int) $user->id]));
        // Never when the log is kept for less than 30 days.
        $DB->set_field('local_sitemanager_role', 'timeon', $long, ['roleid' => $roleid]);
        set_config('logdays', 14, 'local_sitemanager');
        $this->assertSame([], (new permissions())->unused($roleid, [(int) $user->id]));
    }

    public function test_an_approval_that_was_not_used_can_be_revoked(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        [$user] = $this->make_assistant(['courses' => features::MODIFY]);
        $c = $this->caller_for($user);
        $first = $this->run_action($c, 'courses_delete', ['id' => $course->id]);
        $this->assertSame(202, $first['_status']);
        $id = (int) $first['request_id'];
        // A request that still waits for approval is not revoked (reject it).
        $this->assertFalse(confirmations::revoke($id, 2));
        $this->assertTrue(confirmations::decide($id, true, 2));
        $this->assertTrue(confirmations::revoke($id, 2));
        $this->assertSame('revoked', $DB->get_field(confirmations::TABLE, 'status', ['id' => $id]));
        $again = $this->run_action($this->caller_for($user), 'courses_delete', ['id' => $course->id,
            'confirm' => $first['confirm_code']]);
        $this->assertSame(403, $again['_status']);
        $this->assertSame('approval_revoked', $again['error']['code']);
        $this->assertTrue($DB->record_exists('course', ['id' => $course->id]));

        // One that the assistant already used cannot be revoked.
        $second = $this->run_action($this->caller_for($user), 'courses_delete', ['id' => $course->id]);
        confirmations::decide((int) $second['request_id'], true, 2);
        $this->assertTrue($this->run_action($this->caller_for($user), 'courses_delete', ['id' => $course->id,
            'confirm' => $second['confirm_code']])['ok']);
        $this->assertFalse(confirmations::revoke((int) $second['request_id'], 2));
    }

    public function test_a_role_with_site_manager_permissions_is_not_handed_out(): void {
        global $DB;
        $this->resetAfterTest();
        [$user] = $this->make_assistant(['roles' => features::MODIFY]);
        $other = $this->getDataGenerator()->create_role(['shortname' => 'smwider']);
        set_role_contextlevels($other, [CONTEXT_SYSTEM]);
        $target = $this->getDataGenerator()->create_user();
        $this->assertFalse(protected_list::is_protected_role($other));
        // The role is given Site Manager permissions (wider than the assistant's own, or without its limits).
        $this->set_levels($other, ['database' => features::MODIFY]);
        $this->assertTrue(protected_list::is_protected_role($other));
        $body = $this->run_action($this->caller_for($user), 'roles_assign', ['userid' => $target->id, 'roleid' => $other]);
        $this->assertSame('protected_role', $body['error']['code']);
        $this->assertFalse($DB->record_exists('role_assignments', ['roleid' => $other, 'userid' => $target->id]));
    }

    public function test_a_change_is_in_the_log_before_it_starts(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['fullname' => 'Before']);
        [$user] = $this->make_assistant(['courses' => features::WRITE]);
        $before = $DB->count_records(activity_log::TABLE);
        $body = $this->run_action($this->caller_for($user), 'courses_update', ['id' => $course->id,
            'data' => ['fullname' => 'After']]);
        $this->assertTrue($body['ok']);
        // One line, completed: it was written as "started" and finished as "ok", and its backups carry it.
        $this->assertSame($before + 1, $DB->count_records(activity_log::TABLE));
        $line = $DB->get_record(activity_log::TABLE, ['id' => $body['log_id']]);
        $this->assertSame('ok', $line->result);
        $this->assertSame(200, (int) $line->status);
        $backuplog = $DB->get_field('local_sitemanager_backup', 'logid', ['id' => $body['backup_ids'][0]]);
        $this->assertSame((int) $body['log_id'], (int) $backuplog);

        // A change that fails half way leaves its line, with the error, not "started".
        $failed = $this->run_action($this->caller_for($user), 'courses_update', ['id' => $course->id,
            'data' => ['shortname' => $DB->get_field('course', 'shortname', ['id' => SITEID])]]);
        $this->assertFalse($failed['ok']);
        $this->assertNotSame('started', $DB->get_field(activity_log::TABLE, 'result', ['id' => $failed['log_id']]));
        // A read and a dry run write their line once, at the end.
        $count = $DB->count_records(activity_log::TABLE);
        $this->run_action($this->caller_for($user), 'courses_list');
        $this->run_action($this->caller_for($user), 'courses_update', ['id' => $course->id, 'data' => ['fullname' => 'Z'],
            'dry_run' => true]);
        $this->assertSame($count + 2, $DB->count_records(activity_log::TABLE));
        $this->assertSame(0, $DB->count_records(activity_log::TABLE, ['result' => 'started']));
    }

    public function test_hidden_settings_cannot_be_guessed(): void {
        $this->resetAfterTest();
        set_config('quizpassword', 'TheStoredQuizKey1', 'quiz');
        [$user] = $this->make_assistant(['config' => features::WRITE]);
        $c = $this->caller_for($user);
        // The same answer for a wrong and a right guess: whether the value changed is not told.
        $setting = ['plugin' => 'quiz', 'name' => 'quizpassword'];
        $right = $this->run_action($c, 'config_set', $setting + ['value' => 'TheStoredQuizKey1']);
        $wrong = $this->run_action($c, 'config_set', $setting + ['value' => 'AnotherQuizKey22']);
        foreach ([$right, $wrong] as $body) {
            $this->assertTrue($body['ok']);
            $this->assertArrayNotHasKey('changed', $body['data']);
            $this->assertTrue($body['data']['secrets_not_listed']);
        }
        // A setting that is no secret still says whether it changed.
        $plain = $this->run_action($c, 'config_set', ['plugin' => 'core', 'name' => 'forcetimezone', 'value' => 'Europe/Oslo']);
        $this->assertTrue($plain['data']['changed']);
    }

    public function test_a_text_format_sent_as_a_number_is_accepted(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        [$user] = $this->make_assistant(['content' => features::WRITE, 'courses' => features::WRITE]);
        $c = $this->caller_for($user);
        // 1.2.0 refused every request that named a format, also the ones it documents (0, 1 and 2).
        $page = $this->run_action($c, 'content_activity_create', ['courseid' => $course->id, 'section' => 1,
            'modname' => 'page', 'name' => 'Welcome', 'fields' => ['content' => '<p>Hello</p>', 'contentformat' => 1]]);
        $this->assertTrue($page['ok'], json_encode($page));
        foreach ([0, 1, 2, '1'] as $format) {
            $body = $this->run_action($c, 'courses_update', ['id' => $course->id,
                'data' => ['summary' => 'Text', 'summaryformat' => $format]]);
            $this->assertTrue($body['ok'], json_encode($body));
        }
        // Markdown stays refused: it becomes HTML after the cleaning.
        $body = $this->run_action($c, 'courses_update', ['id' => $course->id, 'data' => ['summary' => 'x', 'summaryformat' => 4]]);
        $this->assertSame('invalid_parameter', $body['error']['code']);
    }

    public function test_an_ipv4_address_in_its_ipv6_spelling_is_the_same_address(): void {
        $this->assertSame('203.0.113.5', caller::plain_ip('::ffff:203.0.113.5'));
        $this->assertSame('203.0.113.5', caller::plain_ip('::FFFF:203.0.113.5'));
        $this->assertSame('2001:db8::1', caller::plain_ip('2001:db8::1'));
        $this->assertSame('203.0.113.5', caller::plain_ip('203.0.113.5'));
    }

    public function test_privacy_removal_keeps_the_audit_trail_without_the_person(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        [$user] = $this->make_assistant(['courses' => features::MODIFY]);
        $decided = $this->run_action($this->caller_for($user), 'courses_delete', ['id' => $course->id]);
        confirmations::decide((int) $decided['request_id'], false, 2);
        $other = $this->getDataGenerator()->create_course();
        $pending = $this->run_action($this->caller_for($user), 'courses_delete', ['id' => $other->id]);
        $lines = $DB->count_records(activity_log::TABLE);

        provider::delete_data_for_users(new approved_userlist(\context_system::instance(), 'local_sitemanager', [$user->id]));
        // The log and the decided request stay, without the user, the name and the address.
        $this->assertSame($lines, $DB->count_records(activity_log::TABLE));
        $this->assertSame(0, $DB->count_records(activity_log::TABLE, ['userid' => $user->id]));
        $this->assertSame(0, $DB->count_records_select(activity_log::TABLE, "username <> '' OR ip <> ''"));
        $this->assertSame('rejected', $DB->get_field(confirmations::TABLE, 'status', ['id' => $decided['request_id']]));
        $this->assertSame(0, (int) $DB->get_field(confirmations::TABLE, 'userid', ['id' => $decided['request_id']]));
        // The request that was never decided is gone.
        $this->assertFalse($DB->record_exists(confirmations::TABLE, ['id' => $pending['request_id']]));
    }
}
