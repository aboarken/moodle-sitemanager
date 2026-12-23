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

/**
 * Site Manager dashboard: master switch, emergency stop, who has access and recent activity.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_sitemanager\local\activity_log;
use local_sitemanager\local\admin_support;
use local_sitemanager\local\endpoint;
use local_sitemanager\local\state;
use local_sitemanager\local\token_auth;
use local_sitemanager\local\ui;

admin_externalpage_setup('local_sitemanager_dashboard');
$url = new moodle_url('/local/sitemanager/index.php');

$action = optional_param('action', '', PARAM_ALPHA);
if ($action !== '' && confirm_sesskey()) {
    switch ($action) {
        case 'on':
            $duration = optional_param('duration', 3600, PARAM_INT);
            if (!in_array($duration, state::DURATIONS, true)) {
                $duration = 3600;
            }
            if (state::stop_file_exists()) {
                redirect($url, get_string('stop_file_present', 'local_sitemanager'), null, \core\output\notification::NOTIFY_ERROR);
            }
            state::turn_on($duration);
            redirect($url, get_string('master_turned_on', 'local_sitemanager'), null, \core\output\notification::NOTIFY_SUCCESS);
            break;
        case 'off':
            state::turn_off();
            redirect($url, get_string('master_turned_off', 'local_sitemanager'), null, \core\output\notification::NOTIFY_SUCCESS);
            break;
        case 'stop':
            state::emergency_stop();
            redirect($url, get_string('stopped_now', 'local_sitemanager'), null, \core\output\notification::NOTIFY_WARNING);
            break;
    }
}
if (state::is_expired()) {
    state::turn_off();
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('pluginname', 'local_sitemanager'));
echo ui::tabs('dashboard');

// Warnings.
if (!is_https()) {
    echo $OUTPUT->notification(get_string('warn_https', 'local_sitemanager'), 'warning');
}
$service = token_auth::service();
if (!$service || !$service->enabled) {
    echo $OUTPUT->notification(get_string('warn_service', 'local_sitemanager'), 'error');
}
$overview = admin_support::access_overview();
if ($overview['everyone']) {
    echo $OUTPUT->notification(get_string('warn_everyone', 'local_sitemanager'), 'error');
}

// Master switch.
echo html_writer::start_div('card mb-3');
echo html_writer::start_div('card-body');
echo $OUTPUT->heading(get_string('master_switch', 'local_sitemanager'), 3, 'card-title');
if (state::is_stopped()) {
    echo html_writer::div(ui::badge(get_string('state_stopped', 'local_sitemanager'), 'danger') . ' '
        . s(state::stop_file_exists() ? get_string('stop_file_explain', 'local_sitemanager', state::STOP_FILE)
            : get_string('stopped_explain', 'local_sitemanager', ui::date(state::stopped_at()))), 'mb-2');
} else if (state::is_on()) {
    $until = state::until();
    echo html_writer::div(
        ui::badge(get_string('state_on', 'local_sitemanager'), 'success') . ' '
        . s($until ? get_string('on_until', 'local_sitemanager', ui::date($until)) : get_string('on_forever', 'local_sitemanager')),
        'mb-2'
    );
} else {
    echo html_writer::div(ui::badge(get_string('state_off', 'local_sitemanager'), 'secondary') . ' '
        . s(get_string('off_explain', 'local_sitemanager')), 'mb-2');
}
echo html_writer::start_tag('form', ['method' => 'post', 'action' => $url->out(false),
    'class' => 'd-flex flex-wrap gap-2 align-items-center']);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
$durations = [];
foreach (state::DURATIONS as $d) {
    $durations[$d] = $d ? format_time($d) : get_string('until_off', 'local_sitemanager');
}
if (!state::is_on()) {
    echo html_writer::select($durations, 'duration', 3600, false, ['class' => 'form-select w-auto']);
    echo html_writer::tag(
        'button',
        get_string('turn_on', 'local_sitemanager'),
        ['type' => 'submit', 'name' => 'action', 'value' => 'on', 'class' => 'btn btn-primary']
    );
} else {
    echo html_writer::tag(
        'button',
        get_string('turn_off', 'local_sitemanager'),
        ['type' => 'submit', 'name' => 'action', 'value' => 'off', 'class' => 'btn btn-secondary']
    );
}
echo html_writer::tag(
    'button',
    get_string('stop_now', 'local_sitemanager'),
    ['type' => 'submit', 'name' => 'action', 'value' => 'stop', 'class' => 'btn btn-danger btn-lg ms-auto']
);
echo html_writer::end_tag('form');
echo html_writer::tag(
    'p',
    s(get_string('stop_file_help', 'local_sitemanager', state::STOP_FILE)),
    ['class' => 'small text-muted mt-2 mb-0']
);
echo html_writer::end_div();
echo html_writer::end_div();

// Addresses.
echo html_writer::start_div('card mb-3');
echo html_writer::start_div('card-body');
echo $OUTPUT->heading(get_string('addresses', 'local_sitemanager'), 3, 'card-title');
echo html_writer::tag('dl', html_writer::tag('dt', get_string('rest_url', 'local_sitemanager'))
    . html_writer::tag('dd', html_writer::tag('code', s(endpoint::rest_url() . '/')))
    . html_writer::tag('dt', get_string('mcp_url', 'local_sitemanager'))
    . html_writer::tag('dd', html_writer::tag('code', s(endpoint::mcp_url()))), ['class' => 'mb-0']);
echo html_writer::end_div();
echo html_writer::end_div();

// Who has access.
echo $OUTPUT->heading(get_string('who_has_access', 'local_sitemanager'), 3);
if (!$overview['users']) {
    echo html_writer::tag('p', get_string('nobody', 'local_sitemanager'));
} else {
    $table = new html_table();
    $table->head = [get_string('user'), get_string('level_off', 'local_sitemanager'), get_string('level_read', 'local_sitemanager'),
        get_string('level_write', 'local_sitemanager'), get_string('level_modify', 'local_sitemanager'),
        get_string('can_connect', 'local_sitemanager'), get_string('last_used', 'local_sitemanager')];
    foreach ($overview['users'] as $row) {
        $u = $row['user'];
        $link = html_writer::link(new moodle_url('/local/sitemanager/permissions.php', ['check' => $u->username]), s(fullname($u))
            . ' (' . s($u->username) . ')');
        $connect = $row['canuse'] && $row['token'] ? ui::badge(get_string('yes'), 'success')
            : ui::badge(
                !$row['canuse'] ? get_string('no_capability', 'local_sitemanager') : get_string('no_token', 'local_sitemanager'),
                'secondary'
            );
        $table->data[] = [$link, $row['counts'][0], $row['counts'][1], $row['counts'][2], $row['counts'][3], $connect,
            ui::date($row['lastused'])];
    }
    echo html_writer::table($table);
}

// Recent activity.
echo $OUTPUT->heading(get_string('recent_activity', 'local_sitemanager'), 3);
$recent = activity_log::query([], 10);
if (!$recent['items']) {
    echo html_writer::tag('p', get_string('no_activity', 'local_sitemanager'));
} else {
    $table = new html_table();
    $table->head = [get_string('time'), get_string('user'), get_string('action'), get_string('log_target', 'local_sitemanager'),
        get_string('log_result', 'local_sitemanager')];
    foreach ($recent['items'] as $r) {
        $table->data[] = [ui::date(strtotime($r['time'])), s($r['username']), s($r['action']), s($r['target']),
            s(get_string('result_' . $r['result'], 'local_sitemanager') . ' ' . $r['status'])];
    }
    echo html_writer::table($table);
    echo html_writer::link(new moodle_url('/local/sitemanager/logs.php'), get_string('page_logs', 'local_sitemanager'));
}

echo $OUTPUT->footer();
