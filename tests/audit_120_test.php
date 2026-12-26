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

use local_sitemanager\local\confirmations;
use local_sitemanager\local\features;
use local_sitemanager\local\item_lists;
use local_sitemanager\local\protected_list;
use local_sitemanager\local\rate_limiter;
use local_sitemanager\local\settings;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/generator_trait.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\local_sitemanager\local\backups::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_sitemanager\local\confirmations::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_sitemanager\local\gateway::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_sitemanager\local\protected_list::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_sitemanager\local\rate_limiter::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_sitemanager\local\item_lists::class)]
/**
 * Tests of the fixes of the 1.2.0 security audit.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_sitemanager\local\backups
 * @covers     \local_sitemanager\local\confirmations
 * @covers     \local_sitemanager\local\gateway
 * @covers     \local_sitemanager\local\protected_list
 * @covers     \local_sitemanager\local\rate_limiter
 * @covers     \local_sitemanager\local\item_lists
 */
final class audit_120_test extends \advanced_testcase {
    use generator_trait;

    public function test_database_never_reaches_tables_that_name_code(): void {
        $this->resetAfterTest();
        set_config('confirmationmode', settings::MODE_CODE, 'local_sitemanager');
        [$user] = $this->make_assistant(['database' => features::MODIFY]);
        $c = $this->caller_for($user);
        foreach (
            ['tag_area', 'tag_coll', 'portfolio_tempdata', 'user_info_field', 'user_info_category', 'notifications',
                'message_popup_notifications'] as $table
        ) {
            $this->assertSame('protected_table', $this->run_action($c, 'db_select', ['table' => $table])['error']['code'], $table);
        }
        // Who is enrolled, in a cohort or in a group is read, and changed only by the tools that check the account.
        foreach (['user_enrolments', 'cohort_members', 'groups_members', 'enrol'] as $table) {
            $r = $this->run_action($c, 'db_select', ['table' => $table]);
            $this->assertTrue($r['ok'], $table . json_encode($r));
            $this->assertSame('read_only_table', $this->run_confirmed($c, 'db_insert', ['table' => $table,
                'data' => ['userid' => 2]])['error']['code'], $table);
        }
        $this->assertTrue(protected_list::is_secret_column('enrolmentkey'));
    }

    public function test_database_takes_whole_numbers_for_integer_columns(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('confirmationmode', settings::MODE_CODE, 'local_sitemanager');
        [$user] = $this->make_assistant(['database' => features::MODIFY]);
        $c = $this->caller_for($user);
        $course = $this->getDataGenerator()->create_course();
        $names = ['contextid' => (int) \context_course::instance($course->id)->id, 'name' => 'Boss'];
        // A database may round 0.5 to 1, the manager role: not a whole number, so refused; and checked as a role too.
        $this->assertSame('invalid_parameter', $this->run_confirmed($c, 'db_insert', ['table' => 'role_names',
            'data' => $names + ['roleid' => 0.5]])['error']['code']);
        $this->assertSame('invalid_parameter', $this->run_confirmed($c, 'db_insert', ['table' => 'role_names',
            'data' => $names + ['roleid' => '1e0']])['error']['code']);
        $this->assertTrue(protected_list::names_protected_role('0.5'));
        // A record that names a protected role as it is cannot be changed or deleted either.
        $manager = (int) $DB->get_field('role', 'id', ['shortname' => 'manager']);
        $id = $DB->insert_record('role_names', (object) ($names + ['roleid' => $manager]));
        $this->assertSame('protected_role', $this->run_confirmed($c, 'db_update', ['table' => 'role_names', 'id' => $id,
            'data' => ['name' => 'x']])['error']['code']);
        $this->assertSame('protected_role', $this->run_confirmed($c, 'db_delete', ['table' => 'role_names',
            'id' => $id])['error']['code']);
    }

