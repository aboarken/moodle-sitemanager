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
 * Site Manager connect screen: set up the AI assistant's account and connect an AI client.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_sitemanager\local\admin_support;
use local_sitemanager\local\endpoint;
use local_sitemanager\local\ui;

admin_externalpage_setup('local_sitemanager_connect');
$url = new moodle_url('/local/sitemanager/connect.php');

if (optional_param('setup', false, PARAM_BOOL) && confirm_sesskey()) {
    if (!is_siteadmin()) {
        throw new moodle_exception('err_admins_only', 'local_sitemanager');
    }
    if (!admin_support::check_password(optional_param('password', '', PARAM_RAW))) {
        redirect($url, get_string('password_needed', 'local_sitemanager'), null, \core\output\notification::NOTIFY_ERROR);
    }
    $SESSION->local_sitemanager_newtoken = admin_support::setup_assistant();
    redirect($url, get_string('setup_done', 'local_sitemanager'), null, \core\output\notification::NOTIFY_SUCCESS);
}

$token = $SESSION->local_sitemanager_newtoken ?? null;
unset($SESSION->local_sitemanager_newtoken);
$shown = $token ?? 'YOUR_TOKEN';
$mcp = endpoint::mcp_url();
$rest = endpoint::rest_url();

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('page_connect', 'local_sitemanager'));
echo ui::tabs('connect');

// The assistant account.
$state = admin_support::assistant_state();
echo html_writer::start_div('card mb-4');
echo html_writer::start_div('card-body');
echo $OUTPUT->heading(get_string('assistant_account', 'local_sitemanager'), 3, 'card-title');
echo html_writer::tag('p', get_string('assistant_intro', 'local_sitemanager'));
if ($token) {
    echo $OUTPUT->notification(get_string('token_once', 'local_sitemanager'), 'warning');
    echo html_writer::tag('pre', s($token), ['class' => 'bg-light p-2 user-select-all']);
}
if ($state['blockers']) {
    echo $OUTPUT->notification(s(implode(' ', $state['blockers'])), 'error');
} else if (is_siteadmin()) {
    $label = !$state['role'] && !$state['user'] ? get_string('setup_button', 'local_sitemanager')
        : ($state['missing'] ? get_string('setup_complete', 'local_sitemanager') : get_string(
            'setup_newtoken',
            'local_sitemanager',
            admin_support::USERNAME
        ));
    echo html_writer::start_tag('form', ['method' => 'post', 'action' => $url->out(false), 'class' => 'd-flex flex-wrap gap-2']);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'setup', 'value' => 1]);
    echo html_writer::empty_tag('input', ['type' => 'password', 'name' => 'password', 'class' => 'form-control w-auto',
        'placeholder' => get_string('your_password', 'local_sitemanager'),
        'aria-label' => get_string('your_password', 'local_sitemanager'),
        'autocomplete' => 'current-password', 'required' => 'required']);
    echo html_writer::tag('button', s($label), ['type' => 'submit', 'class' => 'btn btn-primary']);
    echo html_writer::end_tag('form');
}
if ($state['role']) {
    echo html_writer::tag(
        'p',
        html_writer::link(new moodle_url(
            '/local/sitemanager/permissions.php',
            ['roleid' => $state['role']->id]
        ), get_string('set_permissions_of', 'local_sitemanager', role_get_name($state['role']))),
        ['class' => 'mt-3 mb-0']
    );
}
echo html_writer::end_div();
echo html_writer::end_div();

// Clients.
$clients = [
    'claude_code' => ['bash', "claude mcp add --transport http sitemanager {$mcp} --header \"Authorization: Bearer {$shown}\""],
    'codex' => ['toml', "[mcp_servers.sitemanager]\nurl = \"{$mcp}\"\nhttp_headers = { \"Authorization\" = \"Bearer {$shown}\" }"],
    'gemini' => ['bash', "gemini mcp add --transport http --scope user "
        . "--header \"Authorization: Bearer {$shown}\" sitemanager {$mcp}"],
    'desktop' => ['json', json_encode(
        ['mcpServers' => ['sitemanager' => ['command' => 'npx', 'args' => ['-y', 'mcp-remote', $mcp,
        '--header', 'Authorization: Bearer ${SITEMANAGER_TOKEN}'], 'env' => ['SITEMANAGER_TOKEN' => $shown]]]],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
    )],
    'other' => ['text', "URL: {$mcp}\nHeader: Authorization: Bearer {$shown}"],
    'rest' => ['bash', "curl \"{$rest}/site\" -H \"Authorization: Bearer {$shown}\"\n"
        . "curl \"{$rest}/courses?search=intro\" -H \"Authorization: Bearer {$shown}\"\n"
        . "curl -X PATCH \"{$rest}/courses/2?dry_run=1\" -H \"Authorization: Bearer {$shown}\" \\\n"
        . "     -H \"Content-Type: application/json\" -d '{\"data\":{\"visible\":0}}'"],
    'inspector' => ['bash', "npx @modelcontextprotocol/inspector --cli {$mcp} --transport http \\\n"
        . "  --header \"Authorization: Bearer {$shown}\" --method tools/list"],
];
echo $OUTPUT->heading(get_string('connect_clients', 'local_sitemanager'), 3);
echo html_writer::tag('p', get_string('connect_intro', 'local_sitemanager'));
foreach ($clients as $key => [$lang, $code]) {
    echo $OUTPUT->heading(get_string('client_' . $key, 'local_sitemanager'), 4, 'mt-3');
    echo html_writer::tag('p', get_string('client_' . $key . '_desc', 'local_sitemanager'), ['class' => 'small text-muted']);
    echo html_writer::tag('pre', s($code), ['class' => 'bg-light p-2']);
}
echo html_writer::tag('p', get_string('connect_check', 'local_sitemanager'));

echo $OUTPUT->footer();
