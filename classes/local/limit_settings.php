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
 * Reads the per-service limits kept in the configuration of the Datacurso provider instance.
 *
 * On Moodle 5.x the limits are not plugin settings: they are fields of the provider instance form
 * ("Site administration > AI > AI providers > Datacurso") and are stored in the configuration of the instance,
 * which is where the credit limit already lives. This class gives the rest of the plugin, and the consumer plugins,
 * the same read API the Moodle 4.5 line has, so {@see request_limiter} is identical on both lines.
 *
 * The request limit of a service is stored in the instance config as `ratelimit_{service}_requests_enable`,
 * `ratelimit_{service}_requests_limit`, `ratelimit_{service}_requests_window_value` and
 * `ratelimit_{service}_requests_window_unit` (minutes, hours or days), flat like the credit limit fields. It never
 * leaves Moodle. Values the form could not validate on the server are normalised when they are read.
 *
 * @package    aiprovider_datacurso
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class limit_settings {
    /** @var string[] Allowed window units of the request limit. */
    public const UNITS = ['minutes', 'hours', 'days'];

    /** @var int Request limit prefilled for a service. */
    public const DEFAULT_REQUEST_LIMIT = 10;

    /**
     * The enabled Datacurso provider instance, the one the outbound paths use.
     *
     * The provider is meant to have a single instance; with several, the first enabled one decides, as everywhere else
     * in the plugin.
     *
     * @return provider|null Null when there is no enabled instance.
     */
    public static function get_provider_instance(): ?provider {
        global $DB;

        $manager = new \core_ai\manager($DB);
        foreach ($manager->get_provider_instances() as $instance) {
            if ($instance->get_name() === 'aiprovider_datacurso' && $instance->enabled === true) {
                return $instance;
            }
        }
        return null;
    }

    /**
     * Request limit of a service as the instance configuration holds it.
     *
     * @param string $serviceid Service id.
     * @return array{enable: int, limit: int, windowvalue: int, windowunit: string}
     */
    public static function get_request_settings(string $serviceid): array {
        $instance = self::get_provider_instance();
        $config = $instance?->config ?? [];

        $stored = $config["ratelimit_{$serviceid}_requests_limit"] ?? null;
        $limit = ($stored === null || $stored === '') ? self::DEFAULT_REQUEST_LIMIT : max(1, (int) $stored);

        $windowvalue = (int) ($config["ratelimit_{$serviceid}_requests_window_value"] ?? 1);
        $windowunit = (string) ($config["ratelimit_{$serviceid}_requests_window_unit"] ?? 'hours');

        return [
            'enable' => (int) ($config["ratelimit_{$serviceid}_requests_enable"] ?? 0) === 1 ? 1 : 0,
            'limit' => $limit,
            'windowvalue' => $windowvalue > 0 ? $windowvalue : 1,
            'windowunit' => in_array($windowunit, self::UNITS, true) ? $windowunit : 'hours',
        ];
    }

    /**
     * Length of a window in seconds.
     *
     * @param int $value Window length.
     * @param string $unit Window unit; an unknown one counts as hours.
     * @return int
     */
    public static function window_seconds(int $value, string $unit): int {
        $value = $value > 0 ? $value : 1;
        return $value * match ($unit) {
            'minutes' => MINSECS,
            'days' => DAYSECS,
            default => HOURSECS,
        };
    }
}
