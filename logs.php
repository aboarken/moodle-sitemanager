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
 * Site Manager activity log: every request, refused ones too, with Undo.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_sitemanager\local\activity_log;
use local_sitemanager\local\api_exception;
use local_sitemanager\local\backups;
use local_sitemanager\local\caller;
use local_sitemanager\local\ui;

admin_externalpage_setup('local_sitemanager_logs');
$filters = [
    'userid' => optional_param('userid', 0, PARAM_INT) ?: null,
    'feature' => optional_param('feature', '', PARAM_ALPHANUMEXT) ?: null,
    'result' => optional_param('result', '', PARAM_ALPHAEXT) ?: null,
];
$page = optional_param('page', 0, PARAM_INT);
$perpage = 50;
$id = optional_param('id', 0, PARAM_INT);
$url = new moodle_url('/local/sitemanager/logs.php', array_filter($filters));
$PAGE->set_url($url);

// Undo.
$restore = optional_param('restore', 0, PARAM_INT);
if ($restore && confirm_sesskey()) {
    if (!is_siteadmin()) {
        throw new moodle_exception('err_admins_only', 'local_sitemanager');
    }
    $c = new caller();
    $c->userid = (int) $USER->id;
    $c->username = $USER->username;
    $c->ip = getremoteaddr();
    $c->transport = 'admin';
    $c->internal = true;
    $start = microtime(true);
    try {
        $feature = (string) $DB->get_field(activity_log::TABLE, 'feature', ['id' => $restore]);
        backups::restore_log($restore, $c, $feature);
        $logid = activity_log::write(['userid' => $c->userid, 'username' => $c->username, 'ip' => $c->ip, 'transport' => 'admin',
            'feature' => $feature !== '' ? $feature : 'system', 'action' => 'log_restore', 'target' => 'id=' . $restore,
            'result' => 'ok', 'status' => 200,
            'durationms' => (int) round((microtime(true) - $start) * 1000)]);
        backups::link_to_log($c->backupids, $logid);
        redirect($url, get_string('undone', 'local_sitemanager', $restore), null, \core\output\notification::NOTIFY_SUCCESS);
    } catch (api_exception $e) {
        redirect($url, s($e->getMessage()), null, \core\output\notification::NOTIFY_ERROR);
    }
}

// CSV export.
if (optional_param('export', false, PARAM_BOOL)) {
    require_sesskey();
    [$where, $params] = activity_log::where(array_filter($filters));
    $rs = $DB->get_recordset_select(activity_log::TABLE, $where, $params, 'id DESC');
    $fields = ['id', 'time', 'userid', 'username', 'ip', 'transport', 'feature', 'action', 'target', 'result', 'status', 'error',
        'duration_ms', 'backups'];
    \core\dataformat::download_data(
        'sitemanager-log-' . date('Ymd-His'),
        'csv',
        array_combine($fields, $fields),
        $rs,
        // A cell that starts like a formula is prefixed, so a spreadsheet does not run what a caller wrote.
        fn($r) => array_map(
            fn($v) => (is_string($v) && preg_match('/^[=+\-@\t\r]/', $v)) ? "'" . $v : $v,
            activity_log::export($r)
        )
    );
    $rs->close();
    exit;
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('page_logs', 'local_sitemanager'));
echo ui::tabs('logs');

