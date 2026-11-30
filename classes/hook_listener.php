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
     * to append custom elements, including the Rate Limit configuration.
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

        // Rate Limit Settings (For Service).
        $services = \aiprovider_datacurso\provider::get_services();
        \core_collator::asort_array_of_arrays_by_key($services, 'name');

        // Saved config of the instance being edited (empty for a new one): the hook does not receive it.
        $config = self::get_edited_instance_config();

        foreach ($services as $service) {
            $sid = $service['id'];
            $sname = $service['name'];

            // Service Header for Rate Limit section.
            $mform->addElement(
                'header',
                "ratelimit_{$sid}_header",
                format_string($sname)
            );

            // Generic Rate Limit fields (Enabled, Limit, Window).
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
            // The credit budget enforced per window comes from the catalogue (e.g. 2000 credits
            // for local_coursegen) -- it belongs on the "limit" field, not the window length.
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

            // Time window: value and unit grouped under a single label with one help button,
            // mirroring the 4.5 configuration form. Element names are kept flat (no group
            // prefix) so the stored instance config keys stay ratelimit_{sid}_window_value/_unit.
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
            // Window length defaults to "1 hour", mirroring 4.5's config_form::current_data().
            $mform->setDefault("ratelimit_{$sid}_window_value", 1);
            $mform->setDefault("ratelimit_{$sid}_window_unit", 'hours');
            $mform->addHelpButton("ratelimit_{$sid}_window", 'ratelimit_window', 'aiprovider_datacurso');
            $mform->hideIf("ratelimit_{$sid}_window", "ratelimit_{$sid}_enable", 'eq', 0);

            self::add_credit_per_action_fields($mform, $sid, $config);

            if (\aiprovider_datacurso\local\request_limiter::is_supported($sid)) {
                self::add_request_limit_fields($mform, $sid);
            }
        }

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
     * The saved value of each action, then the catalogue default. For Jedomi, a saved
     * `ratelimit_local_jedomi_credit_default` (saved while Jedomi had a single action) prefills every
     * action before the catalogue, as provider::get_credit_for_action() does, so saving the form keeps
     * that value on every action instead of the catalogue defaults.
     *
     * @param string $sid Service identifier.
     * @param array $config Saved instance config, keyed by setting name.
     * @return array<string, int> Action key => credits.
     */
    public static function get_credit_defaults(string $sid, array $config): array {
        $legacy = $sid === 'local_jedomi' ? ($config["ratelimit_{$sid}_credit_default"] ?? null) : null;

        $credits = [];
        foreach (\aiprovider_datacurso\provider::get_actions_for_service($sid) as $action) {
            $key = $action['key'];
            $credits[$key] = (int) ($config["ratelimit_{$sid}_credit_{$key}"] ?? $legacy ?? $action['default']);
        }
        return $credits;
    }

    /**
     * Add the "Credits per action" block for a service: a bold title and description,
     * then one PARAM_INT text field per action of the service (flat-keyed per D1:
     * `ratelimit_{sid}_credit_{actionkey}`), each with a help button and prefilled
     * from get_credit_defaults(), hidden together with the rest of the service's
     * rate-limit fields when the service is disabled.
     *
     * @param \MoodleQuickForm $mform
     * @param string $sid Service identifier.
     * @param array $config Saved config of the edited instance, empty for a new one.
     */
    private static function add_credit_per_action_fields(\MoodleQuickForm $mform, string $sid, array $config): void {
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

            // Core's ai_provider_form has no server-side validation() seam for hook-added
            // fields (unlike 4.5's config_form::validation()), so credits-per-action must be
            // validated client-side, mirroring the 4.5 form's "positive integer" check.
            $mform->addRule($field, get_string('err_positiveint', 'form'), 'regex', '/^[1-9]\d*$/', 'client');
        }
    }

    /**
     * Add the request limit of a service: enable, requests per window and window.
     *
     * Unlike the credit limit, which the Datacurso service counts, this limit is counted by Moodle before each
     * request is sent ({@see \aiprovider_datacurso\local\request_limiter}); the values never leave Moodle. They are
     * stored in the instance config as `ratelimit_{sid}_requests_enable|limit|window_value|window_unit`. Only the
     * services in request_limiter::SUPPORTED_SERVICES get these fields.
     *
     * The core instance form has no server-side validation seam for hook-added fields, so "at least 1" is
     * validated in the browser and normalised again when the settings are read
     * ({@see \aiprovider_datacurso\local\limit_settings::get_request_settings()}).
     *
     * @param \MoodleQuickForm $mform
     * @param string $sid Service identifier.
     */
    private static function add_request_limit_fields(\MoodleQuickForm $mform, string $sid): void {
        $prefix = "ratelimit_{$sid}_requests";

        $mform->addElement(
            'static',
            "{$prefix}_head",
            \html_writer::tag(
                'strong',
                get_string('pluginsettings_requestlimit_heading', 'aiprovider_datacurso'),
                ['class' => 'h5']
            ),
            \html_writer::tag(
                'span',
                get_string('pluginsettings_requestlimit_desc', 'aiprovider_datacurso'),
                ['class' => 'text-muted']
            )
        );

        $mform->addElement(
            'advcheckbox',
            "{$prefix}_enable",
            get_string('requestlimit_enable', 'aiprovider_datacurso')
        );
        $mform->setType("{$prefix}_enable", PARAM_BOOL);
        $mform->addHelpButton("{$prefix}_enable", 'requestlimit_enable', 'aiprovider_datacurso');

        $mform->addElement(
            'text',
            "{$prefix}_limit",
            get_string('requestlimit_limit', 'aiprovider_datacurso'),
            ['size' => 10]
        );
        $mform->setType("{$prefix}_limit", PARAM_INT);
        $mform->setDefault("{$prefix}_limit", \aiprovider_datacurso\local\limit_settings::DEFAULT_REQUEST_LIMIT);
        $mform->addHelpButton("{$prefix}_limit", 'requestlimit_limit', 'aiprovider_datacurso');
        $mform->addRule("{$prefix}_limit", get_string('err_positiveint', 'form'), 'regex', '/^[1-9]\d*$/', 'client');
        $mform->hideIf("{$prefix}_limit", "{$prefix}_enable", 'eq', 0);

        $options = [];
        foreach (\aiprovider_datacurso\local\limit_settings::UNITS as $unit) {
            $options[$unit] = get_string($unit);
        }
        $window = [
            $mform->createElement('text', "{$prefix}_window_value", '', ['size' => 5]),
            $mform->createElement('select', "{$prefix}_window_unit", '', $options),
        ];
        $mform->addGroup($window, "{$prefix}_window", get_string('requestlimit_window', 'aiprovider_datacurso'), ' ', false);
        $mform->setType("{$prefix}_window_value", PARAM_INT);
        $mform->setType("{$prefix}_window_unit", PARAM_ALPHANUMEXT);
        $mform->setDefault("{$prefix}_window_value", 1);
        $mform->setDefault("{$prefix}_window_unit", 'hours');
        $mform->addHelpButton("{$prefix}_window", 'requestlimit_window', 'aiprovider_datacurso');
        $mform->hideIf("{$prefix}_window", "{$prefix}_enable", 'eq', 0);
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
