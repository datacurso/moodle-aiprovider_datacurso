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
 * Test helper: on Workplace the request limit of a service lives in the tenant configuration.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class request_limit_config {
    /**
     * Save the request limit of a service for a tenant.
     *
     * @param string $serviceid Service id.
     * @param bool $enable Whether the limit is on.
     * @param int $limit Requests allowed per window.
     * @param int $value Window length.
     * @param string $unit Window unit.
     * @param int|null $tenantid Tenant the limit is saved for; null saves the site-wide value, which every tenant
     *        without its own value inherits.
     * @return void
     */
    public static function save(
        string $serviceid,
        bool $enable,
        int $limit,
        int $value = 1,
        string $unit = 'days',
        ?int $tenantid = null
    ): void {
        $prefix = "ratelimit_{$serviceid}_requests";
        $values = [
            "{$prefix}_enable" => $enable ? 1 : 0,
            "{$prefix}_limit" => $limit,
            "{$prefix}_window_value" => $value,
            "{$prefix}_window_unit" => $unit,
        ];
        foreach ($values as $name => $stored) {
            if ($tenantid === null) {
                set_config($name, $stored, 'aiprovider_datacurso');
            } else {
                tenant_config::set('aiprovider_datacurso', $tenantid, $name, $stored);
            }
        }
    }
}
