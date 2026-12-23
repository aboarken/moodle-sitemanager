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

use local_sitemanager\local\admin_support;
use local_sitemanager\local\features;
use local_sitemanager\local\html;
use local_sitemanager\local\protected_list;
use local_sitemanager\local\rate_limiter;
use local_sitemanager\local\settings;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/generator_trait.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\local_sitemanager\local\backups::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_sitemanager\local\protected_list::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_sitemanager\local\html::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_sitemanager\local\admin_support::class)]
/**
 * Tests of the fixes of the 1.1.0 security audit.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_sitemanager\local\backups
 * @covers     \local_sitemanager\local\protected_list
 * @covers     \local_sitemanager\local\html
 * @covers     \local_sitemanager\local\admin_support
 */
final class audit_test extends \advanced_testcase {
    use generator_trait;

    /**
     * Run a change that needs confirmation: the first call gives the code, the second uses it.
     *
     * @param \local_sitemanager\local\caller $c
     * @param string $action
     * @param array $params
     * @return array
     */
    private function run_confirmed($c, string $action, array $params): array {
        $first = $this->run_action($c, $action, $params);
        if (empty($first['confirmation_required'])) {
            return $first;
        }
        return $this->run_action($c, $action, $params + ['confirm' => $first['confirm_code']]);
    }

    public function test_security_settings_pages_are_protected(): void {
        $this->resetAfterTest();
        [$user] = $this->make_assistant(['config' => features::WRITE]);
        $c = $this->caller_for($user);
        foreach (
            [['core', 'divertallemailsto'], ['core', 'alternateloginurl'], ['core', 'supportemail'],
                ['core', 'messageinbound_host'], ['filter_mathjaxloader', 'httpsurl'], ['enrol_database', 'dbhost'],
                ['core', 'allowedip'], ['core', 'sessioncookiedomain']] as [$plugin, $name]
        ) {
            $body = $this->run_action($c, 'config_set', ['plugin' => $plugin, 'name' => $name, 'value' => 'x']);
            $this->assertSame('protected_setting', $body['error']['code'], "$plugin/$name");
            $this->assertSame('protected_setting', $this->run_action(
                $c,
                'config_get',
                ['plugin' => $plugin, 'name' => $name]
            )['error']['code'], "$plugin/$name");
        }
        $pages = array_column($this->run_action($c, 'config_pages')['data'], 'page');
        $this->assertNotContains('sitepolicies', $pages);
        $this->assertNotContains('outgoingmailconfig', $pages);
        $this->assertContains('frontpagesettings', $pages);
        $this->assertTrue(protected_list::is_protected_page('authsettingldap'));
    }

    public function test_role_settings_never_take_a_protected_role(): void {
        global $DB;
        $this->resetAfterTest();
        $manager = $DB->get_field('role', 'id', ['shortname' => 'manager']);
        $student = $DB->get_field('role', 'id', ['shortname' => 'student']);
        [$user] = $this->make_assistant(['config' => features::WRITE]);
        $c = $this->caller_for($user);
        $this->assertSame('protected_role', $this->run_action($c, 'config_set', ['plugin' => 'core',
            'name' => 'defaultfrontpageroleid', 'value' => $manager])['error']['code']);
        $this->assertSame('protected_role', $this->run_action($c, 'config_set', ['plugin' => 'enrol_self',
            'name' => 'roleid', 'value' => $manager])['error']['code']);
        $this->assertTrue($this->run_action($c, 'config_set', ['plugin' => 'enrol_self', 'name' => 'roleid',
            'value' => $student])['ok']);
    }

    public function test_database_never_reaches_code_or_privilege_tables(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('confirmationmode', settings::MODE_CODE, 'local_sitemanager');
        [$user] = $this->make_assistant(['database' => features::MODIFY]);
        $c = $this->caller_for($user);
        foreach (
            ['external_functions', 'files', 'context', 'backup_controllers', 'tool_cohortroles', 'modules',
                'logstore_standard_log', 'mnet_host', 'repository_instances'] as $table
        ) {
            $this->assertSame('protected_table', $this->run_action($c, 'db_select', ['table' => $table])['error']['code'], $table);
        }
        $course = $this->getDataGenerator()->create_course();
        $manager = (int) $DB->get_field('role', 'id', ['shortname' => 'manager']);
        $student = (int) $DB->get_field('role', 'id', ['shortname' => 'student']);
        $row = ['enrol' => 'self', 'courseid' => (int) $course->id, 'status' => 1];
        $this->assertSame('protected_role', $this->run_confirmed($c, 'db_insert', ['table' => 'enrol',
            'data' => $row + ['roleid' => $manager]])['error']['code']);
        $this->assertTrue($this->run_confirmed($c, 'db_insert', ['table' => 'enrol',
            'data' => $row + ['roleid' => $student]])['ok']);
        // The checked name is the one that is used, and bad conditions are refused, not passed to the database.
        $this->assertTrue($this->run_action($c, 'db_select', ['table' => ' COURSE ', 'limit' => 1])['ok']);
        $this->assertSame('invalid_parameter', $this->run_action($c, 'db_select', ['table' => 'course',
            'where' => ['id' => ['op' => 'like', 'value' => '%1%']]])['error']['code']);
        $this->assertSame('invalid_parameter', $this->run_action($c, 'db_select', ['table' => 'course',
            'where' => ['id' => ['op' => '>=', 'value' => 'abc']]])['error']['code']);
        $this->assertTrue(protected_list::is_secret_column('moderatorpass'));
        $this->assertTrue(protected_list::is_secret_column('configdata'));
    }

