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
 * The provider's own entry in the plugins list.
 *
 * The provider is not a suite plugin: it is never in {@see suite_plugins} and it is never stored as a suite plugin
 * state. On Moodle 5.x its state is the one of its provider instances on the AI providers page: it is enabled when an
 * enabled Datacurso instance exists ({@see limit_settings::get_provider_instance()}), and it is switched through the
 * core manager (`\core_ai\manager::enable_provider_instance()` / `disable_provider_instance()`), with
 * `moodle/site:config`, as core_ai\external\set_provider_status does. As on the 4.5 line, its settings link opens
 * its own settings page (`admin/plugin_settings.php?component=aiprovider_datacurso`), which holds only the credit
 * limit of its own text and image actions; the license key stays in the instance form
 * (`/ai/configure.php?id=<instance>`, {@see self::get_instance_url()}), linked from that page.
 *
 * @package    aiprovider_datacurso
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider_settings {
    /** @var string Frankenstyle component of the provider, which is also its service id. */
    public const COMPONENT = 'aiprovider_datacurso';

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
     * Display name of the provider.
     *
     * @return string
     */
    public static function get_name(): string {
        return get_string('pluginname', self::COMPONENT);
    }

    /**
     * Whether the site has a Datacurso provider instance, enabled or not.
     *
     * @return bool
     */
    public static function has_instance(): bool {
        return limit_settings::get_first_provider_instance() !== null;
    }

    /**
     * Whether the provider is enabled: an enabled Datacurso instance exists on the AI providers page.
     *
     * @return bool
     */
    public static function is_enabled(): bool {
        return limit_settings::get_provider_instance() !== null;
    }

    /**
     * Enable or disable the provider through the core AI manager, as the Moodle AI providers page does.
     *
     * Enabling enables the first Datacurso instance when none is enabled. Disabling disables every enabled Datacurso
     * instance, so the provider is no longer enabled anywhere; core may refuse to disable one (hook
     * before_provider_disabled), and then the provider stays enabled.
     *
     * @param bool $enabled New state.
     * @return bool Whether the state changed.
     * @throws \required_capability_exception Without moodle/site:config.
     * @throws \moodle_exception When the site has no Datacurso provider instance.
     */
    public static function set_enabled(bool $enabled): bool {
        global $DB;
        require_capability(self::SITE_CONFIG, \context_system::instance());

        $first = limit_settings::get_first_provider_instance();
        if ($first === null) {
            throw new \moodle_exception('provider_noinstance', self::COMPONENT);
        }

        $before = self::is_enabled();
        $manager = new \core_ai\manager($DB);
        if ($enabled) {
            if (!$before) {
                $manager->enable_provider_instance($first);
            }
        } else {
            foreach ($manager->get_provider_instances() as $instance) {
                if ($instance->get_name() === self::COMPONENT && $instance->enabled) {
                    $manager->disable_provider_instance($instance);
                }
            }
        }
        return self::is_enabled() !== $before;
    }

    /**
     * Where the settings of the provider are: its own settings page, with the credit limit of its own text and image
     * actions, as on the 4.5 line.
     *
     * @return \moodle_url
     */
    public static function get_settings_url(): \moodle_url {
        return new \moodle_url('/ai/provider/datacurso/admin/plugin_settings.php', ['component' => self::COMPONENT]);
    }

    /**
     * Where the license key of the provider is: the form of its first instance, which returns to the settings page of
     * the provider after saving or cancelling, or the AI providers page when there is none.
     *
     * @return \moodle_url
     */
    public static function get_instance_url(): \moodle_url {
        $instance = limit_settings::get_first_provider_instance();
        if ($instance === null) {
            return new \moodle_url('/admin/settings.php', ['section' => 'aiprovider']);
        }
        return new \moodle_url('/ai/configure.php', [
            'id' => $instance->id,
            'returnurl' => self::get_settings_url()->out_as_local_url(false),
        ]);
    }

    /**
     * Row of the provider in the plugins list: always installed, with its real state and its settings link.
     *
     * The switch is only offered when an instance exists (`toggleable`); without one there is nothing to enable.
     * The settings link always opens the settings page of the provider, which points to the AI providers page when
     * there is no enabled instance to keep the limit in.
     *
     * @return array{component: string, name: string, description: string, url: string, installed: bool,
     *     enabled: bool, toggleable: bool, hassettings: bool, settingsurl: string}
     */
    public static function get_overview_row(): array {
        return [
            'component' => self::COMPONENT,
            'name' => self::get_name(),
            'description' => get_string('plugindesc_provider', self::COMPONENT),
            'url' => self::DIRECTORY_URL,
            'installed' => true,
            'enabled' => self::is_enabled(),
            'toggleable' => self::has_instance(),
            'hassettings' => true,
            'settingsurl' => self::get_settings_url()->out(false),
        ];
    }
}
