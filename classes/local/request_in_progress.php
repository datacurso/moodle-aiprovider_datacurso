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
 * A request was refused, before anything was sent, because the user already has one of the same plugin in flight.
 *
 * It is a request_limit_exceeded, so a plugin that handles a refusal of the request limit handles this one too; its
 * error code and message are its own, and the moment to try again is a few seconds away.
 *
 * @package    aiprovider_datacurso
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class request_in_progress extends request_limit_exceeded {
    /**
     * Constructor.
     *
     * @param int $resetat Moment (unix time) the user may try again.
     * @param string|null $message Text to show instead of the usual one, for example the one of the service.
     */
    public function __construct(int $resetat, ?string $message = null) {
        parent::__construct($resetat, 'error_request_in_progress', $message);
    }
}
