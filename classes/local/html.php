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
 * @copyright  2026 Abo Arken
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
        self::check_formats($data);
        foreach ($fields as $f) {
            if (isset($data[$f])) {
                $data[$f] = self::clean($data[$f]);
                // A text that was cleaned as HTML is stored as HTML: the format it had before may be Markdown.
                $hasformat = in_array($f, ['summary', 'description'], true);
                if ($hasformat && !isset($data[$f . 'format']) && !settings::unfiltered_html()) {
                    $data[$f . 'format'] = FORMAT_HTML;
                }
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
        self::check_formats($data);
        foreach ($data as $k => $v) {
            $data[$k] = self::clean($v);
        }
        return $data;
    }

    /** @var int[] Text formats that keep the cleaning: Moodle auto-format, HTML and plain text. */
    public const FORMATS = [FORMAT_MOODLE, FORMAT_HTML, FORMAT_PLAIN];

    /**
     * The format of a text (summaryformat, introformat, contentformat…) must be one whose text the cleaning above
     * covers. Markdown is turned into HTML only when the page is shown, after the cleaning, so a Markdown link could
     * carry a script: it is refused unless unfiltered HTML is allowed.
     *
     * @param array $data
     */
    public static function check_formats(array $data): void {
        if (settings::unfiltered_html()) {
            return;
        }
        foreach ($data as $key => $value) {
            if (
                is_string($key) && preg_match('/.format$/', $key) && $value !== null && $value !== ''
                    // Moodle's format constants are strings ('0', '1', '2'): compare as numbers.
                    && (!is_numeric($value) || !in_array((int) $value, array_map('intval', self::FORMATS), true))
            ) {
                throw api_exception::make(400, 'invalid_parameter', (object) ['name' => $key,
                    'type' => '0 (Moodle), 1 (HTML) or 2 (plain text)']);
            }
        }
    }
}
