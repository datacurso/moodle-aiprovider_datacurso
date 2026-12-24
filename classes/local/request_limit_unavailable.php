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
 * A service answered 503 because its request limit could not decide, so it refused the request before any work.
 *
 * It has its own error code, with the string of the same name, so every layer that rebuilds the text from the error code
 * (the AJAX web service layer, for one) shows the dedicated text and not the generic HTTP error. When the service sent a
 * message, it is kept as the message of the exception.
 *
 * @package    aiprovider_datacurso
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class request_limit_unavailable extends \moodle_exception {
    /**
     * Constructor.
     *
     * @param string|null $message Text to show instead of the generic HTTP error, for example the one of the service.
     */
    public function __construct(?string $message = null) {
        parent::__construct('request_limit_unavailable', 'aiprovider_datacurso');
        if ($message !== null) {
            $this->message = $message;
        }
    }
}
