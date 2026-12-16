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
 * The answer of one action: an HTTP status, a JSON body (or a file) and headers.
 *
 * @package    local_sitemanager
 * @copyright  2026 Site Manager contributors
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class response {
    /**
     * Constructor.
     *
     * @param int $status
     * @param array|binary_result $body
     * @param string[] $headers
     */
    public function __construct(
        /** @var int HTTP status */
        public readonly int $status,
        /** @var array|binary_result Body */
        public readonly array|binary_result $body,
        /** @var string[] Headers */
        public readonly array $headers = []
    ) {
    }

    /**
     * Whether the action succeeded.
     *
     * @return bool
     */
    public function ok(): bool {
        return $this->status < 300;
    }
}
