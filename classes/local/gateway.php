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
 * The gateway: every REST request and every MCP tool call goes through run(), so every check runs in one place.
 *
 * Order of checks: emergency stop, master switch and time limit, HTTPS, IP allowlist, the capability to use the API,
 * the roles of the user, rate limit, the action, the permission of the user's roles (Off / Read / Write / Modify, and
 * the items it is limited to), parameters, two-step confirmation. Every request is logged, refused ones too.
 *
 * @package    local_sitemanager
 * @copyright  2026 Abo Arken
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class gateway {
    /** @var int Refusals in a row that send an alert. */
    public const REFUSAL_ALERT = 10;

    /** @var int Deepest nesting of a parameter. */
    public const MAX_DEPTH = 20;

    /** @var permissions Permissions per role */
    public readonly permissions $permissions;

    /** @var catalog All actions */
    public readonly catalog $catalog;

    /**
     * Constructor.
     */
    public function __construct() {
        $this->permissions = new permissions();
        $this->catalog = new catalog($this);
        $this->permissions->set_catalog($this->catalog);
    }

    // Permission helpers.

    /**
     * While an action that deletes runs, every Write check it makes asks for Modify.
     *
     * @param caller $caller
     * @param int $level
     * @return int
     */
    private static function need(caller $caller, int $level): int {
        return ($level === features::WRITE && $caller->level === features::MODIFY) ? features::MODIFY : $level;
    }

    /**
     * The user's roles give this permission at this position (for at least one item).
     *
     * @param caller $caller
     * @param string $feature
     * @param int $level
     * @return bool
     */
    public function allows(caller $caller, string $feature, int $level): bool {
        if ($feature === 'system') {
            return true;
        }
        return $this->permissions->mode($caller->roles, $feature) >= self::need($caller, $level);
    }

    /**
     * The user's roles give this permission at this position for this item (or one of several, e.g. a category
     * and its parents).
     *
     * @param caller $caller
     * @param string $feature
     * @param int $level
     * @param string|string[] $item
     * @return bool
     */
    public function allows_item(caller $caller, string $feature, int $level, string|array $item): bool {
        return $this->permissions->mode_for($caller->roles, $feature, $item) >= self::need($caller, $level);
    }

    /**
     * The items the user may reach at a position (null = all).
     *
     * @param caller $caller
     * @param string $feature
     * @param int $level
     * @return string[]|null
     */
    public function items(caller $caller, string $feature, int $level = features::READ): ?array {
        return $this->permissions->items($caller->roles, $feature, self::need($caller, $level));
    }

    /**
     * Throws when the user's roles do not give the access.
     *
     * @param caller $caller
     * @param string $feature
     * @param int $level
     */
    public function require_feature(caller $caller, string $feature, int $level): void {
        if (!$this->allows($caller, $feature, $level)) {
            $this->refuse_permission($caller, $feature, self::need($caller, $level));
        }
    }

    /**
     * Throws when the user's roles do not give the access to this item.
     *
     * @param caller $caller
     * @param string $feature
     * @param int $level
     * @param string|string[] $item
     * @param string $label How the item is shown in the message
     */
    public function require_item(caller $caller, string $feature, int $level, string|array $item, string $label = ''): void {
        if ($this->allows_item($caller, $feature, $level, $item)) {
            return;
        }
        $this->require_feature($caller, $feature, $level);
        $level = self::need($caller, $level);
        $label = $label !== '' ? $label : (is_array($item) ? (string) end($item) : $item);
        $details = ['permission' => $feature, 'item' => $label];
        $has = $this->permissions->mode_for($caller->roles, $feature, $item);
        if ($level === features::MODIFY && $has === features::WRITE) {
            throw api_exception::make(403, 'item_no_delete', $label, $details);
        }
        if ($level >= features::WRITE && $has === features::READ) {
            throw api_exception::make(403, 'item_read_only', $label, $details);
        }
        throw api_exception::make(403, 'outside_permission', $label, $details);
    }

    /**
     * Throws unless the category (or one of its parents) is allowed.
     *
     * @param caller $caller
     * @param string $feature
     * @param int $level
     * @param int $categoryid
     */
    public function require_category(caller $caller, string $feature, int $level, int $categoryid): void {
        $this->require_item($caller, $feature, $level, self::category_path($categoryid), 'category ' . $categoryid);
    }

    /**
     * Whether the category (or one of its parents) is allowed.
     *
     * @param caller $caller
     * @param string $feature
     * @param int $level
     * @param int $categoryid
     * @return bool
     */
    public function allows_category(caller $caller, string $feature, int $level, int $categoryid): bool {
        return $this->allows_item($caller, $feature, $level, self::category_path($categoryid));
    }

    /**
     * The category and its parents, as item ids.
     *
     * @param int $categoryid
     * @return string[]
     */
    public static function category_path(int $categoryid): array {
        global $DB;
        $path = $DB->get_field('course_categories', 'path', ['id' => $categoryid]);
        if ($path === false) {
            return [(string) $categoryid];
        }
        return array_values(array_filter(explode('/', (string) $path), 'strlen'));
    }

    /**
     * The categories the user may reach, subcategories included (null = all).
     *
     * @param caller $caller
     * @param string $feature
     * @param int $level
     * @return int[]|null
     */
    public function category_ids(caller $caller, string $feature, int $level = features::READ): ?array {
        global $DB;
        $items = $this->items($caller, $feature, $level);
        if ($items === null) {
            return null;
        }
        $ids = [];
        foreach ($items as $id) {
            $ids[] = (int) $id;
            $path = $DB->get_field('course_categories', 'path', ['id' => (int) $id]);
            if ($path) {
                $ids = array_merge($ids, array_map('intval', $DB->get_fieldset_select(
                    'course_categories',
                    'id',
                    $DB->sql_like('path', ':p'),
                    ['p' => $path . '/%']
                )));
            }
        }
        return array_values(array_unique($ids));
    }

    /**
     * Refuse with the right code.
     *
     * @param caller $caller
     * @param string $feature
     * @param int $needed
     * @return never
     */
    private function refuse_permission(caller $caller, string $feature, int $needed): never {
        $has = features::exists($feature) ? $this->permissions->mode($caller->roles, $feature) : features::OFF;
        $details = ['permission' => $feature];
        if ($needed === features::MODIFY && $has === features::WRITE) {
            throw api_exception::make(403, 'feature_no_delete', null, $details);
        }
        if ($has === features::READ) {
            throw api_exception::make(403, 'feature_read_only', null, $details);
        }
        throw api_exception::make(403, 'feature_off', null, $details);
    }

    /**
     * Whether an action is listed for this user (MCP tools/list, describe_site).
     *
     * @param action $def
     * @param caller $caller
     * @return bool
     */
    public function is_listed(action $def, caller $caller): bool {
        $running = $caller->level;
        $caller->level = features::READ;
        try {
            $level = $def->base_level();
            if (!$this->allows($caller, $def->feature, $level)) {
                return false;
            }
            if (
                $def->feature !== 'system'
                    && !$this->permissions->allows_action($caller->roles, $def->feature, $def->name, $level)
            ) {
                return false;
            }
            if ($def->available !== null) {
                try {
                    return (bool) ($def->available)($caller);
                } catch (\Throwable $e) {
                    return false;
                }
            }
            return true;
        } finally {
            $caller->level = $running;
        }
    }

    // Request checks.

    /**
     * Checks that apply to every request, whatever the action. Runs once per HTTP request.
     *
     * @param caller $caller
     */
    public function preflight(caller $caller): void {
        if (state::stop_file_exists() && !state::stopped_at()) {
            state::emergency_stop();
            alerts::send('alert_stop_subject', 'alert_stop_file_body');
        }
        if (state::is_stopped()) {
            throw api_exception::make(403, 'emergency_stop');
        }
        if (state::is_expired()) {
            state::turn_off();
        }
        if (!state::is_on()) {
            throw api_exception::make(403, 'api_off');
        }
        $local = !$caller->forwarded && in_array($caller->ip, ['127.0.0.1', '::1'], true);
        if (!$caller->https && !(settings::allow_http_localhost() && $local)) {
            throw api_exception::make(403, 'https_required');
        }
        $allow = settings::ip_allowlist();
        if ($allow !== '' && !address_in_subnet($caller->ip, str_replace(["\r\n", "\n", "\r"], ',', $allow))) {
            throw api_exception::make(403, 'ip_not_allowed');
        }
        if (!$caller->apiallowed) {
            throw api_exception::make(403, 'api_not_allowed');
        }
        if (!$this->permissions->has_any($caller->roles)) {
            // A role that is switched off is told apart from having been given nothing.
            throw api_exception::make(403, $this->permissions->has_configured($caller->roles) ? 'role_off' : 'role_not_allowed');
        }
        $this->count_request($caller);
    }

    /**
     * Rate limit, per user.
     *
     * @param caller $caller
     */
    public function count_request(caller $caller): void {
        rate_limiter::hit($caller->userid, settings::rate_limit());
    }

    /**
     * Run one action. Never throws: errors become a response.
     *
     * @param string $name
     * @param array $params
     * @param caller $caller
     * @param bool $preflightdone
     * @return response
     */
    public function run(string $name, array $params, caller $caller, bool $preflightdone = false): response {
        $start = microtime(true);
        $def = null;
        $confirmid = 0;
        $caller->reset_call();
        try {
            if (!$preflightdone) {
                $this->preflight($caller);
            }
            $def = $this->catalog->get($name);
            if ($def === null) {
                throw api_exception::make(404, 'unknown_action', $name);
            }
            $caller->action = $def->name;
            $caller->feature = $def->feature;

            // The lowest position first (a refusal comes before any check of the parameters), then this call's.
            $this->check_feature($def, $caller, $def->base_level());
            $params = $this->validate($def, $params);
            $caller->level = $def->level($params);
            if ($caller->level > $def->base_level()) {
                $this->check_feature($def, $caller, $caller->level);
            }
            $caller->target = $this->target($def, $params);

            if ($def->write) {
                $caller->dryrun = (bool) ($params['dry_run'] ?? false);
                $caller->confirm = (isset($params['confirm']) && $params['confirm'] !== '') ? (string) $params['confirm'] : null;
                $approval = $this->permissions->approval($caller->roles, $def->feature);
                if (!$caller->dryrun && !$caller->internal && $def->needs_confirmation($params, $caller, $approval)) {
                    if ($caller->confirm === null) {
                        throw confirmations::create($caller, $def->name, $params, $this->summary($def, $params, $caller));
                    }
                    $confirmid = confirmations::consume(
                        $caller,
                        $def->name,
                        $params,
                        $caller->confirm,
                        $this->summary($def, $params, $caller)
                    );
                }
            }

            // A change is in the log before it starts, as "started, not finished", and its backups are tied to that
            // line from the start: a request that dies half way is not missing from the log. If the log cannot be
            // written, nothing is changed.
            if ($def->write && !$caller->dryrun) {
                try {
                    $caller->logid = $this->log($caller, $def, 'started', 0, '', $start);
                } catch (\Throwable $e) {
                    throw api_exception::make(500, 'log_failed');
                }
            }

            $data = ($def->handler)($params, $caller);
            if ($def->feature !== 'config') {
                $data = secret_mask::mask($data);
            }
            $data = secret_mask::redact($data);

            $logid = $this->log($caller, $def, $caller->dryrun ? 'dry_run' : 'ok', 200, '', $start);
            backups::link_to_log($caller->backupids, $logid);
            confirmations::link_to_log($confirmid, $logid);
            state::reset_refusals();

            if ($data instanceof binary_result) {
                return new response(200, $data, ['X-SiteManager-Log' => (string) $logid]);
            }
            $body = ['ok' => true, 'action' => $def->name, 'data' => $data];
            if ($def->write) {
                $body['dry_run'] = $caller->dryrun;
                if ($caller->backupids) {
                    $body['backup_ids'] = $caller->backupids;
                    $body['undo'] = get_string('undo_hint', 'local_sitemanager', $logid);
                }
            }
            $body['log_id'] = $logid;
            return new response(200, $body);
        } catch (api_exception $e) {
            return $this->fail($e, $caller, $def, $name, $start, $confirmid);
        } catch (\Throwable $e) {
            $message = $e->getMessage();
            if ($e instanceof \moodle_exception && !empty($e->debuginfo) && debugging('', DEBUG_DEVELOPER)) {
                $message .= ' (' . $e->debuginfo . ')';
            }
            $err = api_exception::make(500, 'server_error', \core_text::substr(self::mask_paths($message), 0, 300));
            return $this->fail($err, $caller, $def, $name, $start, $confirmid);
        }
    }

    /**
     * Take the server's folders out of a message.
     *
     * @param string $text
     * @return string
     */
    public static function mask_paths(string $text): string {
        global $CFG;
        $text = str_replace([$CFG->dataroot, $CFG->dirroot], ['[dataroot]', '[dirroot]'], $text);
        return empty($CFG->root) ? $text : str_replace($CFG->root, '[root]', $text);
    }

    /**
     * Build the answer of a refused or failed call, and log it.
     *
     * @param api_exception $e
     * @param caller $caller
     * @param action|null $def
     * @param string $name
     * @param float $start
     * @param int $confirmid
     * @return response
     */
    private function fail(
        api_exception $e,
        caller $caller,
        ?action $def,
        string $name,
        float $start,
        int $confirmid = 0
    ): response {
        $result = match (true) {
            in_array($e->errorcode, ['confirmation_required', 'approval_required'], true) => 'confirm',
            in_array($e->status, [401, 403, 423, 429], true) => 'refused',
            default => 'error',
        };
        $message = secret_mask::redact_text(self::mask_paths($e->getMessage()));
        $logid = $this->log($caller, $def, $result, $e->status, $message, $start, $name);
        backups::link_to_log($caller->backupids, $logid);
        confirmations::link_to_log($confirmid, $logid);

        if ($result === 'refused' && state::increment_refusals() === self::REFUSAL_ALERT) {
            alerts::send(
                'alert_refused_subject',
                'alert_refused_body',
                ['count' => self::REFUSAL_ALERT, 'user' => $caller->username, 'ip' => $caller->ip]
            );
        }
        $error = ['status' => $e->status, 'code' => $e->errorcode, 'message' => $message];
        if ($e->details) {
            $error['details'] = secret_mask::redact($e->details);
        }
        $body = ['ok' => false, 'action' => $def?->name ?? $name, 'error' => $error, 'log_id' => $logid];
        if ($result === 'confirm') {
            $body = ['ok' => false, 'action' => $def?->name ?? $name] + secret_mask::redact($e->details)
                + ['message' => $message, 'error' => $error, 'log_id' => $logid];
        }
        $headers = [];
        if ($e->status === 429 && isset($e->details['retry_after'])) {
            $headers['Retry-After'] = (string) $e->details['retry_after'];
        }
        return new response($e->status, $body, $headers);
    }

    /**
     * Check the permission of an action at a position.
     *
     * @param action $def
     * @param caller $caller
     * @param int $level
     */
    private function check_feature(action $def, caller $caller, int $level): void {
        if ($def->feature === 'system') {
            return;
        }
        if (!$this->allows($caller, $def->feature, $level)) {
            $this->refuse_permission($caller, $def->feature, $level);
        }
        // A permission limited to the actions that are ticked.
        if (!$this->permissions->allows_action($caller->roles, $def->feature, $def->name, $level)) {
            throw api_exception::make(403, 'action_not_allowed', $def->name, ['permission' => $def->feature]);
        }
        if ($def->available !== null && !($def->available)($caller)) {
            throw api_exception::make(404, 'unavailable');
        }
    }

    /**
     * Check the parameters against the action's schema (types, required, enums). Unknown parameters are refused.
     *
     * @param action $def
     * @param array $params
     * @return array
     */
    public function validate(action $def, array $params): array {
        $schema = $def->input_schema();
        $props = (array) $schema['properties'];
        $out = [];
        foreach ($params as $key => $value) {
            $key = (string) $key;
            if (!isset($props[$key])) {
                throw api_exception::make(400, 'unknown_parameter', $key);
            }
            self::check_value($key, $value);
            $out[$key] = self::coerce($key, $value, (array) $props[$key]);
        }
        foreach ($schema['required'] ?? [] as $req) {
            if (!array_key_exists($req, $out) || $out[$req] === null || $out[$req] === '') {
                throw api_exception::make(400, 'missing_parameter', $req);
            }
        }
        return $out;
    }

    /**
     * Refuse values that cannot be written down the same way twice: text that is not UTF-8, numbers that are not
     * finite, and nesting without end. A confirmation is bound to the exact parameters, so they must be exact.
     *
     * @param string $key Name of the parameter, for the message
     * @param mixed $value
     * @param int $depth
     */
    private static function check_value(string $key, mixed $value, int $depth = 0): void {
        $bad = null;
        if ($depth > self::MAX_DEPTH) {
            $bad = 'at most ' . self::MAX_DEPTH . ' levels';
        } else if (is_string($value) && (!mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0"))) {
            $bad = 'valid UTF-8 text';
        } else if (is_float($value) && !is_finite($value)) {
            $bad = 'finite number';
        }
        if ($bad !== null) {
            throw api_exception::make(400, 'invalid_parameter', (object) ['name' => $key, 'type' => $bad]);
        }
        if (is_array($value)) {
            foreach ($value as $k => $v) {
                self::check_value($key, (string) $k, $depth + 1);
                self::check_value($key, $v, $depth + 1);
            }
        }
    }

    /**
     * Turn a value into the type of its schema (REST query strings are text).
     *
     * @param string $key
     * @param mixed $value
     * @param array $prop
     * @return mixed
     */
    public static function coerce(string $key, mixed $value, array $prop): mixed {
        $types = $prop['type'] ?? null;
        $types = is_array($types) ? $types : [$types];
        if ($value === null && in_array('null', $types, true)) {
            return null;
        }
        if (is_string($value) && in_array('string', $types, true) && count(array_diff($types, ['null'])) > 1) {
            // Several types are allowed and text is one of them: text stays as it was written ("007", "1.10", "no").
            $value = (string) $value;
        } else if (
            in_array('integer', $types, true) && (is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $value)))
        ) {
            $value = (int) $value;
        } else if (in_array('number', $types, true) && is_numeric($value)) {
            $value = $value + 0;
        } else if (
            in_array('boolean', $types, true)
                && (is_bool($value) || in_array($value, ['0', '1', 'true', 'false', 0, 1, 'yes', 'no'], true))
        ) {
            $value = is_bool($value) ? $value : in_array($value, ['1', 'true', 1, 'yes'], true);
        } else if (in_array('string', $types, true) && (is_string($value) || is_int($value) || is_float($value))) {
            $value = (string) $value;
        } else if (in_array('array', $types, true) && is_array($value) && array_is_list($value)) {
            $value = array_values($value);
        } else if (in_array('array', $types, true) && is_string($value)) {
            $value = $value === '' ? [] : array_map('trim', explode(',', $value));
        } else if (in_array('object', $types, true) && is_array($value)) {
            // An object arrives as an array: nothing to change.
            $value = (array) $value;
        } else if (in_array('object', $types, true) && is_string($value) && is_array($decoded = json_decode($value, true))) {
            $value = $decoded;
        } else if ($types !== [null]) {
            throw api_exception::make(
                400,
                'invalid_parameter',
                (object) ['name' => $key, 'type' => implode('|', array_filter($types))]
            );
        }
        if (isset($prop['enum']) && !in_array($value, $prop['enum'], true)) {
            throw api_exception::make(400, 'invalid_enum', (object) ['name' => $key, 'values' => implode(', ', $prop['enum'])]);
        }
        return $value;
    }

    /**
     * What a call targets, for the log.
     *
     * @param action $def
     * @param array $params
     * @return string
     */
    private function target(action $def, array $params): string {
        $keys = $def->target !== null ? [$def->target] : ['id', 'courseid', 'userid', 'name', 'path', 'table', 'component',
            'classname', 'script', 'shortname', 'username'];
        foreach ($keys as $k) {
            if (isset($params[$k]) && is_scalar($params[$k]) && (string) $params[$k] !== '') {
                return $k . '=' . \core_text::substr((string) $params[$k], 0, 900);
            }
        }
        return '';
    }

    /**
     * The text shown for confirmation: by default the result of a dry run.
     *
     * @param action $def
     * @param array $params
     * @param caller $caller
     * @return string
     */
    private function summary(action $def, array $params, caller $caller): string {
        $caller->dryrun = true;
        try {
            $preview = ($def->handler)($params, $caller);
            if ($def->feature !== 'config') {
                $preview = secret_mask::mask($preview);
            }
            $preview = secret_mask::redact($preview);
        } finally {
            $caller->dryrun = false;
            $caller->backupids = [];
        }
        $risk = features::exists($def->feature) ? features::risk($def->feature) : 'low';
        $text = get_string('confirm_summary', 'local_sitemanager', (object) ['action' => $def->name,
            'risk' => get_string('risk_' . $risk, 'local_sitemanager')]);
        if ($preview instanceof binary_result) {
            $preview = ['file' => $preview->filename, 'bytes' => strlen($preview->content)];
        }
        return $text . "\n" . json_encode($preview, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    /**
     * Write the log line of a call.
     *
     * @param caller $caller
     * @param action|null $def
     * @param string $result
     * @param int $status
     * @param string $error
     * @param float $start
     * @param string $name
     * @return int
     */
    private function log(
        caller $caller,
        ?action $def,
        string $result,
        int $status,
        string $error,
        float $start,
        string $name = ''
    ): int {
        $id = $caller->logid;
        if ($id > 0 && $result !== 'started') {
            // The line of this call exists already ("started"): complete it, once.
            $caller->logid = 0;
        }
        return activity_log::write([
            'id' => $result === 'started' ? 0 : $id,
            'userid' => $caller->userid,
            'username' => $caller->username,
            'ip' => $caller->ip,
            'transport' => $caller->transport,
            'feature' => $caller->logfeature !== '' ? $caller->logfeature : ($def?->feature ?? ''),
            'action' => $def?->name ?? $name,
            'target' => $caller->target,
            'result' => $result,
            'status' => $status,
            'error' => $error,
            'durationms' => (int) round((microtime(true) - $start) * 1000),
        ]);
    }

    /**
     * Log a request refused before it reached an action (e.g. the preflight of the MCP endpoint failed).
     *
     * @param api_exception $e
     * @param caller $caller
     * @param string $name
     * @return response
     */
    public function refuse(api_exception $e, caller $caller, string $name): response {
        return $this->fail($e, $caller, null, $name, microtime(true));
    }
}
