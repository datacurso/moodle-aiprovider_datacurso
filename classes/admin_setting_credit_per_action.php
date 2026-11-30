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
use aiprovider_datacurso\provider;

/**
 * Estimated credits of each action of a service: one number per action, stored as a JSON map.
 *
 * Stores `{"<action key>": int}` in `ratelimit_{service}_creditperaction`, the map the credit limit has always
 * used. Without a stored value it shows the catalog defaults of the service.
 *
 * @package    aiprovider_datacurso
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class admin_setting_credit_per_action extends \admin_setting {
    /** @var string Service whose actions are listed. */
    private string $serviceid;

    /**
     * Constructor.
     *
     * @param string $name Unique setting name.
     * @param string|\lang_string $visiblename Label.
     * @param string|\lang_string $description Description.
     * @param string $serviceid Service whose actions are listed.
     */
    public function __construct($name, $visiblename, $description, string $serviceid) {
        $this->serviceid = $serviceid;
        parent::__construct($name, $visiblename, $description, '');
    }

    #[\Override]
    public function get_setting() {
        return limit_settings::get_credit_settings($this->serviceid)['credit'];
    }

    #[\Override]
    public function write_setting($data) {
        if (!is_array($data)) {
            return get_string('error_positivevalue', 'aiprovider_datacurso');
        }
        $map = [];
        foreach (array_column(provider::get_actions_for_service($this->serviceid), 'key') as $key) {
            if (!isset($data[$key])) {
                continue;
            }
            if (!is_numeric($data[$key]) || (int) $data[$key] < 0) {
                return get_string('error_positivevalue', 'aiprovider_datacurso');
            }
            $map[$key] = (int) $data[$key];
        }
        return $this->config_write($this->name, json_encode($map)) ? '' : get_string('errorsetting', 'admin');
    }

    #[\Override]
    public function output_html($data, $query = '') {
        global $OUTPUT;

        $data = is_array($data) ? $data : [];
        $element = '';
        foreach (provider::get_actions_for_service($this->serviceid) as $action) {
            $key = $action['key'];
            $input = $OUTPUT->render_from_template('core_admin/setting_configtext', (object) [
                'size' => 6,
                'id' => $this->get_id() . '_' . $key,
                'name' => $this->get_full_name() . '[' . $key . ']',
                'value' => $data[$key] ?? '',
                'forceltr' => true,
                'readonly' => $this->is_readonly(),
                'data' => [],
                'maxcharacter' => false,
            ]);
            $element .= \html_writer::div(
                \html_writer::tag('label', (string) $action['name'], ['for' => $this->get_id() . '_' . $key]) . ' ' . $input
            );
        }

        return format_admin_setting($this, $this->visiblename, $element, $this->description, true, '', '', $query);
    }
}
