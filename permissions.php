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
 * Site Manager permissions per role: Off, Read, Write or Modify for each permission, what it is limited to and which
 * changes need approval.
 *
 * @package    local_sitemanager
 * @copyright  2026 Abo Arken
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_sitemanager\local\admin_support;
use local_sitemanager\local\features;
use local_sitemanager\local\item_lists;
use local_sitemanager\local\permissions;
use local_sitemanager\local\token_auth;
use local_sitemanager\local\ui;

admin_externalpage_setup('local_sitemanager_permissions');
$roleid = optional_param('roleid', permissions::ADMINS, PARAM_INT);
$check = optional_param('check', '', PARAM_USERNAME);
$url = new moodle_url('/local/sitemanager/permissions.php', ['roleid' => $roleid]);
$PAGE->set_url($url);

$roles = admin_support::role_options();
if (!isset($roles[$roleid])) {
    throw new moodle_exception('invalidroleid');
}
$perms = new permissions();

$durations = [];
foreach (permissions::DURATIONS as $d) {
    $durations[$d] = $d ? format_time($d) : get_string('until_off', 'local_sitemanager');
}
$default = (int) get_config('core', 'defaultuserroleid');
$everyone = array_filter([$default, (int) get_config('core', 'guestroleid'), (int) get_config('core', 'defaultfrontpageroleid'),
    (int) get_config('core', 'notloggedinroleid')]);

