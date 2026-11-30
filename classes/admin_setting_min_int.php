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

namespace aiprovider_datacurso;

/**
 * Integer setting with a minimum value (for example a request limit that must be at least 1).
 *
 * @package    aiprovider_datacurso
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class admin_setting_min_int extends \admin_setting_configtext {
    /** @var int Smallest accepted value. */
    private int $minimum;

    /**
     * Constructor.
     *
     * @param string $name Unique setting name.
     * @param string|\lang_string $visiblename Label.
     * @param string|\lang_string $description Description.
     * @param int $defaultsetting Default value.
     * @param int $minimum Smallest accepted value.
     */
    public function __construct($name, $visiblename, $description, int $defaultsetting, int $minimum) {
        $this->minimum = $minimum;
        parent::__construct($name, $visiblename, $description, $defaultsetting, PARAM_INT);
    }

    #[\Override]
    public function validate($data) {
        $valid = parent::validate($data);
        if ($valid !== true) {
            return $valid;
        }
        return (int) $data >= $this->minimum ? true : get_string('error_positivevalue', 'aiprovider_datacurso');
    }
}
