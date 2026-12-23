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
 * Secrets stay on the site: values of keys that name a password, a key or a token are replaced, and every secret
 * value the site holds is taken out of a response wherever it appears.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class secret_mask {
    /** @var string What a secret is replaced with. */
    public const MASK = '********';

    /** @var string Names that hold a secret. */
    public const SECRET_NAME = '/(pass(word|wd|phrase)?$|password|secret|token|api_?key|private_?key|privkey|salt|credential|'
        . 'auth_?key|signature|bearer|^key$|sesskey|cookie|pass$|access_?key|data_?key|license_?key|licence_?key|'
        . 'map_?key|consumer_?key|shared_?key)/i';

    /** @var string[]|null Secret values of this site, longest first. */
    private static ?array $values = null;

    /**
     * Whether a name holds a secret.
     *
     * @param string $name
     * @return bool
     */
    public static function is_secret_name(string $name): bool {
        return (bool) preg_match(self::SECRET_NAME, $name);
    }

    /**
     * Replace the values of secret keys, recursively.
     *
     * @param mixed $data
     * @return mixed
     */
    public static function mask(mixed $data): mixed {
        if ($data instanceof binary_result) {
            return $data;
        }
        if (is_object($data)) {
            $data = (array) $data;
        }
        if (!is_array($data)) {
            return $data;
        }
        foreach ($data as $k => $v) {
            if (is_string($k) && self::is_secret_name($k) && (is_scalar($v) && (string) $v !== '')) {
                $data[$k] = self::MASK;
            } else if (is_array($v) || is_object($v)) {
                $data[$k] = self::mask($v);
            }
        }
        return $data;
    }

    /**
     * Every secret value this site holds (database password, salts, passwords and keys of plugin settings).
     *
     * @return string[]
     */
    public static function site_values(): array {
        global $CFG, $DB;
        if (self::$values !== null) {
            return self::$values;
        }
        $values = [];
        foreach (
            ['dbpass', 'passwordsaltmain', 'smtppass', 'proxypassword', 'cronremotepassword', 'recaptchaprivatekey',
                'sitesecret', 'supportsecret'] as $name
        ) {
            if (!empty($CFG->$name) && is_string($CFG->$name)) {
                $values[] = $CFG->$name;
            }
        }
        foreach ((array) ($CFG->passwordsaltalt1 ?? []) as $v) {
            $values[] = (string) $v;
        }
        try {
            foreach (
                $DB->get_records_select(
                    'config',
                    $DB->sql_like('name', ':a', false) . ' OR ' . $DB->sql_like('name', ':b', false)
                    . ' OR ' . $DB->sql_like('name', ':c', false) . ' OR ' . $DB->sql_like('name', ':d', false),
                    ['a' => '%pass%', 'b' => '%secret%', 'c' => '%key%', 'd' => '%token%'],
                    '',
                    'id, name, value'
                ) as $r
            ) {
                if (self::is_secret_name($r->name)) {
                    $values[] = (string) $r->value;
                }
            }
            foreach (
                $DB->get_records_select(
                    'config_plugins',
                    $DB->sql_like('name', ':a', false) . ' OR '
                    . $DB->sql_like('name', ':b', false) . ' OR ' . $DB->sql_like('name', ':c', false) . ' OR '
                    . $DB->sql_like('name', ':d', false),
                    ['a' => '%pass%', 'b' => '%secret%', 'c' => '%key%', 'd' => '%token%'],
                    '',
                    'id, name, value'
                ) as $r
            ) {
                if (self::is_secret_name($r->name)) {
                    $values[] = (string) $r->value;
                }
            }
        } catch (\Throwable $e) {
            // The masking of keys still applies.
            debugging($e->getMessage(), DEBUG_DEVELOPER);
        }
        // Short values would hide ordinary words; they are masked by their key only.
        $values = array_values(array_unique(array_filter($values, fn($v) => \core_text::strlen($v) >= 8)));
        usort($values, fn($a, $b) => strlen($b) <=> strlen($a));
        return self::$values = $values;
    }

    /**
     * Forget the cached secret values (after a setting changed, and in tests).
     */
    public static function reset(): void {
        self::$values = null;
    }

    /**
     * Take every secret value of the site out of a text.
     *
     * @param string $text
     * @return string
     */
    public static function redact_text(string $text): string {
        foreach (self::site_values() as $v) {
            if (str_contains($text, $v)) {
                $text = str_replace($v, self::MASK, $text);
            }
        }
        return $text;
    }

    /**
     * Take every secret value of the site out of a response, recursively.
     *
     * @param mixed $data
     * @return mixed
     */
    public static function redact(mixed $data): mixed {
        if ($data instanceof binary_result) {
            return new binary_result(self::redact_binary($data), $data->mimetype, $data->filename);
        }
        if (is_string($data)) {
            return self::redact_text($data);
        }
        if (is_object($data)) {
            $data = (array) $data;
        }
        if (is_array($data)) {
            foreach ($data as $k => $v) {
                $data[$k] = self::redact($v);
            }
        }
        return $data;
    }

    /**
     * Text files are redacted; other files are sent as they are.
     *
     * @param binary_result $file
     * @return string
     */
    private static function redact_binary(binary_result $file): string {
        if (
            str_starts_with($file->mimetype, 'text/') || in_array($file->mimetype, ['application/json', 'application/xml',
                'application/javascript', 'image/svg+xml'], true)
        ) {
            return self::redact_text($file->content);
        }
        return $file->content;
    }
}
