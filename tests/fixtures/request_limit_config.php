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

use aiprovider_datacurso\provider;

/**
 * Test helper: the request limit of a service lives in the config of the Datacurso provider instance on Moodle 5.x.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class request_limit_config {
    /** @var string License key of the instance the helper creates. */
    public const LICENSE_KEY = 'test-key';

    /**
     * The enabled provider instance, created with a license key when the site has none.
     *
     * @return provider
     */
    public static function get_instance(): provider {
        global $DB;

        $instance = limit_settings::get_provider_instance();
        if ($instance !== null) {
            return $instance;
        }
        return (new \core_ai\manager($DB))->create_provider_instance(
            classname: provider::class,
            name: 'test',
            enabled: true,
            config: ['licensekey' => self::LICENSE_KEY],
        );
    }

    /**
     * Save the request limit of a service in the instance config.
     *
     * @param string $serviceid Service id.
     * @param bool $enable Whether the limit is on.
     * @param int $limit Requests allowed per window.
     * @param int $value Window length.
     * @param string $unit Window unit.
     * @param array $extra Further raw config keys to set, which win over the ones above.
     * @return void
     */
    public static function save(
        string $serviceid,
        bool $enable,
        int $limit,
        int $value = 1,
        string $unit = 'days',
        array $extra = []
    ): void {
        global $DB;

        $instance = self::get_instance();
        $config = $instance->config ?? [];
        $config["ratelimit_{$serviceid}_requests_enable"] = $enable ? 1 : 0;
        $config["ratelimit_{$serviceid}_requests_limit"] = $limit;
        $config["ratelimit_{$serviceid}_requests_window_value"] = $value;
        $config["ratelimit_{$serviceid}_requests_window_unit"] = $unit;
        (new \core_ai\manager($DB))->update_provider_instance(provider: $instance, config: $extra + $config);
    }
}
