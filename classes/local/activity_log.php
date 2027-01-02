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
 * The activity log: every request, refused ones too. It cannot be changed through the API.
 *
 * @package    local_sitemanager
 * @copyright  2026 Abo Arken
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class activity_log {
    /** @var string Table */
    public const TABLE = 'local_sitemanager_log';

    /**
     * Write one line.
     *
     * @param array $data
     * @return int The log id
     */
    public static function write(array $data): int {
        global $DB;
        $record = (object) [
            'userid' => (int) ($data['userid'] ?? 0),
            'username' => \core_text::substr((string) ($data['username'] ?? ''), 0, 100),
            'ip' => \core_text::substr((string) ($data['ip'] ?? ''), 0, 45),
            'transport' => \core_text::substr((string) ($data['transport'] ?? ''), 0, 10),
            'feature' => \core_text::substr((string) ($data['feature'] ?? ''), 0, 30),
            'action' => \core_text::substr((string) ($data['action'] ?? ''), 0, 100),
            'target' => \core_text::substr((string) ($data['target'] ?? ''), 0, 1000),
            'result' => \core_text::substr((string) ($data['result'] ?? ''), 0, 10),
            'status' => (int) ($data['status'] ?? 0),
            'error' => \core_text::substr((string) ($data['error'] ?? ''), 0, 2000),
            'durationms' => (int) ($data['durationms'] ?? 0),
            'timecreated' => time(),
        ];
        // A change was written as "started" before it began: the same line is completed now.
        if (!empty($data['id'])) {
            $record->id = (int) $data['id'];
            unset($record->timecreated);
            $DB->update_record(self::TABLE, $record);
            return $record->id;
        }
        return (int) $DB->insert_record(self::TABLE, $record);
    }

    /**
     * Lines of the log, newest first.
     *
     * @param array $filters userid, feature, action, result, since, until
     * @param int $limit
     * @param int $offset
     * @return array{total: int, items: array}
     */
    public static function query(array $filters, int $limit = 50, int $offset = 0): array {
        global $DB;
        [$where, $params] = self::where($filters);
        $total = $DB->count_records_select(self::TABLE, $where, $params);
        $rows = $DB->get_records_select(self::TABLE, $where, $params, 'id DESC', '*', $offset, $limit);
        $items = [];
        foreach ($rows as $r) {
            $items[] = self::export($r);
        }
        return ['total' => $total, 'items' => $items];
    }

    /**
     * The SQL condition of the filters.
     *
     * @param array $filters
     * @return array [where, params]
     */
    public static function where(array $filters): array {
        $where = ['1 = 1'];
        $params = [];
        foreach (['userid', 'feature', 'action', 'result', 'transport'] as $k) {
            if (isset($filters[$k]) && $filters[$k] !== '' && $filters[$k] !== null) {
                $where[] = "$k = :$k";
                $params[$k] = $filters[$k];
            }
        }
        if (!empty($filters['since'])) {
            $where[] = 'timecreated >= :since';
            $params['since'] = (int) $filters['since'];
        }
        if (!empty($filters['until'])) {
            $where[] = 'timecreated <= :until';
            $params['until'] = (int) $filters['until'];
        }
        return [implode(' AND ', $where), $params];
    }

    /**
     * One line as the API shows it.
     *
     * @param \stdClass $r
     * @return array
     */
    public static function export(\stdClass $r): array {
        global $DB;
        return [
            'id' => (int) $r->id,
            'time' => gmdate('c', (int) $r->timecreated),
            'userid' => (int) $r->userid,
            'username' => $r->username,
            'ip' => $r->ip,
            'transport' => $r->transport,
            'feature' => $r->feature,
            'action' => $r->action,
            'target' => $r->target,
            'result' => $r->result,
            'status' => (int) $r->status,
            'error' => $r->error,
            'duration_ms' => (int) $r->durationms,
            'backups' => $DB->count_records('local_sitemanager_backup', ['logid' => $r->id]),
        ];
    }

    /**
     * Remove lines older than the retention.
     *
     * @param int $days
     */
    public static function prune(int $days): void {
        global $DB;
        $DB->delete_records_select(self::TABLE, 'timecreated < :t', ['t' => time() - $days * 86400]);
    }
}
