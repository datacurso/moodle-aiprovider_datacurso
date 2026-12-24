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
 * A refusal of a service that has an error code of this plugin and may show the text the service gave.
 *
 * The error code stays the one the clients already handle; only the text can be the one of the answer (see
 * {@see service_refusal::get_message()}).
 *
 * @package    aiprovider_datacurso
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class service_refusal_error extends \moodle_exception {
    /**
     * Constructor.
     *
     * @param string $errorcode Error code, a string of this plugin.
     * @param string|null $message Text to show instead of the string of the error code, null to keep it.
     * @param mixed $a Value for the string of the error code.
     */
    public function __construct(string $errorcode, ?string $message = null, mixed $a = null) {
        parent::__construct($errorcode, 'aiprovider_datacurso', '', $a);
        if ($message !== null) {
            $this->message = $message;
        }
    }
}