if ($id) {
    $r = $DB->get_record(activity_log::TABLE, ['id' => $id], '*', MUST_EXIST);
    $line = activity_log::export($r);
    $dl = '';
    foreach ($line as $k => $v) {
        $dl .= html_writer::tag('dt', s($k)) . html_writer::tag('dd', s((string) $v));
    }
    echo html_writer::tag('dl', $dl, ['class' => 'row']);
    $undo = backups::describe($id);
    if ($undo) {
        $table = new html_table();
        $table->head = [get_string('backup', 'local_sitemanager'), get_string('log_target', 'local_sitemanager'),
            get_string('undo', 'local_sitemanager'), get_string('restored', 'local_sitemanager')];
        foreach ($undo as $b) {
            $table->data[] = [$b['backup_id'], s($b['target']), s($b['undo']),
                $b['restored'] ? get_string('yes') : get_string('no')];
        }
        echo html_writer::table($table);
        // What is undone already is not offered again.
        if (is_siteadmin() && array_filter($undo, fn($b) => !$b['restored'])) {
            echo $OUTPUT->single_button(
                new moodle_url($url, ['restore' => $id, 'sesskey' => sesskey()]),
                get_string('undo_button', 'local_sitemanager'),
                'post',
                ['type' => 'danger']
            );
        }
    }
    echo html_writer::link($url, get_string('back'));
    echo $OUTPUT->footer();
    exit;
}

// Filters.
echo html_writer::start_tag('form', ['method' => 'get', 'action' => $url->out_omit_querystring(),
    'class' => 'd-flex flex-wrap gap-2 mb-3']);
$features = ['' => get_string('all')] + array_combine(\local_sitemanager\local\features::keys(), array_map(
    fn($f) => get_string('feature_' . $f, 'local_sitemanager'),
    \local_sitemanager\local\features::keys()
)) + ['system' => get_string('feature_system', 'local_sitemanager')];
echo html_writer::select($features, 'feature', $filters['feature'] ?? '', false, ['class' => 'form-select w-auto',
    'aria-label' => get_string('permission', 'local_sitemanager')]);
$results = ['' => get_string('all')];
foreach (['ok', 'dry_run', 'confirm', 'refused', 'error'] as $res) {
    $results[$res] = get_string('result_' . $res, 'local_sitemanager');
}
echo html_writer::select($results, 'result', $filters['result'] ?? '', false, ['class' => 'form-select w-auto',
    'aria-label' => get_string('log_result', 'local_sitemanager')]);
echo html_writer::tag('button', get_string('filter'), ['type' => 'submit', 'class' => 'btn btn-secondary']);
echo html_writer::link(
    new moodle_url($url, ['export' => 1, 'sesskey' => sesskey()]),
    get_string('export_csv', 'local_sitemanager'),
    ['class' => 'btn btn-outline-secondary ms-auto']
);
echo html_writer::end_tag('form');

$result = activity_log::query(array_filter($filters), $perpage, $page * $perpage);
$table = new html_table();
$table->head = [get_string('log_id', 'local_sitemanager'), get_string('time'), get_string('user'),
    get_string('log_ip', 'local_sitemanager'), get_string('action'),
    get_string('log_target', 'local_sitemanager'),
    get_string('log_result', 'local_sitemanager'), get_string('backup', 'local_sitemanager')];
foreach ($result['items'] as $r) {
    $kind = ['ok' => 'success', 'dry_run' => 'info', 'confirm' => 'warning', 'refused' => 'danger', 'error' => 'danger'];
    $table->data[] = [
        html_writer::link(new moodle_url($url, ['id' => $r['id']]), $r['id']),
        ui::date(strtotime($r['time'])),
        html_writer::link(new moodle_url($url, ['userid' => $r['userid']]), s($r['username'])),
        s($r['ip']),
        s($r['action']) . ' ' . html_writer::span(s($r['transport']), 'small text-muted'),
        s($r['target']),
        ui::badge(
            get_string('result_' . $r['result'], 'local_sitemanager') . ' ' . $r['status'],
            $kind[$r['result']] ?? 'secondary'
        )
            . ($r['error'] !== '' ? html_writer::div(s(shorten_text($r['error'], 160)), 'small text-muted') : ''),
        $r['backups'] ? html_writer::link(new moodle_url($url, ['id' => $r['id']]), get_string('undo', 'local_sitemanager')) : '',
    ];
}
echo $table->data ? html_writer::table($table) : html_writer::tag('p', get_string('no_activity', 'local_sitemanager'));
echo $OUTPUT->paging_bar($result['total'], $page, $perpage, $url);
echo $OUTPUT->footer();
