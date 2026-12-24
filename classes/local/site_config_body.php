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

use aiprovider_datacurso\httpclient\datacurso_api_base;

/**
 * Builds the body of POST /site-config: the limits this site chose, in the names the token manager uses.
 *
 * Moodle keeps one request limit per counter (see {@see request_limit_defaults}) and the token manager names the
 * counters of the contract. Two of them are named differently on each side. Jedomi is counted by the services too
 * (one question is one request; its follow-up rounds do not count). The messages of the AI tutor
 * (`local_dttutor_messages`) are counted by the service, which needs the limit the site chose.
 *
 * @package    aiprovider_datacurso
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class site_config_body {
    /** @var int Highest limit the token manager accepts for a counter. */
    public const MAX_LIMIT = 10000000;

    /** @var int Highest credit limit the token manager accepts (a thousand times the request limit). */
    public const MAX_CREDIT_LIMIT = 10000000000;

    /** @var int Longest window, in seconds, that the token manager accepts (366 days). */
    public const MAX_WINDOW_SECONDS = 366 * DAYSECS;

    /**
     * Counter of Moodle => counter of the contract.
     *
     * @var array<string, string>
     */
    public const COUNTERS = [
        'local_socialcert' => 'local_socialcert',
        'local_datacurso_ratings' => 'local_datacurso_ratings',
        'report_lifestory' => 'report_lifestory',
        'local_forum_ai' => 'local_forum_ai',
        'local_assign_ai' => 'local_assign_ai',
        'local_dttutor' => 'local_dttutor',
        request_limit_defaults::COUNTER_TUTOR_MESSAGES => 'local_dttutor_messages',
        'aiprovider_datacurso' => 'provider_text',
        request_limit_defaults::COUNTER_PROVIDER_IMAGE => 'provider_image',
        'local_coursegen' => 'local_coursegen_course',
        request_limit_defaults::COUNTER_COURSEGEN_ACTIVITY => 'local_coursegen_activity',
        'local_coursedynamicrules' => 'local_coursedynamicrules',
        'local_jedomi' => 'local_jedomi',
    ];

    /**
     * The body, without the signing secret (the first registration adds it).
     *
     * The token manager keeps one configuration per license and site, so when several tenants use the same license their
     * settings are combined (see {@see request_limit()} and {@see credit_limit()}).
     *
     * @param int[] $tenantids Scopes that use the license; the site scope alone by default.
     * @return array
     */
    public static function build(array $tenantids = [tenant_resolver::NO_TENANT]): array {
        global $CFG;
        return [
            'site_id' => datacurso_api_base::get_site_uuid(),
            'site_url' => $CFG->wwwroot,
            'request_limits' => self::request_limits($tenantids),
            'credit_limit' => self::credit_limit($tenantids),
        ];
    }

    /**
     * The request limit of every counter of the contract.
     *
     * @param int[] $tenantids Scopes that use the license.
     * @return array<string, array{enable: bool, limit: int, window_seconds: int, single: bool}>
     */
    private static function request_limits(array $tenantids): array {
        $limits = [];
        foreach (self::COUNTERS as $counterid => $name) {
            $limits[$name] = self::request_limit($counterid, $tenantids);
        }
        return $limits;
    }

    /**
     * The request limit of one counter: enabled when any of the scopes enables it, with the lowest limit and the longest
     * window of those that do, and one request at a time when any scope asks for it.
     *
     * @param string $counterid Counter id in Moodle.
     * @param int[] $tenantids Scopes that use the license.
     * @return array{enable: bool, limit: int, window_seconds: int, single: bool}
     */
    private static function request_limit(string $counterid, array $tenantids): array {
        $all = [];
        $enabled = [];
        $single = false;
        foreach ($tenantids as $tenantid) {
            $settings = limit_settings::get_request_settings($counterid, $tenantid);
            $rule = [
                'limit' => (int) $settings['limit'],
                'window' => limit_settings::window_seconds($settings['windowvalue'], $settings['windowunit']),
            ];
            $all[] = $rule;
            if ($settings['enable']) {
                $enabled[] = $rule;
            }
            $single = limit_settings::is_single_request_enabled($counterid, $tenantid) || $single;
        }
        $rules = $enabled ?: $all;
        $limit = min(array_column($rules, 'limit'));
        $window = max(array_column($rules, 'window'));
        $clamped = [min(self::MAX_LIMIT, $limit), min(self::MAX_WINDOW_SECONDS, $window)];
        if ($clamped !== [$limit, $window]) {
            // One counter outside the range of the token manager would make it refuse the whole registration.
            debugging("Request limit of {$counterid} is out of the range of the services and was clamped", DEBUG_DEVELOPER);
        }
        return [
            'enable' => $enabled !== [],
            'limit' => $clamped[0],
            'window_seconds' => $clamped[1],
            'single' => $single,
        ];
    }

    /**
     * The credit limit of the provider.
     *
     * Every request carries the credit limit of its tenant in signed headers, and the token manager lets a registered
     * one replace them only when it is stricter. So the license shared by several scopes registers the loosest
     * combination (on only when all of them limit credits, highest limit, shortest window): each tenant keeps its own
     * limit and none is tightened by another.
     *
     * @param int[] $tenantids Scopes that use the license.
     * @return array{enable: bool, limit: int, window_seconds: int}
     */
    private static function credit_limit(array $tenantids): array {
        $rules = [];
        foreach ($tenantids as $tenantid) {
            $settings = limit_settings::get_credit_settings('aiprovider_datacurso', $tenantid);
            $rules[] = [
                'enable' => (bool) $settings['enable'],
                'limit' => (int) $settings['limit'],
                'window' => limit_settings::window_seconds($settings['windowvalue'], $settings['windowunit']),
            ];
        }
        // A limit of 0 is unlimited, so it is the loosest of all.
        $limits = array_column($rules, 'limit');
        $limit = min($limits) <= 0 ? min($limits) : max($limits);
        $window = min(array_column($rules, 'window'));
        $clamped = [min(self::MAX_CREDIT_LIMIT, $limit), min(self::MAX_WINDOW_SECONDS, $window)];
        if ($clamped !== [$limit, $window]) {
            debugging('The credit limit is out of the range of the services and was clamped', DEBUG_DEVELOPER);
        }
        return [
            'enable' => (bool) min(array_column($rules, 'enable')),
            'limit' => $clamped[0],
            'window_seconds' => $clamped[1],
        ];
    }
}