    public function test_undo_rechecks_protections_and_keeps_passwords(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        [$user] = $this->make_assistant(['users' => features::MODIFY]);
        $target = $this->getDataGenerator()->create_user(['city' => 'Bergen', 'password' => 'OldPassw0rd!x']);
        $body = $this->run_action($this->caller_for($user), 'users_update', ['id' => $target->id, 'data' => ['city' => 'Oslo']]);
        $this->assertTrue($body['ok']);
        // The account becomes an administrator and changes its password.
        update_internal_user_password($DB->get_record('user', ['id' => $target->id]), 'NewPassw0rd!x');
        $admins = $CFG->siteadmins;
        set_config('siteadmins', $admins . ',' . $target->id);
        $undo = $this->run_action($this->caller_for($user), 'log_restore', ['id' => $body['log_id']]);
        $this->assertSame('protected_user', $undo['error']['code']);
        $this->assertSame('Oslo', $DB->get_field('user', 'city', ['id' => $target->id]));

        // No longer an administrator: the change is undone, but the password stays as its owner set it.
        set_config('siteadmins', $admins);
        $undo = $this->run_action($this->caller_for($user), 'log_restore', ['id' => $body['log_id']]);
        $this->assertTrue($undo['ok']);
        $record = $DB->get_record('user', ['id' => $target->id]);
        $this->assertSame('Bergen', $record->city);
        $this->assertTrue(validate_internal_user_password($record, 'NewPassw0rd!x'));
        $this->assertFalse(validate_internal_user_password($record, 'OldPassw0rd!x'));
    }

    public function test_undo_does_not_resurrect_what_was_deleted(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('confirmationmode', settings::MODE_CODE, 'local_sitemanager');
        $course = $this->getDataGenerator()->create_course(['fullname' => 'Before']);
        [$user] = $this->make_assistant(['courses' => features::MODIFY]);
        $c = $this->caller_for($user);
        $body = $this->run_action($c, 'courses_update', ['id' => $course->id, 'data' => ['fullname' => 'After']]);
        $this->assertTrue($this->run_confirmed($c, 'courses_delete', ['id' => $course->id])['ok']);
        $undo = $this->run_action($this->caller_for($user), 'log_restore', ['id' => $body['log_id']]);
        $this->assertSame('undo_gone', $undo['error']['code']);
        $this->assertFalse($DB->record_exists('course', ['id' => $course->id]));
    }

