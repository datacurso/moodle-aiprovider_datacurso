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
 * The engine works for any counter id; the counters that exist, and their default limits, are the ones of
 * {@see request_limit_defaults}. The limit is ON by default for all of them until the administrator stores a choice.
 *
 * Rules:
 *  - The counter is taken before sending, so a request that later fails still counts.
 *  - The window starts with the first request after the previous window ended and lasts the configured time.
 *  - A refusal reports the end of the window as the moment to try again, and does not move the window.
 *  - If the lock cannot be obtained the request is refused (fail closed).
 *  - Flows are counted, not internal calls: Course Creator AI, Smart Rules AI and Tutor AI count only the request that
 *    starts the flow (see resolve_counter), and a caller can mark a request as a follow-up of a flow that was already
 *    counted (see consume).
 *  - Requests without a user (cli, cron, system), to a path no service claims and to a privacy path are not limited.
 *    A deletion of personal data must never be blocked by a limit.
 *
 * @package    aiprovider_datacurso
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class request_limiter {
    /** @var string Table holding the counters. */
    public const TABLE = 'aiprovider_datacurso_reqlimit';

    /** @var int Seconds to wait for the lock of a user and service. */
    private const LOCK_TIMEOUT = 5;

    /** @var int Seconds after which to try again when the lock could not be obtained. */
    private const LOCK_RETRY_AFTER = MINSECS;

    /**
     * Whether a counter offers and enforces the request limit.
     *
     * @param string|null $counterid Counter id, normally the id of a service.
     * @return bool
     */
    public static function is_supported(?string $counterid): bool {
        return request_limit_defaults::has_counter($counterid);
    }

    /**
     * Counter a request is counted in, or null when the request does not count.
     *
     * - A privacy path (see {@see privacy_routes}) never counts, whatever the service.
     * - The service is the one of the path; `/activity/` belongs to the calling plugin (Course Creator AI or Smart Rules
     *   AI), and a `/provider/` request made on behalf of another suite plugin counts for that plugin.
     * - Flows count by their start: Course Creator AI counts `/course/init` (courses) and `/activity/init` (its own
     *   activity counter), Smart Rules AI counts `/activity/init` and Tutor AI counts `/chat/start/v2`. The reads,
     *   uploads, feedback and replies of a flow already started do not count.
     * - The images of the Moodle core AI placements have a counter of their own, apart from text and summaries.
     *
     * @param string $path Request path starting with '/'; a query string is ignored.
     * @param string|null $callercomponent Frankenstyle name of the plugin that makes the request, when known.
     * @return string|null Counter id, null when the request is not limited.
     */
    public static function resolve_counter(string $path, ?string $callercomponent = null): ?string {
        if (privacy_routes::is_privacy_path($path)) {
            return null;
        }
        $path = '/' . trim((string) strtok($path, '?#'), '/');

        $service = ratelimiter::resolve_service_for_path($path, $callercomponent);
        if (
            $service === 'aiprovider_datacurso' && $callercomponent !== null && $callercomponent !== $service
            && request_limit_defaults::counters_of($callercomponent)
        ) {
            $service = $callercomponent;
        }

        return match ($service) {
            null => null,
            'aiprovider_datacurso' => str_contains($path, '/images/') ? request_limit_defaults::COUNTER_PROVIDER_IMAGE : $service,
            'local_coursegen' => match ($path) {
                '/course/init' => $service,
                '/activity/init' => request_limit_defaults::COUNTER_COURSEGEN_ACTIVITY,
                default => null,
            },
            'local_coursedynamicrules' => $path === '/activity/init' ? $service : null,
            'local_dttutor' => $path === '/chat/start/v2' ? $service : null,
            default => $service,
        };
    }

    /**
     * Count a request of a user to the counter the path belongs to.
     *
     * This is what the outbound paths call: a path that no counter claims is never limited.
     *
     * @param string $path Request path starting with '/'.
     * @param int $userid Moodle user id, 0 when there is none.
     * @param int|null $now Current time, for tests.
     * @param string|null $callercomponent Frankenstyle name of the plugin that makes the request, when known.
     * @param bool $followup True when the caller says, server side, that the request continues a flow already counted.
     * @return int 0 when the request may be sent, otherwise the moment (unix time) the user may try again.
     */
    public static function consume_for_path(
        string $path,
        int $userid,
        ?int $now = null,
        ?string $callercomponent = null,
        bool $followup = false
    ): int {
        return self::reserve_for_path($path, $userid, $now, $callercomponent, $followup)->resetat;
    }

    /**
     * Count a request of a user to the counter the path belongs to, and say what was counted.
     *
     * Same as {@see consume_for_path()}, but the result can give the use back with {@see refund()} when the request
     * is refused by the service without running.
     *
     * @param string $path Request path starting with '/'.
     * @param int $userid Moodle user id, 0 when there is none.
     * @param int|null $now Current time, for tests.
     * @param string|null $callercomponent Frankenstyle name of the plugin that makes the request, when known.
     * @param bool $followup True when the caller says, server side, that the request continues a flow already counted.
     * @return request_use
     */
    public static function reserve_for_path(
        string $path,
        int $userid,
        ?int $now = null,
        ?string $callercomponent = null,
        bool $followup = false
    ): request_use {
        $counterid = self::resolve_counter($path, $callercomponent);
        if ($counterid === null) {
            return request_use::uncounted();
        }
        return self::reserve($counterid, $userid, $now, self::LOCK_TIMEOUT, $followup);
    }

    /**
     * Count a request of a user to a service.
     *
     * @param string|null $serviceid Service id, null when the path belongs to none.
     * @param int $userid Moodle user id, 0 when there is none.
     * @param int|null $now Current time, for tests.
     * @param int $locktimeout Seconds to wait for the lock.
     * @param bool $followup True when the request continues a flow that was already counted: it is then let through
     *        without counting, but only when the user has a counted request in the current window. A follow-up with
     *        nothing counted before it is counted as the start of a flow, so the mark can never open a free flow.
     * @return int 0 when the request may be sent, otherwise the moment (unix time) the user may try again.
     */
    public static function consume(
        ?string $serviceid,
        int $userid,
        ?int $now = null,
        int $locktimeout = self::LOCK_TIMEOUT,
        bool $followup = false
    ): int {
        return self::reserve($serviceid, $userid, $now, $locktimeout, $followup)->resetat;
    }

    /**
     * Count a request of a user to a service, and say what was counted.
     *
     * @param string|null $serviceid Service id, null when the path belongs to none.
     * @param int $userid Moodle user id, 0 when there is none.
     * @param int|null $now Current time, for tests.
     * @param int $locktimeout Seconds to wait for the lock.
     * @param bool $followup See {@see consume()}.
     * @return request_use What the limit did: refused, counted a use or counted nothing.
     */
    public static function reserve(
        ?string $serviceid,
        int $userid,
        ?int $now = null,
        int $locktimeout = self::LOCK_TIMEOUT,
        bool $followup = false
    ): request_use {
        if ($serviceid === null || $serviceid === '' || $userid <= 0) {
            return request_use::uncounted();
        }
        $settings = limit_settings::get_request_settings($serviceid);
        if (!$settings['enable']) {
            return request_use::uncounted();
        }

        $now ??= time();
        $window = limit_settings::window_seconds($settings['windowvalue'], $settings['windowunit']);

        $lock = \core\lock\lock_config::get_lock_factory('aiprovider_datacurso')
            ->get_lock(self::lock_resource($userid, $serviceid), $locktimeout);
        if (!$lock) {
            return request_use::refused($now + self::LOCK_RETRY_AFTER);
        }

        try {
            return self::count_under_lock($serviceid, $userid, $now, $window, (int) $settings['limit'], $followup);
        } finally {
            $lock->release();
        }
    }

    /**
     * Give back the use a request counted, because the service refused it without running it.
     *
     * Only a use that was counted is given back, once, and only while it belongs to the window that is still open: a
     * use of a window that already ended is not taken from the next one. Without the lock the use stays counted,
     * which is the safe side of the limit.
     *
     * @param request_use $use What {@see reserve()} returned for the request.
     * @return void
     */
    public static function refund(request_use $use): void {
        global $DB;

        if (!$use->is_refundable()) {
            return;
        }
        $lock = \core\lock\lock_config::get_lock_factory('aiprovider_datacurso')
            ->get_lock(self::lock_resource($use->userid, $use->serviceid), self::LOCK_TIMEOUT);
        if (!$lock) {
            return;
        }

        try {
            $row = $DB->get_record(self::TABLE, ['userid' => $use->userid, 'service' => $use->serviceid]);
            if ($row && (int) $row->windowstart === $use->windowstart && (int) $row->requests > 0) {
                $row->requests = (int) $row->requests - 1;
                $row->timemodified = time();
                $DB->update_record(self::TABLE, $row);
            }
            $use->mark_refunded();
        } finally {
            $lock->release();
        }
    }

    /**
     * Take a use of the counter, with the lock of the user and service held.
     *
     * @param string $serviceid Service id.
     * @param int $userid Moodle user id.
     * @param int $now Current time.
     * @param int $window Window length in seconds.
     * @param int $limit Requests allowed per window.
     * @param bool $followup See {@see consume()}.
     * @return request_use
     */
    private static function count_under_lock(
        string $serviceid,
        int $userid,
        int $now,
        int $window,
        int $limit,
        bool $followup
    ): request_use {
        global $DB;

        $row = $DB->get_record(self::TABLE, ['userid' => $userid, 'service' => $serviceid]);
        if ($followup && $row && (int) $row->requests > 0 && (int) $row->windowstart + $window > $now) {
            return request_use::uncounted();
        }
        if (!$row) {
            $DB->insert_record(self::TABLE, (object) [
                'userid' => $userid,
                'service' => $serviceid,
                'windowstart' => $now,
                'requests' => 1,
                'timemodified' => $now,
            ]);
            return new request_use(0, true, $serviceid, $userid, $now);
        }

        if ((int) $row->windowstart + $window <= $now) {
            $row->windowstart = $now;
            $row->requests = 1;
        } else if ((int) $row->requests < $limit) {
            $row->requests = (int) $row->requests + 1;
        } else {
            return request_use::refused((int) $row->windowstart + $window);
        }
        $row->timemodified = $now;
        $DB->update_record(self::TABLE, $row);
        return new request_use(0, true, $serviceid, $userid, (int) $row->windowstart);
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