    public function test_settings_and_plugins_added_to_the_protected_list(): void {
        $this->resetAfterTest();
        [$user] = $this->make_assistant(['config' => features::WRITE, 'plugins' => features::MODIFY]);
        $c = $this->caller_for($user);
        foreach ([['core', 'custommenuitems'], ['core', 'enableportfolios'], ['filter_tex', 'latexpreamble']] as [$plugin, $name]) {
            $this->assertSame('protected_setting', $this->run_action($c, 'config_set', ['plugin' => $plugin, 'name' => $name,
                'value' => 'x'])['error']['code'], "$plugin/$name");
        }
        foreach (['message_email', 'message_popup', 'filter_tex'] as $component) {
            $this->assertTrue(protected_list::is_protected_plugin($component), $component);
        }
        // Text stays as it was written when a setting takes several types.
        $types = ['type' => ['string', 'number', 'boolean']];
        $this->assertSame('007', \local_sitemanager\local\gateway::coerce('value', '007', $types));
        $this->assertSame('no', \local_sitemanager\local\gateway::coerce('value', 'no', ['type' => ['string', 'boolean']]));
        $this->assertSame(7, \local_sitemanager\local\gateway::coerce('id', '7', ['type' => 'integer']));
    }

    public function test_cli_options_and_task_permission(): void {
        $this->resetAfterTest();
        set_config('confirmationmode', settings::MODE_CODE, 'local_sitemanager');
        set_config('pathtophp', PHP_BINARY);
        [$user, $roleid] = $this->make_assistant(['cli' => features::WRITE]);
        $c = $this->caller_for($user);
        foreach (['showsql', 'showdebugging'] as $option) {
            $this->assertSame('unknown_parameter', $this->run_action($c, 'cli_run', ['script' => 'scheduled_task',
                'options' => [$option => true, 'list' => true], 'dry_run' => true])['error']['code']);
        }
        // Running a task now needs the Scheduled tasks permission for that task.
        $run = ['script' => 'scheduled_task', 'options' => ['execute' => '\\core\\task\\cache_cron_task'], 'dry_run' => true];
        $this->assertSame('feature_off', $this->run_action($c, 'cli_run', $run)['error']['code']);
        $this->set_levels($roleid, ['tasks' => [features::WRITE, ['\\core\\task\\session_cleanup_task']]]);
        $this->assertSame('outside_permission', $this->run_action($this->caller_for($user), 'cli_run', $run)['error']['code']);
        $this->set_levels($roleid, ['tasks' => features::WRITE]);
        $this->assertTrue($this->run_action($this->caller_for($user), 'cli_run', $run)['ok']);
    }

    public function test_confirmation_is_bound_to_exact_parameters(): void {
        $this->resetAfterTest();
        set_config('confirmationmode', settings::MODE_CODE, 'local_sitemanager');
        [$user] = $this->make_assistant(['cohorts' => [features::MODIFY, null, features::APPROVAL_ALL]]);
        $c = $this->caller_for($user);
        // Text that is not UTF-8, a number that is not finite and endless nesting are refused before anything else.
        foreach ([['name' => "Rome\xFF"], ['name' => 'x', 'visible' => INF], ['name' => "a\0b"]] as $data) {
            $this->assertSame('invalid_parameter', $this->run_action($c, 'cohorts_create', ['data' => $data])['error']['code']);
        }
        $deep = 'x';
        for ($i = 0; $i < 30; $i++) {
            $deep = [$deep];
        }
        $nested = $this->run_action($c, 'cohorts_create', ['data' => ['name' => $deep]]);
        $this->assertSame('invalid_parameter', $nested['error']['code']);
        // And they cannot be given a hash at all.
        try {
            confirmations::params_hash(['a' => "\xFF"]);
            $this->fail('Parameters that cannot be written down got a hash');
        } catch (\local_sitemanager\local\api_exception $e) {
            $this->assertSame('invalid_parameter', $e->errorcode);
        }
        $this->assertNotSame(confirmations::params_hash(['a' => 1]), confirmations::params_hash(['a' => 2]));
    }

    public function test_confirmation_is_void_when_the_effect_changed(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('confirmationmode', settings::MODE_CODE, 'local_sitemanager');
        [$user] = $this->make_assistant(['categories' => features::MODIFY, 'courses' => features::MODIFY]);
        $c = $this->caller_for($user);
        $cat = $this->getDataGenerator()->create_category();
        $params = ['id' => (int) $cat->id, 'delete_content' => true];
        $first = $this->run_action($c, 'categories_delete', $params);
        $this->assertTrue($first['confirmation_required']);
        // The category was empty when the summary was shown; a course is in it by the time the code is used.
        $this->getDataGenerator()->create_course(['category' => $cat->id]);
        $second = $this->run_action($c, 'categories_delete', $params + ['confirm' => $first['confirm_code']]);
        $this->assertSame('confirm_changed', $second['error']['code']);
        $this->assertTrue($DB->record_exists('course_categories', ['id' => $cat->id]));
        // The code is void for good.
        $this->assertFalse($this->run_action($c, 'categories_delete', $params + ['confirm' => $first['confirm_code']])['ok']);
    }

