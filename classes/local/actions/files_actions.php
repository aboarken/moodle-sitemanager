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
use local_sitemanager\local\binary_result;
use local_sitemanager\local\caller;
use local_sitemanager\local\features;
use local_sitemanager\local\settings;

/**
 * Files stored with Moodle's File API (course files, activity files, block files…). Limited to chosen components.
 * The Moodle code folder and the data folder are never reached directly.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class files_actions extends base {
    /** @var string[] Extensions that are never written. */
    public const BLOCKED_EXTENSIONS = ['php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'pht', 'phps', 'cgi',
        'pl', 'py', 'sh', 'bash', 'exe', 'bat', 'cmd', 'com', 'msi', 'dll', 'so', 'jar', 'htaccess', 'htpasswd', 'asp', 'aspx',
        'jsp', 'shtml', 'vbs', 'ps1', 'scr',
        // Files a browser runs as a page or a script when it opens them from the site.
        'html', 'htm', 'xhtml', 'xht', 'xml', 'xsl', 'xslt', 'js', 'mjs', 'svgz', 'swf', 'hta', 'mht', 'mhtml', 'shtm',
        'appcache', 'manifest'];

    /** @var string[] Components whose files are never reached: course backups, and code that H5P runs in the browser. */
    public const BLOCKED_COMPONENTS = ['local_sitemanager', 'backup', 'core_h5p', 'h5p', 'core_privacy', 'tool_dataprivacy'];

    /** @var string What an SVG file may not contain: scripts, event handlers, animation of attributes, entities. */
    public const UNSAFE_SVG = '/<\s*(script|foreignObject|set|animate\w*|handler|iframe|embed|object|use)\b|\bon[a-z]+\s*='
        . '|javascript|vbscript|data\s*:\s*text|&#|<!ENTITY|<!DOCTYPE|<\?xml-stylesheet/i';

    /** @var string[] Components whose files are private to people and never reached. */
    public const BLOCKED_AREAS = ['user/draft', 'user/backup', 'core/preview', 'assignfeedback_editpdf/stamps',
        'tool_recyclebin/recyclebin_course',
        'tool_recyclebin/recyclebin_coursecat'];

    /**
     * The actions.
     *
     * @return array
     */
    public function definitions(): array {
        $area = ['contextid' => self::int('Context id (e.g. the contextid of a course or activity).'),
            'component' => self::str('Component, e.g. course, mod_resource, mod_folder, block_html.'),
            'filearea' => self::str('File area, e.g. overviewfiles, content, intro.'),
            'itemid' => self::int('Item id (usually 0).')];
        return [
            self::act(
                'files_areas',
                'files',
                false,
                'GET',
                'files/areas',
                'The file areas that hold files in a context, with the number of files and their size.',
                ['contextid' => self::int('Context id.')],
                ['contextid'],
                fn(array $p, caller $c) => $this->areas($p, $c)
            ),
            self::act(
                'files_list',
                'files',
                false,
                'GET',
                'files',
                'Files in a file area.',
                $area + ['filepath' => self::str('Folder, e.g. / (default every folder).')],
                ['contextid', 'component', 'filearea'],
                fn(array $p, caller $c) => $this->list($p, $c)
            ),
            self::act(
                'files_read',
                'files',
                false,
                'GET',
                'files/:id',
                'Read a file. Text files come back as text; other files as base64 (or as the file itself with download=1).',
                ['id' => self::int('File id.'), 'download' => self::bool('Send the file itself (REST).')],
                ['id'],
                fn(array $p, caller $c) => $this->read((int) $p['id'], (bool) ($p['download'] ?? false), $c)
            ),
            self::act(
                'files_write',
                'files',
                true,
                'PUT',
                'files',
                'Create or replace a file in a file area. Send content (text) or content_base64.',
                $area + ['filepath' => self::str('Folder, starting and ending with / (default /).'),
                    'filename' => self::str('File name.'), 'content' => self::str('Text content.'),
                    'content_base64' => self::str('Binary content, base64.'),
                    'overwrite' => self::bool('Replace an existing file.')],
                ['contextid', 'component', 'filearea', 'filename'],
                fn(array $p, caller $c) => $this->write($p, $c),
                ['deletes' => fn(array $p) => !empty($p['overwrite']), 'destructive' => true]
            ),
            self::act(
                'files_delete',
                'files',
                true,
                'DELETE',
                'files/:id',
                'Delete a file. Cannot be undone.',
                ['id' => self::int('File id.')],
                ['id'],
                fn(array $p, caller $c) => $this->delete((int) $p['id'], $c),
                ['destructive' => true]
            ),
        ];
    }

    /**
     * Check that a component and area may be reached.
     *
     * @param caller $c
     * @param string $component
     * @param string $filearea
     * @param int $level
     */
    private function check_area(caller $c, string $component, string $filearea, int $level): void {
        if (
            in_array($component . '/' . $filearea, self::BLOCKED_AREAS, true)
                || in_array($component, self::BLOCKED_COMPONENTS, true)
        ) {
            throw api_exception::make(403, 'protected_area', $component . '/' . $filearea);
        }
        $this->gateway->require_item($c, 'files', $level, $component);
    }

    /**
     * Check the context, and that the caller may reach the course it belongs to (when it is in a course and the
     * course permission limits categories, the course must be reachable).
     *
     * @param int $contextid
     * @param caller $c
     * @return \context
     */
    private function context(int $contextid, caller $c): \context {
        global $DB;
        $context = \context::instance_by_id($contextid, IGNORE_MISSING);
        if (!$context) {
            throw api_exception::make(404, 'not_found', 'context ' . $contextid);
        }
        if ($context->contextlevel == CONTEXT_USER) {
            throw api_exception::make(403, 'protected_area', 'user context');
        }
        // Files of a course or a category: when Courses or Course content is on for the caller, its limit to categories
        // holds for the files too.
        $categoryid = 0;
        $coursecontext = $context->get_course_context(false);
        if ($coursecontext && (int) $coursecontext->instanceid !== (int) SITEID) {
            $categoryid = (int) $DB->get_field('course', 'category', ['id' => $coursecontext->instanceid]);
        } else if ($context->contextlevel == CONTEXT_COURSECAT) {
            $categoryid = (int) $context->instanceid;
        }
        if ($categoryid > 0) {
            $on = array_filter(['courses', 'content'], fn($f) => $this->gateway->allows($c, $f, features::READ));
            $reachable = array_filter($on, fn($f) => $this->gateway->allows_category($c, $f, features::READ, $categoryid));
            if ($on && !$reachable) {
                throw api_exception::make(403, 'outside_permission', 'category ' . $categoryid);
            }
        }
        return $context;
    }

    /**
     * A file as the API shows it.
     *
     * @param \stored_file $f
     * @return array
     */
    private static function export(\stored_file $f): array {
        return [
            'id' => (int) $f->get_id(),
            'contextid' => (int) $f->get_contextid(),
            'component' => $f->get_component(),
            'filearea' => $f->get_filearea(),
            'itemid' => (int) $f->get_itemid(),
            'filepath' => $f->get_filepath(),
            'filename' => $f->get_filename(),
            'mimetype' => $f->get_mimetype(),
            'size' => (int) $f->get_filesize(),
            'contenthash' => $f->get_contenthash(),
            'modified' => self::date($f->get_timemodified()),
            'url' => \moodle_url::make_pluginfile_url(
                $f->get_contextid(),
                $f->get_component(),
                $f->get_filearea(),
                $f->get_itemid(),
                $f->get_filepath(),
                $f->get_filename()
            )->out(false),
        ];
    }

    /**
     * File areas of a context.
     *
     * @param array $p
     * @param caller $c
     * @return array
     */
    private function areas(array $p, caller $c): array {
        global $DB;
        $context = $this->context((int) $p['contextid'], $c);
        // A recordset: the grouped rows have no unique first column.
        $rows = $DB->get_recordset_sql("SELECT component, filearea, itemid, COUNT(1) AS n, SUM(filesize) AS bytes
                                          FROM {files} WHERE contextid = ? AND filename <> '.'
                                      GROUP BY component, filearea, itemid
                                      ORDER BY component, filearea, itemid", [$context->id]);
        $out = [];
        foreach ($rows as $r) {
            if (
                $this->gateway->allows_item($c, 'files', features::READ, $r->component)
                    && !in_array($r->component . '/' . $r->filearea, self::BLOCKED_AREAS, true)
            ) {
                $out[] = ['component' => $r->component, 'filearea' => $r->filearea, 'itemid' => (int) $r->itemid,
                    'files' => (int) $r->n, 'bytes' => (int) $r->bytes];
            }
        }
        $rows->close();
        return ['contextid' => (int) $context->id, 'context' => $context->get_context_name(false, true), 'areas' => $out];
    }

    /**
     * Files of an area.
     *
     * @param array $p
     * @param caller $c
     * @return array
     */
    private function list(array $p, caller $c): array {
        $context = $this->context((int) $p['contextid'], $c);
        $this->check_area($c, $p['component'], $p['filearea'], features::READ);
        $fs = get_file_storage();
        $files = $fs->get_area_files(
            $context->id,
            $p['component'],
            $p['filearea'],
            $p['itemid'] ?? false,
            'filepath, filename',
            false
        );
        $out = [];
        foreach ($files as $f) {
            if (!isset($p['filepath']) || $f->get_filepath() === $p['filepath']) {
                $out[] = self::export($f);
            }
        }
        return $out;
    }

    /**
     * A stored file the caller may reach.
     *
     * @param int $id
     * @param caller $c
     * @param int $level
     * @return \stored_file
     */
    private function file(int $id, caller $c, int $level): \stored_file {
        $f = get_file_storage()->get_file_by_id($id);
        if (!$f || $f->is_directory()) {
            throw api_exception::make(404, 'not_found', 'file ' . $id);
        }
        $this->context((int) $f->get_contextid(), $c);
        $this->check_area($c, $f->get_component(), $f->get_filearea(), $level);
        return $f;
    }

    /**
     * Read a file.
     *
     * @param int $id
     * @param bool $download
     * @param caller $c
     * @return array|binary_result
     */
    private function read(int $id, bool $download, caller $c): array|binary_result {
        $f = $this->file($id, $c, features::READ);
        if ($f->get_filesize() > settings::max_file_size()) {
            throw api_exception::make(413, 'too_large', settings::max_file_size() / 1048576);
        }
        $content = $f->get_content();
        if ($download) {
            return new binary_result($content, $f->get_mimetype(), $f->get_filename());
        }
        $text = str_starts_with((string) $f->get_mimetype(), 'text/') || in_array($f->get_mimetype(), ['application/json',
            'application/xml', 'image/svg+xml', 'application/javascript'], true);
        if ($text && mb_check_encoding($content, 'UTF-8')) {
            return self::export($f) + ['encoding' => 'text', 'content' => $content];
        }
        return self::export($f) + ['encoding' => 'base64', 'content_base64' => base64_encode($content)];
    }

    /**
     * Create or replace a file.
     *
     * @param array $p
     * @param caller $c
     * @return array
     */
    private function write(array $p, caller $c): array {
        global $CFG;
        $context = $this->context((int) $p['contextid'], $c);
        $component = clean_param($p['component'], PARAM_COMPONENT);
        $filearea = clean_param($p['filearea'], PARAM_AREA);
        $this->check_area($c, $component, $filearea, features::WRITE);
        $filepath = (string) ($p['filepath'] ?? '/');
        if (
            $filepath === '' || $filepath[0] !== '/' || substr($filepath, -1) !== '/' || str_contains($filepath, '..')
                || clean_param($filepath, PARAM_PATH) !== $filepath
        ) {
            throw api_exception::make(400, 'invalid_parameter', (object) ['name' => 'filepath', 'type' => '/folder/']);
        }
        $filename = clean_param($p['filename'], PARAM_FILE);
        if ($filename === '' || $filename !== $p['filename']) {
            throw api_exception::make(400, 'invalid_parameter', (object) ['name' => 'filename', 'type' => 'file name']);
        }
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        require_once($CFG->libdir . '/filelib.php');
        $mimetype = (string) mimeinfo('type', $filename);
        if (
            in_array($ext, self::BLOCKED_EXTENSIONS, true) || str_starts_with($filename, '.')
                || in_array($mimetype, ['text/html', 'application/xhtml+xml', 'application/javascript', 'text/javascript',
                    'application/x-javascript', 'application/xml', 'text/xml'], true)
        ) {
            throw api_exception::make(415, 'file_type_blocked', $ext);
        }
        if (isset($p['content_base64'])) {
            $content = base64_decode((string) $p['content_base64'], true);
            if ($content === false) {
                throw api_exception::make(400, 'invalid_parameter', (object) ['name' => 'content_base64', 'type' => 'base64']);
            }
        } else if (isset($p['content'])) {
            $content = (string) $p['content'];
        } else {
            throw api_exception::make(400, 'missing_parameter', 'content');
        }
        if (strlen($content) > settings::max_file_size()) {
            throw api_exception::make(413, 'too_large', settings::max_file_size() / 1048576);
        }
        if (($ext === 'svg' || $mimetype === 'image/svg+xml') && preg_match(self::UNSAFE_SVG, $content)) {
            throw api_exception::make(415, 'unsafe_svg');
        }
        $itemid = (int) ($p['itemid'] ?? 0);
        $fs = get_file_storage();
        $existing = $fs->get_file($context->id, $component, $filearea, $itemid, $filepath, $filename);
        if ($existing && empty($p['overwrite'])) {
            throw api_exception::make(409, 'file_exists');
        }
        if ($c->dryrun) {
            return self::preview($c, ['action' => $existing ? 'replace' : 'create', 'contextid' => (int) $context->id,
                'component' => $component, 'filearea' => $filearea, 'itemid' => $itemid, 'filepath' => $filepath,
                'filename' => $filename, 'bytes' => strlen($content)]);
        }
        if ($existing) {
            $existing->delete();
        }
        $file = $fs->create_file_from_string(['contextid' => $context->id, 'component' => $component, 'filearea' => $filearea,
            'itemid' => $itemid, 'filepath' => $filepath, 'filename' => $filename, 'userid' => $c->userid], $content);
        if ($context->contextlevel == CONTEXT_MODULE || $context->contextlevel == CONTEXT_COURSE) {
            $courseid = $context->get_course_context()->instanceid;
            rebuild_course_cache($courseid, true);
        }
        return self::export($file) + ['replaced' => (bool) $existing];
    }

    /**
     * Delete a file.
     *
     * @param int $id
     * @param caller $c
     * @return array
     */
    private function delete(int $id, caller $c): array {
        $f = $this->file($id, $c, features::MODIFY);
        $info = self::export($f);
        if ($c->dryrun) {
            return self::preview($c, ['action' => 'delete', 'file' => $info]);
        }
        $f->delete();
        return ['deleted' => $info];
    }
}
