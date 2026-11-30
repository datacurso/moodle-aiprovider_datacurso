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

use aiprovider_datacurso\local\limit_settings;

/**
 * Window of a limit: a length of at least 1 and a unit (minutes, hours or days), stored as JSON.
 *
 * Stores `{"value": int, "unit": "minutes|hours|days"}`, as the plugin settings page does for the limits of the
 * suite plugins. Without a stored value it shows one hour.
 *
 * @package    aiprovider_datacurso
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class admin_setting_ratelimit_window extends admin_setting_duration_unit {
    /** @var array Allowed units and their language string ids. */
    protected array $units = [
        'minutes' => 'minutes',
        'hours' => 'hours',
        'days' => 'days',
    ];

    /**
     * Constructor.
     *
     * @param string $name Unique setting name.
     * @param string|\lang_string $visiblename Label.
     * @param string|\lang_string $description Description.
     */
    public function __construct($name, $visiblename, $description) {
        parent::__construct($name, $visiblename, $description, '');
    }

    #[\Override]
    public function get_setting() {
        $stored = $this->config_read($this->name);
        $window = json_decode((string) $stored, true);
        $value = is_array($window) && (int) ($window['value'] ?? 0) > 0 ? (int) $window['value'] : 1;
        $unit = is_array($window) && array_key_exists((string) ($window['unit'] ?? ''), $this->units)
            ? $window['unit'] : 'hours';
        return ['value' => $value, 'unit' => $unit];
    }

    #[\Override]
    public function validate($data) {
        $validunit = is_array($data) && array_key_exists((string) ($data['unit'] ?? ''), $this->units);
        if (!$validunit || (int) ($data['value'] ?? 0) < 1) {
            return get_string('error_positivevalue', 'aiprovider_datacurso');
        }
        return true;
    }

    #[\Override]
    public function write_setting($data) {
        $valid = $this->validate($data);
        if ($valid !== true) {
            return $valid;
        }
        $stored = limit_settings::encode_window((int) $data['value'], (string) $data['unit']);
        return $this->config_write($this->name, $stored) ? '' : get_string('errorsetting', 'admin');
    }
}