    public function test_same_request_waits_for_approval_once(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('confirmationmode', settings::MODE_ADMIN, 'local_sitemanager');
        [$user] = $this->make_assistant(['cohorts' => [features::MODIFY, null, features::APPROVAL_ALL]]);
        $c = $this->caller_for($user);
        $params = ['data' => ['name' => 'Waiting']];
        $first = $this->run_action($c, 'cohorts_create', $params);
        $second = $this->run_action($c, 'cohorts_create', $params);
        $this->assertSame($first['request_id'], $second['request_id']);
        $this->assertSame(1, $DB->count_records(confirmations::TABLE, ['userid' => $user->id]));
        // The newest code is the one that works after approval.
        $this->assertTrue(confirmations::decide((int) $second['request_id'], true, 2));
        $this->assertSame('confirm_invalid', $this->run_action($c, 'cohorts_create', $params
            + ['confirm' => $first['confirm_code']])['error']['code']);
        $this->assertTrue($this->run_action($c, 'cohorts_create', $params + ['confirm' => $second['confirm_code']])['ok']);
        $this->assertSame('confirm_used', $this->run_action($c, 'cohorts_create', $params
            + ['confirm' => $second['confirm_code']])['error']['code']);
    }

    public function test_undo_of_a_creation_needs_confirmation_and_an_empty_category(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('confirmationmode', settings::MODE_CODE, 'local_sitemanager');
        // The choice "No approval" does not take away the confirmation of an undo that deletes.
        [$user] = $this->make_assistant(['categories' => [features::MODIFY, null, features::APPROVAL_NONE],
            'courses' => [features::WRITE, null, features::APPROVAL_NONE]]);
        $c = $this->caller_for($user);
        $created = $this->run_action($c, 'categories_create', ['data' => ['name' => 'Temp']]);
        $catid = (int) $created['data']['id'];
        $course = $this->getDataGenerator()->create_course();
        $this->assertTrue($this->run_action($c, 'courses_update', ['id' => (int) $course->id,
            'data' => ['category' => $catid]])['ok']);
        // The category holds a course by now: undoing its creation would delete the course without the Courses permission.
        $undo = $this->run_action($c, 'log_restore', ['id' => $created['log_id']]);
        $this->assertSame('undo_not_empty', $undo['error']['code']);
        $this->assertTrue($DB->record_exists('course', ['id' => $course->id]));
        // An empty one is deleted, after confirmation.
        $empty = $this->run_action($c, 'categories_create', ['data' => ['name' => 'Empty']]);
        $first = $this->run_action($c, 'log_restore', ['id' => $empty['log_id']]);
        $this->assertTrue($first['confirmation_required']);
        $this->assertTrue($this->run_confirmed($c, 'log_restore', ['id' => $empty['log_id']])['ok']);
        $this->assertFalse($DB->record_exists('course_categories', ['id' => $empty['data']['id']]));
        // An undo is done once.
        $this->assertFalse($this->run_confirmed($c, 'log_restore', ['id' => $empty['log_id']])['ok']);
    }

    public function test_undo_puts_back_only_what_the_change_touched(): void {
        global $DB;
        $this->resetAfterTest();
        [$user] = $this->make_assistant(['users' => features::MODIFY, 'courses' => features::MODIFY]);
        $c = $this->caller_for($user);
        $person = $this->getDataGenerator()->create_user(['city' => 'Old', 'email' => 'old@example.com']);
        $changed = $this->run_action($c, 'users_update', ['id' => (int) $person->id, 'data' => ['city' => 'New']]);
        $this->assertTrue($changed['ok']);
        // Someone else suspends the account and changes its address afterwards.
        $DB->set_field('user', 'suspended', 1, ['id' => $person->id]);
        $DB->set_field('user', 'email', 'new@example.com', ['id' => $person->id]);
        $this->assertTrue($this->run_action($c, 'log_restore', ['id' => $changed['log_id']])['ok']);
        $now = $DB->get_record('user', ['id' => $person->id]);
        $this->assertSame('Old', $now->city);
        $this->assertEquals(1, $now->suspended);
        $this->assertSame('new@example.com', $now->email);
    }

