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
 * Site Manager approvals: requests of the AI assistant that wait for an administrator.
 *
 * @package    local_sitemanager
 * @copyright  2026 Abo Arken
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_sitemanager\local\confirmations;
use local_sitemanager\local\ui;

admin_externalpage_setup('local_sitemanager_approvals');
$url = new moodle_url('/local/sitemanager/approvals.php');

$id = optional_param('id', 0, PARAM_INT);
$decision = optional_param('decision', '', PARAM_ALPHA);
if ($id && in_array($decision, ['approve', 'reject'], true) && confirm_sesskey()) {
    if (!is_siteadmin()) {
        throw new moodle_exception('err_admins_only', 'local_sitemanager');
    }
    $ok = confirmations::decide($id, $decision === 'approve', (int) $USER->id);
    redirect(
        $url,
        get_string($ok ? 'decision_' . $decision : 'decision_too_late', 'local_sitemanager'),
        null,
        $ok ? \core\output\notification::NOTIFY_SUCCESS : \core\output\notification::NOTIFY_WARNING
    );
}

// Take back an approval the assistant has not used yet.
$revoke = optional_param('revoke', 0, PARAM_INT);
if ($revoke && confirm_sesskey()) {
    if (!is_siteadmin()) {
        throw new moodle_exception('err_admins_only', 'local_sitemanager');
    }
    $ok = confirmations::revoke($revoke, (int) $USER->id);
    if ($ok) {
        $request = $DB->get_record(confirmations::TABLE, ['id' => $revoke]);
        \local_sitemanager\local\activity_log::write(['userid' => (int) $USER->id, 'username' => $USER->username,
            'ip' => getremoteaddr(), 'transport' => 'admin', 'feature' => (string) $request->feature,
            'action' => 'approval_revoke', 'target' => 'request=' . $revoke . ' ' . $request->action, 'result' => 'ok',
            'status' => 200]);
    }
    redirect(
        $url,
        get_string($ok ? 'decision_revoke' : 'decision_too_late', 'local_sitemanager'),
        null,
        $ok ? \core\output\notification::NOTIFY_SUCCESS : \core\output\notification::NOTIFY_WARNING
    );
}

confirmations::prune(3650);

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('page_approvals', 'local_sitemanager'));
echo ui::tabs('approvals');
echo html_writer::tag('p', get_string('approvals_intro', 'local_sitemanager'));

$pending = $DB->get_records(confirmations::TABLE, ['status' => 'pending'], 'id DESC');
if (!$pending) {
    echo $OUTPUT->notification(get_string('no_pending', 'local_sitemanager'), 'info');
}
foreach ($pending as $r) {
    $user = core_user::get_user($r->userid);
    echo html_writer::start_div('card mb-3 border-warning');
    echo html_writer::start_div('card-body');
    echo $OUTPUT->heading(s($r->action) . ' ' . ui::badge(get_string('feature_' . $r->feature, 'local_sitemanager'), 'info'), 4);
    echo html_writer::tag('p', get_string('requested_by', 'local_sitemanager', (object) [
        'user' => $user ? s(fullname($user) . ' (' . $user->username . ')') : (int) $r->userid,
        'time' => ui::date((int) $r->timecreated), 'expires' => ui::date((int) $r->timeexpires)]), ['class' => 'small']);
    echo html_writer::tag('pre', s($r->summary), ['class' => 'bg-light p-2 small', 'style' => 'max-height: 24em; overflow: auto']);
    echo html_writer::tag('details', html_writer::tag('summary', get_string('parameters', 'local_sitemanager'))
        . html_writer::tag('pre', s(json_encode(json_decode((string) $r->params), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
            | JSON_UNESCAPED_UNICODE)), ['class' => 'small']));
    if (is_siteadmin()) {
        echo html_writer::start_tag('form', ['method' => 'post', 'action' => $url->out(false), 'class' => 'd-flex gap-2 mt-2']);
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'id', 'value' => $r->id]);
        echo html_writer::tag(
            'button',
            get_string('approve', 'local_sitemanager'),
            ['type' => 'submit', 'name' => 'decision', 'value' => 'approve', 'class' => 'btn btn-success']
        );
        echo html_writer::tag(
            'button',
            get_string('reject', 'local_sitemanager'),
            ['type' => 'submit', 'name' => 'decision', 'value' => 'reject', 'class' => 'btn btn-outline-danger']
        );
        echo html_writer::end_tag('form');
    }
    echo html_writer::end_div();
    echo html_writer::end_div();
}

echo $OUTPUT->heading(get_string('recent_decisions', 'local_sitemanager'), 3);
$recent = $DB->get_records_select(confirmations::TABLE, "status <> 'pending'", null, 'id DESC', '*', 0, 30);
$table = new html_table();
$table->head = [get_string('time'), get_string('user'), get_string('action'), get_string('status'),
    get_string('decided_by', 'local_sitemanager'), get_string('log_id', 'local_sitemanager'), ''];
foreach ($recent as $r) {
    $user = $r->userid ? core_user::get_user($r->userid) : null;
    $admin = $r->decidedby ? core_user::get_user($r->decidedby) : null;
    // An approval that waits for the assistant can still be taken back.
    $waiting = $r->status === 'approved' && $r->mode === \local_sitemanager\local\settings::MODE_ADMIN;
    $button = '';
    if ($waiting && is_siteadmin()) {
        $button = html_writer::start_tag('form', ['method' => 'post', 'action' => $url->out(false)])
            . html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()])
            . html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'revoke', 'value' => $r->id])
            . html_writer::tag(
                'button',
                get_string('revoke', 'local_sitemanager'),
                ['type' => 'submit', 'class' => 'btn btn-sm btn-outline-danger']
            )
            . html_writer::end_tag('form');
    }
    $status = $waiting ? get_string('status_waiting_assistant', 'local_sitemanager')
        : get_string('status_' . $r->status, 'local_sitemanager');
    $table->data[] = [ui::date((int) $r->timecreated), $user ? s($user->username) : '-', s($r->action),
        s($status) . ($r->timedecided ? html_writer::div(ui::date((int) $r->timedecided), 'small text-muted') : ''),
        $admin ? s(fullname($admin)) : '-',
        $r->logid ? html_writer::link(new moodle_url('/local/sitemanager/logs.php', ['id' => $r->logid]), $r->logid) : '-',
        $button];
}
echo $table->data ? html_writer::table($table) : '';

echo $OUTPUT->footer();
