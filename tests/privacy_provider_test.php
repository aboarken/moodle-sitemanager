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

use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use local_sitemanager\local\activity_log;
use local_sitemanager\privacy\provider;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_sitemanager\privacy\provider::class)]
/**
 * Tests of the privacy provider.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_sitemanager\privacy\provider
 */
final class privacy_provider_test extends \core_privacy\tests\provider_testcase {
    public function test_export_and_delete(): void {
        global $DB;
        $this->resetAfterTest();
        $u1 = $this->getDataGenerator()->create_user();
        $u2 = $this->getDataGenerator()->create_user();
        activity_log::write(['userid' => $u1->id, 'username' => $u1->username, 'action' => 'describe_site', 'result' => 'ok']);
        activity_log::write(['userid' => $u2->id, 'username' => $u2->username, 'action' => 'courses_list', 'result' => 'ok']);
        $system = \context_system::instance();

        $contexts = provider::get_contexts_for_userid($u1->id);
        $this->assertSame([(int) $system->id], array_map('intval', $contexts->get_contextids()));

        $userlist = new userlist($system, 'local_sitemanager');
        provider::get_users_in_context($userlist);
        $this->assertEqualsCanonicalizing([$u1->id, $u2->id], $userlist->get_userids());

        provider::export_user_data(new approved_contextlist($u1, 'local_sitemanager', [$system->id]));
        $data = writer::with_context($system)->get_data([get_string('pluginname', 'local_sitemanager')]);
        $this->assertSame('describe_site', $data->activity_log[0]['action']);

        provider::delete_data_for_user(new approved_contextlist($u1, 'local_sitemanager', [$system->id]));
        $this->assertFalse($DB->record_exists(activity_log::TABLE, ['userid' => $u1->id]));
        $this->assertTrue($DB->record_exists(activity_log::TABLE, ['userid' => $u2->id]));

        provider::delete_data_for_users(new approved_userlist($system, 'local_sitemanager', [$u2->id]));
        $this->assertFalse($DB->record_exists(activity_log::TABLE, ['userid' => $u2->id]));
    }
}
