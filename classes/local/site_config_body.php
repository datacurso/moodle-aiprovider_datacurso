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
     * @return array
     */
    public static function build(): array {
        global $CFG;
        return [
            'site_id' => datacurso_api_base::get_site_uuid(),
            'site_url' => $CFG->wwwroot,
            'request_limits' => self::request_limits(),
            'credit_limit' => self::credit_limit(),
        ];
    }

    /**
     * The request limit of every counter of the contract.
     *
     * @return array<string, array{enable: bool, limit: int, window_seconds: int, single: bool}>
     */
    private static function request_limits(): array {
        $limits = [];
        foreach (self::COUNTERS as $counterid => $name) {
            $limits[$name] = self::request_limit($counterid);
        }
        return $limits;
    }

    /**
     * The request limit of one counter.
     *
     * @param string $counterid Counter id in Moodle.
     * @return array{enable: bool, limit: int, window_seconds: int, single: bool}
     */
    private static function request_limit(string $counterid): array {
        $settings = limit_settings::get_request_settings($counterid);
        $limit = (int) $settings['limit'];
        $window = limit_settings::window_seconds($settings['windowvalue'], $settings['windowunit']);
        $clamped = [min(self::MAX_LIMIT, $limit), min(self::MAX_WINDOW_SECONDS, $window)];
        if ($clamped !== [$limit, $window]) {
            // One counter outside the range of the token manager would make it refuse the whole registration.
            debugging("Request limit of {$counterid} is out of the range of the services and was clamped", DEBUG_DEVELOPER);
        }
        return [
            'enable' => (bool) $settings['enable'],
            'limit' => $clamped[0],
            'window_seconds' => $clamped[1],
            'single' => limit_settings::is_single_request_enabled($counterid),
        ];
    }

    /**
     * The credit limit of the provider.
     *
     * @return array{enable: bool, limit: int, window_seconds: int}
     */
    private static function credit_limit(): array {
        $settings = limit_settings::get_credit_settings('aiprovider_datacurso');
        $limit = (int) $settings['limit'];
        $window = limit_settings::window_seconds($settings['windowvalue'], $settings['windowunit']);
        $clamped = [min(self::MAX_CREDIT_LIMIT, $limit), min(self::MAX_WINDOW_SECONDS, $window)];
        if ($clamped !== [$limit, $window]) {
            debugging('The credit limit is out of the range of the services and was clamped', DEBUG_DEVELOPER);
        }
        return [
            'enable' => (bool) $settings['enable'],
            'limit' => $clamped[0],
            'window_seconds' => $clamped[1],
        ];
    }
}
