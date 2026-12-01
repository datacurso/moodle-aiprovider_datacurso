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
     * to append custom elements: the license key and the limits of the provider's own actions.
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

        // The limits of each suite plugin are edited on the settings page of the plugin (plugins list), as on the
        // 4.5 line. Only the provider's own text and image actions are limited here, next to the license key.
        $mform->addElement(
            'static',
            'ratelimits_moved',
            get_string('ratelimits_heading', 'aiprovider_datacurso'),
            get_string('ratelimits_moved_desc', 'aiprovider_datacurso', (object) [
                'url' => (new \moodle_url('/ai/provider/datacurso/admin/report_sections.php', ['tab' => 'pluginslist']))->out(),
            ])
        );

        // Saved config of the instance being edited (empty for a new one): the hook does not receive it.
        $config = self::get_edited_instance_config();
        self::add_own_limit_fields($mform, $config);
        self::add_preserved_limit_fields($mform, $config);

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
     * Kept for the callers of the instance form; the rule lives in {@see \aiprovider_datacurso\local\limit_settings}.
     *
     * @param string $sid Service identifier.
     * @param array $config Saved instance config, keyed by setting name.
     * @return array<int|string, int> Action key => credits.
     */
    public static function get_credit_defaults(string $sid, array $config): array {
        return \aiprovider_datacurso\local\limit_settings::get_credit_defaults($sid, $config);
    }

    /**
     * Add the credit limit of the provider's own text and image actions: enable, limit, window and credits per action.
     *
     * These are the only limits left in the instance form, the equivalent of the limits the 4.5 line keeps next to the
     * license key. Element names stay flat so the stored instance config keys are `ratelimit_{sid}_enable`, `_limit`,
     * `_window_value`, `_window_unit` and `_credit_{actionkey}`.
     *
     * Core's ai_provider_form has no server-side validation() seam for hook-added fields, so the numbers are
     * validated in the browser and normalised again when the settings are read.
     *
     * @param \MoodleQuickForm $mform
     * @param array $config Saved config of the edited instance, empty for a new one.
     */
    private static function add_own_limit_fields(\MoodleQuickForm $mform, array $config): void {
        $sid = 'aiprovider_datacurso';

        $mform->addElement('header', "ratelimit_{$sid}_header", get_string('providerlimits_heading', 'aiprovider_datacurso'));

        $mform->addElement(
            'advcheckbox',
            "ratelimit_{$sid}_enable",
            get_string('ratelimit_enable', 'aiprovider_datacurso'),
            get_string('ratelimit_enable_desc', 'aiprovider_datacurso')
        );
        $mform->setType("ratelimit_{$sid}_enable", PARAM_BOOL);

        $mform->addElement(
            'text',
            "ratelimit_{$sid}_limit",
            get_string('ratelimit_limit', 'aiprovider_datacurso'),
            ['size' => 10]
        );
        $mform->setType("ratelimit_{$sid}_limit", PARAM_INT);
        // The credit budget enforced per window comes from the catalogue; it belongs on the "limit" field, not on the
        // window length.
        $mform->setDefault("ratelimit_{$sid}_limit", \aiprovider_datacurso\provider::get_default_window_limit($sid));
        $mform->addHelpButton("ratelimit_{$sid}_limit", 'ratelimit_limit', 'aiprovider_datacurso');
        $mform->hideIf("ratelimit_{$sid}_limit", "ratelimit_{$sid}_enable", 'eq', 0);

        $options = [
            'seconds' => get_string('seconds'),
            'minutes' => get_string('minutes'),
            'hours' => get_string('hours'),
            'days' => get_string('days'),
            'months' => get_string('months'),
            'years' => get_string('years'),
        ];
        $window = [
            $mform->createElement(
                'text',
                "ratelimit_{$sid}_window_value",
                get_string('ratelimit_window_value', 'aiprovider_datacurso'),
                ['size' => 5]
            ),
            $mform->createElement(
                'select',
                "ratelimit_{$sid}_window_unit",
                get_string('ratelimit_window_unit', 'aiprovider_datacurso'),
                $options
            ),
        ];
        $mform->addGroup(
            $window,
            "ratelimit_{$sid}_window",
            get_string('ratelimit_window', 'aiprovider_datacurso'),
            ' ',
            false
        );
        $mform->setType("ratelimit_{$sid}_window_value", PARAM_INT);
        $mform->setType("ratelimit_{$sid}_window_unit", PARAM_ALPHANUMEXT);
        $mform->setDefault("ratelimit_{$sid}_window_value", 1);
        $mform->setDefault("ratelimit_{$sid}_window_unit", 'hours');
        $mform->addHelpButton("ratelimit_{$sid}_window", 'ratelimit_window', 'aiprovider_datacurso');
        $mform->hideIf("ratelimit_{$sid}_window", "ratelimit_{$sid}_enable", 'eq', 0);

        $mform->addElement(
            'static',
            "ratelimit_{$sid}_creditperaction_head",
            \html_writer::tag(
                'strong',
                get_string('ratelimit_creditperaction', 'aiprovider_datacurso'),
                ['class' => 'h5']
            ),
            \html_writer::tag(
                'span',
                get_string('ratelimit_creditperaction_desc', 'aiprovider_datacurso'),
                ['class' => 'text-muted']
            )
        );
        $mform->hideIf("ratelimit_{$sid}_creditperaction_head", "ratelimit_{$sid}_enable", 'eq', 0);

        $defaults = self::get_credit_defaults($sid, $config);
        foreach (\aiprovider_datacurso\provider::get_actions_for_service($sid) as $action) {
            $key = $action['key'];
            $field = "ratelimit_{$sid}_credit_{$key}";

            $mform->addElement('text', $field, (string) $action['name'], ['size' => 10]);
            $mform->setType($field, PARAM_INT);
            $mform->setDefault($field, $defaults[$key]);
            $mform->addHelpButton($field, 'ratelimit_creditperaction', 'aiprovider_datacurso');
            $mform->hideIf($field, "ratelimit_{$sid}_enable", 'eq', 0);
            $mform->addRule($field, get_string('err_positiveint', 'form'), 'regex', '/^[1-9]\d*$/', 'client');
        }
    }

    /**
     * Carry the saved limits of the suite plugins in hidden fields.
     *
     * ai/configure.php stores exactly the submitted fields as the config of the instance, so without these fields
     * saving the instance form (to change the license key, say) would erase the limits that are edited on the
     * settings page of each plugin. Only keys that are already saved get a field, so a new instance keeps the
     * catalogue defaults.
     *
     * @param \MoodleQuickForm $mform
     * @param array $config Saved config of the edited instance, empty for a new one.
     */
    private static function add_preserved_limit_fields(\MoodleQuickForm $mform, array $config): void {
        // Fields of the provider's own actions are already visible in the form, children of a group included.
        $own = ['enable', 'limit', 'window_value', 'window_unit'];
        foreach (array_column(\aiprovider_datacurso\provider::get_actions_for_service('aiprovider_datacurso'), 'key') as $key) {
            $own[] = "credit_{$key}";
        }
        $visible = array_map(static fn(string $name): string => "ratelimit_aiprovider_datacurso_{$name}", $own);

        foreach (array_keys($config) as $name) {
            if (!is_string($name) || !preg_match('/^ratelimit_[a-z0-9_]+$/', $name)) {
                continue;
            }
            if (in_array($name, $visible, true) || $mform->elementExists($name)) {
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
