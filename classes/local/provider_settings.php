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
 * The provider's own entry in the plugins list and on its settings page.
 *
 * The provider is not a suite plugin: it is never in {@see suite_plugins}. Its license key is the `licensekey` setting of
 * the main settings page (it needs `moodle/site:config`).
 *
 * On Moodle Workplace the entry acts on the scope shown on the plugins list:
 * - On the site scope (tenant_resolver::NO_TENANT, the only scope of a site without tenancy) its switch is the real
 *   state of the Moodle AI providers page (`\core\plugininfo\aiprovider`), changed only through the core API and with
 *   `moodle/site:config`, and its settings page in the plugins list holds only the site credit limit of its own actions.
 * - On a tenant scope its switch is the tenant switch of {@see provider_status} (the one the tenant configuration page
 *   saves) and its settings link opens the tenant configuration page, where the tenant license key, switch and limit of
 *   the provider's own actions live. While the provider is disabled for the whole site, the tenant entry shows it
 *   disabled and offers no switch, because the site switch wins ({@see provider_status::is_enabled()}).
 *
 * @package    aiprovider_datacurso
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider_settings {
    /** @var string Frankenstyle component of the provider, which is also its service id. */
    public const COMPONENT = 'aiprovider_datacurso';

    /** @var string Name of the provider inside the aiprovider plugin type. */
    private const PLUGINNAME = 'datacurso';

    /** @var string Config name of the license key. */
    public const LICENSE_KEY = 'licensekey';

    /** @var string Capability core requires to change the providers and the site configuration. */
    private const SITE_CONFIG = 'moodle/site:config';

    /** @var string Page of the provider in the moodle.org plugins directory. */
    private const DIRECTORY_URL = 'https://moodle.org/plugins/aiprovider_datacurso';

    /**
     * Whether a component is the provider itself.
     *
     * @param string $component Frankenstyle component name.
     * @return bool
     */
    public static function is_provider(string $component): bool {
        return $component === self::COMPONENT;
    }

    /**
     * Whether a scope is the site scope, whose entry is the core AI provider.
     *
     * @param int $tenantid Scope: a tenant id, or tenant_resolver::NO_TENANT for the site.
     * @return bool
     */
    public static function is_site_scope(int $tenantid): bool {
        return $tenantid === tenant_resolver::NO_TENANT;
    }

    /**
     * Display name of the provider.
     *
     * @return string
     */
    public static function get_name(): string {
        return get_string('pluginname', self::COMPONENT);
    }

    /**
     * Whether the provider is enabled on the Moodle AI providers page (the site switch).
     *
     * @return bool
     */
    public static function is_enabled(): bool {
        return \core\plugininfo\aiprovider::is_plugin_enabled(self::PLUGINNAME);
    }

    /**
     * Enable or disable the provider through the core API, as the Moodle AI providers page does.
     *
     * Core writes the config_log row and resets the plugin caches.
     *
     * @param bool $enabled New state.
     * @return bool Whether the state changed.
     * @throws \required_capability_exception Without moodle/site:config.
     */
    public static function set_enabled(bool $enabled): bool {
        require_capability(self::SITE_CONFIG, \context_system::instance());
        return \core\plugininfo\aiprovider::enable_plugin(self::PLUGINNAME, $enabled ? 1 : 0);
    }

    /**
     * Whether the current user may change the site switch of the provider.
     *
     * @return bool
     */
    public static function can_set_enabled(): bool {
        return has_capability(self::SITE_CONFIG, \context_system::instance());
    }

    /**
     * Stop unless the scope is the site scope: the provider page of the plugins list holds only the site credit limit.
     *
     * A tenant keeps the limit of the provider's own actions on its tenant configuration page
     * ({@see self::settings_url()}).
     *
     * @param int $tenantid Scope: a tenant id, or tenant_resolver::NO_TENANT for the site.
     * @return void
     * @throws \moodle_exception When the scope is a tenant.
     */
    public static function require_site_scope(int $tenantid): void {
        if (!self::is_site_scope($tenantid)) {
            throw new \moodle_exception('nopermissions', 'error', '', get_string('pluginscope', self::COMPONENT));
        }
    }

    /**
     * Settings page of the provider for a scope.
     *
     * The site scope opens the credit limit page of the provider in the plugins list; a tenant opens the tenant
     * configuration page of that tenant. On Moodle Workplace the link carries the scope, as the links of the suite
     * plugins do.
     *
     * @param int $tenantid Scope: a tenant id, or tenant_resolver::NO_TENANT for the site.
     * @return \moodle_url
     */
    public static function settings_url(int $tenantid): \moodle_url {
        $params = tenant_resolver::is_tenancy_available() ? ['tenantid' => $tenantid] : [];
        if (self::is_site_scope($tenantid)) {
            return new \moodle_url(
                '/ai/provider/datacurso/admin/plugin_settings.php',
                ['component' => self::COMPONENT] + $params
            );
        }
        return new \moodle_url('/ai/provider/datacurso/admin/settings_tenant.php', $params);
    }

    /**
     * The license key setting of the main settings page.
     *
     * Saving a new key drops the region resolved for the former one ({@see license_region::forget()}).
     *
     * @return \admin_setting_configpasswordunmask
     */
    public static function create_license_key_setting(): \admin_setting_configpasswordunmask {
        global $CFG;
        require_once($CFG->libdir . '/adminlib.php');

        $setting = new \admin_setting_configpasswordunmask(
            self::COMPONENT . '/' . self::LICENSE_KEY,
            new \lang_string('licensekey', self::COMPONENT),
            new \lang_string('licensekey_desc', self::COMPONENT),
            ''
        );
        // The licence decides which region serves this site, and it is the only thing that does.
        // Saving a new one drops the region resolved for the old one, so the next request resolves
        // it again instead of answering for a licence that is no longer in force.
        $setting->set_updatedcallback(self::class . '::on_license_key_updated');
        return $setting;
    }

    /**
     * Called when the license key is saved: drop the region of the former license and register the limits of the site.
     *
     * The registration never fails the save: a failure shows a notice and the daily task tries again.
     *
     * @return void
     */
    public static function on_license_key_updated(): void {
        license_region::forget();
        \core\di::get(\aiprovider_datacurso\local\service\site_config_service::class)->sync_with_notice();
    }

    /**
     * Row of the provider in the plugins list for a scope: always installed, with its state and its settings link.
     *
     * `canswitch` says whether the switch may be offered at all (the site switch needs moodle/site:config; a tenant
     * switch is not offered while the provider is disabled for the whole site) and `statusnote` says why a tenant
     * has no switch. Whether the current user may manage the scope is decided by the plugins list.
     *
     * @param int $tenantid Scope: a tenant id, or tenant_resolver::NO_TENANT for the site.
     * @return array{component: string, name: string, description: string, url: string, installed: bool,
     *     enabled: bool, hassettings: bool, settingsurl: string, canswitch: bool, statusnote: string}
     */
    public static function get_overview_row(int $tenantid): array {
        if (self::is_site_scope($tenantid)) {
            $enabled = self::is_enabled();
            $canswitch = self::can_set_enabled();
            $statusnote = '';
        } else {
            $siteenabled = provider_status::is_site_enabled();
            $enabled = provider_status::is_enabled($tenantid);
            $canswitch = $siteenabled;
            $statusnote = $siteenabled ? '' : get_string('provider_sitedisabled_note', self::COMPONENT);
        }
        return [
            'component' => self::COMPONENT,
            'name' => self::get_name(),
            'description' => get_string('plugindesc_provider', self::COMPONENT),
            'url' => self::DIRECTORY_URL,
            'installed' => true,
            'enabled' => $enabled,
            'hassettings' => true,
            'settingsurl' => self::settings_url($tenantid)->out(false),
            'canswitch' => $canswitch,
            'statusnote' => $statusnote,
        ];
    }
}
