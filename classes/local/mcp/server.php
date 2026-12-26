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

namespace local_sitemanager\local\mcp;

use local_sitemanager\local\action;
use local_sitemanager\local\api_exception;
use local_sitemanager\local\state;
use local_sitemanager\local\binary_result;
use local_sitemanager\local\caller;
use local_sitemanager\local\gateway;

/**
 * Remote MCP server (Streamable HTTP transport, JSON-RPC 2.0).
 *
 * The server is stateless: every POST carries one JSON-RPC message (or a batch, for older clients) and gets one
 * JSON answer. There is no server-to-client stream, so GET answers 405.
 * The list of tools always matches the user's permissions.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class server {
    /** @var string Server name */
    public const SERVER_NAME = 'moodle-sitemanager';

    /** @var string[] Protocol versions, newest first */
    public const PROTOCOL_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];

    /** @var int Largest file sent through MCP (base64) */
    public const MAX_BINARY = 20 * 1048576;

    /** @var int Most messages in one batch */
    public const MAX_BATCH = 20;

    /**
     * Constructor.
     *
     * @param gateway $gateway
     */
    public function __construct(
        /** @var gateway The gateway */
        private readonly gateway $gateway
    ) {
    }

    /**
     * Handle the body of one HTTP POST.
     *
     * @param string $raw
     * @param caller $caller
     * @return array{status: int, body: array|null}
     */
    public function handle(string $raw, caller $caller): array {
        $message = json_decode($raw, true);
        if ($raw === '' || json_last_error() !== JSON_ERROR_NONE || !is_array($message)) {
            return ['status' => 400, 'body' => self::error(null, -32700, 'Parse error')];
        }
        if (array_is_list($message) && $message !== []) {
            if (count($message) > self::MAX_BATCH) {
                return ['status' => 400, 'body' => self::error(null, -32600, 'Batch too large: at most ' . self::MAX_BATCH)];
            }
            $out = [];
            foreach ($message as $i => $m) {
                if ($i > 0 && is_array($m) && isset($m['method']) && array_key_exists('id', $m)) {
                    try {
                        // A stop or the end of the time limit also ends a batch that is already running.
                        if (state::is_stopped()) {
                            throw api_exception::make(403, 'emergency_stop');
                        }
                        if (!state::is_on()) {
                            throw api_exception::make(403, 'api_off');
                        }
                        $this->gateway->count_request($caller);
                    } catch (api_exception $e) {
                        $out[] = self::error(self::valid_id($m['id']), -32000, $e->getMessage(), ['code' => $e->errorcode]
                            + $e->details);
                        continue;
                    }
                }
                $r = is_array($m) ? $this->handle_one($m, $caller) : self::error(null, -32600, 'Invalid Request');
                if ($r !== null) {
                    $out[] = $r;
                }
            }
            return $out ? ['status' => 200, 'body' => $out] : ['status' => 202, 'body' => null];
        }
        $r = $this->handle_one($message, $caller);
        return $r === null ? ['status' => 202, 'body' => null] : ['status' => 200, 'body' => $r];
    }

    /**
     * An id is a string or an integer.
     *
     * @param mixed $id
     * @return int|string|null
     */
    private static function valid_id(mixed $id): int|string|null {
        return (is_string($id) || is_int($id)) ? $id : null;
    }

    /**
     * Handle one message.
     *
     * @param array $m
     * @param caller $caller
     * @return array|null null for notifications and responses
     */
    public function handle_one(array $m, caller $caller): ?array {
        if (($m['jsonrpc'] ?? null) !== '2.0') {
            return self::error(self::valid_id($m['id'] ?? null), -32600, 'Invalid Request');
        }
        if (!isset($m['method']) || !array_key_exists('id', $m)) {
            return null;
        }
        $id = $m['id'];
        if ($id !== null && !is_string($id) && !is_int($id)) {
            return self::error(null, -32600, 'Invalid Request');
        }
        $method = (string) $m['method'];
        $params = is_array($m['params'] ?? null) ? $m['params'] : [];
        try {
            $result = match ($method) {
                'initialize' => $this->initialize($params),
                'ping' => new \stdClass(),
                'tools/list' => $this->tools_list($caller),
                'tools/call' => $this->tools_call($params, $caller),
                'resources/list' => ['resources' => []],
                'resources/templates/list' => ['resourceTemplates' => []],
                'prompts/list' => ['prompts' => []],
                'logging/setLevel' => new \stdClass(),
                default => throw new mcp_error(-32601, 'Method not found: ' . \core_text::substr($method, 0, 100)),
            };
        } catch (mcp_error $e) {
            return self::error($id, $e->getCode(), $e->getMessage(), $e->data);
        } catch (\Throwable $e) {
            return self::error($id, -32603, 'Internal error');
        }
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /**
     * The protocol version to answer with.
     *
     * @param string|null $requested
     * @return string
     */
    public static function negotiate(?string $requested): string {
        return ($requested !== null && in_array($requested, self::PROTOCOL_VERSIONS, true))
            ? $requested : self::PROTOCOL_VERSIONS[0];
    }

    /**
     * Answer to initialize.
     *
     * @param array $params
     * @return array
     */
    private function initialize(array $params): array {
        return [
            'protocolVersion' => self::negotiate(isset($params['protocolVersion']) ? (string) $params['protocolVersion'] : null),
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => [
                'name' => self::SERVER_NAME,
                'title' => 'Site Manager for Moodle',
                'version' => self::release(),
            ],
            'instructions' => get_string('mcp_instructions', 'local_sitemanager'),
        ];
    }

    /**
     * The release of the plugin.
     *
     * @return string
     */
    public static function release(): string {
        $info = \core_plugin_manager::instance()->get_plugin_info('local_sitemanager');
        return $info ? (string) $info->release : '';
    }

    /**
     * The tools this user may use.
     *
     * @param caller $caller
     * @return array
     */
    public function tools_list(caller $caller): array {
        $tools = [];
        foreach ($this->gateway->catalog->all() as $def) {
            if ($this->gateway->is_listed($def, $caller)) {
                $tools[] = self::describe_tool($def);
            }
        }
        return ['tools' => $tools];
    }

    /**
     * One tool as MCP describes it.
     *
     * @param action $def
     * @return array
     */
    public static function describe_tool(action $def): array {
        $annotations = $def->annotations();
        return [
            'name' => $def->name,
            'title' => $annotations['title'],
            'description' => $def->description,
            'inputSchema' => $def->input_schema(),
            'annotations' => $annotations,
        ];
    }

    /**
     * Call a tool.
     *
     * @param array $params
     * @param caller $caller
     * @return array
     */
    private function tools_call(array $params, caller $caller): array {
        $name = (string) ($params['name'] ?? '');
        $args = $params['arguments'] ?? [];
        if ($args instanceof \stdClass) {
            $args = (array) $args;
        }
        if ($name === '' || !is_array($args)) {
            throw new mcp_error(-32602, 'Invalid params');
        }
        if ($this->gateway->catalog->get($name) === null) {
            throw new mcp_error(-32602, 'Unknown tool: ' . \core_text::substr($name, 0, 100));
        }
        $response = $this->gateway->run($name, $args, $caller, true);
        if ($response->body instanceof binary_result) {
            $bin = $response->body;
            if (strlen($bin->content) > self::MAX_BINARY) {
                return self::tool_result(['ok' => false, 'error' => ['status' => 413, 'code' => 'too_large',
                    'message' => api_exception::text('too_large', self::MAX_BINARY / 1048576)]], true);
            }
            return [
                'content' => [
                    ['type' => 'text', 'text' => json_encode(['ok' => true, 'filename' => $bin->filename,
                        'mime' => $bin->mimetype, 'size' => strlen($bin->content), 'encoding' => 'base64'])],
                    ['type' => 'resource', 'resource' => ['uri' => 'sitemanager://file/' . rawurlencode($bin->filename),
                        'mimeType' => $bin->mimetype, 'blob' => base64_encode($bin->content)]],
                ],
                'isError' => false,
            ];
        }
        $body = $response->body;
        $code = $body['error']['code'] ?? '';
        $iserror = !$response->ok() && !in_array($code, ['confirmation_required', 'approval_required'], true);
        return self::tool_result($body, $iserror);
    }

    /**
     * A tool result with the body as text and as structured content.
     *
     * @param array $body
     * @param bool $iserror
     * @return array
     */
    private static function tool_result(array $body, bool $iserror): array {
        $text = json_encode($body, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        return [
            'content' => [['type' => 'text', 'text' => (string) $text]],
            'structuredContent' => $body,
            'isError' => $iserror,
        ];
    }

    /**
     * A JSON-RPC error.
     *
     * @param int|string|null $id
     * @param int $code
     * @param string $message
     * @param mixed $data
     * @return array
     */
    public static function error(int|string|null $id, int $code, string $message, mixed $data = null): array {
        $error = ['code' => $code, 'message' => $message];
        if ($data !== null) {
            $error['data'] = $data;
        }
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => $error];
    }

    /**
     * The JSON-RPC answer for a request refused before any tool ran.
     *
     * @param string $raw
     * @param api_exception $e
     * @return array
     */
    public static function refusal(string $raw, api_exception $e): array {
        $m = json_decode($raw, true);
        $id = (is_array($m) && isset($m['id'])) ? self::valid_id($m['id']) : null;
        return self::error($id, -32001, $e->getMessage(), ['status' => $e->status, 'code' => $e->errorcode] + $e->details);
    }
}