    public function test_undo_of_a_move_goes_through_moodle(): void {
        global $DB;
        $this->resetAfterTest();
        [$user] = $this->make_assistant(['courses' => features::MODIFY, 'categories' => features::MODIFY]);
        $c = $this->caller_for($user);
        $a = $this->getDataGenerator()->create_category();
        $b = $this->getDataGenerator()->create_category();
        $course = $this->getDataGenerator()->create_course(['category' => $a->id]);
        $moved = $this->run_action($c, 'courses_update', ['id' => (int) $course->id, 'data' => ['category' => (int) $b->id]]);
        $this->assertTrue($moved['ok']);
        $this->assertTrue($this->run_action($c, 'log_restore', ['id' => $moved['log_id']])['ok']);
        $this->assertEquals($a->id, $DB->get_field('course', 'category', ['id' => $course->id]));
        // The context of the course is under the category it is in again.
        $path = $DB->get_field('context', 'path', ['id' => \context_course::instance($course->id)->id]);
        $this->assertStringContainsString('/' . \context_coursecat::instance($a->id)->id . '/', $path);
        // A category with a child: the child's path follows the undo.
        $child = $this->getDataGenerator()->create_category(['parent' => $a->id]);
        $grand = $this->getDataGenerator()->create_category(['parent' => $child->id]);
        $moved = $this->run_action($c, 'categories_update', ['id' => (int) $child->id, 'data' => ['parent' => (int) $b->id]]);
        $this->assertTrue($moved['ok']);
        $this->assertTrue($this->run_action($c, 'log_restore', ['id' => $moved['log_id']])['ok']);
        $this->assertSame('/' . $a->id . '/' . $child->id . '/' . $grand->id, $DB->get_field(
            'course_categories',
            'path',
            ['id' => $grand->id]
        ));
    }

    public function test_undo_rechecks_the_limit(): void {
        global $DB;
        $this->resetAfterTest();
        $a = $this->getDataGenerator()->create_category();
        $b = $this->getDataGenerator()->create_category();
        [$user] = $this->make_assistant(['courses' => [features::MODIFY, [(string) $a->id]]]);
        $c = $this->caller_for($user);
        $course = $this->getDataGenerator()->create_course(['category' => $a->id, 'fullname' => 'Before']);
        $changed = $this->run_action($c, 'courses_update', ['id' => (int) $course->id, 'data' => ['fullname' => 'After']]);
        $this->assertTrue($changed['ok']);
        // An administrator moves the course out of the assistant's reach.
        move_courses([$course->id], $b->id);
        $undo = $this->run_action($c, 'log_restore', ['id' => $changed['log_id']]);
        $this->assertSame('outside_permission', $undo['error']['code']);
        $this->assertSame('After', $DB->get_field('course', 'fullname', ['id' => $course->id]));
    }

    public function test_maintenance_mode_can_be_undone(): void {
        $this->resetAfterTest();
        [$user] = $this->make_assistant(['maintenance' => [features::WRITE, null, features::APPROVAL_NONE]]);
        $c = $this->caller_for($user);
        $on = $this->run_action($c, 'maintenance_enable', ['message' => 'Back soon']);
        $this->assertTrue($on['ok']);
        $this->assertTrue($this->run_action($c, 'log_restore', ['id' => $on['log_id']])['ok']);
        $this->assertEmpty(get_config('core', 'maintenance_enabled'));
    }

