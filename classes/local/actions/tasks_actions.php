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

use local_sitemanager\local\api_exception;
use local_sitemanager\local\backups;
use local_sitemanager\local\caller;
use local_sitemanager\local\features;

/**
 * Scheduled tasks: list, change the schedule, enable, disable, run at the next cron. Limited to chosen tasks.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class tasks_actions extends base {
    /** @var string[] Tasks that cannot be changed (Site Manager's own). */
    private const PROTECTED = ['\\local_sitemanager\\task\\cleanup'];

    /**
     * The actions.
     *
     * @return array
     */
    public function definitions(): array {
        $class = ['classname' => self::str('Task class, e.g. \\core\\task\\send_new_user_passwords_task.')];
        return [
            self::act(
                'tasks_list',
                'tasks',
                false,
                'GET',
                'tasks',
                'Scheduled tasks you may reach, with their schedule and state.',
                ['component' => self::str('Only tasks of this component.'), 'failing' => self::bool('Only failing tasks.')],
                [],
                fn(array $p, caller $c) => $this->list($p, $c)
            ),
            self::act(
                'tasks_get',
                'tasks',
                false,
                'GET',
                'tasks/:classname',
                'One scheduled task.',
                $class,
                ['classname'],
                fn(array $p, caller $c) => self::export($this->task($p['classname'], $c, features::READ))
            ),
            self::act(
                'tasks_update',
                'tasks',
                true,
                'PATCH',
                'tasks/:classname',
                'Change the schedule of a task or enable/disable it. Fields: minute, hour, day, month, dayofweek (cron '
                . 'syntax), disabled (true/false), reset (true = back to the default schedule).',
                $class + ['data' => self::obj('minute, hour, day, month, dayofweek, disabled, reset.')],
                ['classname', 'data'],
                fn(array $p, caller $c) => $this->update($p['classname'], $p['data'], $c),
                ['undoable' => true]
            ),
            self::act(
                'tasks_run_next',
                'tasks',
                true,
                'POST',
                'tasks/:classname/run',
                'Run a task at the next cron run (it is not run inside this request).',
                $class,
                ['classname'],
                fn(array $p, caller $c) => $this->run_next($p['classname'], $c),
                ['undoable' => true]
            ),
        ];
    }

    /**
     * Normalise a class name.
     *
     * @param string $classname
     * @return string
     */
    private static function normalise(string $classname): string {
        return '\\' . ltrim(trim($classname), '\\');
    }

    /**
     * A task the caller may reach.
     *
     * @param string $classname
     * @param caller $c
     * @param int $level
     * @return \core\task\scheduled_task
     */
    private function task(string $classname, caller $c, int $level): \core\task\scheduled_task {
        $classname = self::normalise($classname);
        $task = \core\task\manager::get_scheduled_task($classname);
        if (!$task) {
            throw api_exception::make(404, 'not_found', 'task ' . $classname);
        }
        $this->gateway->require_item($c, 'tasks', $level, $classname);
        // Some databases find the task whatever the case of the name: the class that was found decides.
        $found = '\\' . ltrim(strtolower(get_class($task)), '\\');
        if ($level >= features::WRITE && (in_array($found, self::PROTECTED, true) || in_array($classname, self::PROTECTED, true))) {
            throw api_exception::make(403, 'protected_task');
        }
        return $task;
    }

    /**
     * A task as the API shows it.
     *
     * @param \core\task\scheduled_task $t
     * @return array
     */
    private static function export(\core\task\scheduled_task $t): array {
        return [
            'classname' => self::normalise(get_class($t)),
            'name' => $t->get_name(),
            'component' => $t->get_component(),
            'minute' => $t->get_minute(),
            'hour' => $t->get_hour(),
            'day' => $t->get_day(),
            'month' => $t->get_month(),
            'dayofweek' => $t->get_day_of_week(),
            'disabled' => (bool) $t->get_disabled(),
            'customised' => (bool) $t->is_customised(),
            'last_run' => self::date($t->get_last_run_time()),
            'next_run' => self::date($t->get_next_run_time()),
            'fail_delay' => (int) $t->get_fail_delay(),
        ];
    }

    /**
     * List tasks.
     *
     * @param array $p
     * @param caller $c
     * @return array
     */
    private function list(array $p, caller $c): array {
        $out = [];
        foreach (\core\task\manager::get_all_scheduled_tasks() as $t) {
            $class = self::normalise(get_class($t));
            if (!$this->gateway->allows_item($c, 'tasks', features::READ, $class)) {
                continue;
            }
            if (!empty($p['component']) && $t->get_component() !== $p['component']) {
                continue;
            }
            if (!empty($p['failing']) && !$t->get_fail_delay()) {
                continue;
            }
            $out[] = self::export($t);
        }
        return $out;
    }

    /**
     * Change a task.
     *
     * @param string $classname
     * @param array $data
     * @param caller $c
     * @return array
     */
    private function update(string $classname, array $data, caller $c): array {
        global $DB;
        $task = $this->task($classname, $c, features::WRITE);
        $data = self::only($data, ['minute', 'hour', 'day', 'month', 'dayofweek', 'disabled', 'reset']);
        if (!empty($data['reset'])) {
            $task = \core\task\manager::get_default_scheduled_task(self::normalise($classname));
            $task->set_customised(false);
        } else {
            foreach (
                ['minute' => 'set_minute', 'hour' => 'set_hour', 'day' => 'set_day', 'month' => 'set_month',
                    'dayofweek' => 'set_day_of_week'] as $field => $setter
            ) {
                if (isset($data[$field])) {
                    $task->$setter(trim((string) $data[$field]));
                    if (!$task->is_valid($field)) {
                        throw api_exception::make(400, 'invalid_parameter', (object) ['name' => $field, 'type' => 'cron field']);
                    }
                }
            }
            $task->set_customised(true);
        }
        if (isset($data['disabled'])) {
            $task->set_disabled((bool) $data['disabled']);
        }
        if ($c->dryrun) {
            return self::preview($c, ['before' => self::export($this->task($classname, $c, features::READ)),
                'after' => self::export($task)]);
        }
        $id = (int) $DB->get_field('task_scheduled', 'id', ['classname' => self::normalise($classname)]);
        if ($id) {
            backups::record($c, 'task_scheduled', $id);
        }
        \core\task\manager::configure_scheduled_task($task);
        return self::export(\core\task\manager::get_scheduled_task(self::normalise($classname)));
    }

    /**
     * Run at the next cron.
     *
     * @param string $classname
     * @param caller $c
     * @return array
     */
    private function run_next(string $classname, caller $c): array {
        global $DB;
        $task = $this->task($classname, $c, features::WRITE);
        if ($c->dryrun) {
            return self::preview($c, ['classname' => self::normalise($classname), 'next_run' => 'next cron run']);
        }
        $id = (int) $DB->get_field('task_scheduled', 'id', ['classname' => self::normalise($classname)]);
        if ($id) {
            backups::record($c, 'task_scheduled', $id);
        }
        $DB->set_field('task_scheduled', 'nextruntime', time() - 1, ['classname' => self::normalise($classname)]);
        return self::export(\core\task\manager::get_scheduled_task(self::normalise($classname))) + ['queued' => true];
    }
}
