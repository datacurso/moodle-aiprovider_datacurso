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
 * One request in flight per user and plugin.
 *
 * The request limit bounds how many requests a user sends in a window, but a script can still send the whole allowance
 * at the same instant. This turn makes them go one at a time: while a counted request of a user is running, another
 * one of the same user to the same counter is refused at once. The refusal is taken before the request limit is
 * counted, so it spends nothing, and before anything is sent.
 *
 * Rules:
 *  - The turn is per user and counter (see request_limiter::resolve_counter), so other users and other plugins are
 *    never blocked, and only the requests the request limit counts take a turn.
 *  - A request marked as the follow-up of a counted flow takes no turn: it belongs to a flow already admitted.
 *  - Background work (cli, cron, scheduled and adhoc tasks) takes no turn: it is not started at will by the user, its
 *    parallelism is bounded by the task runners, and refusing it would only delay queued work.
 *  - It is on by default for every counter and the administrator can turn it off per counter.
 *  - The turn is released when the request ends, and expires by itself if the process dies.
 *
 * @package    aiprovider_datacurso
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class request_inflight {
    /** @var int Seconds after which a turn that was never released expires. */
    public const MAX_LIFETIME = 5 * MINSECS;

    /** @var int Seconds after which a refused request may be tried again. */
    public const RETRY_AFTER = 5;

    /** @var array<string, true> Turns this process holds: some lock factories let a process take its own lock again. */
    private static array $held = [];

    /**
     * Take the turn of a user for the counter a path belongs to.
     *
     * @param string $path Request path starting with '/'.
     * @param int $userid Moodle user id, 0 when there is none.
     * @param string|null $callercomponent Frankenstyle name of the plugin that makes the request, when known.
     * @param bool $followup True when the request continues a flow already counted.
     * @return request_turn|null The turn to release when the request ends, null when the request takes no turn.
     * @throws request_in_progress When the user already has a request of that counter in flight.
     */
    public static function enter(
        string $path,
        int $userid,
        ?string $callercomponent = null,
        bool $followup = false
    ): ?request_turn {
        if ($userid <= 0 || $followup || self::is_background() || privacy_routes::is_privacy_path($path)) {
            return null;
        }
        $counterid = request_limiter::resolve_counter($path, $callercomponent);
        if ($counterid === null || !limit_settings::is_single_request_enabled($counterid)) {
            return null;
        }

        $resource = self::lock_resource($userid, $counterid);
        $lock = isset(self::$held[$resource]) ? false : \core\lock\lock_config::get_lock_factory('aiprovider_datacurso')
            ->get_lock($resource, 0, self::MAX_LIFETIME);
        if (!$lock) {
            throw new request_in_progress(time() + self::RETRY_AFTER);
        }
        self::$held[$resource] = true;
        return new request_turn($resource, $lock);
    }

    /**
     * Give back a turn taken with enter(). Called by the turn itself.
     *
     * @param string $resource Name of the locked resource.
     * @return void
     */
    public static function forget(string $resource): void {
        unset(self::$held[$resource]);
    }

    /**
     * Name of the locked resource for a user and counter.
     *
     * @param int $userid User.
     * @param string $counterid Counter id.
     * @return string
     */
    public static function lock_resource(int $userid, string $counterid): string {
        return 'inflight_' . $userid . '_' . $counterid;
    }

    /**
     * Whether the process is background work, which takes no turn. PHPUnit runs as cli and is not background work.
     *
     * @return bool
     */
    private static function is_background(): bool {
        return CLI_SCRIPT && !PHPUNIT_TEST;
    }
}