// The switch of the role: on for a time, off, or a new time limit while it is on.
$switch = optional_param('roleswitch', '', PARAM_ALPHA);
if ($switch !== '' && confirm_sesskey()) {
    $duration = optional_param('duration', 3600, PARAM_INT);
    if (!in_array($duration, permissions::DURATIONS, true)) {
        $duration = 3600;
    }
    if ($switch === 'off') {
        $perms->turn_role_off($roleid);
        redirect($url, get_string('role_turned_off', 'local_sitemanager'), null, \core\output\notification::NOTIFY_SUCCESS);
    }
    // A role that holds a permission only a site administrator may give is theirs to turn on, too.
    if ($perms->holds_protected($roleid) && !is_siteadmin()) {
        throw new moodle_exception('err_admins_only', 'local_sitemanager');
    }
    $was = $perms->role_is_on($roleid);
    $perms->turn_role_on($roleid, $duration);
    if (!$was) {
        \local_sitemanager\local\alerts::send('alert_role_on_subject', 'alert_role_on_body', ['role' => $roles[$roleid],
            'user' => fullname($USER)]);
    }
    redirect(
        $url,
        get_string($was ? 'role_limit_changed' : 'role_turned_on', 'local_sitemanager'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// One click on an unused permission: turn it off, or lower it to Read. It only ever lowers.
$lower = optional_param('lower', '', PARAM_ALPHA);
if ($lower !== '' && features::exists($lower) && confirm_sesskey()) {
    $row = $perms->row($roleid, $lower);
    $to = optional_param('to', 'off', PARAM_ALPHA) === 'read' ? features::READ : features::OFF;
    if ($row && (int) $row->level > $to) {
        $perms->save($roleid, $lower, $to, $row->itemlist, $row->approval);
    }
    redirect($url, get_string('changessaved'), null, \core\output\notification::NOTIFY_SUCCESS);
}

if (optional_param('save', false, PARAM_BOOL) && confirm_sesskey()) {
    $changes = [];
    $needpassword = false;
    foreach (features::keys() as $f) {
        $row = $perms->row($roleid, $f);
        $time = optional_param('time_' . $f, 'keep', PARAM_ALPHANUM);
        // A permission whose time is over stays off until its time limit is chosen again: saving the page for
        // something else must not turn it on.
        if ($row && $row->expired && $time === 'keep') {
            continue;
        }
        $level = min(features::max($f), max(0, optional_param('level_' . $f, 0, PARAM_INT)));
        $limit = optional_param('limit_' . $f, 'all', PARAM_ALPHA);
        $items = $limit === 'chosen' ? optional_param_array('items_' . $f, [], PARAM_RAW_TRIMMED) : null;
        if ($items !== null) {
            $valid = array_map('strval', array_keys(item_lists::options($f)));
            $items = array_values(array_intersect(array_map('strval', $items), $valid));
        }
        // Allowed actions: every action, or the ones that are ticked (never one the position does not allow).
        $actions = optional_param('actmode_' . $f, 'all', PARAM_ALPHA) === 'chosen'
            ? optional_param_array('actions_' . $f, [], PARAM_ALPHANUMEXT) : null;
        if ($actions !== null) {
            $allowed = array_filter($perms->action_levels($f), fn(int $needs) => $needs <= $level);
            $actions = array_values(array_intersect($actions, array_keys($allowed)));
        }
        $timeuntil = null;
        if ($time !== 'keep') {
            $seconds = (int) $time;
            $timeuntil = ($seconds > 0 && in_array($seconds, permissions::DURATIONS, true)) ? time() + $seconds : 0;
        }
        $approval = optional_param('approval_' . $f, features::APPROVAL_RISKY, PARAM_ALPHA);
        $oldapproval = $row ? $row->approval : features::APPROVAL_RISKY;
        if (in_array($f, features::PASSWORD_PROTECTED, true) && $perms->widens($roleid, $f, $level, $items, $actions, $timeuntil)) {
            $needpassword = true;
        }
        // Choosing "No approval" for changes needs the password whenever it starts to count: chosen now, or chosen earlier while
        // the permission could not change anything yet.
        $hadnone = $row && !$row->expired && $oldapproval === features::APPROVAL_NONE && (int) $row->level >= features::WRITE;
        if ($approval === features::APPROVAL_NONE && $level >= features::WRITE && !$hadnone) {
            $needpassword = true;
        }
        $changes[$f] = [$level, $items, $approval, $actions, $timeuntil];
    }
    if ($needpassword) {
        $password = optional_param('password', '', PARAM_RAW);
        if (!admin_support::check_password($password)) {
            redirect($url, get_string('password_needed', 'local_sitemanager'), null, \core\output\notification::NOTIFY_ERROR);
        }
    }
    foreach ($changes as $f => [$level, $items, $approval, $actions, $timeuntil]) {
        $perms->save($roleid, $f, $level, $items, $approval, $actions, $timeuntil);
    }
    redirect($url, get_string('changessaved'), null, \core\output\notification::NOTIFY_SUCCESS);
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('page_permissions', 'local_sitemanager'));
echo ui::tabs('permissions');
echo html_writer::tag('p', get_string('permissions_intro', 'local_sitemanager'));
echo html_writer::tag('details', html_writer::tag('summary', get_string('permissions_how', 'local_sitemanager'))
    . html_writer::tag('ul', implode('', array_map(
        fn($k) => html_writer::tag('li', get_string($k, 'local_sitemanager')),
        ['permissions_how_role', 'permissions_how_position', 'permissions_how_items', 'permissions_how_actions',
        'permissions_how_time',
        'permissions_how_approval',
        'permissions_how_unused']
    ))), ['class' => 'mb-3']);

// Choose a role.
echo $OUTPUT->single_select(
    new moodle_url('/local/sitemanager/permissions.php'),
    'roleid',
    $roles,
    $roleid,
    null,
    null,
    ['label' => get_string('role')]
);

// The switch of this role.
$state = $perms->role_state($roleid);
$hasany = false;
foreach (features::keys() as $f) {
    $r = $perms->row($roleid, $f);
    $hasany = $hasany || ($r && (int) $r->level > features::OFF && !$r->expired);
}
echo html_writer::start_div('card my-3' . ($state['on'] ? ' border-success' : ''));
echo html_writer::start_div('card-body');
echo $OUTPUT->heading(get_string('role_switch', 'local_sitemanager', s($roles[$roleid])), 4, 'card-title');
if ($state['on']) {
    echo html_writer::div(ui::badge(get_string('state_on', 'local_sitemanager'), 'success') . ' '
        . s($state['until'] ? get_string('role_on_until', 'local_sitemanager', ui::date($state['until']))
            : get_string('role_on_forever', 'local_sitemanager')), 'mb-2');
} else {
    echo html_writer::div(ui::badge(get_string('state_off', 'local_sitemanager'), 'secondary') . ' '
        . s(get_string(
            $state['expired'] ? 'role_off_expired' : 'role_off_explain',
            'local_sitemanager',
            ui::date($state['until'])
        )), 'mb-2');
}
if (!\local_sitemanager\local\state::is_on()) {
    echo html_writer::div(s(get_string('role_master_off', 'local_sitemanager')), 'small text-muted mb-2');
}
echo html_writer::start_tag('form', ['method' => 'post', 'action' => $url->out(false),
    'class' => 'd-flex flex-wrap gap-2 align-items-center']);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
echo html_writer::select($durations, 'duration', 3600, false, ['class' => 'form-select w-auto',
    'aria-label' => get_string('time_limit', 'local_sitemanager')]);
if ($state['on']) {
    echo html_writer::tag(
        'button',
        get_string('role_change_limit', 'local_sitemanager'),
        ['type' => 'submit', 'name' => 'roleswitch', 'value' => 'limit', 'class' => 'btn btn-outline-secondary']
    );
    echo html_writer::tag(
        'button',
        get_string('role_turn_off', 'local_sitemanager'),
        ['type' => 'submit', 'name' => 'roleswitch', 'value' => 'off', 'class' => 'btn btn-secondary']
    );
} else {
    echo html_writer::tag(
        'button',
        get_string('role_turn_on', 'local_sitemanager'),
        ['type' => 'submit', 'name' => 'roleswitch', 'value' => 'on', 'class' => 'btn btn-primary']
    );
}
echo html_writer::end_tag('form');
echo html_writer::end_div();
echo html_writer::end_div();

// Nearly every account has these roles.
if (in_array($roleid, $everyone, true) && $hasany) {
    echo $OUTPUT->notification(
        get_string($state['on'] ? 'warn_everyone_role_on' : 'warn_default_role', 'local_sitemanager'),
        $state['on'] ? 'error' : 'warning'
    );
}

// Permissions the activity log shows as unused.
$holders = [];
if ($roleid === permissions::ADMINS) {
    $holders = array_map('intval', array_keys(get_admins()));
} else if (!in_array($roleid, $everyone, true)) {
    $holders = array_map('intval', array_keys(get_role_users($roleid, context_system::instance(), false, 'u.id', 'u.id')));
}
$unused = $perms->unused($roleid, $holders);
if ($unused) {
    echo html_writer::start_div('alert alert-info');
    echo html_writer::tag('strong', get_string('unused_title', 'local_sitemanager', permissions::UNUSED_DAYS));
    foreach ($unused as $f => $what) {
        echo html_writer::start_tag('form', ['method' => 'post', 'action' => $url->out(false),
            'class' => 'd-flex flex-wrap gap-2 align-items-center mt-2']);
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'lower', 'value' => $f]);
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'to', 'value' => $what]);
        $featurename = get_string('feature_' . $f, 'local_sitemanager');
        echo html_writer::span(s(get_string('unused_' . $what, 'local_sitemanager', $featurename)));
        echo html_writer::tag(
            'button',
            get_string('unused_' . $what . '_button', 'local_sitemanager'),
            ['type' => 'submit', 'class' => 'btn btn-sm btn-outline-primary']
        );
        echo html_writer::end_tag('form');
    }
    echo html_writer::end_div();
}

