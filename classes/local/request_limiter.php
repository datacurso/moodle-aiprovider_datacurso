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
 * Per-user request limit, enforced inside Moodle before a request is sent to a Datacurso service.
 *
 * The credit limit is counted by the Datacurso service after the AI answers, so many simultaneous requests of
 * one user can all pass it. This limit is counted here, before the request leaves Moodle, and atomically: the
 * counter of a user and service is read and updated under a Moodle lock, so parallel requests cannot overtake it.
 *
 * The engine works for any service id, but the outbound paths only limit the services in SUPPORTED_SERVICES.
 *
 * Rules:
 *  - The counter is taken before sending, so a request that later fails still counts.
 *  - The window starts with the first request after the previous window ended and lasts the configured time.
 *  - A refusal reports the end of the window as the moment to try again, and does not move the window.
 *  - If the lock cannot be obtained the request is refused (fail closed).
 *  - Requests without a user (cli, cron, system) and to a path no service claims are not limited.
 *
 * @package    aiprovider_datacurso
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class request_limiter {
    /** @var string Table holding the counters. */
    public const TABLE = 'aiprovider_datacurso_reqlimit';

    /**
     * Services that offer and enforce the request limit. The engine is generic; only these services use it.
     *
     * @var string[]
     */
    public const SUPPORTED_SERVICES = ['local_socialcert'];

    /** @var int Seconds to wait for the lock of a user and service. */
    private const LOCK_TIMEOUT = 5;

    /** @var int Seconds after which to try again when the lock could not be obtained. */
    private const LOCK_RETRY_AFTER = MINSECS;

    /**
     * Whether a service offers and enforces the request limit.
     *
     * @param string|null $serviceid Service id.
     * @return bool
     */
    public static function is_supported(?string $serviceid): bool {
        return $serviceid !== null && in_array($serviceid, self::SUPPORTED_SERVICES, true);
    }

    /**
     * Count a request of a user to the service the path belongs to.
     *
     * This is what the outbound paths call: a service that is not in SUPPORTED_SERVICES is never limited, whatever
     * its configuration says.
     *
     * @param string $path Request path starting with '/'.
     * @param int $userid Moodle user id, 0 when there is none.
     * @param int|null $now Current time, for tests.
     * @return int 0 when the request may be sent, otherwise the moment (unix time) the user may try again.
     */
    public static function consume_for_path(string $path, int $userid, ?int $now = null): int {
        $serviceid = ratelimiter::resolve_service_for_path($path);
        return self::is_supported($serviceid) ? self::consume($serviceid, $userid, $now) : 0;
    }

    /**
     * Count a request of a user to a service.
     *
     * @param string|null $serviceid Service id, null when the path belongs to none.
     * @param int $userid Moodle user id, 0 when there is none.
     * @param int|null $now Current time, for tests.
     * @param int $locktimeout Seconds to wait for the lock.
     * @return int 0 when the request may be sent, otherwise the moment (unix time) the user may try again.
     */
    public static function consume(
        ?string $serviceid,
        int $userid,
        ?int $now = null,
        int $locktimeout = self::LOCK_TIMEOUT
    ): int {
        global $DB;

        if ($serviceid === null || $serviceid === '' || $userid <= 0) {
            return 0;
        }
        // On Workplace the limit is the one of the tenant of the user.
        $settings = limit_settings::get_request_settings($serviceid, tenant_resolver::get_tenant_id($userid));
        if (!$settings['enable']) {
            return 0;
        }

        $now ??= time();
        $window = limit_settings::window_seconds($settings['windowvalue'], $settings['windowunit']);

        $lock = \core\lock\lock_config::get_lock_factory('aiprovider_datacurso')
            ->get_lock(self::lock_resource($userid, $serviceid), $locktimeout);
        if (!$lock) {
            return $now + self::LOCK_RETRY_AFTER;
        }

        try {
            $row = $DB->get_record(self::TABLE, ['userid' => $userid, 'service' => $serviceid]);
            if (!$row) {
                $DB->insert_record(self::TABLE, (object) [
                    'userid' => $userid,
                    'service' => $serviceid,
                    'windowstart' => $now,
                    'requests' => 1,
                    'timemodified' => $now,
                ]);
                return 0;
            }

            if ((int) $row->windowstart + $window <= $now) {
                $row->windowstart = $now;
                $row->requests = 1;
            } else if ((int) $row->requests < $settings['limit']) {
                $row->requests = (int) $row->requests + 1;
            } else {
                return (int) $row->windowstart + $window;
            }
            $row->timemodified = $now;
            $DB->update_record(self::TABLE, $row);
            return 0;
        } finally {
            $lock->release();
        }
    }

    /**
     * Lock resource that serialises the requests of one user to one service.
     *
     * @param int $userid Moodle user id.
     * @param string $serviceid Service id.
     * @return string
     */
    public static function lock_resource(int $userid, string $serviceid): string {
        return 'reqlimit_' . $userid . '_' . $serviceid;
    }

    /**
     * Text shown to the user when a request is refused, the same one the service refusal shows.
     *
     * @param int $resetat Moment (unix time) the user may try again.
     * @return string
     */
    public static function get_refusal_message(int $resetat): string {
        $retryat = $resetat > 0 ? userdate($resetat, get_string('strftimedatetime', 'langconfig')) : '';
        return get_string('error_ratelimit_exceeded', 'aiprovider_datacurso', $retryat);
    }
}
