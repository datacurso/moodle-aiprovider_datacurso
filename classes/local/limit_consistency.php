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
 * Detects a credit limit and a request limit of one plugin that contradict, so the settings page can warn.
 *
 * Both limits are always enforced and each on its own: the request limit locally before sending, the credit limit
 * by the Datacurso service. Whichever is reached first blocks the request. To compare them both windows are
 * normalised to the credit window: a longer credit window holds several request windows, while a shorter one can
 * hold a whole request window. The most the request limit lets a user spend in the credit window is then the number
 * of requests times the highest credit cost of an action of the plugin. With that:
 *  - below the credit limit: the credit limit can never be reached, the request limit always applies first;
 *  - above the credit limit: the credit limit can apply first, once enough credits are spent;
 *  - equal, or an unlimited credit limit (0): nothing contradicts.
 *
 * @package    aiprovider_datacurso
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class limit_consistency {
    /** @var string The request limit always stops the user before the credit limit is reached. */
    public const CREDIT_NEVER_REACHED = 'creditneverreached';

    /** @var string The credit limit can stop the user before the request limit is reached. */
    public const CREDIT_APPLIES_FIRST = 'creditappliesfirst';

    /**
     * Compare two limits.
     *
     * @param int $creditlimit Credits per credit window, 0 for unlimited.
     * @param int $creditwindow Credit window in seconds.
     * @param int $requestlimit Requests per request window.
     * @param int $requestwindow Request window in seconds.
     * @param int $maxcredit Highest credit cost of one request.
     * @return string|null CREDIT_NEVER_REACHED, CREDIT_APPLIES_FIRST or null when they do not contradict.
     */
    public static function analyse(
        int $creditlimit,
        int $creditwindow,
        int $requestlimit,
        int $requestwindow,
        int $maxcredit
    ): ?string {
        if ($creditlimit <= 0 || $creditwindow <= 0 || $requestwindow <= 0) {
            return null;
        }

        $requestsincreditwindow = $requestlimit * max(1, intdiv($creditwindow, $requestwindow));
        $maxspend = $requestsincreditwindow * max(1, $maxcredit);

        if ($maxspend < $creditlimit) {
            return self::CREDIT_NEVER_REACHED;
        }
        if ($maxspend > $creditlimit) {
            return self::CREDIT_APPLIES_FIRST;
        }
        return null;
    }

    /**
     * Warning text for the saved limits of a service.
     *
     * @param string $serviceid Service id.
     * @param int|null $tenantid Scope whose saved limits are compared; null is the tenant of the current user.
     * @return string|null The text, or null when the service has no request limit, counts flows, a limit is off or
     *         they do not contradict.
     */
    public static function get_warning(string $serviceid, ?int $tenantid = null): ?string {
        // A limit that counts flows, not requests, cannot be compared with the credits of a request.
        if (!request_limit_defaults::has_counter($serviceid) || in_array($serviceid, request_limit_defaults::FLOW_COUNTED, true)) {
            return null;
        }
        $tenantid = plugin_settings::resolve_tenant($tenantid);
        $credit = limit_settings::get_credit_settings($serviceid, $tenantid);
        $requests = limit_settings::get_request_settings($serviceid, $tenantid);
        if (!$credit['enable'] || !$requests['enable']) {
            return null;
        }

        $maxcredit = 1;
        foreach (provider::get_actions_for_service($serviceid) as $action) {
            $maxcredit = max($maxcredit, provider::get_credit_for_action($serviceid, $action['key'], $tenantid));
        }

        $result = self::analyse(
            $credit['limit'],
            limit_settings::window_seconds($credit['windowvalue'], $credit['windowunit']),
            $requests['limit'],
            limit_settings::window_seconds($requests['windowvalue'], $requests['windowunit']),
            $maxcredit
        );
        return $result === null ? null : get_string('limitconflict_' . $result, 'aiprovider_datacurso');
    }
}
