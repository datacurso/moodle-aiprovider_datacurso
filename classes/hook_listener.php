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

use core_ai\hook\after_ai_provider_form_hook;
use core_ai\hook\after_ai_action_settings_form_hook;

/**
 * Hook listener for the Datacurso AI Provider.
 *
 * @package     aiprovider_datacurso
 * @copyright   2025 Industria Elearning
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class hook_listener {
    /**
     * Extend the AI provider configuration form for Datacurso.
     *
     * This method is triggered by the hook after_ai_provider_form_hook
     * to append custom elements: the license key, pointers to the pages where the limits are edited and, in hidden
     * fields, the saved limits, so that saving the form keeps them.
     *
     * @param after_ai_provider_form_hook $hook The hook object containing the form instance.
     */
    public static function set_form_definition_for_aiprovider_datacurso(after_ai_provider_form_hook $hook): void {
        global $PAGE;

        if ($hook->plugin !== 'aiprovider_datacurso') {
            return;
        }

        $mform = $hook->mform;

        // License Key and Warning (Unchanged from original).
        $mform->addElement(
            'passwordunmask',
            'licensekey',
            get_string('licensekey', 'aiprovider_datacurso'),
            ['size' => 50]
        );
        $mform->addHelpButton('licensekey', 'licensekey', 'aiprovider_datacurso');
        $mform->addRule('licensekey', get_string('required'), 'required', null, 'client');

        $mform->addElement(
            'static',
            'warningconfig_instance',
            '',
            \html_writer::div(
                get_string('warningconfig_instance', 'aiprovider_datacurso'),
                'alert alert-warning'
            )
        );

        // The limits of each suite plugin, and the credit limit of the provider's own text and image actions, are
        // edited on their settings pages (plugins list), as on the 4.5 line. The instance form only keeps the license
        // key and carries the saved limits along.
        $mform->addElement(
            'static',
            'ratelimits_moved',
            get_string('ratelimits_heading', 'aiprovider_datacurso'),
            get_string('ratelimits_moved_desc', 'aiprovider_datacurso', (object) [
                'url' => (new \moodle_url('/ai/provider/datacurso/admin/report_sections.php', ['tab' => 'pluginslist']))->out(),
            ])
        );
        $mform->addElement(
            'static',
            'providerlimits_moved',
            get_string('providerlimits_heading', 'aiprovider_datacurso'),
            get_string('providerlimits_moved_desc', 'aiprovider_datacurso', (object) [
                'url' => \aiprovider_datacurso\local\provider_settings::get_settings_url()->out(),
            ])
        );

        // Saved config of the instance being edited (empty for a new one): the hook does not receive it.
        self::add_preserved_limit_fields($mform, self::get_edited_instance_config());

        $mform->addElement(
            'header',
            'connection_header',
            get_string('connection', 'aiprovider_datacurso')
        );

        $PAGE->requires->js_call_amd('aiprovider_datacurso/hiden_fields', 'init');
    }

    /**
     * Saved config of the Datacurso provider instance the form edits.
     *
     * core_ai\form\ai_provider_form dispatches after_ai_provider_form_hook before it calls set_data() and
     * the hook does not carry the instance, so it is read from the "id" parameter of ai/configure.php.
     * Anything that is not an existing Datacurso instance (a new instance, another provider) gives [].
     *
     * @return array Saved instance config, keyed by setting name.
     */
    private static function get_edited_instance_config(): array {
        $id = optional_param('id', 0, PARAM_INT);
        if ($id <= 0) {
            return [];
        }

        $record = \core\di::get(\core_ai\manager::class)->get_provider_record(['id' => $id]);
        if (!$record || $record->provider !== \aiprovider_datacurso\provider::class) {
            return [];
        }

        $config = json_decode((string) $record->config, true);
        return is_array($config) ? $config : [];
    }

    /**
     * Values the credits-per-action fields of a service are prefilled with.
     *
     * Kept for backwards compatibility of external callers; the rule lives in {@see \aiprovider_datacurso\local\limit_settings}.
     *
     * @param string $sid Service identifier.
     * @param array $config Saved instance config, keyed by setting name.
     * @return array<int|string, int> Action key => credits.
     */
    public static function get_credit_defaults(string $sid, array $config): array {
        return \aiprovider_datacurso\local\limit_settings::get_credit_defaults($sid, $config);
    }

    /**
     * Carry the saved limits of the suite plugins and of the provider's own actions in hidden fields.
     *
     * ai/configure.php stores exactly the submitted fields as the config of the instance, so without these fields
     * saving the instance form (to change the license key, say) would erase the limits that are edited on the
     * settings page of each plugin and of the provider itself (plugins list). Every saved `ratelimit_*` key gets a
     * hidden field, the provider's own `ratelimit_aiprovider_datacurso_*` keys included; core's set_data() fills them
     * with the saved values. Only keys that are already saved get a field, so a new instance keeps the catalogue
     * defaults.
     *
     * @param \MoodleQuickForm $mform
     * @param array $config Saved config of the edited instance, empty for a new one.
     */
    private static function add_preserved_limit_fields(\MoodleQuickForm $mform, array $config): void {
        foreach (array_keys($config) as $name) {
            if (!is_string($name) || !preg_match('/^ratelimit_[a-z0-9_]+$/', $name)) {
                continue;
            }
            if ($mform->elementExists($name)) {
                continue;
            }
            $mform->addElement('hidden', $name);
            $mform->setType($name, PARAM_RAW);
        }
    }

    /**
     * Extend the AI action settings form for Datacurso.
     *
     * @param after_ai_action_settings_form_hook $hook
     */
    public static function set_model_form_definition_for_aiprovider_datacurso(after_ai_action_settings_form_hook $hook): void {
        if ($hook->plugin !== 'aiprovider_datacurso') {
            return;
        }

        $mform = $hook->mform;

        if (isset($mform->_elementIndex['modeltemplate'])) {
            $model = $mform->getElementValue('modeltemplate');

            if (is_array($model)) {
                $model = $model[0];
            }
        }
    }
}
