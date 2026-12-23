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
 * Sets up the Datacurso provider instance of a test: on this line the license key and the enabled state live there.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class site_licence_helper {
    /**
     * Put a license key in the provider instance, creating an enabled one when the test has none.
     *
     * @param string $licensekey License key, empty to remove it.
     */
    public static function set_key(string $licensekey): void {
        global $DB;

        $manager = new \core_ai\manager($DB);
        $instance = self::instance($manager);
        if ($instance === null) {
            $manager->create_provider_instance(
                classname: provider::class,
                name: 'test',
                enabled: true,
                config: ['licensekey' => $licensekey],
            );
            return;
        }
        $manager->update_provider_instance($instance, ['licensekey' => $licensekey] + $instance->config);
    }

    /**
     * Enable or disable the provider instance, creating it without a license key when the test has none.
     *
     * @param bool $enabled New state.
     */
    public static function enable(bool $enabled): void {
        global $DB;

        $manager = new \core_ai\manager($DB);
        $instance = self::instance($manager);
        if ($instance === null) {
            $manager->create_provider_instance(classname: provider::class, name: 'test', enabled: $enabled, config: []);
        } else if ($enabled) {
            $manager->enable_provider_instance($instance);
        } else {
            $manager->disable_provider_instance($instance);
        }
    }

    /**
     * The provider instance of the test, created enabled and with a license key when there is none.
     *
     * @return provider
     */
    public static function get_provider(): provider {
        global $DB;

        $manager = new \core_ai\manager($DB);
        if (self::instance($manager) === null) {
            self::set_key('test-key');
        }
        return self::instance($manager);
    }

    /**
     * Merge values into the config of the provider instance, where this line keeps the limits.
     *
     * @param array $values Config keys and values.
     */
    public static function set_instance_config(array $values): void {
        global $DB;

        $instance = self::get_provider();
        (new \core_ai\manager($DB))->update_provider_instance($instance, $values + $instance->config);
    }

    /**
     * The first instance of the test.
     *
     * @param \core_ai\manager $manager AI manager.
     * @return provider|null
     */
    private static function instance(\core_ai\manager $manager): ?provider {
        foreach ($manager->get_provider_instances() as $instance) {
            if ($instance instanceof provider) {
                return $instance;
            }
        }
        return null;
    }
}
