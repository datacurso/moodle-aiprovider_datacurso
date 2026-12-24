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

use aiprovider_datacurso\local\license_region;
use aiprovider_datacurso\local\limit_settings;
use aiprovider_datacurso\local\plugin_settings;
use aiprovider_datacurso\local\provider_status;
use aiprovider_datacurso\local\service\site_config_service;
use aiprovider_datacurso\local\tenant_config;

defined('MOODLE_INTERNAL') || die();
require_once($CFG->libdir . '/formslib.php');

/**
 * Tenant-aware configuration form for Datacurso AI Provider.
 *
 * This form replaces settings.php UI and will later persist data
 * to mdl_aiprovider_datacurso_tenant_config instead of mdl_config_plugins.
 *
 * It edits one tenant: the tenant of the current user, or, for a site administrator, the tenant named in the custom
 * data `tenantid` (the provider row of a tenant scope in the plugins list links here with it). A tenant administrator
 * only ever edits their own tenant ({@see plugin_settings::require_manage_scope()}).
 *
 * @package    aiprovider_datacurso
 * @copyright  2025 Industria Elearning
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class settings_tenant_form extends \moodleform {
    /** @var string Service id of the provider's own text and image actions, the only limit kept on this page. */
    private const SERVICE = 'aiprovider_datacurso';

    /**
     * Form definition.
     */
    public function definition(): void {
        $mform = $this->_form;

        $mform->addElement('header', 'general', get_string('settings', 'core'));

        // Switches the provider off for this tenant only; the site switch in AI providers still wins.
        $mform->addElement(
            'advcheckbox',
            provider_status::CONFIG_NAME,
            get_string('provider_enabled', 'aiprovider_datacurso'),
            get_string('provider_enabled_desc', 'aiprovider_datacurso')
        );
        $mform->setType(provider_status::CONFIG_NAME, PARAM_BOOL);
        $mform->setDefault(provider_status::CONFIG_NAME, 1);

        $mform->addElement(
            'passwordunmask',
            'licensekey',
            get_string('licensekey', 'aiprovider_datacurso')
        );
        $mform->addHelpButton('licensekey', 'licensekey', 'aiprovider_datacurso');
        if (self::hides_site_licence($this->get_tenantid())) {
            $mform->addElement(
                'static',
                'licensekey_usessitelicence',
                '',
                get_string('licensekey_usessitelicence', 'aiprovider_datacurso')
            );
        }

        // The limits of each suite plugin live on its own settings page (plugins list). Only the provider's own text
        // and image actions are limited here, next to the license key.
        $mform->addElement(
            'header',
            'providerlimits',
            get_string('providerlimits_heading', 'aiprovider_datacurso')
        );
        $mform->addElement(
            'static',
            'ratelimits_moved',
            '',
            get_string('ratelimits_moved_desc', 'aiprovider_datacurso', (object) [
                'url' => (new \moodle_url('/ai/provider/datacurso/admin/report_sections.php', ['tab' => 'pluginslist']))->out(),
            ])
        );

        $this->add_provider_limit_fields($mform);

        $this->add_action_buttons(true);
    }

    /**
     * Add the credit limit of the provider's own text and image actions: enable, credits per window, window and
     * credits per action.
     *
     * @param \MoodleQuickForm $mform Form to add the fields to.
     * @return void
     */
    private function add_provider_limit_fields(\MoodleQuickForm $mform): void {
        $sid = self::SERVICE;

        $mform->addElement(
            'advcheckbox',
            "ratelimit_{$sid}_enable",
            get_string('ratelimit_enable', 'aiprovider_datacurso'),
            get_string('ratelimit_enable_desc', 'aiprovider_datacurso')
        );
        $mform->setType("ratelimit_{$sid}_enable", PARAM_BOOL);

        $mform->addElement('text', "ratelimit_{$sid}_limit", get_string('ratelimit_limit', 'aiprovider_datacurso'), ['size' => 10]);
        $mform->setType("ratelimit_{$sid}_limit", PARAM_INT);
        $mform->addHelpButton("ratelimit_{$sid}_limit", 'ratelimit_limit', 'aiprovider_datacurso');
        $mform->hideIf("ratelimit_{$sid}_limit", "ratelimit_{$sid}_enable", 'eq', 0);

        $units = [];
        foreach (limit_settings::UNITS as $unit) {
            $units[$unit] = get_string($unit, 'aiprovider_datacurso');
        }
        $window = [
            $mform->createElement('text', "ratelimit_{$sid}_window_value", '', ['size' => 5]),
            $mform->createElement('select', "ratelimit_{$sid}_window_unit", '', $units),
        ];
        $mform->addGroup($window, "ratelimit_{$sid}_window", get_string('ratelimit_window', 'aiprovider_datacurso'), ' ', false);
        $mform->setType("ratelimit_{$sid}_window_value", PARAM_INT);
        $mform->setType("ratelimit_{$sid}_window_unit", PARAM_ALPHANUMEXT);
        $mform->addHelpButton("ratelimit_{$sid}_window", 'ratelimit_window', 'aiprovider_datacurso');
        $mform->hideIf("ratelimit_{$sid}_window", "ratelimit_{$sid}_enable", 'eq', 0);

        // Credits per action: bold title in the label column, description alongside.
        $mform->addElement(
            'static',
            "cpahead_{$sid}",
            \html_writer::tag('strong', get_string('ratelimit_creditperaction', 'aiprovider_datacurso'), ['class' => 'h5']),
            \html_writer::tag(
                'span',
                get_string('ratelimit_creditperaction_desc', 'aiprovider_datacurso'),
                ['class' => 'text-muted']
            )
        );
        $mform->hideIf("cpahead_{$sid}", "ratelimit_{$sid}_enable", 'eq', 0);

        foreach (\aiprovider_datacurso\provider::get_actions_for_service($sid) as $action) {
            $name = "credit[{$sid}][{$action['key']}]";
            $mform->addElement('text', $name, (string) $action['name'], ['size' => 8]);
            $mform->setType($name, PARAM_INT);
            $mform->addHelpButton($name, 'ratelimit_creditperaction', 'aiprovider_datacurso');
            $mform->hideIf($name, "ratelimit_{$sid}_enable", 'eq', 0);
        }
    }

    /**
     * Reject negative per-action credit costs.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files): array {
        $errors = parent::validation($data, $files);

        $sid = self::SERVICE;
        if (isset($data["ratelimit_{$sid}_limit"]) && (int) $data["ratelimit_{$sid}_limit"] < 0) {
            $errors["ratelimit_{$sid}_limit"] = get_string('error_positivevalue', 'aiprovider_datacurso');
        }
        if (isset($data["ratelimit_{$sid}_window_value"]) && (int) $data["ratelimit_{$sid}_window_value"] < 1) {
            $errors["ratelimit_{$sid}_window"] = get_string('error_positivevalue', 'aiprovider_datacurso');
        }

        foreach (($data['credit'] ?? []) as $sid => $map) {
            foreach ((array) $map as $key => $value) {
                if ((int) $value < 0) {
                    $errors["credit[{$sid}][{$key}]"] = get_string('error_positivevalue', 'aiprovider_datacurso');
                }
            }
        }

        return $errors;
    }

    /**
     * Tenant the form edits: the one named in the custom data, or the tenant of the current user.
     *
     * @return int
     */
    private function get_tenantid(): int {
        $tenantid = $this->_customdata['tenantid'] ?? null;
        return plugin_settings::resolve_tenant($tenantid === null ? null : (int) $tenantid);
    }

    /**
     * Initial data population (tenant-aware).
     */
    protected function get_initial_data(): \stdClass {
        $data = new \stdClass();

        $tenantid = $this->get_tenantid();

        $data->{provider_status::CONFIG_NAME} = provider_status::is_tenant_disabled($tenantid) ? 0 : 1;

        // The site licence key is never sent to a user who may not see the site configuration:
        // a tenant without a key of its own gets an empty field and keeps using the site licence.
        $data->licensekey = self::hides_site_licence($tenantid)
            ? ''
            : \aiprovider_datacurso\local\tenant_config::get(
                'aiprovider_datacurso',
                $tenantid,
                'licensekey',
                get_config('aiprovider_datacurso', 'licensekey')
            );

        $sid = self::SERVICE;
        $credit = limit_settings::get_credit_settings($sid, $tenantid);
        $data->{"ratelimit_{$sid}_enable"} = $credit['enable'];
        $data->{"ratelimit_{$sid}_limit"} = $credit['limit'];
        $data->{"ratelimit_{$sid}_window_value"} = $credit['windowvalue'];
        $data->{"ratelimit_{$sid}_window_unit"} = $credit['windowunit'];
        $data->credit = [$sid => $credit['credit']];

        return $data;
    }

    /**
     * Whether the current user may change the provider configuration (AIP-SEC-003).
     *
     * Viewing the reports (aiprovider/datacurso:viewreports) is not enough: it takes
     * aiprovider/datacurso:manageconfig, or moodle/site:config as before.
     *
     * @return bool
     */
    public static function can_manage(): bool {
        return plugin_settings::can_manage();
    }

    /**
     * Whether the licence key field must hide the site licence key from the current user.
     *
     * True when the tenant edited has no licence key of its own, so the field would
     * otherwise show the site key, and the user may not see the site configuration.
     *
     * @param int $tenantid Tenant the form edits.
     * @return bool
     */
    private static function hides_site_licence(int $tenantid): bool {
        if (has_capability('moodle/site:config', \context_system::instance())) {
            return false;
        }
        return tenant_config::get_stored('aiprovider_datacurso', $tenantid, 'licensekey') === null;
    }

    /**
     * Stop unless the current user may change the provider configuration.
     *
     * @return void
     * @throws \required_capability_exception When the user may not.
     */
    public static function require_manage_capability(): void {
        plugin_settings::require_manage_capability();
    }

    /**
     * Stop unless the current user may edit a tenant here, and return that tenant.
     *
     * Without a tenant the tenant of the current user is edited. Only a site administrator may name another tenant.
     *
     * @param int|null $tenantid Tenant asked for, or null for the tenant of the current user.
     * @return int Tenant to edit.
     * @throws \required_capability_exception When the user may not change the configuration.
     * @throws \moodle_exception When the tenant is another one and the user is not a site administrator.
     */
    public static function resolve_scope(?int $tenantid = null): int {
        return plugin_settings::require_manage_scope($tenantid);
    }

    /**
     * Save the submitted configuration for a tenant: the tenant of the current user unless a site administrator
     * names another one.
     *
     * The capability and the scope are checked here as well as on the page, so the write path is guarded on its own.
     * A tenant administrator only changes their own tenant.
     *
     * @param \stdClass $data Submitted form data.
     * @param int|null $tenantid Tenant to save for, or null for the tenant of the current user.
     * @return int Tenant the configuration was saved for.
     * @throws \required_capability_exception When the user may not change the configuration.
     * @throws \moodle_exception When the tenant is another one and the user is not a site administrator.
     */
    public static function save(\stdClass $data, ?int $tenantid = null): int {
        $tenantid = self::resolve_scope($tenantid);
        $previouslicence = tenant_config::get_stored('aiprovider_datacurso', $tenantid, 'licensekey');
        $previouslydisabled = provider_status::is_tenant_disabled($tenantid);

        $values = clone $data;
        if (property_exists($values, provider_status::CONFIG_NAME)) {
            provider_status::set_tenant_enabled($tenantid, !empty($values->{provider_status::CONFIG_NAME}));
            unset($values->{provider_status::CONFIG_NAME});
        }
        // An empty key for a tenant that has none of its own stores nothing, so the tenant keeps
        // using the site licence instead of being left with an empty one.
        if ($previouslicence === null && trim((string) ($values->licensekey ?? '')) === '') {
            unset($values->licensekey);
        }
        // The provider's own limit is saved as the plugin settings pages save theirs, so both read the same values.
        // A submission without its fields leaves it as it is.
        $sid = self::SERVICE;
        $credit = limit_settings::get_credit_settings($sid, $tenantid);
        if (property_exists($values, "ratelimit_{$sid}_enable") || isset($values->credit[$sid])) {
            limit_settings::save_credit_settings(
                $sid,
                property_exists($values, "ratelimit_{$sid}_enable")
                    ? !empty($values->{"ratelimit_{$sid}_enable"}) : (bool) $credit['enable'],
                (int) ($values->{"ratelimit_{$sid}_limit"} ?? $credit['limit']),
                (int) ($values->{"ratelimit_{$sid}_window_value"} ?? $credit['windowvalue']),
                (string) ($values->{"ratelimit_{$sid}_window_unit"} ?? $credit['windowunit']),
                array_merge($credit['credit'], (array) ($values->credit[$sid] ?? [])),
                $tenantid
            );
        }
        foreach (array_keys((array) $values) as $name) {
            if ($name === 'credit' || str_starts_with($name, "ratelimit_{$sid}_")) {
                unset($values->$name);
            }
        }
        tenant_config::save_from_form('aiprovider_datacurso', $tenantid, $values);

        // The licence decides the region that serves this tenant: drop the region kept for the
        // previous licence so the next request resolves it for the new one.
        $licencechanged = property_exists($data, 'licensekey')
            && trim((string) $data->licensekey) !== trim((string) $previouslicence);
        if (trim((string) ($data->licensekey ?? '')) !== trim((string) $previouslicence)) {
            license_region::forget_for_tenant($tenantid);
        }

        // The services enforce the limits, so they receive what was just saved. A change of licence or of the switch
        // also changes what the other licences in use stand for, so all of them are registered again. A failure never
        // undoes the save.
        $all = $licencechanged || $previouslydisabled !== provider_status::is_tenant_disabled($tenantid);
        \core\di::get(site_config_service::class)->sync_with_notice($all ? null : $tenantid);

        return $tenantid;
    }

    /**
     * Required for dynamic submissions.
     */
    public function set_data_for_dynamic_submission(): void {
         $this->set_data($this->get_initial_data());
    }
}