// Counts.
$counts = [0, 0, 0, 0];
foreach (features::keys() as $f) {
    $r = $perms->row($roleid, $f);
    $counts[($r && !$r->expired) ? (int) $r->level : 0]++;
}
echo html_writer::div(ui::level_badge(0) . ' ' . $counts[0] . ' &nbsp; ' . ui::level_badge(1) . ' ' . $counts[1] . ' &nbsp; '
    . ui::level_badge(2) . ' ' . $counts[2] . ' &nbsp; ' . ui::level_badge(3) . ' ' . $counts[3], 'my-3');

// The form.
echo html_writer::start_tag('form', ['method' => 'post', 'action' => $url->out(false)]);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'save', 'value' => 1]);
$table = new html_table();
$table->head = [get_string('permission', 'local_sitemanager'), get_string('position', 'local_sitemanager'),
    get_string('limited_to', 'local_sitemanager'), get_string('allowed_actions', 'local_sitemanager'),
    get_string('approval', 'local_sitemanager')];
$table->attributes['class'] = 'generaltable table-sm';
$table->size = ['22%', '16%', '24%', '24%', '14%'];
$levels = [];
foreach ([0, 1, 2, 3] as $l) {
    $levels[$l] = get_string('level_' . features::level_name($l), 'local_sitemanager');
}
$approvals = [
    features::APPROVAL_RISKY => get_string('approval_risky', 'local_sitemanager'),
    features::APPROVAL_ALL => get_string('approval_all', 'local_sitemanager'),
    features::APPROVAL_NONE => get_string('approval_none', 'local_sitemanager'),
];
$modes = ['all' => get_string('limit_all', 'local_sitemanager'), 'chosen' => get_string('limit_chosen', 'local_sitemanager')];
foreach (features::keys() as $f) {
    $r = $perms->row($roleid, $f);
    $level = $r ? (int) $r->level : 0;
    $protected = in_array($f, features::PASSWORD_PROTECTED, true);
    $name = html_writer::tag('strong', get_string('feature_' . $f, 'local_sitemanager')) . ' '
        . ui::risk_badge(features::risk($f))
        . ($protected ? ' ' . ui::badge(get_string('needs_password', 'local_sitemanager'), 'light') : '')
        . html_writer::div(s(get_string('feature_' . $f . '_desc', 'local_sitemanager')), 'small text-muted');

    // Position, and how long it stays on.
    $levelselect = html_writer::select(
        array_slice($levels, 0, features::max($f) + 1, true),
        'level_' . $f,
        $level,
        false,
        ['class' => 'form-select form-select-sm w-100', 'data-sm-level' => $f]
    );
    $times = ['keep' => get_string('time_keep', 'local_sitemanager'), '0' => get_string('time_none', 'local_sitemanager')];
    foreach (permissions::DURATIONS as $d) {
        if ($d) {
            $times[(string) $d] = get_string('time_for', 'local_sitemanager', format_time($d));
        }
    }
    $timestate = '';
    if ($r && $r->expired) {
        $timestate = ui::badge(get_string('time_ended', 'local_sitemanager', ui::date($r->timeuntil)), 'danger');
    } else if ($r && $r->timeuntil > 0 && $level > features::OFF) {
        $timestate = ui::badge(get_string('time_until', 'local_sitemanager', ui::date($r->timeuntil)), 'info');
    }
    $levelselect .= html_writer::div($timestate, 'my-1')
        . html_writer::label(
            get_string('time_limit', 'local_sitemanager'),
            'sm-time-' . $f,
            true,
            ['class' => 'small text-muted mb-0 mt-1']
        )
        . html_writer::select($times, 'time_' . $f, 'keep', false, ['class' => 'form-select form-select-sm w-100',
            'id' => 'sm-time-' . $f]);

    // Limited to chosen items.
    $options = item_lists::options($f);
    if ($options) {
        $chosen = $r && $r->itemlist !== null;
        $limit = html_writer::select(
            $modes,
            'limit_' . $f,
            $chosen ? 'chosen' : 'all',
            false,
            ['class' => 'form-select form-select-sm mb-1 w-100', 'data-sm-toggle' => 'items_' . $f]
        );
        $limit .= html_writer::select(
            $options,
            'items_' . $f . '[]',
            $chosen ? $r->itemlist : [],
            false,
            ['multiple' => 'multiple', 'size' => min(8, max(3, count($options))),
                'class' => 'form-select form-select-sm w-100', 'data-sm-list' => 'items_' . $f,
                'aria-label' => get_string('limited_to', 'local_sitemanager')]
        );
    } else {
        $limit = '-';
    }

    // Allowed actions, grouped by the position each one needs. A High or Critical permission that is off starts at
    // "chosen" with nothing ticked, so everything is never given by accident.
    $groups = [];
    foreach ($perms->action_levels($f) as $action => $needs) {
        $groups[$needs][$action] = $action;
    }
    ksort($groups);
    $actionoptions = [];
    foreach ($groups as $needs => $list) {
        $actionoptions[] = [$levels[$needs] => $list];
    }
    $ticked = $r && $r->actionlist !== null;
    $startchosen = $level === features::OFF && in_array(features::risk($f), ['high', 'critical'], true);
    $actions = html_writer::select(
        $modes,
        'actmode_' . $f,
        ($ticked || $startchosen) ? 'chosen' : 'all',
        false,
        ['class' => 'form-select form-select-sm mb-1 w-100', 'data-sm-toggle' => 'actions_' . $f]
    );
    $actions .= html_writer::select(
        $actionoptions,
        'actions_' . $f . '[]',
        $ticked ? $r->actionlist : [],
        false,
        ['multiple' => 'multiple', 'size' => min(8, max(3, count($perms->action_levels($f)) + count($groups))),
            'class' => 'form-select form-select-sm w-100', 'data-sm-list' => 'actions_' . $f,
            'data-sm-actions' => $f, 'aria-label' => get_string('allowed_actions', 'local_sitemanager')]
    );

    if (features::max($f) >= features::WRITE) {
        $approval = features::always_approval($f) ? ui::badge(get_string('approval_always', 'local_sitemanager'), 'danger')
            : html_writer::select(
                $approvals,
                'approval_' . $f,
                $r ? $r->approval : features::APPROVAL_RISKY,
                false,
                ['class' => 'form-select form-select-sm w-100']
            );
        if (features::always_approval($f)) {
            $approval .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'approval_' . $f, 'value' => 'risky']);
        }
    } else {
        $approval = '-';
    }
    $table->data[] = [$name, $levelselect, $limit, $actions, $approval];
}
echo html_writer::table($table);
// The lists are shown only for "Chosen items only"; the list of actions shows only what the chosen position allows
// (Read lists the read actions, Write adds the ones that change, Modify the ones that delete), and lowering the
// position unticks what it no longer allows.
$order = json_encode(array_values($levels));
$PAGE->requires->js_amd_inline("(function() {
    var order = $order;
    document.querySelectorAll('select[data-sm-toggle]').forEach(function(s) {
        var m = document.querySelector('select[data-sm-list=\"' + s.getAttribute('data-sm-toggle') + '\"]');
        var f = function() { m.classList.toggle('d-none', s.value !== 'chosen'); };
        s.addEventListener('change', f);
        f();
    });
    document.querySelectorAll('select[data-sm-level]').forEach(function(s) {
        var m = document.querySelector('select[data-sm-actions=\"' + s.getAttribute('data-sm-level') + '\"]');
        var f = function() {
            m.querySelectorAll('optgroup').forEach(function(g) {
                var allowed = order.indexOf(g.label) <= parseInt(s.value, 10);
                g.hidden = !allowed;
                g.disabled = !allowed;
                if (!allowed) {
                    g.querySelectorAll('option').forEach(function(o) { o.selected = false; });
                }
            });
        };
        s.addEventListener('change', f);
        f();
    });
})();");
echo html_writer::div(html_writer::label(get_string('your_password', 'local_sitemanager'), 'sm-password', true, ['class' => 'me-2'])
    . html_writer::empty_tag('input', ['type' => 'password', 'name' => 'password', 'id' => 'sm-password',
        'class' => 'form-control w-auto d-inline-block', 'autocomplete' => 'current-password'])
    . html_writer::div(get_string('password_help', 'local_sitemanager'), 'small text-muted'), 'mb-3');
