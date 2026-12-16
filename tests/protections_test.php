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

use local_sitemanager\local\features;
use local_sitemanager\local\protected_list;
use local_sitemanager\local\secret_mask;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/generator_trait.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\local_sitemanager\local\protected_list::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_sitemanager\local\secret_mask::class)]
/**
 * Tests of what no permission allows.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_sitemanager\local\protected_list
 * @covers     \local_sitemanager\local\secret_mask
 */
final class protections_test extends \advanced_testcase {
    use generator_trait;

    public function test_admins_and_own_account_are_protected(): void {
        $this->resetAfterTest();
        [$user] = $this->make_assistant(['users' => features::MODIFY]);
        $c = $this->caller_for($user);
        $admin = get_admin();
        $this->assertSame('protected_user', $this->run_action($c, 'users_update', ['id' => $admin->id,
            'data' => ['city' => 'X']])['error']['code']);
        $this->assertSame('protected_user', $this->run_action($c, 'users_update', ['id' => $user->id,
            'data' => ['city' => 'X']])['error']['code']);
        $this->assertSame('protected_user', $this->run_action($c, 'users_delete', ['id' => $admin->id])['error']['code']);
        $normal = $this->getDataGenerator()->create_user();
        $this->assertTrue($this->run_action($c, 'users_update', ['id' => $normal->id, 'data' => ['city' => 'Oslo']])['ok']);
    }

    public function test_protected_roles(): void {
        global $DB;
        $this->resetAfterTest();
        $manager = (int) $DB->get_field('role', 'id', ['shortname' => 'manager']);
        $student = (int) $DB->get_field('role', 'id', ['shortname' => 'student']);
        $this->assertTrue(protected_list::is_protected_role($manager));
        $this->assertFalse(protected_list::is_protected_role($student));
        [$user] = $this->make_assistant(['roles' => features::MODIFY, 'enrolments' => features::MODIFY]);
        $c = $this->caller_for($user);
        $target = $this->getDataGenerator()->create_user();
        $this->assertSame('protected_role', $this->run_action($c, 'roles_assign', ['userid' => $target->id,
            'roleid' => $manager])['error']['code']);
        $course = $this->getDataGenerator()->create_course();
        $this->assertSame('protected_role', $this->run_action($c, 'enrolments_enrol', ['courseid' => $course->id,
            'userid' => $target->id, 'role' => 'manager'])['error']['code']);
        $this->assertTrue($this->run_action($c, 'enrolments_enrol', ['courseid' => $course->id, 'userid' => $target->id])['ok']);
    }

    public function test_protected_settings(): void {
        $this->resetAfterTest();
        set_config('smtppass', 'VerySecretSmtpPassword');
        [$user] = $this->make_assistant(['config' => features::WRITE, 'reports' => features::READ]);
        $c = $this->caller_for($user);
        $this->assertSame('protected_setting', $this->run_action($c, 'config_set', ['plugin' => 'core', 'name' => 'siteadmins',
            'value' => (string) $user->id])['error']['code']);
        $this->assertSame('protected_setting', $this->run_action($c, 'config_get', ['plugin' => 'core',
            'name' => 'smtppass'])['error']['code']);
        $this->assertSame('protected_setting', $this->run_action($c, 'config_set', ['plugin' => 'core',
            'name' => 'pathtophp', 'value' => '/bin/sh'])['error']['code']);
        $this->assertSame('protected_setting', $this->run_action($c, 'config_set', ['plugin' => 'local_sitemanager',
            'name' => 'ratelimit', 'value' => '100000'])['error']['code']);
        $ok = $this->run_action($c, 'config_set', ['plugin' => 'core', 'name' => 'forcetimezone', 'value' => 'Europe/Oslo']);
        $this->assertTrue($ok['ok']);
        $this->assertSame('Europe/Oslo', get_config('core', 'forcetimezone'));
        $this->assertSame('invalid_value', $this->run_action($c, 'config_set', ['plugin' => 'core', 'name' => 'forcetimezone',
            'value' => 'Mars/Base'])['error']['code']);
    }

    public function test_protected_tables_and_columns(): void {
        $this->resetAfterTest();
        [$user] = $this->make_assistant(['database' => features::READ]);
        $c = $this->caller_for($user);
        foreach (['user', 'config', 'external_tokens', 'sessions', 'local_sitemanager_perm', 'role_assignments'] as $t) {
            $this->assertSame('protected_table', $this->run_action($c, 'db_select', ['table' => $t])['error']['code'], $t);
        }
        $this->assertTrue($this->run_action($c, 'db_select', ['table' => 'course'])['ok']);
        $this->assertTrue(protected_list::is_secret_column('password'));
        $this->assertTrue(protected_list::is_secret_column('secret'));
        $this->assertFalse(protected_list::is_secret_column('fullname'));
    }

    public function test_secrets_never_leave(): void {
        $this->resetAfterTest();
        set_config('apikey', 'Abcdefgh12345678SECRET', 'mod_forum');
        secret_mask::reset();
        $this->assertSame(['password' => secret_mask::MASK, 'name' => 'x'], secret_mask::mask(['password' => 'p', 'name' => 'x']));
        $this->assertSame('key is ' . secret_mask::MASK, secret_mask::redact_text('key is Abcdefgh12345678SECRET'));
        // A value written by someone into a course summary is taken out of every response too.
        $course = $this->getDataGenerator()->create_course(['summary' => 'Abcdefgh12345678SECRET']);
        [$user] = $this->make_assistant(['courses' => features::READ]);
        $body = $this->run_action($this->caller_for($user), 'courses_get', ['id' => $course->id]);
        $this->assertStringNotContainsString('Abcdefgh12345678SECRET', json_encode($body));
    }

    public function test_file_types(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $ctx = \context_course::instance($course->id);
        [$user] = $this->make_assistant(['files' => features::MODIFY]);
        $c = $this->caller_for($user);
        $base = ['contextid' => $ctx->id, 'component' => 'course', 'filearea' => 'overviewfiles'];
        $this->assertSame('file_type_blocked', $this->run_action($c, 'files_write', $base + ['filename' => 'x.php',
            'content' => '<?php'])['error']['code']);
        $this->assertSame('unsafe_svg', $this->run_action($c, 'files_write', $base + ['filename' => 'x.svg',
            'content' => '<svg onload="alert(1)"/>'])['error']['code']);
        $ok = $this->run_action($c, 'files_write', $base + ['filename' => 'a.txt', 'content' => 'Hello']);
        $this->assertTrue($ok['ok']);
        $read = $this->run_action($c, 'files_read', ['id' => $ok['data']['id']]);
        $this->assertSame('Hello', $read['data']['content']);
        $this->assertSame('file_exists', $this->run_action($c, 'files_write', $base + ['filename' => 'a.txt',
            'content' => 'Again'])['error']['code']);
    }

    public function test_plugins_protected(): void {
        $this->resetAfterTest();
        [$user] = $this->make_assistant(['plugins' => features::MODIFY]);
        $c = $this->caller_for($user);
        $this->assertSame('protected_plugin', $this->run_action(
            $c,
            'plugins_disable',
            ['component' => 'auth_manual']
        )['error']['code']);
        $this->assertSame('protected_plugin', $this->run_action(
            $c,
            'plugins_uninstall',
            ['component' => 'local_sitemanager']
        )['error']['code']);
        $this->assertSame('standard_plugin', $this->run_action(
            $c,
            'plugins_uninstall',
            ['component' => 'mod_forum']
        )['error']['code']);
    }
}
