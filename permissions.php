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
 * @copyright  2026 Site Manager contributors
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

if (optional_param('save', false, PARAM_BOOL) && confirm_sesskey()) {
    $changes = [];
    $needpassword = false;
    foreach (features::keys() as $f) {
        $level = min(features::max($f), max(0, optional_param('level_' . $f, 0, PARAM_INT)));
        $limit = optional_param('limit_' . $f, 'all', PARAM_ALPHA);
        $items = $limit === 'chosen' ? optional_param_array('items_' . $f, [], PARAM_RAW_TRIMMED) : null;
        if ($items !== null) {
            $valid = array_map('strval', array_keys(item_lists::options($f)));
            $items = array_values(array_intersect(array_map('strval', $items), $valid));
        }
        $approval = optional_param('approval_' . $f, features::APPROVAL_RISKY, PARAM_ALPHA);
        $row = $perms->row($roleid, $f);
        $oldapproval = $row ? $row->approval : features::APPROVAL_RISKY;
        if (in_array($f, features::PASSWORD_PROTECTED, true) && $perms->widens($roleid, $f, $level, $items)) {
            $needpassword = true;
        }
        // Choosing "No approval" for changes needs the password whenever it starts to count: chosen now, or chosen earlier while
        // the permission could not change anything yet.
        $hadnone = $row && $oldapproval === features::APPROVAL_NONE && (int) $row->level >= features::WRITE;
        if ($approval === features::APPROVAL_NONE && $level >= features::WRITE && !$hadnone) {
            $needpassword = true;
        }
        $changes[$f] = [$level, $items, $approval];
    }
    if ($needpassword) {
        $password = optional_param('password', '', PARAM_RAW);
        if (!admin_support::check_password($password)) {
            redirect($url, get_string('password_needed', 'local_sitemanager'), null, \core\output\notification::NOTIFY_ERROR);
        }
    }
    foreach ($changes as $f => [$level, $items, $approval]) {
        $perms->save($roleid, $f, $level, $items, $approval);
    }
    redirect($url, get_string('changessaved'), null, \core\output\notification::NOTIFY_SUCCESS);
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('page_permissions', 'local_sitemanager'));
echo ui::tabs('permissions');
echo html_writer::tag('p', get_string('permissions_intro', 'local_sitemanager'));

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
if ($roleid === (int) get_config('core', 'defaultuserroleid')) {
    echo $OUTPUT->notification(get_string('warn_default_role', 'local_sitemanager'), 'warning');
}

// Counts.
$counts = [0, 0, 0, 0];
foreach (features::keys() as $f) {
    $r = $perms->row($roleid, $f);
    $counts[$r ? (int) $r->level : 0]++;
}
echo html_writer::div(ui::level_badge(0) . ' ' . $counts[0] . ' &nbsp; ' . ui::level_badge(1) . ' ' . $counts[1] . ' &nbsp; '
    . ui::level_badge(2) . ' ' . $counts[2] . ' &nbsp; ' . ui::level_badge(3) . ' ' . $counts[3], 'my-3');

// The form.
echo html_writer::start_tag('form', ['method' => 'post', 'action' => $url->out(false)]);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'save', 'value' => 1]);
$table = new html_table();
$table->head = [get_string('permission', 'local_sitemanager'), get_string('position', 'local_sitemanager'),
    get_string('limited_to', 'local_sitemanager'), get_string('approval', 'local_sitemanager')];
$table->attributes['class'] = 'generaltable table-sm';
$table->size = ['34%', '12%', '36%', '18%'];
$levels = [];
foreach ([0, 1, 2, 3] as $l) {
    $levels[$l] = get_string('level_' . features::level_name($l), 'local_sitemanager');
}
$approvals = [
    features::APPROVAL_RISKY => get_string('approval_risky', 'local_sitemanager'),
    features::APPROVAL_ALL => get_string('approval_all', 'local_sitemanager'),
    features::APPROVAL_NONE => get_string('approval_none', 'local_sitemanager'),
];
foreach (features::keys() as $f) {
    $r = $perms->row($roleid, $f);
    $level = $r ? (int) $r->level : 0;
    $name = html_writer::tag('strong', get_string('feature_' . $f, 'local_sitemanager')) . ' '
        . ui::risk_badge(features::risk($f))
        . (in_array($f, features::PASSWORD_PROTECTED, true)
            ? ' ' . ui::badge(get_string('needs_password', 'local_sitemanager'), 'light') : '')
        . html_writer::div(s(get_string('feature_' . $f . '_desc', 'local_sitemanager')), 'small text-muted');
    $levelselect = html_writer::select(
        array_slice($levels, 0, features::max($f) + 1, true),
        'level_' . $f,
        $level,
        false,
        ['class' => 'form-select form-select-sm w-100']
    );
    $options = item_lists::options($f);
    $chosen = $r && $r->itemlist !== null;
    $limit = html_writer::select(
        ['all' => get_string('limit_all', 'local_sitemanager'),
        'chosen' => get_string('limit_chosen', 'local_sitemanager')],
        'limit_' . $f,
        $chosen ? 'chosen' : 'all',
        false,
        ['class' => 'form-select form-select-sm mb-1 w-100']
    );
    $limit .= html_writer::select(
        $options,
        'items_' . $f . '[]',
        $chosen ? $r->itemlist : [],
        false,
        ['multiple' => 'multiple', 'size' => min(8, max(3, count($options))), 'class' => 'form-select form-select-sm w-100 d-block',
        'aria-label' => get_string(
            'limited_to',
            'local_sitemanager'
        )]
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
    $table->data[] = [$name, $levelselect, $limit, $approval];
}
echo html_writer::table($table);
// The list of items is shown only for "Chosen items only".
$PAGE->requires->js_amd_inline("document.querySelectorAll('select[name^=\"limit_\"]').forEach(function(s) {
    var m = document.querySelector('select[name=\"items_' + s.name.substring(6) + '[]\"]');
    var f = function() { m.style.display = s.value === 'chosen' ? '' : 'none'; };
    s.addEventListener('change', f);
    f();
});");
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
