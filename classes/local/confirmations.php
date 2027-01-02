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
 * Two-step confirmation of risky changes.
 *
 * With "Approval in the Moodle administration" (default) the first request answers 202 and waits for an
 * administrator on the Approvals screen; the code it returns works only after approval. With "Confirmation code"
 * the first request answers 409 with a code that the assistant repeats within 5 minutes.
 * A code is bound to the user, the action and the exact parameters, and works once.
 *
 * @package    local_sitemanager
 * @copyright  2026 Abo Arken
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class confirmations {
    /** @var string Table */
    public const TABLE = 'local_sitemanager_confirm';

    /**
     * Hash of the parameters a code is bound to.
     *
     * @param array $params
     * @return string
     */
    public static function params_hash(array $params): string {
        unset($params['confirm'], $params['dry_run']);
        $params = self::sort($params);
        try {
            $json = json_encode($params, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            // Parameters that cannot be written down cannot be confirmed: every such set would look the same.
            throw api_exception::make(400, 'invalid_parameter', (object) ['name' => 'parameters', 'type' => 'valid JSON values']);
        }
        return hash('sha256', $json);
    }

    /**
     * Sort keys recursively so the hash does not depend on their order.
     *
     * @param mixed $v
     * @return mixed
     */
    private static function sort(mixed $v): mixed {
        if (!is_array($v)) {
            return $v;
        }
        if (!array_is_list($v)) {
            ksort($v);
        }
        return array_map([self::class, 'sort'], $v);
    }

    /**
     * A new random code, e.g. 7F3A-19C2-B0D4.
     *
     * @return string
     */
    public static function new_code(): string {
        $hex = strtoupper(bin2hex(random_bytes(6)));
        return implode('-', str_split($hex, 4));
    }

    /**
     * Record a request that needs confirmation and return the exception the client gets.
     *
     * @param caller $caller
     * @param string $action
     * @param array $params
     * @param string $summary
     * @return api_exception
     */
    public static function create(caller $caller, string $action, array $params, string $summary): api_exception {
        global $DB;
        $mode = settings::confirmation_mode();
        $code = self::new_code();
        $expires = time() + settings::confirmation_ttl();
        unset($params['confirm'], $params['dry_run']);
        $hash = self::params_hash($params);
        // The same request asked again while it waits for approval takes the place of the first: one line on the
        // Approvals screen and one alert, however often it is repeated.
        $waiting = $mode === settings::MODE_CODE ? null : $DB->get_record_select(
            self::TABLE,
            "userid = :userid AND action = :action AND paramshash = :hash AND status = 'pending' AND timeexpires > :now",
            ['userid' => $caller->userid, 'action' => $action, 'hash' => $hash, 'now' => time()],
            '*',
            IGNORE_MULTIPLE
        );
        if ($waiting) {
            $DB->update_record(self::TABLE, (object) ['id' => $waiting->id, 'codehash' => hash('sha256', $code),
                'summary' => \core_text::substr($summary, 0, 60000), 'timeexpires' => $expires]);
            return new api_exception(202, 'approval_required', get_string('err_approval_required', 'local_sitemanager'), [
                'confirmation_required' => true,
                'confirm_code' => $code,
                'expires_at' => gmdate('c', $expires),
                'summary' => $summary,
                'request_id' => (int) $waiting->id,
                'approval_required' => true,
                'approve_at' => (new \moodle_url('/local/sitemanager/approvals.php'))->out(false),
            ]);
        }
        $id = $DB->insert_record(self::TABLE, (object) [
            'userid' => $caller->userid,
            'action' => $action,
            'feature' => $caller->feature,
            'paramshash' => $hash,
            'params' => json_encode(secret_mask::mask($params), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'summary' => \core_text::substr($summary, 0, 60000),
            'codehash' => hash('sha256', $code),
            'mode' => $mode,
            'status' => $mode === settings::MODE_CODE ? 'approved' : 'pending',
            'timecreated' => time(),
            'timeexpires' => $expires,
            'decidedby' => 0,
            'timedecided' => 0,
            'logid' => 0,
        ]);
        $details = [
            'confirmation_required' => true,
            'confirm_code' => $code,
            'expires_at' => gmdate('c', $expires),
            'summary' => $summary,
            'request_id' => (int) $id,
        ];
        if ($mode === settings::MODE_CODE) {
            return new api_exception(
                409,
                'confirmation_required',
                get_string('err_confirmation_required', 'local_sitemanager'),
                $details
            );
        }
        $details['approval_required'] = true;
        $details['approve_at'] = (new \moodle_url('/local/sitemanager/approvals.php'))->out(false);
        alerts::send('alert_approval_subject', 'alert_approval_body', ['user' => $caller->username, 'action' => $action]);
        return new api_exception(202, 'approval_required', get_string('err_approval_required', 'local_sitemanager'), $details);
    }

    /**
     * Use a code. Returns the id of the confirmation, or throws.
     *
     * @param caller $caller
     * @param string $action
     * @param array $params
     * @param string $code
     * @param string|null $summary What a dry run of the request shows now
     * @return int
     */
    public static function consume(caller $caller, string $action, array $params, string $code, ?string $summary = null): int {
        global $DB;
        $code = strtoupper(trim($code));
        $row = $DB->get_record(self::TABLE, ['userid' => $caller->userid, 'codehash' => hash('sha256', $code)]);
        if (!$row || $row->action !== $action || !hash_equals($row->paramshash, self::params_hash($params))) {
            throw api_exception::make(403, 'confirm_invalid');
        }
        if ((int) $row->timeexpires < time() && in_array($row->status, ['pending', 'approved'], true)) {
            $DB->set_field(self::TABLE, 'status', 'expired', ['id' => $row->id]);
            $row->status = 'expired';
        }
        switch ($row->status) {
            case 'approved':
                break;
            case 'pending':
                throw api_exception::make(409, 'approval_pending', null, ['request_id' => (int) $row->id]);
            case 'rejected':
                throw api_exception::make(403, 'approval_rejected', null, ['request_id' => (int) $row->id]);
            case 'revoked':
                throw api_exception::make(403, 'approval_revoked', null, ['request_id' => (int) $row->id]);
            case 'expired':
                throw api_exception::make(403, 'confirm_expired');
            default:
                throw api_exception::make(403, 'confirm_used');
        }
        // What was confirmed is what a dry run showed then. When the same request would do something else by now (more
        // records, a category that has courses in it since), the code is void and the request must be confirmed again.
        if ($summary !== null && \core_text::substr($summary, 0, 60000) !== (string) $row->summary) {
            $DB->set_field(self::TABLE, 'status', 'expired', ['id' => $row->id]);
            throw api_exception::make(409, 'confirm_changed');
        }
        // Only one request may use the code, even when two arrive at once.
        $lock = \core\lock\lock_config::get_lock_factory('local_sitemanager')->get_lock('confirm' . $row->id, 10);
        if (!$lock) {
            throw api_exception::make(403, 'confirm_used');
        }
        try {
            if ($DB->get_field(self::TABLE, 'status', ['id' => $row->id]) !== 'approved') {
                throw api_exception::make(403, 'confirm_used');
            }
            $DB->set_field(self::TABLE, 'status', 'used', ['id' => $row->id]);
        } finally {
            $lock->release();
        }
        return (int) $row->id;
    }

    /**
     * Attach the log line of the request that used a code.
     *
     * @param int $id
     * @param int $logid
     */
    public static function link_to_log(int $id, int $logid): void {
        global $DB;
        if ($id > 0) {
            $DB->set_field(self::TABLE, 'logid', $logid, ['id' => $id]);
        }
    }

    /**
     * An administrator approves or rejects a pending request.
     *
     * @param int $id
     * @param bool $approve
     * @param int $adminid
     * @return bool Whether it was pending
     */
    public static function decide(int $id, bool $approve, int $adminid): bool {
        global $DB;
        $row = $DB->get_record(self::TABLE, ['id' => $id]);
        if (!$row || $row->status !== 'pending') {
            return false;
        }
        if ((int) $row->timeexpires < time()) {
            $DB->set_field(self::TABLE, 'status', 'expired', ['id' => $id]);
            return false;
        }
        $DB->update_record(self::TABLE, (object) [
            'id' => $id,
            'status' => $approve ? 'approved' : 'rejected',
            'decidedby' => $adminid,
            'timedecided' => time(),
            // After approval the assistant has the usual time again to repeat the request.
            'timeexpires' => $approve ? time() + settings::confirmation_ttl() : (int) $row->timeexpires,
        ]);
        return true;
    }

    /**
     * An administrator takes back an approval the assistant has not used yet: its code is refused from now on.
     * A request that was already applied cannot be revoked (undo it in the activity log).
     *
     * @param int $id
     * @param int $adminid
     * @return bool Whether it was approved and not used
     */
    public static function revoke(int $id, int $adminid): bool {
        global $DB;
        // One statement, so a request that is being used at this moment is either used or revoked, never both.
        $DB->execute(
            "UPDATE {" . self::TABLE . "} SET status = 'revoked', decidedby = :admin, timedecided = :now
              WHERE id = :id AND status = 'approved' AND mode = :mode",
            ['admin' => $adminid, 'now' => time(), 'id' => $id, 'mode' => settings::MODE_ADMIN]
        );
        return $DB->get_field(self::TABLE, 'status', ['id' => $id]) === 'revoked'
            && (int) $DB->get_field(self::TABLE, 'decidedby', ['id' => $id]) === $adminid;
    }

    /**
     * Mark expired requests and remove old ones.
     *
     * @param int $days
     */
    public static function prune(int $days): void {
        global $DB;
        $DB->execute("UPDATE {" . self::TABLE . "} SET status = 'expired'
                       WHERE status IN ('pending', 'approved') AND timeexpires < :now", ['now' => time()]);
        $DB->delete_records_select(self::TABLE, 'timecreated < :t', ['t' => time() - $days * 86400]);
    }
}
