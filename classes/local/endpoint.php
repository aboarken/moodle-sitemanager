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

namespace local_sitemanager\local;

use local_sitemanager\local\mcp\server;

/**
 * The two HTTP endpoints: the REST API (api.php) and the MCP server (mcp.php).
 *
 * @package    local_sitemanager
 * @copyright  2026 Abo Arken
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class endpoint {
    /** @var int Largest request body, in bytes. */
    public const MAX_BODY = 60 * 1048576;

    /**
     * The REST base address.
     *
     * @return string
     */
    public static function rest_url(): string {
        return (new \moodle_url('/local/sitemanager/api.php'))->out(false);
    }

    /**
     * The MCP address.
     *
     * @return string
     */
    public static function mcp_url(): string {
        return (new \moodle_url('/local/sitemanager/mcp.php'))->out(false);
    }

    /**
     * Authenticate the request, or answer 401 and stop.
     *
     * @param string $transport
     * @return caller
     */
    private static function authenticate(string $transport): caller {
        $user = token_auth::authenticate(token_auth::token_from_request());
        \core\session\manager::set_user($user);
        return caller::for_user($user, $transport);
    }

    /**
     * A caller for a request that could not be authenticated (for the log).
     *
     * @param string $transport
     * @return caller
     */
    private static function anonymous(string $transport): caller {
        $c = new caller();
        $c->ip = caller::plain_ip(getremoteaddr('0.0.0.0'));
        $c->https = caller::request_is_https();
        $c->transport = $transport;
        return $c;
    }

    /**
     * Requests refused before any action ran (no token, a wrong token, the API off…) are logged, but only so many a
     * minute from one address or one user: past that they get 429 and no log line, so the log cannot be flooded.
     *
     * @param caller $caller
     * @return bool Whether the request was answered here with 429
     */
    private static function flooding(caller $caller): bool {
        $key = $caller->userid > 0 ? 'user:' . $caller->userid : $caller->ip;
        if (rate_limiter::failed_signin($key)) {
            return false;
        }
        self::send_json(429, ['ok' => false, 'error' => ['status' => 429, 'code' => 'rate_limited',
            'message' => api_exception::text('rate_limited', rate_limiter::FAILED_LIMIT)]], ['Retry-After' => '60']);
        return true;
    }

    /**
     * The request body.
     *
     * @return string
     */
    private static function body(): string {
        $length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($length > self::MAX_BODY) {
            throw api_exception::make(413, 'too_large', self::MAX_BODY / 1048576);
        }
        return (string) file_get_contents('php://input');
    }

    /**
     * Handle a REST request.
     */
    public static function rest(): void {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        // The path after api.php (slash arguments), or ?route= where the server does not pass it.
        $path = trim((string) get_file_argument(), '/');
        if ($path === '') {
            $path = trim(optional_param('route', '', PARAM_PATH), '/');
        }
        $gateway = new gateway();
        $caller = self::anonymous('rest');
        $name = $method . ' ' . $path;
        try {
            if ($method === 'OPTIONS') {
                self::send_json(204, null, ['Allow' => 'GET, POST, PUT, PATCH, DELETE, OPTIONS']);
                return;
            }
            $caller = self::authenticate('rest');
            // The checks of every request run here, not inside the action, so that a caller who is refused over and
            // over (the API off, a stop, the rate limit) is cut off below instead of filling the log.
            $gateway->preflight($caller);
            $route = $gateway->catalog->route($method, $path === '' ? 'site' : $path);
            if ($route === null) {
                throw api_exception::make(404, 'not_found', $path);
            }
            [$def, $vars] = $route;
            $name = $def->name;
            // Every parameter is checked against the action's schema by the gateway (types, enums, unknown names),
            // as Moodle's own REST server takes the parameters of a web service function.
            $params = $_GET;
            unset($params['route']);
            if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
                $raw = self::body();
                if (trim($raw) !== '') {
                    $json = json_decode($raw, true);
                    if (!is_array($json)) {
                        throw api_exception::make(400, 'invalid_json');
                    }
                    $params = array_merge($params, $json);
                }
            }
            $params = array_merge($params, $vars);
            $response = $gateway->run($def->name, $params, $caller, true);
        } catch (api_exception $e) {
            if (self::flooding($caller)) {
                return;
            }
            $response = $gateway->refuse($e, $caller, $name);
        }
        self::send($response);
    }

    /**
     * Handle an MCP request.
     */
    public static function mcp(): void {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $gateway = new gateway();
        $caller = self::anonymous('mcp');
        if ($method === 'OPTIONS') {
            self::send_json(204, null, ['Allow' => 'POST, OPTIONS']);
            return;
        }
        if ($method !== 'POST') {
            self::send_json(405, server::error(null, -32000, 'Method not allowed: use POST'), ['Allow' => 'POST, OPTIONS']);
            return;
        }
        $raw = '';
        try {
            $raw = self::body();
            $caller = self::authenticate('mcp');
            $gateway->preflight($caller);
        } catch (api_exception $e) {
            if (self::flooding($caller)) {
                return;
            }
            $gateway->refuse($e, $caller, 'mcp');
            $headers = [];
            if ($e->status === 401) {
                $headers['WWW-Authenticate'] = 'Bearer realm="sitemanager"';
            }
            self::send_json(in_array($e->status, [401, 413, 429], true) ? $e->status : 403, server::refusal($raw, $e), $headers);
            return;
        }
        $result = (new server($gateway))->handle($raw, $caller);
        self::send_json($result['status'], $result['body']);
    }

    /**
     * Send a gateway response.
     *
     * @param response $response
     */
    public static function send(response $response): void {
        if ($response->body instanceof binary_result) {
            $file = $response->body;
            http_response_code($response->status);
            header('Content-Type: ' . $file->mimetype);
            header('Content-Length: ' . strlen($file->content));
            header('Content-Disposition: attachment; filename="' . str_replace(['"', "\r", "\n"], '', $file->filename) . '"');
            header('X-Content-Type-Options: nosniff');
            foreach ($response->headers as $k => $v) {
                header($k . ': ' . $v);
            }
            echo $file->content;
            return;
        }
        self::send_json($response->status, $response->body, $response->headers);
    }

    /**
     * Send JSON.
     *
     * @param int $status
     * @param array|null $body
     * @param array $headers
     */
    public static function send_json(int $status, ?array $body, array $headers = []): void {
        http_response_code($status);
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        foreach ($headers as $k => $v) {
            header($k . ': ' . $v);
        }
        if ($body === null) {
            return;
        }
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR
            | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
