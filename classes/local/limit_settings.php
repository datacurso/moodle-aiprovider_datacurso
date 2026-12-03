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
 * Reads and writes the per-service limits kept in the configuration of the Datacurso provider instance.
 *
 * On Moodle 5.x the limits are not plugin settings: they are stored in the configuration of the provider instance
 * ("Site administration > AI > AI providers > Datacurso"), which is where the limiter and the consumer plugins read
 * them. They are edited on the settings page of each plugin and of the provider itself (plugins list); the instance
 * form only carries them in hidden fields. This class gives the rest of the plugin the same API the Moodle 4.5 line has, so
 * {@see request_limiter} and {@see limit_consistency} are identical on both lines.
 *
 * Two independent limits exist per service (the id of a suite plugin, or `aiprovider_datacurso` itself):
 *  - The credit limit is sent to the Datacurso service, which counts the credits consumed once the AI answers. It is
 *    stored as `ratelimit_{service}_enable`, `_limit`, `_window_value`, `_window_unit` and
 *    `_credit_{actionkey}`.
 *  - The request limit never leaves Moodle: {@see request_limiter} counts it before each request is sent. It is stored
 *    as `ratelimit_{service}_requests_enable`, `_limit`, `_window_value` and `_window_unit` (minutes, hours or days).
 *
 * Values the form could not validate on the server are normalised when they are read.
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
     * The first Datacurso provider instance of the site, enabled or not.
     *
     * Used to link to the instance page; the limits are only read from an enabled instance.
     *
     * @return provider|null Null when the site has no Datacurso instance.
     */
    public static function get_first_provider_instance(): ?provider {
        global $DB;

        $manager = new \core_ai\manager($DB);
        foreach ($manager->get_provider_instances() as $instance) {
            if ($instance->get_name() === 'aiprovider_datacurso') {
                return $instance;
            }
        }
        return null;
    }

    /**
     * Credit limit of a service as the settings form shows it.
     *
     * Saved instance values are merged with the catalogue defaults. For Jedomi, a saved 'default' credit (saved while
     * it had a single action) prefills every action before the catalogue, as the provider does. A window of an earlier
     * version in seconds, months or years is shown in the units of the form (minutes or days).
     *
     * @param string $serviceid Service id.
     * @return array{enable: int, limit: int, windowvalue: int, windowunit: string, credit: array<string, int>}
     */
    public static function get_credit_settings(string $serviceid): array {
        $config = self::get_provider_instance()?->config ?? [];

        $stored = $config["ratelimit_{$serviceid}_limit"] ?? null;
        $limit = ($stored === null || $stored === '')
            ? provider::get_default_window_limit($serviceid)
            : max(0, (int) $stored);

        [$windowvalue, $windowunit] = self::normalise_credit_window(
            (int) ($config["ratelimit_{$serviceid}_window_value"] ?? 1),
            (string) ($config["ratelimit_{$serviceid}_window_unit"] ?? 'hours')
        );

        return [
            'enable' => (int) ($config["ratelimit_{$serviceid}_enable"] ?? 0) === 1 ? 1 : 0,
            'limit' => $limit,
            'windowvalue' => $windowvalue,
            'windowunit' => $windowunit,
            'credit' => self::get_credit_defaults($serviceid, $config),
        ];
    }

    /**
     * Credits per action of a service: the saved value of each action, then the catalogue default.
     *
     * For Jedomi, a saved `ratelimit_local_jedomi_credit_default` (saved while Jedomi had a single action) prefills
     * every action before the catalogue, as {@see provider::get_credit_for_action()} does.
     *
     * @param string $serviceid Service id.
     * @param array $config Instance config, keyed by setting name.
     * @return array<string, int> Action key => credits.
     */
    public static function get_credit_defaults(string $serviceid, array $config): array {
        $legacy = $serviceid === 'local_jedomi' ? ($config["ratelimit_{$serviceid}_credit_default"] ?? null) : null;

        $credits = [];
        foreach (provider::get_actions_for_service($serviceid) as $action) {
            $key = $action['key'];
            $credits[$key] = (int) ($config["ratelimit_{$serviceid}_credit_{$key}"] ?? $legacy ?? $action['default']);
        }
        return $credits;
    }

    /**
     * Store the credit limit of a service in the instance config.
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
     * @throws \coding_exception When there is no enabled provider instance to keep the limit in.
     */
    public static function save_credit_settings(
        string $serviceid,
        bool $enable,
        int $limit,
        int $windowvalue,
        string $windowunit,
        array $credit
    ): void {
        $changes = [
            "ratelimit_{$serviceid}_enable" => $enable ? 1 : 0,
            "ratelimit_{$serviceid}_limit" => max(0, $limit),
            "ratelimit_{$serviceid}_window_value" => $windowvalue > 0 ? $windowvalue : 1,
            "ratelimit_{$serviceid}_window_unit" => in_array($windowunit, self::UNITS, true) ? $windowunit : 'hours',
        ];
        foreach (array_column(provider::get_actions_for_service($serviceid), 'key') as $key) {
            if (isset($credit[$key])) {
                $changes["ratelimit_{$serviceid}_credit_{$key}"] = max(0, (int) $credit[$key]);
            }
        }
        self::update_instance_config($changes);
    }

    /**
     * Store the request limit of a service in the instance config.
     *
     * No capability check: the caller decides who may change the configuration.
     *
     * @param string $serviceid Service id.
     * @param bool $enable Whether the limit is on.
     * @param int $limit Requests per window, at least 1.
     * @param int $windowvalue Window length, at least 1.
     * @param string $windowunit Window unit, one of UNITS.
     * @return void
     * @throws \coding_exception When there is no enabled provider instance to keep the limit in.
     */
    public static function save_request_settings(
        string $serviceid,
        bool $enable,
        int $limit,
        int $windowvalue,
        string $windowunit
    ): void {
        self::update_instance_config([
            "ratelimit_{$serviceid}_requests_enable" => $enable ? 1 : 0,
            "ratelimit_{$serviceid}_requests_limit" => max(1, $limit),
            "ratelimit_{$serviceid}_requests_window_value" => $windowvalue > 0 ? $windowvalue : 1,
            "ratelimit_{$serviceid}_requests_window_unit" => in_array($windowunit, self::UNITS, true) ? $windowunit : 'hours',
        ]);
    }

    /**
     * Merge settings into the config of the enabled provider instance, keeping every other key (license key included).
     *
     * @param array $changes Config keys to set, as name => value.
     * @return void
     * @throws \coding_exception When there is no enabled provider instance.
     */
    private static function update_instance_config(array $changes): void {
        global $DB;

        $instance = self::get_provider_instance();
        if ($instance === null) {
            throw new \coding_exception('The limits are kept in an enabled Datacurso provider instance, and there is none');
        }
        (new \core_ai\manager($DB))->update_provider_instance(
            provider: $instance,
            config: $changes + ($instance->config ?? [])
        );
    }

    /**
     * Express a stored credit window in the units of the settings form (minutes, hours or days).
     *
     * The instance form of earlier versions also offered seconds, months and years.
     *
     * @param int $value Stored window length.
     * @param string $unit Stored window unit.
     * @return array{0: int, 1: string} Window length (at least 1) and unit; one hour when nothing valid is stored.
     */
    private static function normalise_credit_window(int $value, string $unit): array {
        $value = $value > 0 ? $value : 1;
        return match (true) {
            in_array($unit, self::UNITS, true) => [$value, $unit],
            $unit === 'seconds' => [max(1, (int) ceil($value / MINSECS)), 'minutes'],
            $unit === 'months' => [$value * 30, 'days'],
            $unit === 'years' => [$value * 365, 'days'],
            default => [$value, 'hours'],
        };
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
