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

/**
 * Who is calling and what the current call is: one object per HTTP request, reset before each action.
 *
 * @package    local_sitemanager
 * @copyright  2026 Abo Arken
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class caller {
    /** @var int Moodle user id */
    public int $userid = 0;
    /** @var string Username */
    public string $username = '';
    /** @var int[] Role ids that count (0 = site administrators) */
    public array $roles = [];
    /** @var string Client IP address */
    public string $ip = '';
    /** @var bool The request came over HTTPS */
    public bool $https = false;
    /** @var bool The request came through a proxy (X-Forwarded-For) */
    public bool $forwarded = false;
    /** @var string rest, mcp or admin */
    public string $transport = 'rest';
    /** @var bool The user holds local/sitemanager:use */
    public bool $apiallowed = false;
    /** @var bool Called by Site Manager itself (Undo from the admin): no confirmation */
    public bool $internal = false;

    /** @var string Name of the running action */
    public string $action = '';
    /** @var string Permission of the running action */
    public string $feature = '';
    /** @var int Position the running call needs */
    public int $level = features::READ;
    /** @var bool Dry run: change nothing */
    public bool $dryrun = false;
    /** @var string|null Confirmation code sent with the call */
    public ?string $confirm = null;
    /** @var string What the call targets, for the log */
    public string $target = '';
    /** @var int[] Backups made by the running call */
    public array $backupids = [];
    /** @var int Log line of the running change, written before it started (0 = none) */
    public int $logid = 0;
    /** @var string Permission the call is logged under, when it differs from the action's own (Undo) */
    public string $logfeature = '';

    /**
     * Reset everything that belongs to one call.
     */
    public function reset_call(): void {
        $this->action = '';
        $this->feature = '';
        $this->level = features::READ;
        $this->dryrun = false;
        $this->confirm = null;
        $this->target = '';
        $this->backupids = [];
        $this->logfeature = '';
        $this->logid = 0;
    }

    /**
     * An IPv4 address that arrives in its IPv6 spelling (::ffff:203.0.113.5) is the IPv4 address, so the allowlist
     * and the log see one address however the server is reached.
     *
     * @param string $ip
     * @return string
     */
    public static function plain_ip(string $ip): string {
        if (preg_match('/^::ffff:(\d{1,3}(?:\.\d{1,3}){3})$/i', $ip, $m)) {
            return $m[1];
        }
        return $ip;
    }

    /**
     * Whether this request came over HTTPS: the site address must be https, and the request too (or, with
     * "SSL proxy" on, the proxy in front of the site).
     *
     * @return bool
     */
    public static function request_is_https(): bool {
        global $CFG;
        if (!is_https()) {
            return false;
        }
        if (!empty($CFG->sslproxy)) {
            return true;
        }
        return (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
            || (($_SERVER['SERVER_PORT'] ?? '') === '443');
    }

    /**
     * A caller for a user, as the REST and MCP endpoints build it.
     *
     * @param \stdClass $user
     * @param string $transport
     * @return self
     */
    public static function for_user(\stdClass $user, string $transport): self {
        $c = new self();
        $c->userid = (int) $user->id;
        $c->username = (string) $user->username;
        $c->roles = permissions::user_roles((int) $user->id);
        $c->ip = self::plain_ip(getremoteaddr('0.0.0.0'));
        $c->https = self::request_is_https();
        $c->forwarded = !empty($_SERVER['HTTP_X_FORWARDED_FOR']);
        $c->transport = $transport;
        $c->apiallowed = has_capability('local/sitemanager:use', \context_system::instance(), $user);
        return $c;
    }
}
