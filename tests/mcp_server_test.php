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
use local_sitemanager\local\gateway;
use local_sitemanager\local\mcp\server;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/generator_trait.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\local_sitemanager\local\mcp\server::class)]
/**
 * Tests of the MCP server.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_sitemanager\local\mcp\server
 */
final class mcp_server_test extends \advanced_testcase {
    use generator_trait;

    /**
     * Send one message.
     *
     * @param array|string $message
     * @param \local_sitemanager\local\caller $c
     * @return array
     */
    private function send(array|string $message, $c): array {
        $raw = is_string($message) ? $message : json_encode($message);
        return (new server(new gateway()))->handle($raw, $c);
    }

    public function test_initialize_and_ping(): void {
        $this->resetAfterTest();
        [$user] = $this->make_assistant(['siteinfo' => features::READ]);
        $c = $this->caller_for($user, 'mcp');
        $r = $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
            'params' => ['protocolVersion' => '2025-06-18']], $c);
        $this->assertSame(200, $r['status']);
        $this->assertSame('2025-06-18', $r['body']['result']['protocolVersion']);
        $this->assertSame('moodle-sitemanager', $r['body']['result']['serverInfo']['name']);
        $this->assertSame(202, $this->send(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $c)['status']);
        $this->assertSame(-32700, $this->send('{bad', $c)['body']['error']['code']);
        $this->assertSame(-32601, $this->send(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'nope'], $c)['body']['error']['code']);
    }

    public function test_tools_follow_permissions(): void {
        $this->resetAfterTest();
        [$user, $roleid] = $this->make_assistant(['courses' => features::READ]);
        $c = $this->caller_for($user, 'mcp');
        $names = array_column(
            $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $c)['body']['result']['tools'],
            'name'
        );
        $this->assertContains('courses_list', $names);
        $this->assertContains('describe_site', $names);
        $this->assertNotContains('courses_update', $names);
        $this->assertNotContains('courses_delete', $names);
        $this->assertNotContains('users_list', $names);

        $this->set_levels($roleid, ['courses' => features::WRITE]);
        $names = array_column(
            $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $c)['body']['result']['tools'],
            'name'
        );
        $this->assertContains('courses_update', $names);
        $this->assertNotContains('courses_delete', $names);
    }

    public function test_tools_call_and_batch(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['fullname' => 'Hello MCP']);
        [$user] = $this->make_assistant(['courses' => features::READ]);
        $c = $this->caller_for($user, 'mcp');
        $r = $this->send(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call',
            'params' => ['name' => 'courses_get', 'arguments' => ['id' => $course->id]]], $c);
        $this->assertFalse($r['body']['result']['isError']);
        $this->assertSame('Hello MCP', $r['body']['result']['structuredContent']['data']['fullname']);

        $r = $this->send([
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'],
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'users_list', 'arguments' => []]],
        ], $c);
        $this->assertCount(2, $r['body']);
        $this->assertTrue($r['body'][1]['result']['isError']);
        $this->assertSame('feature_off', $r['body'][1]['result']['structuredContent']['error']['code']);
    }
}
