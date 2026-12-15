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
 * Turns a refusal of a Datacurso service into the exception the provider already raises for the same refusal.
 *
 * A service answers 429 with `{"detail": "request_limit_exceeded" | "request_in_progress", "reset_at": <epoch>}` when the
 * user reached the request limit that the token manager enforces, or already has a request running. The consumer
 * plugins handle {@see request_limit_exceeded} and {@see request_in_progress}, so they show their existing message.
 *
 * @package    aiprovider_datacurso
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class service_refusal {
    /** @var string Reason: the user reached the request limit. */
    public const REASON_LIMIT = 'request_limit_exceeded';

    /** @var string Reason: the user already has a request running. */
    public const REASON_IN_PROGRESS = 'request_in_progress';

    /** @var int Furthest ahead, in seconds, that a reset time of a service is believed. */
    public const MAX_RESET_AHEAD = DAYSECS;

    /**
     * A reset time of a service that can be trusted.
     *
     * The value comes from the network, so only a number between now and 24 hours ahead is kept; anything else
     * (a past time, a huge or non numeric value) is dropped.
     *
     * @param mixed $value The `reset_at` value of the answer, as decoded.
     * @return int Unix time, or 0 when the value is missing or out of range.
     */
    public static function bounded_reset_at(mixed $value): int {
        if (!is_int($value) && !is_float($value)) {
            return 0;
        }
        $now = time();
        if ($value <= $now || $value > $now + self::MAX_RESET_AHEAD) {
            return 0;
        }
        return (int) $value;
    }

    /**
     * Exception for the body of a 429 answer.
     *
     * @param string $body Body of the answer; it is not trusted and may not be JSON.
     * @return \moodle_exception|null request_in_progress or request_limit_exceeded, null for any other 429 (such as the
     *         provider rate limit of Jedomi), which keeps the generic HTTP error.
     */
    public static function from_too_many_requests(string $body): ?\moodle_exception {
        $decoded = json_decode($body, true);
        $detail = is_array($decoded) ? ($decoded['detail'] ?? null) : null;
        $rawresetat = is_array($decoded) ? ($decoded['reset_at'] ?? 0) : 0;
        $resetat = self::bounded_reset_at($rawresetat);

        if ($detail === self::REASON_IN_PROGRESS) {
            return new request_in_progress(self::reset_or_default($resetat));
        }
        if ($detail === self::REASON_LIMIT && $resetat > 0) {
            return new request_limit_exceeded($resetat);
        }
        if ($detail === self::REASON_LIMIT) {
            return new request_limit_exceeded(time() + request_inflight::RETRY_AFTER);
        }
        return null;
    }

    /**
     * The moment to try again, or the usual wait of a running request when the service gave none.
     *
     * @param int $resetat Moment given by the service, 0 when none.
     * @return int
     */
    private static function reset_or_default(int $resetat): int {
        if ($resetat > 0) {
            return $resetat;
        }
        return time() + request_inflight::RETRY_AFTER;
    }
}