    public function test_undoing_an_undo_needs_the_permission(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['fullname' => 'Before']);
        [$user, $roleid] = $this->make_assistant(['courses' => features::WRITE]);
        $change = $this->run_action($this->caller_for($user), 'courses_update', ['id' => $course->id,
            'data' => ['fullname' => 'After']]);
        $undo = $this->run_action($this->caller_for($user), 'log_restore', ['id' => $change['log_id']]);
        $this->assertTrue($undo['ok']);
        $this->assertSame('courses', $DB->get_field('local_sitemanager_log', 'feature', ['id' => $undo['log_id']]));
        // The permission is taken away: the undo cannot be undone.
        $this->set_levels($roleid, ['courses' => features::READ, 'siteinfo' => features::READ]);
        $again = $this->run_action($this->caller_for($user), 'log_restore', ['id' => $undo['log_id']]);
        $this->assertSame('feature_read_only', $again['error']['code']);
        $this->assertSame('Before', $DB->get_field('course', 'fullname', ['id' => $course->id]));
    }

    public function test_html_is_cleaned_unless_allowed(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        [$user] = $this->make_assistant(['courses' => features::WRITE, 'content' => features::WRITE]);
        $dirty = '<p onclick="steal()">Hello</p><script>alert(1)</script>';
        $this->run_action($this->caller_for($user), 'courses_update', ['id' => $course->id, 'data' => ['summary' => $dirty]]);
        $summary = $DB->get_field('course', 'summary', ['id' => $course->id]);
        $this->assertStringContainsString('Hello', $summary);
        $this->assertStringNotContainsString('script', $summary);
        $this->assertStringNotContainsString('onclick', $summary);
        $label = $this->run_action($this->caller_for($user), 'content_activity_create', ['courseid' => $course->id,
            'section' => 1, 'modname' => 'label', 'intro' => $dirty]);
        $this->assertTrue($label['ok']);
        $this->assertStringNotContainsString('script', $DB->get_field('label', 'intro', ['id' => $label['data']['instance']]));
        $this->assertSame('A & B', html::clean('A & B'));

        set_config('unfilteredhtml', 1, 'local_sitemanager');
        $this->assertSame($dirty, html::clean($dirty));
    }

    public function test_activities_get_their_defaults_and_safe_links(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        [$user] = $this->make_assistant(['content' => features::WRITE]);
        $c = $this->caller_for($user);
        $page = $this->run_action($c, 'content_activity_create', ['courseid' => $course->id, 'section' => 1,
            'modname' => 'page', 'name' => 'Welcome', 'fields' => ['content' => '<p>Hello</p>']]);
        $this->assertTrue($page['ok'], json_encode($page));
        $this->assertSame('<p>Hello</p>', $DB->get_field('page', 'content', ['id' => $page['data']['instance']]));
        $url = $this->run_action($c, 'content_activity_create', ['courseid' => $course->id, 'section' => 1,
            'modname' => 'url', 'name' => 'Moodle', 'fields' => ['externalurl' => 'https://moodle.org']]);
        $this->assertTrue($url['ok'], json_encode($url));
        $bad = $this->run_action($c, 'content_activity_create', ['courseid' => $course->id, 'section' => 1,
            'modname' => 'url', 'name' => 'Bad', 'fields' => ['externalurl' => 'javascript:alert(1)']]);
        $this->assertSame('invalid_parameter', $bad['error']['code']);
        $this->assertDebuggingNotCalled();
    }

    public function test_deleting_a_category_with_courses_needs_the_courses_permission(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('confirmationmode', settings::MODE_CODE, 'local_sitemanager');
        $cat = $this->getDataGenerator()->create_category();
        $course = $this->getDataGenerator()->create_course(['category' => $cat->id]);
        [$user, $roleid] = $this->make_assistant(['categories' => features::MODIFY, 'courses' => features::READ]);
        $body = $this->run_confirmed($this->caller_for($user), 'categories_delete', ['id' => $cat->id, 'delete_content' => true]);
        $this->assertSame('feature_read_only', $body['error']['code']);
        $this->assertTrue($DB->record_exists('course', ['id' => $course->id]));
        $this->set_levels($roleid, ['courses' => features::MODIFY]);
        $body = $this->run_confirmed($this->caller_for($user), 'categories_delete', ['id' => $cat->id, 'delete_content' => true]);
        $this->assertTrue($body['ok']);
        $this->assertFalse($DB->record_exists('course', ['id' => $course->id]));
    }

    public function test_powerful_roles_in_any_context_protect_the_account(): void {
        global $DB;
        $this->resetAfterTest();
        $cat = $this->getDataGenerator()->create_category();
        $manager = $DB->get_field('role', 'id', ['shortname' => 'manager']);
        $catmanager = $this->getDataGenerator()->create_user();
        role_assign($manager, $catmanager->id, \context_coursecat::instance($cat->id)->id);
        [$user] = $this->make_assistant(['users' => features::MODIFY, 'cohorts' => features::MODIFY]);
        $c = $this->caller_for($user);
        $this->assertSame('protected_user', $this->run_action($c, 'users_update', ['id' => $catmanager->id,
            'data' => ['password' => 'Takeover1!x']])['error']['code']);
        $cohort = $this->getDataGenerator()->create_cohort();
        $this->assertSame('protected_user', $this->run_action($c, 'cohorts_add_member', ['id' => $cohort->id,
            'userid' => get_admin()->id])['error']['code']);
    }

    public function test_setup_adopts_what_an_earlier_installation_left(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $token = admin_support::setup_assistant();
        $this->assertNotEmpty($token);
        // The plugin was uninstalled and installed again: it no longer knows the role and the user.
        unset_config('assistantroleid', 'local_sitemanager');
        unset_config('assistantuserid', 'local_sitemanager');
        $state = admin_support::assistant_state();
        $this->assertSame([], $state['blockers']);
        $this->assertNotSame($token, admin_support::setup_assistant());

        // A role with the same name that allows other things is not taken over.
        unset_config('assistantroleid', 'local_sitemanager');
        assign_capability('moodle/course:view', CAP_ALLOW, $state['role']->id, \context_system::instance()->id, true);
        $this->assertNotEmpty(admin_support::assistant_state()['blockers']);
    }

    public function test_requests_without_a_token_are_throttled(): void {
        $this->resetAfterTest();
        for ($i = 0; $i < rate_limiter::FAILED_LIMIT; $i++) {
            $this->assertTrue(rate_limiter::failed_signin('198.51.100.7'));
        }
        $this->assertFalse(rate_limiter::failed_signin('198.51.100.7'));
        $this->assertTrue(rate_limiter::failed_signin('198.51.100.8'));
    }
}