echo html_writer::tag('button', get_string('savechanges'), ['type' => 'submit', 'class' => 'btn btn-primary']);
echo html_writer::end_tag('form');

// Check a user.
echo $OUTPUT->heading(get_string('check_user', 'local_sitemanager'), 3, 'mt-5');
echo html_writer::start_tag('form', ['method' => 'get', 'action' => $url->out_omit_querystring(), 'class' => 'd-flex gap-2 mb-3']);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'roleid', 'value' => $roleid]);
echo html_writer::empty_tag('input', ['type' => 'text', 'name' => 'check', 'value' => $check, 'class' => 'form-control w-auto',
    'placeholder' => get_string('username'), 'aria-label' => get_string('username')]);
echo html_writer::tag(
    'button',
    get_string('check_user_button', 'local_sitemanager'),
    ['type' => 'submit', 'class' => 'btn btn-secondary']
);
echo html_writer::end_tag('form');
if ($check !== '') {
    $user = $DB->get_record('user', ['username' => $check, 'deleted' => 0, 'mnethostid' => $CFG->mnet_localhost_id]);
    if (!$user) {
        echo $OUTPUT->notification(get_string('usernotfound', 'local_sitemanager'), 'warning');
    } else {
        $userroles = permissions::user_roles((int) $user->id);
        $names = array_map(fn($id) => $roles[$id] ?? $id, $userroles);
        $service = token_auth::service();
        $facts = [
            get_string('check_roles', 'local_sitemanager') => s(implode(', ', $names)),
            get_string('check_capability', 'local_sitemanager') =>
                has_capability('local/sitemanager:use', context_system::instance(), $user)
                ? get_string('yes') : get_string('no'),
            get_string('check_token', 'local_sitemanager') => ($service && $DB->record_exists(
                'external_tokens',
                ['externalserviceid' => $service->id, 'userid' => $user->id]
            )) ? get_string('yes') : get_string('no'),
            get_string('check_suspended', 'local_sitemanager') => $user->suspended ? get_string('yes') : get_string('no'),
        ];
        $dl = '';
        foreach ($facts as $k => $v) {
            $dl .= html_writer::tag('dt', $k) . html_writer::tag('dd', $v);
        }
        echo html_writer::tag('dl', $dl);
        $table = new html_table();
        $table->head = [get_string('permission', 'local_sitemanager'), get_string('position', 'local_sitemanager'),
            get_string('limited_to', 'local_sitemanager'), get_string('approval', 'local_sitemanager')];
        foreach (features::keys() as $f) {
            $level = $perms->mode($userroles, $f);
            if ($level === features::OFF) {
                continue;
            }
            $items = $perms->items($userroles, $f);
            $table->data[] = [get_string('feature_' . $f, 'local_sitemanager'), ui::level_badge($level),
                $items === null ? get_string('limit_all', 'local_sitemanager') : s(implode(', ', item_lists::labels($f, $items))),
                $level >= features::WRITE ? (features::always_approval($f) ? get_string('approval_always', 'local_sitemanager')
                    : get_string('approval_' . $perms->approval($userroles, $f), 'local_sitemanager')) : '-'];
        }
        echo $table->data ? html_writer::table($table) : html_writer::tag('p', get_string('check_none', 'local_sitemanager'));
    }
}

echo $OUTPUT->footer();
