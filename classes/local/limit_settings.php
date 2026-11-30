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
 * Reads the per-service request limit kept in the tenant configuration (Moodle Workplace).
 *
 * On Workplace the limits are not site plugin settings: each tenant keeps its own in the tenant configuration
 * table, edited in the tenant settings page, and a tenant that has saved nothing inherits the site-wide value
 * ({@see tenant_config::get()}). This class gives the rest of the plugin, and the consumer plugins, the same read API
 * as the Moodle 4.5 line, so {@see request_limiter} counts the same way; the only difference is the tenant.
 *
 * The request limit of a service is stored as `ratelimit_{service}_requests_enable`,
 * `ratelimit_{service}_requests_limit`, `ratelimit_{service}_requests_window_value` and
 * `ratelimit_{service}_requests_window_unit` (minutes, hours or days), flat like the credit limit fields. It never
 * leaves Moodle.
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
     * Request limit of a service for a tenant.
     *
     * @param string $serviceid Service id.
     * @param int|null $tenantid Tenant to read; null reads the tenant of the current user.
     * @return array{enable: int, limit: int, windowvalue: int, windowunit: string}
     */
    public static function get_request_settings(string $serviceid, ?int $tenantid = null): array {
        $tenantid ??= tenant_resolver::get_tenant_id();
        $get = static fn(string $name, mixed $default = null): mixed =>
            tenant_config::get('aiprovider_datacurso', $tenantid, "ratelimit_{$serviceid}_requests_{$name}", $default);

        $stored = $get('limit');
        $limit = ($stored === null || $stored === '') ? self::DEFAULT_REQUEST_LIMIT : max(1, (int) $stored);
        $windowvalue = (int) $get('window_value', 1);
        $windowunit = (string) $get('window_unit', 'hours');

        return [
            'enable' => (int) $get('enable', 0) === 1 ? 1 : 0,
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
