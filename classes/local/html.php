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

namespace local_sitemanager\local;

/**
 * HTML written through the API. Moodle shows descriptions and activity texts without cleaning them, because it
 * trusts the teachers who write them. The assistant is not trusted that way: its HTML is cleaned (scripts, event
 * handlers, frames and the like are taken out) unless the administrator turned on "Allow unfiltered HTML".
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class html {
    /**
     * Clean a text that may hold HTML.
     *
     * @param mixed $text
     * @return mixed The cleaned text (other types are returned as they are)
     */
    public static function clean(mixed $text): mixed {
        if (!is_string($text) || $text === '' || settings::unfiltered_html()) {
            return $text;
        }
        // Text without a tag cannot hold markup.
        if (!str_contains($text, '<')) {
            return $text;
        }
        return clean_text($text, FORMAT_HTML);
    }

    /**
     * Clean chosen fields of a record.
     *
     * @param array $data
     * @param string[] $fields
     * @return array
     */
    public static function clean_fields(array $data, array $fields): array {
        foreach ($fields as $f) {
            if (isset($data[$f])) {
                $data[$f] = self::clean($data[$f]);
            }
        }
        return $data;
    }

    /**
     * Clean every text value of a record (the columns of an activity's own table).
     *
     * @param array $data
     * @return array
     */
    public static function clean_all(array $data): array {
        foreach ($data as $k => $v) {
            $data[$k] = self::clean($v);
        }
        return $data;
    }
}
