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
 * Reads and writes the per-service limits kept by the provider.
 *
 * Two independent limits exist per service (the id of a suite plugin, or `aiprovider_datacurso` itself):
 *  - The credit limit (`ratelimit_{service}_enable|limit|window|creditperaction`) is sent to the Datacurso
 *    service, which counts the credits consumed once the AI answers.
 *  - The request limit (`ratelimit_{service}_requests_enable|limit|window|single`) is registered, signed, with the
 *    token manager (see {@see site_config_body}), and the services count it in one single counter. Moodle does not
 *    count requests. It is ON by default with the values of {@see request_limit_defaults} until the administrator
 *    stores a choice.
 *
 * The windows are JSON `{"value": int, "unit": "minutes|hours|days"}`. The config names and encodings of the
 * credit limit are the ones the former Configuration tab wrote, so existing sites keep their values.
 *
 * @package    aiprovider_datacurso
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class limit_settings {
    /** @var string[] Allowed window units. */
    public const UNITS = ['minutes', 'hours', 'days'];

    /** @var int Request limit of a counter that has no default (never applied while it is off). */
    public const DEFAULT_REQUEST_LIMIT = 10;

    /**
     * Credit limit of a service as the settings form shows it.
     *
     * Catalog defaults are merged with the stored JSON map. For Jedomi, a stored 'default' (saved while it had a
     * single action) prefills every action before the catalog, as the provider does.
     *
     * @param string $serviceid Service id.
     * @return array{enable: int, limit: int, windowvalue: int, windowunit: string, credit: array<string, int>}
     */
    public static function get_credit_settings(string $serviceid): array {
        $storedlimit = get_config('aiprovider_datacurso', "ratelimit_{$serviceid}_limit");
        $limit = ($storedlimit === false || $storedlimit === '')
            ? provider::get_default_window_limit($serviceid)
            : (int) $storedlimit;

        $stored = json_decode((string) get_config('aiprovider_datacurso', "ratelimit_{$serviceid}_creditperaction"), true);
        $stored = is_array($stored) ? $stored : [];
        $legacy = $serviceid === 'local_jedomi' ? ($stored['default'] ?? null) : null;
        $credit = [];
        foreach (provider::get_actions_for_service($serviceid) as $action) {
            $credit[$action['key']] = (int) ($stored[$action['key']] ?? $legacy ?? $action['default']);
        }

        [$windowvalue, $windowunit] = self::read_window("ratelimit_{$serviceid}_window");

        return [
            'enable' => (int) get_config('aiprovider_datacurso', "ratelimit_{$serviceid}_enable") === 1 ? 1 : 0,
            'limit' => $limit,
            'windowvalue' => $windowvalue,
            'windowunit' => $windowunit,
            'credit' => $credit,
        ];
    }

    /**
     * Store the credit limit of a service.
     *
     * No capability check: the caller decides who may change the configuration.
     *
     * @param string $serviceid Service id.
     * @param bool $enable Whether the limit is on.
     * @param int $limit Credits per window, 0 for unlimited.
     * @param int $windowvalue Window length.
     * @param string $windowunit Window unit, one of UNITS.
     * @param array $credit Credits per action (key => credits); keys that are not actions of the service are dropped.
     * @return void
     */
    public static function save_credit_settings(
        string $serviceid,
        bool $enable,
        int $limit,
        int $windowvalue,
        string $windowunit,
        array $credit
    ): void {
        $map = [];
        foreach (array_column(provider::get_actions_for_service($serviceid), 'key') as $key) {
            if (isset($credit[$key])) {
                $map[$key] = max(0, (int) $credit[$key]);
            }
        }

        self::set_config_audited("ratelimit_{$serviceid}_enable", $enable ? 1 : 0);
        self::set_config_audited("ratelimit_{$serviceid}_limit", max(0, $limit));
        self::set_config_audited("ratelimit_{$serviceid}_creditperaction", json_encode($map));
        self::set_config_audited("ratelimit_{$serviceid}_window", self::encode_window($windowvalue, $windowunit));
    }

    /**
     * Request limit of a counter as it applies and as the settings form shows it.
     *
     * Each value that was never stored takes the default of {@see request_limit_defaults}: the limit is ON by default
     * for every counter that has one, and a stored value (an administrator's choice, including "off") always wins.
     * A counter without a default stays off until it is configured.
     *
     * @param string $serviceid Counter id: the service id, or a counter of the service (see request_limit_defaults).
     * @return array{enable: int, limit: int, windowvalue: int, windowunit: string}
     */
    public static function get_request_settings(string $serviceid): array {
        $default = request_limit_defaults::get($serviceid);

        $storedlimit = get_config('aiprovider_datacurso', "ratelimit_{$serviceid}_requests_limit");
        if ($storedlimit === false || $storedlimit === '') {
            $limit = $default['limit'] ?? self::DEFAULT_REQUEST_LIMIT;
        } else {
            $limit = max(1, (int) $storedlimit);
        }

        [$windowvalue, $windowunit] = self::read_window(
            "ratelimit_{$serviceid}_requests_window",
            $default['windowvalue'] ?? 1,
            $default['windowunit'] ?? 'hours'
        );

        $storedenable = get_config('aiprovider_datacurso', "ratelimit_{$serviceid}_requests_enable");
        $enable = ($storedenable === false || $storedenable === '') ? $default !== null : (int) $storedenable === 1;

        return [
            'enable' => $enable ? 1 : 0,
            'limit' => $limit,
            'windowvalue' => $windowvalue,
            'windowunit' => $windowunit,
        ];
    }

    /**
     * Store the request limit of a service.
     *
     * No capability check: the caller decides who may change the configuration.
     *
     * @param string $serviceid Service id.
     * @param bool $enable Whether the limit is on.
     * @param int $limit Requests per window, at least 1.
     * @param int $windowvalue Window length, at least 1.
     * @param string $windowunit Window unit, one of UNITS.
     * @return void
     */
    public static function save_request_settings(
        string $serviceid,
        bool $enable,
        int $limit,
        int $windowvalue,
        string $windowunit
    ): void {
        self::set_config_audited("ratelimit_{$serviceid}_requests_enable", $enable ? 1 : 0);
        self::set_config_audited("ratelimit_{$serviceid}_requests_limit", max(1, $limit));
        self::set_config_audited("ratelimit_{$serviceid}_requests_window", self::encode_window($windowvalue, $windowunit));
    }

    /**
     * Whether a user may have only one request of a counter in flight; the services enforce it (see {@see site_config_body}).
     *
     * On by default for every counter that has a default limit; a stored choice of the administrator always wins.
     *
     * @param string $serviceid Counter id.
     * @return bool
     */
    public static function is_single_request_enabled(string $serviceid): bool {
        $stored = get_config('aiprovider_datacurso', "ratelimit_{$serviceid}_requests_single");
        if ($stored === false || $stored === '') {
            return request_limit_defaults::has_counter($serviceid);
        }
        return (int) $stored === 1;
    }

    /**
     * Store whether a user may have only one request of a counter in flight.
     *
     * No capability check: the caller decides who may change the configuration.
     *
     * @param string $serviceid Counter id.
     * @param bool $enable Whether only one request at a time is allowed.
     * @return void
     */
    public static function save_single_request(string $serviceid, bool $enable): void {
        self::set_config_audited("ratelimit_{$serviceid}_requests_single", $enable ? 1 : 0);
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

    /**
     * Encode a window as the JSON the settings store, normalising an invalid length or unit.
     *
     * @param int $value Window length.
     * @param string $unit Window unit.
     * @return string
     */
    public static function encode_window(int $value, string $unit): string {
        return json_encode([
            'value' => $value > 0 ? $value : 1,
            'unit' => in_array($unit, self::UNITS, true) ? $unit : 'hours',
        ]);
    }

    /**
     * Read a stored window.
     *
     * @param string $name Config name.
     * @param int $defaultvalue Window length used when nothing valid is stored.
     * @param string $defaultunit Window unit used when nothing valid is stored.
     * @return array{0: int, 1: string} Window length and unit; one hour unless the defaults say otherwise.
     */
    private static function read_window(string $name, int $defaultvalue = 1, string $defaultunit = 'hours'): array {
        $window = json_decode((string) get_config('aiprovider_datacurso', $name), true);
        $value = is_array($window) && (int) ($window['value'] ?? 0) > 0 ? (int) $window['value'] : $defaultvalue;
        $unit = is_array($window) && in_array(($window['unit'] ?? ''), self::UNITS, true) ? $window['unit'] : $defaultunit;
        return [$value, $unit];
    }

    /**
     * Store a plugin setting, writing a config_log row only when the value actually changes.
     *
     * Saving a form re-submits every field, so logging unconditionally would fill the audit trail with rows that
     * record no change.
     *
     * @param string $name Setting name.
     * @param mixed $value New value (stored as a string, as set_config does).
     * @return void
     */
    private static function set_config_audited(string $name, mixed $value): void {
        $previous = get_config('aiprovider_datacurso', $name);
        $changed = $previous === false || (string) $previous !== (string) $value;
        set_config($name, $value, 'aiprovider_datacurso', $changed);
    }
}
