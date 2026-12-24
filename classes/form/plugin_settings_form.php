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

namespace aiprovider_datacurso\form;

use aiprovider_datacurso\local\limit_consistency;
use aiprovider_datacurso\local\limit_settings;
use aiprovider_datacurso\local\plugin_settings;
use aiprovider_datacurso\local\plugin_settings_extension;
use aiprovider_datacurso\local\provider_settings;
use aiprovider_datacurso\local\request_limit_defaults;
use aiprovider_datacurso\local\service\site_config_service;
use aiprovider_datacurso\local\suite_plugins;
use aiprovider_datacurso\local\tenant_resolver;
use aiprovider_datacurso\provider;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * Settings of one suite plugin, or of the provider itself, in the provider (native moodleform).
 *
 * Every suite plugin gets, in this order: the "Enabled" field, its credit limit (enable, credits per window, window and
 * estimated credits per action), its request limit (enable, requests per window and window; on by default, with the
 * values of {@see request_limit_defaults}, until a choice is saved) and, when the plugin ships a settings extension
 * (`\<component>\aiprovider\settings_extension`), a section of its own with the fields, validation and saving of
 * that extension. The license key is not here: it lives only on the settings page of the provider itself.
 *
 * Two services have a request limit for each of two kinds of flow, so their page has two request limit sections: the
 * provider (text and summaries, images) and Course Creator AI (courses, activities). Each one is a counter, and the
 * fields of the additional counter carry its suffix (`requestlimit_image_limit`).
 *
 * The provider itself (`aiprovider_datacurso`, {@see provider_settings}) gets its credit limit and its request limit
 * (for the Moodle core AI actions), and only on the site scope: its license key lives on the main settings page, it has
 * no "Enabled" field (its switch in the plugins list changes the real state of the AI provider) and no extension. A
 * tenant keeps the provider's credit limit on its tenant configuration page.
 *
 * On Moodle Workplace the "Enabled" field and both limits are kept for the scope being edited (a tenant, or the site
 * default that every tenant without values of its own inherits). The fields of the extension are kept per site, so
 * they are only offered on the site default.
 *
 * Custom data: `component` (string), the Frankenstyle name of the plugin, which is also its service id, and
 * `tenantid` (int|null), the scope being edited (tenant_resolver::NO_TENANT for the site default, null for the
 * user's tenant).
 *
 * @package    aiprovider_datacurso
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class plugin_settings_form extends \moodleform {
    /**
     * Form definition: the component, "Enabled" (not for the provider), the two limits and the extension fields in
     * their own section.
     *
     * @return void
     */
    protected function definition(): void {
        $mform = $this->_form;

        $mform->addElement('hidden', 'component', $this->get_component());
        $mform->setType('component', PARAM_COMPONENT);

        if (!provider_settings::is_provider($this->get_component())) {
            $mform->addElement(
                'advcheckbox',
                'enabled',
                get_string('pluginsettings_enabled', 'aiprovider_datacurso'),
                get_string('pluginsettings_enabled_desc', 'aiprovider_datacurso')
            );
            $mform->setDefault('enabled', 1);
        }

        $this->add_credit_limit_fields($mform);
        foreach (request_limit_defaults::counters_of($this->get_component()) as $counterid) {
            $this->add_request_limit_fields($mform, $counterid);
        }

        $extension = $this->get_extension();
        if ($extension !== null) {
            // The extension fields get a section of their own, so they never fall inside the last limit section.
            $mform->addElement(
                'header',
                'extension_header',
                get_string('pluginsettings_extension_heading', 'aiprovider_datacurso', $this->get_plugin_name())
            );
            $mform->setExpanded('extension_header', true);
            $extension->add_fields($mform);
        }

        $this->add_action_buttons();
    }

    /**
     * Display name of the plugin whose settings the form edits.
     *
     * Suite plugins and the provider use the provider's strings; any other component its own `pluginname`, or the
     * component name when it has none.
     *
     * @return string
     */
    private function get_plugin_name(): string {
        $component = $this->get_component();
        if (suite_plugins::is_suite_plugin($component) || provider_settings::is_provider($component)) {
            return suite_plugins::get_display_name($component);
        }
        if (get_string_manager()->string_exists('pluginname', $component)) {
            return get_string('pluginname', $component);
        }
        return $component;
    }

    /**
     * Add the credit limit section: enable, credits per window, window and credits per action.
     *
     * @param \MoodleQuickForm $mform Form to add the fields to.
     * @return void
     */
    private function add_credit_limit_fields(\MoodleQuickForm $mform): void {
        $mform->addElement(
            'header',
            'creditlimit_header',
            get_string('pluginsettings_creditlimit_heading', 'aiprovider_datacurso')
        );
        $mform->setExpanded('creditlimit_header', true);
        $mform->addElement(
            'static',
            'creditlimit_desc',
            '',
            get_string('pluginsettings_creditlimit_desc', 'aiprovider_datacurso')
        );

        $mform->addElement('advcheckbox', 'creditlimit_enable', get_string('ratelimit_enable', 'aiprovider_datacurso'));
        $mform->setType('creditlimit_enable', PARAM_INT);
        $mform->addHelpButton('creditlimit_enable', 'ratelimit_enable', 'aiprovider_datacurso');

        $mform->addElement(
            'text',
            'creditlimit_limit',
            get_string('ratelimit_limit', 'aiprovider_datacurso'),
            ['size' => 8]
        );
        $mform->setType('creditlimit_limit', PARAM_INT);
        $mform->addHelpButton('creditlimit_limit', 'ratelimit_limit', 'aiprovider_datacurso');
        $mform->hideIf('creditlimit_limit', 'creditlimit_enable');

        $this->add_window_group($mform, 'creditlimit', 'ratelimit_window');

        $mform->addElement(
            'static',
            'creditperaction_head',
            \html_writer::tag('strong', get_string('ratelimit_creditperaction', 'aiprovider_datacurso'), ['class' => 'h5']),
            \html_writer::tag(
                'span',
                get_string('ratelimit_creditperaction_desc', 'aiprovider_datacurso'),
                ['class' => 'text-muted']
            )
        );
        $mform->hideIf('creditperaction_head', 'creditlimit_enable');
        foreach (provider::get_actions_for_service($this->get_component()) as $action) {
            $name = "creditperaction[{$action['key']}]";
            $mform->addElement('text', $name, (string) $action['name'], ['size' => 8]);
            $mform->setType($name, PARAM_INT);
            $mform->addHelpButton($name, 'ratelimit_creditperaction', 'aiprovider_datacurso');
            $mform->hideIf($name, 'creditlimit_enable');
        }
    }

    /**
     * Prefix of the fields of a counter: `requestlimit` for the main counter of the component, and the id of the
     * counter minus the component for the additional ones (`requestlimit_image`).
     *
     * @param string $counterid Counter id.
     * @param string $component Component the counter belongs to.
     * @return string
     */
    public static function request_field_prefix(string $counterid, string $component): string {
        return 'requestlimit' . substr($counterid, strlen($component));
    }

    /**
     * Add the request limit section of a counter: enable, requests per window and window.
     *
     * @param \MoodleQuickForm $mform Form to add the fields to.
     * @param string $counterid Counter id.
     * @return void
     */
    private function add_request_limit_fields(\MoodleQuickForm $mform, string $counterid): void {
        $component = $this->get_component();
        $prefix = self::request_field_prefix($counterid, $component);
        $extra = substr($counterid, strlen($component));

        $mform->addElement(
            'header',
            "{$prefix}_header",
            get_string('pluginsettings_requestlimit_heading' . $extra, 'aiprovider_datacurso')
        );
        $mform->setExpanded("{$prefix}_header", true);

        $default = request_limit_defaults::get($counterid);
        $defaulttext = get_string('requestlimit_defaultvalue', 'aiprovider_datacurso', (object) [
            'limit' => $default['limit'],
            'windowvalue' => $default['windowvalue'],
            'windowunit' => get_string($default['windowunit'], 'aiprovider_datacurso'),
        ]);
        $description = get_string('pluginsettings_requestlimit_desc', 'aiprovider_datacurso') . ' ' . $defaulttext;
        if (in_array($counterid, request_limit_defaults::FLOW_COUNTED, true)) {
            $description .= ' ' . get_string('pluginsettings_requestlimit_flows', 'aiprovider_datacurso');
        }
        if (in_array($counterid, request_limit_defaults::SERVICE_COUNTED, true)) {
            $description = get_string('pluginsettings_requestlimit_servicecounted', 'aiprovider_datacurso') . ' ' . $defaulttext;
        }
        $description .= ' ' . get_string('pluginsettings_requestlimit_servicemax', 'aiprovider_datacurso');
        $mform->addElement('static', "{$prefix}_desc", '', $description);

        $mform->addElement('advcheckbox', "{$prefix}_enable", get_string('requestlimit_enable', 'aiprovider_datacurso'));
        $mform->setType("{$prefix}_enable", PARAM_INT);
        $mform->addHelpButton("{$prefix}_enable", 'requestlimit_enable', 'aiprovider_datacurso');

        $mform->addElement(
            'text',
            "{$prefix}_limit",
            get_string('requestlimit_limit', 'aiprovider_datacurso'),
            ['size' => 8]
        );
        $mform->setType("{$prefix}_limit", PARAM_INT);
        $mform->addHelpButton("{$prefix}_limit", 'requestlimit_limit', 'aiprovider_datacurso');
        $mform->hideIf("{$prefix}_limit", "{$prefix}_enable");

        $this->add_window_group($mform, $prefix, 'requestlimit_window');

        $mform->addElement('advcheckbox', "{$prefix}_single", get_string('requestlimit_single', 'aiprovider_datacurso'));
        $mform->setType("{$prefix}_single", PARAM_INT);
        $mform->addHelpButton("{$prefix}_single", 'requestlimit_single', 'aiprovider_datacurso');
    }

    /**
     * Add a window (value and unit side by side) named `<prefix>_windowvalue` and `<prefix>_windowunit`.
     *
     * @param \MoodleQuickForm $mform Form to add the fields to.
     * @param string $prefix Field prefix, `creditlimit` or `requestlimit`.
     * @param string $stringid Label string, which also has the `_help` string.
     * @return void
     */
    private function add_window_group(\MoodleQuickForm $mform, string $prefix, string $stringid): void {
        $unitoptions = [];
        foreach (limit_settings::UNITS as $unit) {
            $unitoptions[$unit] = get_string($unit, 'aiprovider_datacurso');
        }
        $group = [
            $mform->createElement('text', "{$prefix}_windowvalue", '', ['size' => 6]),
            $mform->createElement('select', "{$prefix}_windowunit", '', $unitoptions),
        ];
        $mform->addGroup($group, "{$prefix}_windowgroup", get_string($stringid, 'aiprovider_datacurso'), ' ', false);
        $mform->setType("{$prefix}_windowvalue", PARAM_INT);
        $mform->addHelpButton("{$prefix}_windowgroup", $stringid, 'aiprovider_datacurso');
        $mform->hideIf("{$prefix}_windowgroup", "{$prefix}_enable");
    }

    /**
     * Validate the limits and, with the extension of the plugin if any, its fields.
     *
     * The credit limit may be 0 (unlimited) and its costs may be 0; the request limit and both windows need 1 or more.
     *
     * @param array $data Submitted data.
     * @param array $files Submitted files.
     * @return array<string, string> Errors keyed by element name.
     */
    public function validation($data, $files): array {
        $errors = parent::validation($data, $files);
        $invalid = get_string('error_positivevalue', 'aiprovider_datacurso');

        if (isset($data['creditlimit_limit']) && (int) $data['creditlimit_limit'] < 0) {
            $errors['creditlimit_limit'] = $invalid;
        }
        if (isset($data['creditlimit_windowvalue']) && (int) $data['creditlimit_windowvalue'] < 1) {
            $errors['creditlimit_windowgroup'] = $invalid;
        }
        foreach ((array) ($data['creditperaction'] ?? []) as $key => $value) {
            if ((int) $value < 0) {
                $errors["creditperaction[{$key}]"] = $invalid;
            }
        }
        foreach (request_limit_defaults::counters_of($this->get_component()) as $counterid) {
            $prefix = self::request_field_prefix($counterid, $this->get_component());
            if (isset($data["{$prefix}_limit"]) && (int) $data["{$prefix}_limit"] < 1) {
                $errors["{$prefix}_limit"] = $invalid;
            }
            if (isset($data["{$prefix}_windowvalue"]) && (int) $data["{$prefix}_windowvalue"] < 1) {
                $errors["{$prefix}_windowgroup"] = $invalid;
            }
        }

        $extension = $this->get_extension();
        if ($extension !== null) {
            $errors = array_merge($errors, $extension->validate($data));
        }
        return $errors;
    }

    /**
     * Component of the plugin whose settings the form edits.
     *
     * @return string
     */
    private function get_component(): string {
        return (string) ($this->_customdata['component'] ?? '');
    }

    /**
     * Settings extension of the plugin, or null when it has none or the scope is a tenant.
     *
     * @return plugin_settings_extension|null
     */
    private function get_extension(): ?plugin_settings_extension {
        $tenantid = $this->_customdata['tenantid'] ?? null;
        return self::scope_extension($this->get_component(), $tenantid === null ? null : (int) $tenantid);
    }

    /**
     * Settings extension used for a scope: the plugin's one on the site default, none on a tenant, and never one for
     * the provider itself.
     *
     * @param string $component Frankenstyle component name.
     * @param int|null $tenantid Scope; null is the tenant of the current user.
     * @return plugin_settings_extension|null
     */
    private static function scope_extension(string $component, ?int $tenantid): ?plugin_settings_extension {
        if (provider_settings::is_provider($component)) {
            return null;
        }
        if (plugin_settings::resolve_tenant($tenantid) !== tenant_resolver::NO_TENANT) {
            return null;
        }
        return plugin_settings::get_extension($component);
    }

    /**
     * Stop unless the component is one of the suite plugins or the provider itself, the only components with a
     * settings page.
     *
     * @param string $component Frankenstyle component name.
     * @return void
     * @throws \moodle_exception When the component is not in the list.
     */
    public static function require_suite_plugin(string $component): void {
        if (!suite_plugins::is_suite_plugin($component) && !provider_settings::is_provider($component)) {
            throw new \moodle_exception('invalidsuiteplugin', 'aiprovider_datacurso', '', s($component));
        }
    }

    /**
     * Values that prefill the form: the state of the plugin (none for the provider), its two limits and the values of
     * its extension.
     *
     * @param string $component Frankenstyle component name of a suite plugin or of the provider.
     * @param int|null $tenantid Scope; null is the tenant of the current user.
     * @return array<string, mixed>
     */
    public static function current_data(string $component, ?int $tenantid = null): array {
        $credit = limit_settings::get_credit_settings($component, $tenantid);
        $data = ['component' => $component];
        if (!provider_settings::is_provider($component)) {
            $data['enabled'] = plugin_settings::is_enabled($component, $tenantid) ? 1 : 0;
        }
        $data += [
            'creditlimit_enable' => $credit['enable'],
            'creditlimit_limit' => $credit['limit'],
            'creditlimit_windowvalue' => $credit['windowvalue'],
            'creditlimit_windowunit' => $credit['windowunit'],
            'creditperaction' => $credit['credit'],
        ];
        foreach (request_limit_defaults::counters_of($component) as $counterid) {
            $prefix = self::request_field_prefix($counterid, $component);
            $requests = limit_settings::get_request_settings($counterid, $tenantid);
            $data += [
                "{$prefix}_enable" => $requests['enable'],
                "{$prefix}_limit" => $requests['limit'],
                "{$prefix}_windowvalue" => $requests['windowvalue'],
                "{$prefix}_windowunit" => $requests['windowunit'],
                "{$prefix}_single" => (int) limit_settings::is_single_request_enabled($counterid, $tenantid),
            ];
        }
        $extension = self::scope_extension($component, $tenantid);
        if ($extension !== null) {
            $data = array_merge($data, $extension->get_data());
        }
        return $data;
    }

    /**
     * Save the state of a plugin, its two limits and the values of its extension.
     *
     * For the provider itself only its two site limits are saved: its enabled state is never touched here, a submitted
     * license key is ignored (the license key is set only on the main settings page) and a tenant scope is refused.
     * A submission without the fields of a limit leaves that limit as it is.
     *
     * @param string $component Frankenstyle component name of a suite plugin or of the provider.
     * @param \stdClass $data Submitted data from get_data().
     * @param int|null $tenantid Scope; null is the tenant of the current user.
     * @return void
     * @throws \required_capability_exception When the current user may not change the configuration.
     * @throws \moodle_exception When the scope is another tenant, the component is neither a suite plugin nor the
     *     provider, or the component is the provider and the scope a tenant.
     */
    public static function save(string $component, \stdClass $data, ?int $tenantid = null): void {
        $tenantid = plugin_settings::require_manage_scope($tenantid);
        self::require_suite_plugin($component);

        if (provider_settings::is_provider($component)) {
            provider_settings::require_site_scope($tenantid);
        } else {
            plugin_settings::set_enabled($component, !empty($data->enabled), $tenantid);
        }

        $credit = limit_settings::get_credit_settings($component, $tenantid);
        limit_settings::save_credit_settings(
            $component,
            property_exists($data, 'creditlimit_enable') ? !empty($data->creditlimit_enable) : (bool) $credit['enable'],
            (int) ($data->creditlimit_limit ?? $credit['limit']),
            (int) ($data->creditlimit_windowvalue ?? $credit['windowvalue']),
            (string) ($data->creditlimit_windowunit ?? $credit['windowunit']),
            array_merge($credit['credit'], (array) ($data->creditperaction ?? [])),
            $tenantid
        );

        foreach (request_limit_defaults::counters_of($component) as $counterid) {
            $prefix = self::request_field_prefix($counterid, $component);
            $requests = limit_settings::get_request_settings($counterid, $tenantid);
            limit_settings::save_request_settings(
                $counterid,
                property_exists($data, "{$prefix}_enable") ? !empty($data->{"{$prefix}_enable"}) : (bool) $requests['enable'],
                (int) ($data->{"{$prefix}_limit"} ?? $requests['limit']),
                (int) ($data->{"{$prefix}_windowvalue"} ?? $requests['windowvalue']),
                (string) ($data->{"{$prefix}_windowunit"} ?? $requests['windowunit']),
                $tenantid
            );
            if (property_exists($data, "{$prefix}_single")) {
                limit_settings::save_single_request($counterid, !empty($data->{"{$prefix}_single"}), $tenantid);
            }
        }

        $extension = self::scope_extension($component, $tenantid);
        if ($extension !== null) {
            $extension->save($data);
        }

        // The services enforce the limits, so they receive what was just saved. A failure never undoes the save.
        \core\di::get(site_config_service::class)->sync_with_notice($tenantid);
    }

    /**
     * Notice for the provider's settings page when the last registration of the limits of the site failed.
     *
     * A conflict is solved only by Datacurso support (the plugin never replaces its secret by itself); a refused
     * license or signature and any other failure are shown with their code until a registration succeeds.
     *
     * @param string $component Frankenstyle component name of the page.
     * @return string|null Null when there is nothing to tell.
     */
    public static function get_registration_notice(string $component): ?string {
        if (!provider_settings::is_provider($component)) {
            return null;
        }
        $code = (string) get_config('aiprovider_datacurso', site_config_service::LAST_ERROR);
        if ($code === '') {
            return null;
        }
        if ($code === site_config_service::ERROR_CONFLICT) {
            return get_string('siteconfig_conflict', 'aiprovider_datacurso');
        }
        if ($code === site_config_service::ERROR_UNAUTHORIZED) {
            return get_string('siteconfig_unauthorized', 'aiprovider_datacurso');
        }
        return get_string('siteconfig_lasterror', 'aiprovider_datacurso', $code);
    }

    /**
     * Line for the provider's settings page with the time of the last successful registration of the limits.
     *
     * @param string $component Frankenstyle component name of the page.
     * @return string|null Null when the page is not the provider's, or no registration ever succeeded.
     */
    public static function get_registration_status(string $component): ?string {
        if (!provider_settings::is_provider($component)) {
            return null;
        }
        $lastsync = (int) get_config('aiprovider_datacurso', site_config_service::LAST_SYNC);
        if ($lastsync <= 0) {
            return null;
        }
        $when = userdate($lastsync, get_string('strftimedatetime', 'langconfig'));
        return get_string('siteconfig_lastsync', 'aiprovider_datacurso', $when);
    }

    /**
     * Warning to show when the saved credit limit and request limit of a plugin contradict.
     *
     * Saving is never blocked by it.
     *
     * @param string $component Frankenstyle component name of a suite plugin.
     * @param int|null $tenantid Scope; null is the tenant of the current user.
     * @return string|null
     */
    public static function get_limit_warning(string $component, ?int $tenantid = null): ?string {
        return limit_consistency::get_warning($component, $tenantid);
    }
}
