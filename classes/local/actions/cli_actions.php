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
use local_sitemanager\local\caller;
use local_sitemanager\local\features;
use local_sitemanager\local\gateway;

/**
 * Moodle command-line scripts: a fixed list of maintenance scripts of admin/cli, run with PHP's command line
 * program set in "Path to PHP CLI" (Site administration > Server > System paths). No shell is used, and every argument
 * is checked. Limited to chosen scripts. Every run needs approval.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class cli_actions extends base {
    /** @var array Script key => [file, description, allowed options]. */
    public const SCRIPTS = [
        'purge_caches' => ['admin/cli/purge_caches.php', 'Purge caches.',
            ['muc', 'theme', 'lang', 'js', 'template', 'filter', 'other']],
        'checks' => ['admin/cli/checks.php', 'Run the status, security or performance checks.', ['filter', 'type', 'verbose']],
        'check_database_schema' => ['admin/cli/check_database_schema.php', 'Compare the database with the expected schema.', []],
        'fix_course_sequence' => ['admin/cli/fix_course_sequence.php',
            'Find (and with --fix repair) broken course section sequences.',
            ['courses', 'fix']],
        'fix_orphaned_calendar_events' => ['admin/cli/fix_orphaned_calendar_events.php',
            'Repair calendar events whose activity is gone.', ['fix']],
        'fix_deleted_users' => ['admin/cli/fix_deleted_users.php', 'Finish the deletion of half-deleted users.', []],
        'scheduled_task' => ['admin/cli/scheduled_task.php', 'List scheduled tasks or run one now (--execute=\\\\class\\\\name).',
            ['list', 'execute', 'force']],
        'adhoc_task' => ['admin/cli/adhoc_task.php', 'Run waiting ad hoc tasks (--execute) or one by id (--id=).',
            ['execute', 'id', 'classname', 'failed', 'force']],
        'build_theme_css' => ['admin/cli/build_theme_css.php', 'Build the CSS of themes (--themes=boost,classic).', ['themes']],
    ];

    /** @var int Seconds a script may run. */
    public const TIMEOUT = 300;

    /**
     * The actions.
     *
     * @return array
     */
    public function definitions(): array {
        return [
            self::act(
                'cli_scripts',
                'cli',
                false,
                'GET',
                'cli',
                'The command-line scripts you may run, with their options.',
                [],
                [],
                fn(array $p, caller $c) => $this->scripts($c),
                ['available' => fn(caller $c) => self::php() !== null]
            ),
            self::act(
                'cli_run',
                'cli',
                true,
                'POST',
                'cli/run',
                'Run a command-line script with options, e.g. {"script": "scheduled_task", "options": {"execute": '
                . '"\\\\core\\\\task\\\\session_cleanup_task"}}. Returns the exit code and the output.',
                ['script' => self::str('Script.', array_keys(self::SCRIPTS)),
                    'options' => self::obj('Options without the dashes: {"name": "value"} or {"name": true}.')],
                ['script'],
                fn(array $p, caller $c) => $this->run($p, $c),
                ['available' => fn(caller $c) => self::php() !== null, 'target' => 'script', 'destructive' => true]
            ),
        ];
    }

    /**
     * The PHP command-line program, if it is set and exists.
     *
     * @return string|null
     */
    public static function php(): ?string {
        global $CFG;
        $php = (string) ($CFG->pathtophp ?? '');
        return ($php !== '' && is_file($php) && is_executable($php)) ? $php : null;
    }

    /**
     * Scripts the caller may run.
     *
     * @param caller $c
     * @return array
     */
    private function scripts(caller $c): array {
        $out = [];
        foreach (self::SCRIPTS as $key => [$file, $desc, $options]) {
            if ($this->gateway->allows_item($c, 'cli', features::READ, $key)) {
                $out[] = ['script' => $key, 'file' => $file, 'description' => $desc, 'options' => $options];
            }
        }
        return $out;
    }

    /**
     * Build the arguments.
     *
     * @param array $options
     * @param string[] $allowed
     * @return string[]
     */
    public static function arguments(array $options, array $allowed): array {
        $args = [];
        foreach ($options as $name => $value) {
            $name = (string) $name;
            if (!in_array($name, $allowed, true)) {
                throw api_exception::make(400, 'unknown_parameter', $name);
            }
            if ($value === true || $value === null || $value === '') {
                $args[] = '--' . $name;
                continue;
            }
            if (!is_scalar($value) || !preg_match('/^[A-Za-z0-9_\\\\,.:\/@=-]{1,200}$/', (string) $value)) {
                throw api_exception::make(400, 'invalid_parameter', (object) ['name' => $name, 'type' => 'simple value']);
            }
            $args[] = '--' . $name . '=' . $value;
        }
        return $args;
    }

    /**
     * Run a script.
     *
     * @param array $p
     * @param caller $c
     * @return array
     */
    private function run(array $p, caller $c): array {
        global $CFG;
        $key = $p['script'];
        $this->gateway->require_item($c, 'cli', features::WRITE, $key);
        [$file, , $allowed] = self::SCRIPTS[$key];
        $options = (array) ($p['options'] ?? []);
        $args = self::arguments($options, $allowed);
        if ($key === 'scheduled_task' && isset($options['execute']) && is_string($options['execute']) && $options['execute'] !== '') {
            // Running a scheduled task now is a change of that task: the Scheduled tasks permission decides, with its limit.
            $this->gateway->require_item($c, 'tasks', features::WRITE, '\\' . ltrim($options['execute'], '\\'));
        }
        $php = self::php();
        if ($php === null) {
            throw api_exception::make(409, 'no_php_cli');
        }
        // From Moodle 5.1 the command-line scripts are beside the public folder, in $CFG->root.
        $root = $CFG->root ?? $CFG->dirroot;
        $command = array_merge([$php, $root . '/' . $file], $args);
        if ($c->dryrun) {
            return self::preview($c, ['script' => $key, 'command' => 'php ' . $file . ' ' . implode(' ', $args)]);
        }
        $pipes = [];
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
        if (!is_resource($process)) {
            throw api_exception::make(500, 'server_error', 'proc_open failed');
        }
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $output = '';
        $start = time();
        $timedout = false;
        while (true) {
            $output .= (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }
            if (time() - $start > self::TIMEOUT) {
                proc_terminate($process);
                $timedout = true;
                break;
            }
            usleep(100000);
        }
        $output .= (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        if (isset($status['exitcode']) && $status['exitcode'] >= 0) {
            $code = $status['exitcode'];
        }
        return ['script' => $key, 'exit_code' => $code, 'timed_out' => $timedout,
            'output' => \core_text::substr(gateway::mask_paths($output), -20000)];
    }
}
