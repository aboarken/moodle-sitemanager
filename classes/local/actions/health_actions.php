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

namespace local_sitemanager\local\actions;

use local_sitemanager\local\caller;

/**
 * Health check: Moodle's status, security and performance checks, and the state of the scheduled tasks.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class health_actions extends base {
    /**
     * The actions.
     *
     * @return array
     */
    public function definitions(): array {
        return [
            self::act(
                'health_checks',
                'health',
                false,
                'GET',
                'health/checks',
                'Run Moodle\'s own checks (Site administration > Reports): status, security or performance. Returns each '
                . 'check with its result (ok, info, notice, warning, error, critical, na, unknown) and summary.',
                ['type' => self::str('Kind of checks (default status).', ['status', 'security', 'performance']),
                    'problems_only' => self::bool('Only checks that are not ok.')],
                [],
                fn(array $p, caller $c) => $this->checks($p['type'] ?? 'status', (bool) ($p['problems_only'] ?? false))
            ),
            self::act(
                'health_tasks',
                'health',
                false,
                'GET',
                'health/tasks',
                'State of cron and the tasks: last cron run, failing scheduled tasks, failing and waiting ad hoc tasks.',
                [],
                [],
                fn(array $p, caller $c) => $this->tasks()
            ),
        ];
    }

    /**
     * Run checks.
     *
     * @param string $type
     * @param bool $problemsonly
     * @return array
     */
    private function checks(string $type, bool $problemsonly): array {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');
        $out = [];
        $counts = [];
        foreach (\core\check\manager::get_checks($type) as $check) {
            try {
                $result = $check->get_result();
                $status = $result->get_status();
                $summary = html_to_text((string) $result->get_summary(), 0, false);
            } catch (\Throwable $e) {
                $status = 'unknown';
                $summary = $e->getMessage();
            }
            $counts[$status] = ($counts[$status] ?? 0) + 1;
            if ($problemsonly && in_array($status, ['ok', 'na', 'info'], true)) {
                continue;
            }
            $out[] = [
                'id' => $check->get_ref(),
                'name' => (string) $check->get_name(),
                'status' => $status,
                'summary' => trim($summary),
            ];
        }
        return ['type' => $type, 'counts' => $counts, 'checks' => $out];
    }

    /**
     * Cron and tasks.
     *
     * @return array
     */
    private function tasks(): array {
        global $DB;
        $last = (int) get_config('tool_task', 'lastcronstart');
        $failing = [];
        foreach ($DB->get_records_select('task_scheduled', 'faildelay > 0', null, 'classname') as $t) {
            $failing[] = ['classname' => $t->classname, 'component' => $t->component, 'fail_delay' => (int) $t->faildelay,
                'last_run' => self::date($t->lastruntime), 'next_run' => self::date($t->nextruntime)];
        }
        $adhocfailing = $DB->get_records_sql('SELECT classname, COUNT(1) AS n, MAX(faildelay) AS faildelay
                                                FROM {task_adhoc} WHERE faildelay > 0 GROUP BY classname');
        $adhocqueued = $DB->get_records_sql('SELECT classname, COUNT(1) AS n FROM {task_adhoc} GROUP BY classname');
        return [
            'cron_last_start' => self::date($last),
            'cron_minutes_since' => $last ? (int) floor((time() - $last) / 60) : null,
            'scheduled_failing' => $failing,
            'adhoc_failing' => array_values(array_map(fn($r) => ['classname' => $r->classname, 'count' => (int) $r->n,
                'max_fail_delay' => (int) $r->faildelay], $adhocfailing)),
            'adhoc_queued' => array_values(array_map(
                fn($r) => ['classname' => $r->classname, 'count' => (int) $r->n],
                $adhocqueued
            )),
        ];
    }
}
