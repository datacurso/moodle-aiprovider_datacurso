<?php
// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace aiprovider_datacurso\local;

/**
 * A request was refused, before anything was sent, because the user reached the request limit.
 *
 * It is a moodle_exception with the error code `error_ratelimit_exceeded`, the same one the service gives when its
 * credit limit is exceeded, so a plugin that already handles that error handles this one. Unlike that one it also
 * carries the moment the user may try again as a number, so a plugin can wait for it instead of retrying.
 *
 * @package    aiprovider_datacurso
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class request_limit_exceeded extends \moodle_exception {
    /** @var int Moment (unix time) the user may try again. */
    public readonly int $resetat;

    /**
     * Constructor.
     *
     * @param int $resetat Moment (unix time) the user may try again.
     * @param string $errorcode Error code, a string of this plugin that may take the moment to try again.
     * @param string|null $message Text to show instead of the one of the error code, for example the one of the service.
     */
    public function __construct(int $resetat, string $errorcode = 'error_ratelimit_exceeded', ?string $message = null) {
        $this->resetat = $resetat;
        parent::__construct(
            $errorcode,
            'aiprovider_datacurso',
            '',
            userdate($resetat, get_string('strftimedatetime', 'langconfig'))
        );
        if ($message !== null) {
            $this->message = $message;
        }
    }
}