    public function test_files_a_browser_would_run_are_refused(): void {
        $this->resetAfterTest();
        $a = $this->getDataGenerator()->create_category();
        $b = $this->getDataGenerator()->create_category();
        $course = $this->getDataGenerator()->create_course(['category' => $a->id]);
        $other = $this->getDataGenerator()->create_course(['category' => $b->id]);
        [$user, $roleid] = $this->make_assistant(['files' => features::MODIFY]);
        $c = $this->caller_for($user);
        $area = ['contextid' => (int) \context_course::instance($course->id)->id, 'component' => 'course',
            'filearea' => 'overviewfiles'];
        foreach (['x.html', 'x.htm', 'x.xhtml', 'x.xml', 'x.js', 'x.svgz', 'x.mht'] as $name) {
            $this->assertSame('file_type_blocked', $this->run_action($c, 'files_write', $area + ['filename' => $name,
                'content' => '<script>alert(1)</script>'])['error']['code'], $name);
        }
        foreach (
            ['<svg xmlns="http://www.w3.org/2000/svg"><set attributeName="onmouseover" to="alert(1)"/></svg>',
                '<svg xmlns="http://www.w3.org/2000/svg"><a href="java&#115;cript:alert(1)">x</a></svg>',
                '<svg xmlns="http://www.w3.org/2000/svg"><animate attributeName="href" values="javascript:alert(1)"/></svg>',
                '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"></svg>'] as $svg
        ) {
            $this->assertSame('unsafe_svg', $this->run_action($c, 'files_write', $area + ['filename' => 'x.svg',
                'content' => $svg])['error']['code'], $svg);
        }
        $this->assertTrue($this->run_action($c, 'files_write', $area + ['filename' => 'ok.svg',
            'content' => '<svg xmlns="http://www.w3.org/2000/svg"><circle r="4"/></svg>'])['ok']);
        $this->assertTrue($this->run_action($c, 'files_write', $area + ['filename' => 'a.txt', 'content' => 'hello'])['ok']);
        // Course backups and the code H5P runs are never reached.
        foreach ([['backup', 'course'], ['backup', 'automated'], ['core_h5p', 'libraries']] as [$component, $filearea]) {
            $this->assertSame('protected_area', $this->run_action($c, 'files_list', ['contextid' => $area['contextid'],
                'component' => $component, 'filearea' => $filearea])['error']['code'], $component);
        }
        // With Course content limited to a category, files of courses elsewhere are out of reach too.
        $this->set_levels($roleid, ['content' => [features::READ, [(string) $a->id]]]);
        $c = $this->caller_for($user);
        $this->assertTrue($this->run_action($c, 'files_list', $area)['ok']);
        $this->assertSame('outside_permission', $this->run_action($c, 'files_list', ['contextid'
            => (int) \context_course::instance($other->id)->id] + $area)['error']['code']);
    }

    public function test_activity_columns_and_text_formats(): void {
        global $DB;
        $this->resetAfterTest();
        [$user] = $this->make_assistant(['content' => features::MODIFY, 'courses' => features::MODIFY,
            'roles' => features::MODIFY]);
        $c = $this->caller_for($user);
        $course = $this->getDataGenerator()->create_course();
        $data = $this->getDataGenerator()->create_module('data', ['course' => $course->id]);
        foreach (['jstemplate' => 'alert(1)', 'csstemplate' => 'body{}'] as $column => $value) {
            $this->assertSame('field_protected', $this->run_action($c, 'content_activity_update', ['id' => (int) $data->cmid,
                'data' => ['fields' => [$column => $value]]])['error']['code'], $column);
        }
        $this->assertSame('', (string) $DB->get_field('data', 'jstemplate', ['id' => $data->id]));
        // Markdown is turned into HTML after the cleaning, so it is not accepted as the format of a text.
        $link = '[Materials](javascript:alert(document.domain))';
        $this->assertSame('invalid_parameter', $this->run_action($c, 'courses_update', ['id' => (int) $course->id,
            'data' => ['summary' => $link, 'summaryformat' => FORMAT_MARKDOWN]])['error']['code']);
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $this->assertSame('invalid_parameter', $this->run_action($c, 'content_activity_update', ['id' => (int) $page->cmid,
            'data' => ['fields' => ['content' => $link, 'contentformat' => FORMAT_MARKDOWN]]])['error']['code']);
        // A text written into a field that was Markdown before is stored as HTML.
        $DB->set_field('course', 'summaryformat', FORMAT_MARKDOWN, ['id' => $course->id]);
        $this->assertTrue($this->run_action($c, 'courses_update', ['id' => (int) $course->id,
            'data' => ['summary' => $link]])['ok']);
        $this->assertEquals(FORMAT_HTML, $DB->get_field('course', 'summaryformat', ['id' => $course->id]));
        // A section far beyond the last one is not created.
        $this->assertSame('invalid_parameter', $this->run_action($c, 'content_activity_create', ['courseid' => (int) $course->id,
            'section' => 100000, 'modname' => 'label', 'intro' => 'x'])['error']['code']);
        // The front page is not reached by its context id.
        $student = (int) $DB->get_field('role', 'id', ['shortname' => 'student']);
        $person = $this->getDataGenerator()->create_user();
        $front = $this->run_action($c, 'roles_assign', ['contextid' => (int) \context_course::instance(SITEID)->id,
            'userid' => (int) $person->id, 'roleid' => $student]);
        $this->assertSame('site_course', $front['error']['code'] ?? json_encode($front));
        foreach (
            [['roles_assign', ['courseid' => (int) SITEID, 'userid' => (int) $person->id, 'roleid' => $student]],
            ['courses_update', ['id' => (int) SITEID, 'data' => ['fullname' => 'x']]],
            ['courses_delete', ['id' => (int) SITEID]]] as [$action, $params]
        ) {
            $this->assertFalse($this->run_action($c, $action, $params)['ok'], $action);
        }
        $this->assertTrue($DB->record_exists('course', ['id' => SITEID]));
    }

