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
 * The licences in use on the site: the site licence and the one a tenant may have of its own (Moodle Workplace).
 *
 * @package    aiprovider_datacurso
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class site_licence {
    /** @var string Component that owns the settings. */
    private const PLUGIN = 'aiprovider_datacurso';

    /**
     * The licence the requests of a tenant are sent with: its own, else the site licence.
     *
     * @param int|null $tenantid Tenant; null is the tenant of the current user.
     * @return string The licence, or an empty string when there is none.
     */
    public static function get(?int $tenantid = null): string {
        $tenantid = $tenantid ?? tenant_resolver::get_tenant_id();
        $sitelicence = get_config(self::PLUGIN, 'licensekey');
        return trim((string) tenant_config::get(self::PLUGIN, $tenantid, 'licensekey', $sitelicence));
    }

    /**
     * The licences whose limits have to be registered, each with the tenants that use it.
     *
     * A tenant that switched the provider off sends nothing, so it is left out. The site licence is listed even when no
     * tenant uses it, with the site scope (tenant_resolver::NO_TENANT), whose settings are then the ones registered.
     *
     * @return array<int, array{licence: string, tenantids: int[]}> The site licence first when nobody else holds it.
     */
    public static function in_use(): array {
        $groups = [];
        foreach (self::tenant_ids() as $tenantid) {
            $licence = self::get($tenantid);
            if ($licence === '' || provider_status::is_tenant_disabled($tenantid)) {
                continue;
            }
            $groups[$licence]['licence'] = $licence;
            $groups[$licence]['tenantids'][] = $tenantid;
        }

        $site = trim((string) get_config(self::PLUGIN, 'licensekey'));
        if ($site !== '' && !isset($groups[$site])) {
            $groups = [$site => ['licence' => $site, 'tenantids' => [tenant_resolver::NO_TENANT]]] + $groups;
        }

        return array_values($groups);
    }

    /**
     * Every licence that may hold data of a user of this site: the site licence and every licence any tenant has saved,
     * including those of archived tenants. A user may have been moved between tenants.
     *
     * @return string[] Distinct licences.
     */
    public static function all(): array {
        global $DB;

        $licences = [trim((string) get_config(self::PLUGIN, 'licensekey'))];
        $records = $DB->get_records(
            'aiprovider_datacurso_tenant_config',
            ['plugin' => self::PLUGIN, 'name' => 'licensekey'],
            'tenant_id',
            'id, value'
        );
        foreach ($records as $record) {
            $licences[] = trim((string) $record->value);
        }

        return array_values(array_unique(array_filter($licences, static fn(string $licence): bool => $licence !== '')));
    }

    /**
     * The tenant whose cached region belongs to a licence: the preferred one when it uses it, else a tenant that saved
     * it, else the site scope.
     *
     * @param string $licence Licence.
     * @param int|null $preferred Tenant to take when it uses the licence.
     * @return int
     */
    public static function tenant_of(string $licence, ?int $preferred = null): int {
        global $DB;

        if ($preferred !== null && self::get($preferred) === $licence) {
            return $preferred;
        }
        if (trim((string) get_config(self::PLUGIN, 'licensekey')) === $licence) {
            return tenant_resolver::NO_TENANT;
        }
        $records = $DB->get_records(
            'aiprovider_datacurso_tenant_config',
            ['plugin' => self::PLUGIN, 'name' => 'licensekey'],
            'tenant_id',
            'id, tenant_id, value'
        );
        foreach ($records as $record) {
            if (trim((string) $record->value) === $licence) {
                return (int) $record->tenant_id;
            }
        }
        return tenant_resolver::NO_TENANT;
    }

    /**
     * Tenants of the site that are not archived; the site scope alone on a site without tenancy.
     *
     * @return int[]
     */
    private static function tenant_ids(): array {
        if (!tenant_resolver::is_tenancy_available()) {
            return [tenant_resolver::NO_TENANT];
        }
        return array_map('intval', array_keys(\tool_tenant\tenancy::get_tenants()));
    }
}