    public function test_labels_on_the_permissions_screen_are_escaped(): void {
        global $DB;
        $this->resetAfterTest();
        [$user] = $this->make_assistant(['cohorts' => features::MODIFY]);
        $c = $this->caller_for($user);
        $created = $this->run_action($c, 'cohorts_create', ['data' => ['name' => 'Group',
            'idnumber' => '</select><img src=x onerror="alert(1)">']]);
        $this->assertTrue($created['ok']);
        $this->assertStringNotContainsString('<', (string) $DB->get_field('cohort', 'idnumber', ['id' => $created['data']['id']]));
        // An ID number written by someone else is escaped where it is shown.
        $DB->set_field('cohort', 'idnumber', '</select><img src=x onerror="alert(1)">', ['id' => $created['data']['id']]);
        $label = item_lists::options('cohorts')[(string) $created['data']['id']];
        $this->assertStringNotContainsString('<img', $label);
        $this->assertStringContainsString('&lt;img', $label);
    }

    public function test_rate_limit_survives_a_cache_purge(): void {
        $this->resetAfterTest();
        $now = 1700000000;
        for ($i = 1; $i <= 5; $i++) {
            $this->assertSame($i, rate_limiter::count('u77', $now));
        }
        purge_all_caches();
        $this->assertSame(6, rate_limiter::count('u77', $now + 1));
        // A new minute starts again at one.
        $this->assertSame(1, rate_limiter::count('u77', $now + 120));
        rate_limiter::prune();
        $this->assertSame(1, rate_limiter::count('u77', $now + 121));
    }

    public function test_reports_hide_protected_settings(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        add_to_config_log('siteadmins', '2', '2,5', null);
        add_to_config_log('enableblogs', '0', '1', null);
        [$user] = $this->make_assistant(['reports' => features::READ]);
        $changes = $this->run_action($this->caller_for($user), 'reports_config_changes', ['limit' => 50])['data']['items'];
        $byname = array_column($changes, null, 'name');
        $this->assertSame('********', $byname['siteadmins']['value']);
        $this->assertSame('1', (string) $byname['enableblogs']['value']);
    }

    public function test_users_one_address_and_text_values(): void {
        $this->resetAfterTest();
        [$user] = $this->make_assistant(['users' => features::MODIFY]);
        $c = $this->caller_for($user);
        $person = $this->getDataGenerator()->create_user(['email' => 'taken@example.com']);
        $new = ['username' => 'newone', 'firstname' => 'N', 'lastname' => 'One', 'password' => 'Passw0rd!long'];
        $this->assertSame('duplicate', $this->run_action($c, 'users_create', ['data' => $new
            + ['email' => 'Taken@example.com']])['error']['code']);
        $this->assertSame('invalid_parameter', $this->run_action($c, 'users_update', ['id' => (int) $person->id,
            'data' => ['city' => ['x']]])['error']['code']);
        $this->assertTrue($this->run_action($c, 'users_create', ['data' => $new + ['email' => 'free@example.com']])['ok']);
    }
}
